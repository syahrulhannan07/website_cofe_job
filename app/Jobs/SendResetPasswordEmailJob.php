<?php

namespace App\Jobs;

use App\Services\EmailCircuitBreaker;
use App\Services\EmailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class SendResetPasswordEmailJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $maxExceptions = 3;
    public array $backoff = [30, 60, 120];

    public string $email;
    public string $token;
    public string $resetLink;
    public ?int $expiresAt = null;

    public function __construct(string $email, string $token, string $resetLink, ?int $expiresAt = null)
    {
        $this->email = $email;
        $this->token = $token;
        $this->resetLink = $resetLink;
        $this->expiresAt = $expiresAt ?? now()->addMinutes(60)->timestamp;
    }

    /**
     * Gunakan batas kedaluwarsa asli token reset password (tidak diperpanjang pada retry).
     */
    public function retryUntil(): \DateTimeInterface
    {
        return Carbon::createFromTimestamp($this->expiresAt ?? now()->addMinutes(60)->timestamp);
    }

    public function handle(): void
    {
        $emailSender = app(EmailSender::class);
        $circuitBreaker = app(EmailCircuitBreaker::class);
        $maskedEmail = EmailSender::maskEmail($this->email);

        if ($this->expiresAt !== null && now()->timestamp >= $this->expiresAt) {
            Log::warning('Reset password email dilewati karena link sudah kedaluwarsa', [
                'email' => $maskedEmail,
                'email_type' => 'reset_password',
                'status' => 'failed',
                'reason' => 'reset_link_expired',
            ]);
            return;
        }

        // 1. Cek circuit breaker — jika paused, release untuk dicoba lagi hingga expiresAt
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            $retryAfter = $this->expiresAt !== null
                ? max(0, min(60, $this->expiresAt - now()->timestamp))
                : 60;

            if ($retryAfter <= 0) {
                return;
            }

            Log::warning('Reset password email ditunda karena circuit breaker aktif', [
                'email' => $maskedEmail,
                'email_type' => 'reset_password',
                'status' => 'deferred',
                'reason' => $reason,
                'retry_after' => $retryAfter,
            ]);

            $this->release($retryAfter);
            return;
        }

        // 2. Buat konten HTML email dengan escaping aman
        $safeResetLink = e($this->resetLink);
        $html = "
            <div style='font-family: sans-serif; padding: 20px; color: #4B2E2B;'>
                <h2>Halo!</h2>
                <p>Anda menerima email ini karena kami menerima permintaan atur ulang kata sandi untuk akun Anda.</p>
                <div style='text-align: center; margin: 30px 0;'>
                    <a href='{$safeResetLink}' style='background-color: #C69C6D; color: #4B2E2B; padding: 12px 25px; text-decoration: none; border-radius: 50px; font-weight: bold;'>
                        Atur Ulang Kata Sandi
                    </a>
                </div>
                <p>Link reset password ini akan kadaluarsa dalam 60 menit.</p>
                <p>Jika Anda tidak merasa meminta atur ulang kata sandi, abaikan email ini.</p>
                <hr style='border: none; border-top: 1px solid #D5C4B3; margin: 20px 0;'>
                <p style='font-size: 12px; color: #7A6555;'>Jika Anda kesulitan mengklik tombol 'Atur Ulang Kata Sandi', salin dan tempel URL di browser Anda: <br> {$safeResetLink}</p>
            </div>
        ";

        // 3. Kirim email via EmailSender (rate limiter & validasi SMTP dicek tepat 1x di dalam EmailSender)
        $result = $emailSender->sendHtml(
            $this->email,
            'Pengguna C.A.F.E.',
            'Reset Password Cofe Job',
            $html,
            EmailSender::PRIORITY_CRITICAL,
            'reset_password',
        );

        if (($result['result'] ?? null) === EmailSender::RESULT_DEFERRED) {
            $retryAfter = (int) ($result['retry_after'] ?? 60);
            if ($this->expiresAt !== null) {
                $retryAfter = max(0, min($retryAfter, $this->expiresAt - now()->timestamp));
            }
            if ($retryAfter > 0) {
                $this->release($retryAfter);
            }
            return;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendResetPasswordEmailJob gagal setelah semua retry', [
            'email' => EmailSender::maskEmail($this->email),
            'email_type' => 'reset_password',
            'status' => 'failed',
            'reason' => 'job_failed_permanently',
            'exception_class' => get_class($e),
            'smtp_code' => app(EmailCircuitBreaker::class)->extractSmtpCode($e),
        ]);
    }
}

<?php

namespace App\Jobs;

use App\Services\EmailCircuitBreaker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendResetPasswordEmailJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $maxExceptions = 3;

    public string $email;
    public string $token;
    public string $resetLink;

    public function __construct(string $email, string $token, string $resetLink)
    {
        $this->email = $email;
        $this->token = $token;
        $this->resetLink = $resetLink;
    }

    public function handle(): void
    {
        $emailSender = app(\App\Services\EmailSender::class);
        $circuitBreaker = app(\App\Services\EmailCircuitBreaker::class);

        // 1. Cek circuit breaker — jika paused, release tanpa mengkonsumsi attempts
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('Reset password email ditunda karena circuit breaker aktif', [
                'email' => $this->email,
                'reason' => $reason,
            ]);

            $this->release(60);
            return;
        }

        // 2. Buat konten HTML email
        $html = "
            <div style='font-family: sans-serif; padding: 20px; color: #4B2E2B;'>
                <h2>Halo!</h2>
                <p>Anda menerima email ini karena kami menerima permintaan atur ulang kata sandi untuk akun Anda.</p>
                <div style='text-align: center; margin: 30px 0;'>
                    <a href='{$this->resetLink}' style='background-color: #C69C6D; color: #4B2E2B; padding: 12px 25px; text-decoration: none; border-radius: 50px; font-weight: bold;'>
                        Atur Ulang Kata Sandi
                    </a>
                </div>
                <p>Link reset password ini akan kadaluarsa dalam 60 menit.</p>
                <p>Jika Anda tidak merasa meminta atur ulang kata sandi, abaikan email ini.</p>
                <hr style='border: none; border-top: 1px solid #D5C4B3; margin: 20px 0;'>
                <p style='font-size: 12px; color: #7A6555;'>Jika Anda kesulitan mengklik tombol 'Atur Ulang Kata Sandi', salin dan tempel URL di browser Anda: <br> {$this->resetLink}</p>
            </div>
        ";

        // 3. Kirim email via EmailSender (rate limiter dicek di dalam EmailSender)
        $result = $emailSender->sendHtml(
            $this->email,
            'Pengguna C.A.F.E.',
            'Reset Password Cofe Job',
            $html,
        );

        if ($result['result'] === 'deferred') {
            $this->release($result['retry_after'] ?? 60);
            return;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendResetPasswordEmailJob gagal setelah semua retry', [
            'email' => $this->email,
            'exception' => $e->getMessage(),
        ]);
    }
}

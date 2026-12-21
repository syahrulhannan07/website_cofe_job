<?php

namespace App\Jobs;

use App\Mail\OtpRegistrasiMail;
use App\Services\EmailCircuitBreaker;
use App\Services\EmailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class SendOtpEmailJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $maxExceptions = 3;
    public array $backoff = [30, 60, 120];

    public string $email;
    public string $nama;
    public string $kodeOtp;
    public string $tipe;
    public int $ttlMinutes;
    public ?int $expiresAt = null;

    public function __construct(
        string $email,
        string $nama,
        string $kodeOtp,
        string $tipe,
        int $ttlMinutes = 10,
        ?int $expiresAt = null
    ) {
        $this->email = $email;
        $this->nama = $nama;
        $this->kodeOtp = $kodeOtp;
        $this->tipe = $tipe;
        $this->ttlMinutes = $ttlMinutes;
        $this->expiresAt = $expiresAt ?? now()->addMinutes($ttlMinutes)->timestamp;
    }

    /**
     * Gunakan waktu kedaluwarsa OTP asli (bukan menghitung ulang now() + ttlMinutes setiap retry).
     */
    public function retryUntil(): \DateTimeInterface
    {
        return Carbon::createFromTimestamp($this->resolveExpiresAtTimestamp(Cache::get($this->cacheKey())));
    }

    public function handle(): void
    {
        $emailSender = app(EmailSender::class);
        $circuitBreaker = app(EmailCircuitBreaker::class);

        $cacheKey = $this->cacheKey();
        $data = Cache::get($cacheKey);
        $maskedEmail = EmailSender::maskEmail($this->email);

        // 1. Jika data OTP sudah tidak tersedia, berhenti tanpa mengirim email.
        if (!is_array($data) || empty($data['hash'])) {
            Log::warning('OTP email dilewati karena data OTP tidak tersedia atau kedaluwarsa', [
                'email' => $maskedEmail,
                'email_type' => 'otp',
                'tipe' => $this->tipe,
                'status' => 'skipped',
                'reason' => 'otp_data_missing_or_expired',
            ]);
            return;
        }

        // 2. Jika OTP sudah diganti oleh permintaan baru, job lama tidak boleh mengirim OTP lama.
        if (!Hash::check($this->kodeOtp, $data['hash'])) {
            Log::info('OTP email dilewati karena sudah diganti OTP baru', [
                'email' => $maskedEmail,
                'email_type' => 'otp',
                'tipe' => $this->tipe,
                'status' => 'skipped',
                'reason' => 'otp_replaced',
            ]);
            return;
        }

        // 3. Jika OTP sudah melewati waktu kedaluwarsa asli, berhenti tanpa mengirim email.
        $expiresAtTimestamp = $this->resolveExpiresAtTimestamp($data);
        if (now()->timestamp >= $expiresAtTimestamp) {
            Cache::forget($cacheKey);
            Log::warning('OTP email dilewati karena masa berlaku OTP sudah berakhir', [
                'email' => $maskedEmail,
                'email_type' => 'otp',
                'tipe' => $this->tipe,
                'status' => 'failed',
                'reason' => 'otp_expired',
            ]);
            return;
        }

        // 4. Cegah pengiriman OTP duplikat apabila kode yang sama sudah berstatus sent.
        if (($data['status'] ?? null) === 'sent') {
            Log::info('OTP email dilewati karena sudah berstatus sent', [
                'email' => $maskedEmail,
                'email_type' => 'otp',
                'tipe' => $this->tipe,
                'status' => 'skipped',
                'reason' => 'already_sent',
            ]);
            return;
        }

        // 5. Cek circuit breaker — jika paused, tandai deferred & release tanpa melewati expires_at.
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            $retryAfter = $this->clampRetryAfter(60, $expiresAtTimestamp);

            if ($retryAfter <= 0) {
                Cache::forget($cacheKey);
                Log::warning('OTP email dihentikan karena kedaluwarsa saat circuit breaker aktif', [
                    'email' => $maskedEmail,
                    'email_type' => 'otp',
                    'tipe' => $this->tipe,
                    'status' => 'failed',
                    'reason' => 'otp_expired_while_paused',
                ]);
                return;
            }

            Log::warning('OTP email ditunda karena circuit breaker aktif', [
                'email' => $maskedEmail,
                'email_type' => 'otp',
                'tipe' => $this->tipe,
                'status' => 'deferred',
                'reason' => $reason,
                'retry_after' => $retryAfter,
            ]);

            $this->updateCacheStatus($data, 'deferred', $expiresAtTimestamp);
            $this->release($retryAfter);
            return;
        }

        // 6. Kirim email via EmailSender (rate limiter & validasi SMTP dicek tepat 1x di dalam EmailSender).
        $result = $emailSender->send(
            $this->email,
            new OtpRegistrasiMail($this->nama, $this->kodeOtp, $this->ttlMinutes),
            EmailSender::PRIORITY_CRITICAL,
            'otp',
        );

        $sendStatus = $result['result'] ?? EmailSender::RESULT_FAILED;

        if ($sendStatus === EmailSender::RESULT_DEFERRED) {
            $retryAfter = $this->clampRetryAfter((int) ($result['retry_after'] ?? 60), $expiresAtTimestamp);
            if ($retryAfter <= 0) {
                Cache::forget($cacheKey);
                Log::warning('OTP email dihentikan karena kedaluwarsa saat ditunda', [
                    'email' => $maskedEmail,
                    'email_type' => 'otp',
                    'tipe' => $this->tipe,
                    'status' => 'failed',
                    'reason' => 'otp_expired_while_deferred',
                ]);
                return;
            }

            $this->updateCacheStatus($data, 'deferred', $expiresAtTimestamp);
            $this->release($retryAfter);
            return;
        }

        // Hanya tandai sent apabila EmailSender secara eksplisit mengembalikan RESULT_SENT.
        if ($sendStatus !== EmailSender::RESULT_SENT) {
            $this->updateCacheStatus($data, 'failed', $expiresAtTimestamp);
            Log::error('SendOtpEmailJob menerima status pengiriman bukan sent', [
                'email' => $maskedEmail,
                'email_type' => 'otp',
                'tipe' => $this->tipe,
                'status' => 'failed',
                'reason' => $result['reason'] ?? 'unexpected_send_result',
            ]);
            return;
        }

        $this->updateCacheStatus($data, 'sent', $expiresAtTimestamp);
    }

    public function failed(\Throwable $e): void
    {
        $data = Cache::get($this->cacheKey());
        $expiresAtTimestamp = $this->resolveExpiresAtTimestamp($data);
        $this->updateCacheStatus($data, 'failed', $expiresAtTimestamp);

        Log::error('SendOtpEmailJob gagal setelah semua retry', [
            'email' => EmailSender::maskEmail($this->email),
            'email_type' => 'otp',
            'tipe' => $this->tipe,
            'status' => 'failed',
            'reason' => 'job_failed_permanently',
            'exception_class' => get_class($e),
            'smtp_code' => app(EmailCircuitBreaker::class)->extractSmtpCode($e),
        ]);
    }

    private function cacheKey(): string
    {
        return 'otp_registrasi:' . $this->tipe . ':' . sha1(strtolower(trim($this->email)));
    }

    private function resolveExpiresAtTimestamp(mixed $data): int
    {
        if (is_array($data) && isset($data['expires_at']) && is_numeric($data['expires_at'])) {
            return (int) $data['expires_at'];
        }

        if ($this->expiresAt !== null) {
            return $this->expiresAt;
        }

        if (is_array($data) && isset($data['sent_at']) && is_numeric($data['sent_at'])) {
            return ((int) $data['sent_at']) + ($this->ttlMinutes * 60);
        }

        // Fallback untuk job lama tanpa expiresAt atau metadata cache.
        return now()->timestamp;
    }

    private function clampRetryAfter(int $desiredSeconds, int $expiresAtTimestamp): int
    {
        $remaining = $expiresAtTimestamp - now()->timestamp;
        if ($remaining <= 0) {
            return 0;
        }

        return max(1, min($desiredSeconds, $remaining));
    }

    private function updateCacheStatus(mixed $data, string $status, int $expiresAtTimestamp): void
    {
        if (!is_array($data) || empty($data['hash'])) {
            return;
        }

        // Hanya perbarui status jika cache masih menyimpan kode OTP yang sama.
        if (!Hash::check($this->kodeOtp, $data['hash'])) {
            return;
        }

        $data['status'] = $status;
        $data['expires_at'] = $expiresAtTimestamp;
        if ($status === 'sent') {
            $data['email_sent_at'] = now()->timestamp;
        }

        $expiresAt = Carbon::createFromTimestamp($expiresAtTimestamp);
        if ($expiresAt->isFuture()) {
            Cache::put($this->cacheKey(), $data, $expiresAt);
        } else {
            Cache::forget($this->cacheKey());
        }
    }
}

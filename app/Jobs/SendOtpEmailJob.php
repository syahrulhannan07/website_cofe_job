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

    public function __construct(string $email, string $nama, string $kodeOtp, string $tipe, int $ttlMinutes = 10)
    {
        $this->email = $email;
        $this->nama = $nama;
        $this->kodeOtp = $kodeOtp;
        $this->tipe = $tipe;
        $this->ttlMinutes = $ttlMinutes;
    }

    /**
     * Izinkan penundaan akibat circuit breaker/rate limiter tanpa menghabiskan
     * kuota exception, namun jangan pernah retry melewati masa berlaku OTP.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes($this->ttlMinutes);
    }

    public function handle(): void
    {
        $emailSender = app(EmailSender::class);
        $circuitBreaker = app(EmailCircuitBreaker::class);

        $cacheKey = $this->cacheKey();
        $data = Cache::get($cacheKey);

        // Cegah pengiriman OTP duplikat apabila kode yang sama sudah berhasil dikirim
        if (is_array($data)
            && ($data['status'] ?? null) === 'sent'
            && !empty($data['hash'])
            && Hash::check($this->kodeOtp, $data['hash'])
        ) {
            Log::info('OTP email dilewati karena sudah berstatus sent', [
                'email' => $this->email,
                'tipe' => $this->tipe,
            ]);
            return;
        }

        // 1. Cek circuit breaker — jika paused, release untuk dicoba lagi
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('OTP email ditunda karena circuit breaker aktif', [
                'email' => $this->email,
                'tipe' => $this->tipe,
                'reason' => $reason,
            ]);

            $this->updateCacheStatus($data, 'deferred');
            $this->release(60);
            return;
        }

        // 2. Kirim email via EmailSender (rate limiter & validasi SMTP dicek tepat 1x di dalam EmailSender)
        $result = $emailSender->send(
            $this->email,
            new OtpRegistrasiMail($this->nama, $this->kodeOtp, $this->ttlMinutes),
            EmailSender::PRIORITY_CRITICAL,
        );

        if ($result['result'] === EmailSender::RESULT_DEFERRED) {
            $this->updateCacheStatus($data, 'deferred');
            $this->release($result['retry_after'] ?? 60);
            return;
        }

        // 3. Tandai email benar-benar berhasil diserahkan ke SMTP mailer
        $this->updateCacheStatus($data, 'sent');
    }

    public function failed(\Throwable $e): void
    {
        $data = Cache::get($this->cacheKey());
        $this->updateCacheStatus($data, 'failed');

        Log::error('SendOtpEmailJob gagal setelah semua retry', [
            'email' => $this->email,
            'tipe' => $this->tipe,
            'exception_class' => get_class($e),
            'exception' => $e->getMessage(),
        ]);
    }

    private function cacheKey(): string
    {
        return 'otp_registrasi:' . $this->tipe . ':' . sha1(strtolower(trim($this->email)));
    }

    private function updateCacheStatus(mixed $data, string $status): void
    {
        if (!is_array($data) || empty($data['hash'])) {
            return;
        }

        // Hanya perbarui status jika cache masih menyimpan kode OTP yang sama
        if (!Hash::check($this->kodeOtp, $data['hash'])) {
            return;
        }

        $data['status'] = $status;
        if ($status === 'sent') {
            $data['email_sent_at'] = now()->timestamp;
        }

        $expiresAt = isset($data['sent_at'])
            ? \Illuminate\Support\Carbon::createFromTimestamp((int) $data['sent_at'])->addMinutes($this->ttlMinutes)
            : now()->addMinutes($this->ttlMinutes);

        if ($expiresAt->isFuture()) {
            Cache::put($this->cacheKey(), $data, $expiresAt);
        }
    }
}

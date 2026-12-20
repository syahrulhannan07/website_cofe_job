<?php

namespace App\Jobs;

use App\Mail\OtpRegistrasiMail;
use App\Services\EmailCircuitBreaker;
use App\Services\EmailRateLimiter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendOtpEmailJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $maxExceptions = 3;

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

    public function handle(): void
    {
        $emailSender = app(\App\Services\EmailSender::class);
        $circuitBreaker = app(EmailCircuitBreaker::class);

        // 1. Cek circuit breaker — jika paused, release tanpa mengkonsumsi attempts
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('OTP email ditunda karena circuit breaker aktif', [
                'email' => $this->email,
                'reason' => $reason,
            ]);

            $this->release(60);
            return;
        }

        // 2. Kirim email via EmailSender (rate limiter dicek di dalam EmailSender)
        $result = $emailSender->send(
            $this->email,
            new OtpRegistrasiMail($this->nama, $this->kodeOtp, $this->ttlMinutes),
        );

        if ($result['result'] === 'deferred') {
            $this->release($result['retry_after'] ?? 60);
            return;
        }

        // 3. Update cache status
        $cacheKey = 'otp_registrasi:' . $this->tipe . ':' . sha1(strtolower(trim($this->email)));
        $data = Cache::get($cacheKey);

        if (is_array($data)) {
            $data['status'] = 'sent';
            Cache::put($cacheKey, $data, now()->addMinutes($this->ttlMinutes));
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendOtpEmailJob gagal setelah semua retry', [
            'email' => $this->email,
            'tipe' => $this->tipe,
            'exception' => $e->getMessage(),
        ]);
    }
}

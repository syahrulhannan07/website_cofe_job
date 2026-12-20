<?php

namespace App\Services;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;

class EmailCircuitBreaker
{
    private const KEY_GLOBAL = 'cb:email:global';
    private const KEY_REASON = 'cb:email:reason';
    private const KEY_PAUSED_AT = 'cb:email:paused_at';

    private const ERROR_DAILY_LIMIT = '550_5_4_5';

    /**
     * Cek apakah pengiriman email secara global sedang dijeda.
     */
    public function isPaused(): bool
    {
        return Cache::get(self::KEY_GLOBAL) === 'paused';
    }

    /**
     * Aktifkan jeda global karena batas harian Gmail terlampaui.
     * Status bertahan sampai administrator membuka secara manual.
     */
    public function pause(string $reason = self::ERROR_DAILY_LIMIT): void
    {
        Cache::put(self::KEY_GLOBAL, 'paused');
        Cache::put(self::KEY_REASON, $reason);
        Cache::put(self::KEY_PAUSED_AT, now()->toIso8601String());

        Log::warning('Email circuit breaker diaktifkan', [
            'reason' => $reason,
            'paused_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Buka jeda global (hanya administrator manual).
     */
    public function unlock(): void
    {
        Cache::forget(self::KEY_GLOBAL);
        Cache::forget(self::KEY_REASON);
        Cache::forget(self::KEY_PAUSED_AT);

        Log::info('Email circuit breaker dibuka oleh administrator');
    }

    /**
     * Ambil alasan jeda saat ini.
     */
    public function getReason(): ?string
    {
        return Cache::get(self::KEY_REASON);
    }

    /**
     * Ambil waktu jeda diaktifkan.
     */
    public function getPausedAt(): ?string
    {
        return Cache::get(self::KEY_PAUSED_AT);
    }

    /**
     * Deteksi apakah exception adalah error batas harian Gmail 550 5.4.5.
     */
    public function isDailyLimitExceeded(\Throwable $e): bool
    {
        $message = $e->getMessage();

        // Deteksi kode SMTP 550 dengan enhanced code 5.4.5
        if (str_contains($message, '5.4.5') && str_contains($message, '550')) {
            return true;
        }

        // Deteksi pesan Gmail "Daily user sending limit exceeded"
        if (stripos($message, 'daily user sending limit') !== false) {
            return true;
        }

        // Deteksi via TransportException dengan kode 550
        if ($e instanceof TransportException) {
            $debug = $e->getDebug();
            if (str_contains($debug, '5.4.5') || str_contains($debug, 'Daily user sending limit')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tangani exception SMTP. Jika 550 5.4.5, aktifkan circuit breaker.
     * Jika bukan, biarkan job melempar exception untuk retry normal.
     */
    public function handleSmtpException(\Throwable $e, ShouldQueue $job): void
    {
        if ($this->isDailyLimitExceeded($e)) {
            $this->pause(self::ERROR_DAILY_LIMIT);

            // Jangan melempar exception — job akan di-release dengan delay,
            // tidak mengkonsumsi attempts, tidak hilang dari antrean.
            return;
        }

        // Error SMTP lainnya (4xx, timeout, auth failure, dll.)
        // Biarkan job melempar exception untuk retry sesuai --tries.
        throw $e;
    }
}

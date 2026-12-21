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
     * Status bertahan tanpa TTL otomatis sampai administrator membuka secara manual
     * agar status tidak hilang saat aplikasi restart.
     */
    public function pause(string $reason = self::ERROR_DAILY_LIMIT): void
    {
        $alreadyPaused = $this->isPaused();
        $pausedAt = $alreadyPaused ? ($this->getPausedAt() ?? now()->toIso8601String()) : now()->toIso8601String();

        Cache::forever(self::KEY_GLOBAL, 'paused');
        Cache::forever(self::KEY_REASON, $reason);
        if (!$alreadyPaused || !$this->getPausedAt()) {
            Cache::forever(self::KEY_PAUSED_AT, $pausedAt);
        }

        Log::warning('Email circuit breaker diaktifkan', [
            'status' => 'paused',
            'reason' => $reason,
            'paused_at' => $pausedAt,
            'unlock_mechanism' => 'manual',
            'unlock_command' => 'php artisan email:circuit-breaker:unlock',
            'already_paused' => $alreadyPaused,
        ]);
    }

    /**
     * Buka jeda global (hanya administrator manual).
     */
    public function unlock(): void
    {
        $previousReason = $this->getReason();
        $previousPausedAt = $this->getPausedAt();

        Cache::forget(self::KEY_GLOBAL);
        Cache::forget(self::KEY_REASON);
        Cache::forget(self::KEY_PAUSED_AT);

        Log::info('Email circuit breaker dibuka oleh administrator', [
            'status' => 'normal',
            'previous_reason' => $previousReason,
            'previous_paused_at' => $previousPausedAt,
        ]);
    }

    /**
     * Ambil ringkasan diagnostik status circuit breaker.
     *
     * @return array{active: bool, status: string, reason: ?string, paused_at: ?string, unlock_mechanism: string, unlock_command: string}
     */
    public function getStatus(): array
    {
        $active = $this->isPaused();

        return [
            'active' => $active,
            'status' => $active ? 'paused' : 'normal',
            'reason' => $active ? $this->getReason() : null,
            'paused_at' => $active ? $this->getPausedAt() : null,
            'unlock_mechanism' => 'manual',
            'unlock_command' => 'php artisan email:circuit-breaker:unlock',
        ];
    }

    /**
     * Ekstrak kode SMTP dari exception (mis. "550 5.4.5", "535 5.7.8", atau "421").
     */
    public function extractSmtpCode(\Throwable $e): ?string
    {
        $sources = [$e->getMessage()];
        if ($e instanceof TransportException) {
            $sources[] = $e->getDebug();
        }

        foreach ($sources as $text) {
            if (!is_string($text) || $text === '') {
                continue;
            }
            if (preg_match('/\b([45]\d{2})[\s-](\d\.\d\.\d)\b/', $text, $matches) === 1) {
                return $matches[1] . ' ' . $matches[2];
            }
        }

        foreach ($sources as $text) {
            if (!is_string($text) || $text === '') {
                continue;
            }
            if (preg_match('/\b([45]\d{2})\b/', $text, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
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

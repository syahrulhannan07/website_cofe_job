<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class EmailRateLimiter
{
    private const KEY_GLOBAL_PER_MINUTE = 'rl:email:global:minute:';
    private const KEY_GLOBAL_PER_DAY = 'rl:email:global:day:';

    // Batas global (berlaku untuk email prioritas tinggi seperti OTP & reset password)
    private const LIMIT_PER_MINUTE = 5;
    private const LIMIT_PER_DAY = 300;

    // Batas email notifikasi biasa agar menyisakan cadangan kuota bagi OTP & reset password
    private const NORMAL_LIMIT_PER_MINUTE = 4;
    private const NORMAL_LIMIT_PER_DAY = 250;

    /**
     * Cek dan catat satu kuota pengiriman email global.
     *
     * Satu email hanya boleh memanggil method ini satu kali (melalui EmailSender).
     * Jika ditolak oleh rate limiter, counter dikembalikan agar retry tidak menguras kuota.
     *
     * @param  string  $priority  'critical' (OTP/reset password) atau 'normal' (notifikasi)
     * @return array{allowed: bool, remaining_minute: int, remaining_day: int, retry_after: int, priority: string}
     */
    public function check(string $priority = 'critical'): array
    {
        $now = now();
        $minuteKey = self::KEY_GLOBAL_PER_MINUTE . $now->format('Y-m-d-H-i');
        $dayKey = self::KEY_GLOBAL_PER_DAY . $now->format('Y-m-d');

        $isNormal = $priority === 'normal';
        $minuteLimit = $isNormal ? self::NORMAL_LIMIT_PER_MINUTE : self::LIMIT_PER_MINUTE;
        $dayLimit = $isNormal ? self::NORMAL_LIMIT_PER_DAY : self::LIMIT_PER_DAY;

        // Inisialisasi counter jika belum ada (atomic via Cache::add)
        Cache::add($minuteKey, 0, 60);
        Cache::add($dayKey, 0, 86400);

        $minuteCount = (int) Cache::increment($minuteKey);
        $dayCount = (int) Cache::increment($dayKey);

        $allowed = $minuteCount <= $minuteLimit && $dayCount <= $dayLimit;

        if (!$allowed) {
            // Kembalikan counter karena email ini tidak jadi dikirim
            $this->safeDecrement($minuteKey);
            $this->safeDecrement($dayKey);
            $minuteCount = max(0, $minuteCount - 1);
            $dayCount = max(0, $dayCount - 1);
        }

        $remainingMinute = max(0, $minuteLimit - $minuteCount);
        $remainingDay = max(0, $dayLimit - $dayCount);

        $retryAfter = 0;
        if (!$allowed) {
            if ($dayCount >= $dayLimit) {
                $nextDay = $now->copy()->addDay()->startOfDay();
                $retryAfter = max(60, (int) $now->diffInSeconds($nextDay));
            } else {
                $nextMinute = $now->copy()->addMinute()->startOfMinute();
                $retryAfter = max(1, (int) $now->diffInSeconds($nextMinute));
            }

            Log::warning('Rate limiter email global terlampaui', [
                'priority' => $priority,
                'minute_count' => $minuteCount,
                'minute_limit' => $minuteLimit,
                'day_count' => $dayCount,
                'day_limit' => $dayLimit,
                'retry_after' => $retryAfter,
            ]);
        }

        return [
            'allowed' => $allowed,
            'remaining_minute' => $remainingMinute,
            'remaining_day' => $remainingDay,
            'retry_after' => $retryAfter,
            'priority' => $priority,
        ];
    }

    /**
     * Kembalikan satu slot kuota jika pengiriman dibatalkan sebelum diterima SMTP.
     */
    public function releaseSlot(): void
    {
        $now = now();
        $this->safeDecrement(self::KEY_GLOBAL_PER_MINUTE . $now->format('Y-m-d-H-i'));
        $this->safeDecrement(self::KEY_GLOBAL_PER_DAY . $now->format('Y-m-d'));
    }

    /**
     * Ambil snapshot pemakaian kuota saat ini tanpa menambah counter.
     *
     * @return array{minute_count: int, day_count: int, limit_per_minute: int, limit_per_day: int, normal_limit_per_minute: int, normal_limit_per_day: int}
     */
    public function getUsageSnapshot(): array
    {
        $now = now();

        return [
            'minute_count' => (int) Cache::get(self::KEY_GLOBAL_PER_MINUTE . $now->format('Y-m-d-H-i'), 0),
            'day_count' => (int) Cache::get(self::KEY_GLOBAL_PER_DAY . $now->format('Y-m-d'), 0),
            'limit_per_minute' => self::LIMIT_PER_MINUTE,
            'limit_per_day' => self::LIMIT_PER_DAY,
            'normal_limit_per_minute' => self::NORMAL_LIMIT_PER_MINUTE,
            'normal_limit_per_day' => self::NORMAL_LIMIT_PER_DAY,
        ];
    }

    public function getLimitPerMinute(): int
    {
        return self::LIMIT_PER_MINUTE;
    }

    public function getLimitPerDay(): int
    {
        return self::LIMIT_PER_DAY;
    }

    public function getNormalLimitPerMinute(): int
    {
        return self::NORMAL_LIMIT_PER_MINUTE;
    }

    public function getNormalLimitPerDay(): int
    {
        return self::NORMAL_LIMIT_PER_DAY;
    }

    private function safeDecrement(string $key): void
    {
        if ((int) Cache::get($key, 0) > 0) {
            Cache::decrement($key);
        }
    }
}

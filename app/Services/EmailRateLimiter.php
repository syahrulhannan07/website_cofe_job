<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class EmailRateLimiter
{
    private const KEY_GLOBAL_PER_MINUTE = 'rl:email:global:minute:';
    private const KEY_GLOBAL_PER_DAY = 'rl:email:global:day:';

    private const LIMIT_PER_MINUTE = 5;
    private const LIMIT_PER_DAY = 300;

    /**
     * Cek apakah pengiriman email melebihi batas global.
     *
     * @return array{allowed: bool, remaining_minute: int, remaining_day: int, retry_after: int}
     */
    public function check(): array
    {
        $now = now();
        $minuteKey = self::KEY_GLOBAL_PER_MINUTE . $now->format('Y-m-d-H-i');
        $dayKey = self::KEY_GLOBAL_PER_DAY . $now->format('Y-m-d');

        // Inisialisasi counter jika belum ada (atomic via Cache::add)
        $minuteInitialized = Cache::add($minuteKey, 0, 60);
        $dayInitialized = Cache::add($dayKey, 0, 86400);

        // Increment counter (atomic via Cache::increment)
        $minuteCount = (int) Cache::increment($minuteKey) - ($minuteInitialized ? 1 : 0);
        $dayCount = (int) Cache::increment($dayKey) - ($dayInitialized ? 1 : 0);

        // Perbaikan: Cache::increment mengembalikan nilai baru setelah increment.
        // Jika baru diinisialisasi (add berhasil), increment akan membuatnya 1,
        // tapi kita ingin menghitung pemanggilan saat ini sebagai 1.
        // Jika tidak diinisialisasi, increment menambah nilai yang sudah ada.
        if ($minuteInitialized) {
            $minuteCount = 1;
        }
        if ($dayInitialized) {
            $dayCount = 1;
        }

        $allowed = $minuteCount <= self::LIMIT_PER_MINUTE && $dayCount <= self::LIMIT_PER_DAY;

        $remainingMinute = max(0, self::LIMIT_PER_MINUTE - $minuteCount);
        $remainingDay = max(0, self::LIMIT_PER_DAY - $dayCount);

        // Hitung waktu tunggu sampai menit berikutnya jika limit per menit terlampaui
        $retryAfter = 0;
        if (!$allowed) {
            $nextMinute = $now->copy()->addMinute()->startOfMinute();
            $retryAfter = (int) $now->diffInSeconds($nextMinute);
            if ($retryAfter < 1) {
                $retryAfter = 1;
            }
        }

        if (!$allowed) {
            Log::warning('Rate limiter email global terlampaui', [
                'minute_count' => $minuteCount,
                'day_count' => $dayCount,
                'retry_after' => $retryAfter,
            ]);
        }

        return [
            'allowed' => $allowed,
            'remaining_minute' => $remainingMinute,
            'remaining_day' => $remainingDay,
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * Ambil batas per menit.
     */
    public function getLimitPerMinute(): int
    {
        return self::LIMIT_PER_MINUTE;
    }

    /**
     * Ambil batas per hari.
     */
    public function getLimitPerDay(): int
    {
        return self::LIMIT_PER_DAY;
    }
}

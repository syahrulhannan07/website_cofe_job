<?php

namespace App\Console\Commands;

use App\Services\EmailCircuitBreaker;
use Illuminate\Console\Command;

class EmailCircuitBreakerUnlockCommand extends Command
{
    protected $signature = 'email:circuit-breaker:unlock {--status : Tampilkan informasi diagnostik tanpa membuka jeda}';

    protected $description = 'Tampilkan status atau buka jeda global pengiriman email (circuit breaker) secara manual';

    public function handle(): int
    {
        $circuitBreaker = app(EmailCircuitBreaker::class);
        $status = $circuitBreaker->getStatus();

        if ($this->option('status')) {
            $this->line('Status aktif: ' . ($status['active'] ? 'YA (JEDA)' : 'TIDAK (NORMAL)'));
            $this->line('Alasan jeda: ' . ($status['reason'] ?? '-'));
            $this->line('Waktu jeda: ' . ($status['paused_at'] ?? '-'));
            $this->line('Mekanisme pembukaan: ' . $status['unlock_mechanism'] . ' (' . $status['unlock_command'] . ')');
            return Command::SUCCESS;
        }

        if (!$status['active']) {
            $this->info('Circuit breaker tidak dalam status jeda. Pengiriman email normal.');
            return Command::SUCCESS;
        }

        $reason = $status['reason'] ?? 'tidak diketahui';
        $pausedAt = $status['paused_at'] ?? 'tidak diketahui';

        $this->warn('Circuit breaker saat ini dalam status JEDA.');
        $this->warn("Status aktif: YA ({$status['status']})");
        $this->warn("Alasan jeda: {$reason}");
        $this->warn("Waktu jeda: {$pausedAt}");
        $this->warn("Mekanisme pembukaan: {$status['unlock_mechanism']} ({$status['unlock_command']})");

        if (!$this->confirm('Yakin ingin membuka jeda pengiriman email?')) {
            $this->info('Dibatalkan.');
            return Command::FAILURE;
        }

        $circuitBreaker->unlock();

        $this->info('Circuit breaker berhasil dibuka. Pengiriman email akan dilanjutkan.');

        return Command::SUCCESS;
    }
}

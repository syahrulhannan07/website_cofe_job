<?php

namespace App\Console\Commands;

use App\Services\EmailCircuitBreaker;
use Illuminate\Console\Command;

class EmailCircuitBreakerUnlockCommand extends Command
{
    protected $signature = 'email:circuit-breaker:unlock';

    protected $description = 'Buka jeda global pengiriman email (circuit breaker) secara manual';

    public function handle(): int
    {
        $circuitBreaker = app(EmailCircuitBreaker::class);

        if (!$circuitBreaker->isPaused()) {
            $this->info('Circuit breaker tidak dalam status jeda. Pengiriman email normal.');
            return Command::SUCCESS;
        }

        $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
        $pausedAt = $circuitBreaker->getPausedAt() ?? 'tidak diketahui';

        $this->warn("Circuit breaker saat ini dalam status JEDA.");
        $this->warn("Alasan: {$reason}");
        $this->warn("Diaktifkan pada: {$pausedAt}");

        if (!$this->confirm('Yakin ingin membuka jeda pengiriman email?')) {
            $this->info('Dibatalkan.');
            return Command::FAILURE;
        }

        $circuitBreaker->unlock();

        $this->info('Circuit breaker berhasil dibuka. Pengiriman email akan dilanjutkan.');

        return Command::SUCCESS;
    }
}

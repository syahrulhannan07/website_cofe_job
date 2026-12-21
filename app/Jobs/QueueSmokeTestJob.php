<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Redis;

class QueueSmokeTestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public function handle(): void
    {
        Redis::setex(
            'queue_smoke_test',
            300,
            json_encode([
                'status' => 'processed',
                'processed_at' => now()->toIso8601String(),
                'worker' => gethostname(),
            ])
        );
    }
}

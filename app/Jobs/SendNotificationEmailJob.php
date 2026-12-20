<?php

namespace App\Jobs;

use App\Services\EmailCircuitBreaker;
use App\Services\EmailRateLimiter;
use App\Services\EmailSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendNotificationEmailJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;
    public int $maxExceptions = 3;

    public $notifiable;
    public $notification;

    public function __construct($notifiable, Notification $notification)
    {
        $this->notifiable = $notifiable;
        $this->notification = $notification;
    }

    public function handle(): void
    {
        $emailSender = app(EmailSender::class);
        $circuitBreaker = app(EmailCircuitBreaker::class);
        $rateLimiter = app(EmailRateLimiter::class);

        // 1. Cek circuit breaker — jika paused, release tanpa mengkonsumsi attempts
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('Notifikasi email ditunda karena circuit breaker aktif', [
                'email' => $this->notifiable->email ?? 'unknown',
                'reason' => $reason,
                'notification' => get_class($this->notification),
            ]);

            $this->release(60);
            return;
        }

        // 2. Cek rate limiter global — jika terlampaui, release tanpa mengkonsumsi attempts
        $rateCheck = $rateLimiter->check();
        if (!$rateCheck['allowed']) {
            Log::warning('Notifikasi email ditunda karena rate limiter global', [
                'email' => $this->notifiable->email ?? 'unknown',
                'retry_after' => $rateCheck['retry_after'],
                'notification' => get_class($this->notification),
            ]);

            $this->release($rateCheck['retry_after'] ?? 60);
            return;
        }

        // 3. Bangun MailMessage dari notifikasi
        $mailMessage = $this->notification->toMail($this->notifiable);

        if (!$mailMessage instanceof MailMessage) {
            return;
        }

        $email = $this->notifiable->email;
        $name = $this->notifiable->nama_pengguna ?? $this->notifiable->name ?? 'User';

        // 4. Kirim email via EmailSender
        $result = $emailSender->sendNotification($email, $name, $mailMessage);

        if ($result['result'] === 'deferred') {
            $this->release($result['retry_after'] ?? 60);
            return;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendNotificationEmailJob gagal setelah semua retry', [
            'notification' => get_class($this->notification),
            'exception' => $e->getMessage(),
        ]);
    }
}

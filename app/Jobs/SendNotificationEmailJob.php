<?php

namespace App\Jobs;

use App\Services\EmailCircuitBreaker;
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
    public array $backoff = [30, 60, 120];

    public $notifiable;
    public $notification;

    public function __construct($notifiable, Notification $notification)
    {
        $this->notifiable = $notifiable;
        $this->notification = $notification;
    }

    /**
     * Izinkan penundaan akibat circuit breaker/rate limiter hingga 24 jam
     * tanpa menghabiskan kuota 3 exception untuk error SMTP nyata.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(24);
    }

    public function handle(): void
    {
        $emailSender = app(EmailSender::class);
        $circuitBreaker = app(EmailCircuitBreaker::class);

        $email = method_exists($this->notifiable, 'routeNotificationFor')
            ? $this->notifiable->routeNotificationFor('mail', $this->notification)
            : ($this->notifiable->email ?? null);

        if (empty($email) || !is_string($email)) {
            Log::warning('Notifikasi email dilewati karena alamat email tidak tersedia', [
                'notification' => get_class($this->notification),
            ]);
            return;
        }

        // 1. Cek circuit breaker — jika paused, release tanpa menambah counter rate limiter
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            Log::warning('Notifikasi email ditunda karena circuit breaker aktif', [
                'email' => $email,
                'reason' => $reason,
                'notification' => get_class($this->notification),
            ]);

            $this->release(60);
            return;
        }

        // 2. Bangun MailMessage dari notifikasi
        $mailMessage = $this->notification->toMail($this->notifiable);

        if (!$mailMessage instanceof MailMessage) {
            return;
        }

        $name = $this->notifiable->nama_pengguna ?? $this->notifiable->name ?? 'User';

        // 3. Kirim email via EmailSender (rate limiter & validasi SMTP dicek tepat 1x di dalam EmailSender)
        $result = $emailSender->sendNotification(
            $email,
            $name,
            $mailMessage,
            EmailSender::PRIORITY_NORMAL,
        );

        if ($result['result'] === EmailSender::RESULT_DEFERRED) {
            $this->release($result['retry_after'] ?? 60);
            return;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendNotificationEmailJob gagal setelah semua retry', [
            'notification' => get_class($this->notification),
            'exception_class' => get_class($e),
            'exception' => $e->getMessage(),
        ]);
    }
}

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
use Illuminate\Support\Carbon;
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
    public ?int $retryUntilTimestamp = null;

    public function __construct($notifiable, Notification $notification, ?int $retryUntilTimestamp = null)
    {
        $this->notifiable = $notifiable;
        $this->notification = $notification;
        $this->retryUntilTimestamp = $retryUntilTimestamp ?? now()->addHours(24)->timestamp;
    }

    /**
     * Gunakan batas waktu retry asli (tidak diperpanjang setiap kali retry).
     */
    public function retryUntil(): \DateTimeInterface
    {
        return Carbon::createFromTimestamp($this->retryUntilTimestamp ?? now()->addHours(24)->timestamp);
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
                'email_type' => 'notification',
                'notification' => get_class($this->notification),
                'status' => 'skipped',
                'reason' => 'recipient_email_missing',
            ]);
            return;
        }

        $maskedEmail = EmailSender::maskEmail($email);

        if ($this->retryUntilTimestamp !== null && now()->timestamp >= $this->retryUntilTimestamp) {
            Log::warning('Notifikasi email dihentikan karena melewati batas retry', [
                'email' => $maskedEmail,
                'email_type' => 'notification',
                'notification' => get_class($this->notification),
                'status' => 'failed',
                'reason' => 'retry_window_expired',
            ]);
            return;
        }

        // 1. Cek circuit breaker — jika paused, release tanpa menambah counter rate limiter
        if ($circuitBreaker->isPaused()) {
            $reason = $circuitBreaker->getReason() ?? 'tidak diketahui';
            $retryAfter = $this->retryUntilTimestamp !== null
                ? max(0, min(60, $this->retryUntilTimestamp - now()->timestamp))
                : 60;

            if ($retryAfter <= 0) {
                return;
            }

            Log::warning('Notifikasi email ditunda karena circuit breaker aktif', [
                'email' => $maskedEmail,
                'email_type' => 'notification',
                'notification' => get_class($this->notification),
                'status' => 'deferred',
                'reason' => $reason,
                'retry_after' => $retryAfter,
            ]);

            $this->release($retryAfter);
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
            'notification',
        );

        if (($result['result'] ?? null) === EmailSender::RESULT_DEFERRED) {
            $retryAfter = (int) ($result['retry_after'] ?? 60);
            if ($this->retryUntilTimestamp !== null) {
                $retryAfter = max(0, min($retryAfter, $this->retryUntilTimestamp - now()->timestamp));
            }
            if ($retryAfter > 0) {
                $this->release($retryAfter);
            }
            return;
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('SendNotificationEmailJob gagal setelah semua retry', [
            'email_type' => 'notification',
            'notification' => get_class($this->notification),
            'status' => 'failed',
            'reason' => 'job_failed_permanently',
            'exception_class' => get_class($e),
            'smtp_code' => app(EmailCircuitBreaker::class)->extractSmtpCode($e),
        ]);
    }
}

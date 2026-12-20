<?php

namespace App\Mail\Channels;

use App\Jobs\SendNotificationEmailJob;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ProtectedMailChannel
{
    /**
     * Kirim notifikasi email dengan perlindungan circuit breaker dan rate limiter.
     *
     * Channel ini tidak memanggil EmailSender secara langsung. Sebaliknya,
     * channel ini melakukan dispatch job terpisah (SendNotificationEmailJob)
     * sehingga:
     *   - Jika circuit breaker aktif, job di-release dengan delay (tidak hilang).
     *   - Jika rate limiter tercapai, job di-release dengan delay (tidak hilang).
     *   - Notifikasi database, FCM, dan WhatsApp tetap berjalan secara independen
     *     karena channel ini tidak melempar exception ketika email ditunda.
     */
    public function send($notifiable, Notification $notification): void
    {
        $mailMessage = $notification->toMail($notifiable);

        if (!$mailMessage instanceof MailMessage) {
            return;
        }

        // Dispatch job terpadu untuk pengiriman email notifikasi.
        // Job ini menggunakan ShouldBeEncrypted agar payload (termasuk notifikasi)
        // tidak tersimpan sebagai plaintext di antrean.
        SendNotificationEmailJob::dispatch($notifiable, $notification)
            ->onConnection('redis')
            ->onQueue('emails-critical');
    }
}

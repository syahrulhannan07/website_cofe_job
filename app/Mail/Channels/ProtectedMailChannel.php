<?php

namespace App\Mail\Channels;

use App\Jobs\SendNotificationEmailJob;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class ProtectedMailChannel
{
    /**
     * Kirim notifikasi email dengan perlindungan circuit breaker dan rate limiter.
     *
     * Channel ini tidak memanggil EmailSender secara langsung. Sebaliknya,
     * channel ini melakukan dispatch job terpisah (SendNotificationEmailJob)
     * ke antrean `emails` (prioritas di bawah `emails-critical` yang khusus OTP/reset)
     * sehingga:
     *   - OTP dan reset password selalu diprioritaskan oleh worker email.
     *   - Jika circuit breaker aktif atau rate limiter tercapai, job di-release dengan delay.
     *   - Notifikasi database, Reverb, FCM, dan WhatsApp tetap berjalan secara independen
     *     karena channel ini tidak melempar exception.
     */
    public function send($notifiable, Notification $notification): void
    {
        $email = method_exists($notifiable, 'routeNotificationFor')
            ? $notifiable->routeNotificationFor('mail', $notification)
            : ($notifiable->email ?? null);

        if (empty($email) || !is_string($email)) {
            Log::warning('ProtectedMailChannel: alamat email penerima kosong, notifikasi dilewati', [
                'notification' => get_class($notification),
            ]);
            return;
        }

        $mailMessage = $notification->toMail($notifiable);

        if (!$mailMessage instanceof MailMessage) {
            return;
        }

        try {
            // Dispatch job terpadu ke antrean `emails` dengan enkripsi payload.
            // Tanpa hardcode onConnection('redis'), Laravel mengikuti QUEUE_CONNECTION:
            // 'sync' pada testing (tidak bocor ke Redis lokal) dan 'redis' pada lokal/Docker/production.
            SendNotificationEmailJob::dispatch($notifiable, $notification)
                ->onQueue('emails');
        } catch (\Throwable $e) {
            Log::error('ProtectedMailChannel: gagal mengantrekan SendNotificationEmailJob', [
                'email' => $email,
                'notification' => get_class($notification),
                'exception' => $e->getMessage(),
            ]);
        }
    }
}

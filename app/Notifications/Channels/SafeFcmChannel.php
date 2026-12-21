<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use NotificationChannels\Fcm\FcmChannel;

class SafeFcmChannel
{
    /**
     * Wrapper aman di atas FcmChannel agar:
     * - Kegagalan Firebase/FCM tidak menggagalkan channel database, email, atau WhatsApp.
     * - Token kosong atau kredensial Firebase yang belum tersedia dilewati dengan rapi.
     * - Pengujian yang mem-mock FcmChannel::class di container tetap berjalan normal.
     */
    public function send(mixed $notifiable, Notification $notification): void
    {
        $isBound = app()->bound(FcmChannel::class);

        if (!$isBound) {
            $tokens = array_filter(Arr::wrap(
                method_exists($notifiable, 'routeNotificationFor')
                    ? $notifiable->routeNotificationFor('fcm', $notification)
                    : null
            ));

            if (empty($tokens)) {
                Log::debug('SafeFcmChannel: token FCM tidak tersedia, push dilewati', [
                    'notification' => get_class($notification),
                ]);
                return;
            }

            if (!$this->isFirebaseConfigured()) {
                Log::warning('SafeFcmChannel: kredensial Firebase belum tersedia, push FCM dilewati', [
                    'notification' => get_class($notification),
                ]);
                return;
            }
        }

        try {
            app(FcmChannel::class)->send($notifiable, $notification);
        } catch (\Throwable $e) {
            Log::error('SafeFcmChannel: gagal mengirim push notification FCM', [
                'notification' => get_class($notification),
                'exception_class' => get_class($e),
                'exception' => $e->getMessage(),
            ]);
        }
    }

    private function isFirebaseConfigured(): bool
    {
        $credentials = (string) (
            config('firebase.projects.app.credentials')
            ?: config('services.firebase.credentials')
            ?: ''
        );

        if ($credentials === '') {
            return false;
        }

        if (is_file($credentials)) {
            return true;
        }

        return is_file(base_path($credentials));
    }
}

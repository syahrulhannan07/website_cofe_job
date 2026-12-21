<?php

namespace App\Notifications\Channels;

use App\Models\Notifikasi;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class CustomDbChannel
{
    /**
     * Simpan notifikasi ke tabel `notifikasi` custom beserta URL deep-link,
     * lalu broadcast ke Reverb secara terisolasi agar kegagalan WebSocket
     * tidak menggagalkan atau menduplikasi penyimpanan database.
     *
     * @param  mixed  $notifiable
     * @param  \Illuminate\Notifications\Notification  $notification
     * @return void
     */
    public function send($notifiable, Notification $notification): void
    {
        $data = $notification->toDatabase($notifiable);

        Notifikasi::create([
            'id_pengguna' => $notifiable->id_pengguna,
            'judul'       => $data['judul'] ?? 'Notifikasi Baru',
            'pesan'       => $data['pesan'] ?? '',
            'url'         => $data['url'] ?? null,
            'dibaca'      => false,
        ]);

        // Broadcast event agar frontend (Laravel Echo / Reverb) menerimanya secara real-time.
        // Kegagalan broadcast dicatat tanpa melempar exception agar tidak memicu retry DB duplikat.
        try {
            event(new BroadcastNotificationCreated(
                $notifiable,
                $notification,
                $data
            ));
        } catch (\Throwable $e) {
            Log::warning('CustomDbChannel: gagal mengirim broadcast real-time Reverb', [
                'id_pengguna' => $notifiable->id_pengguna ?? null,
                'notification' => get_class($notification),
                'exception' => $e->getMessage(),
            ]);
        }
    }
}

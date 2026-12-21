<?php

namespace App\Notifications;

use App\Mail\Channels\ProtectedMailChannel;
use App\Models\Lowongan;
use App\Notifications\Channels\CustomDbChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use App\Notifications\Channels\SafeFcmChannel;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;

class NewVacancyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public Lowongan $lowongan;

    public function __construct(Lowongan $lowongan)
    {
        $this->lowongan = $lowongan;
    }

    public function via($notifiable): array
    {
        return [CustomDbChannel::class, ProtectedMailChannel::class, SafeFcmChannel::class];
    }

    public function toMail($notifiable): MailMessage
    {
        $namaKafe = $this->lowongan->perusahaan?->nama_perusahaan ?? 'Kafe Baru';
        return (new MailMessage)
            ->subject("Lowongan Baru di {$namaKafe}")
            ->line("Kabar gembira! {$namaKafe} baru saja membuka lowongan baru untuk posisi {$this->lowongan->posisi}.")
            ->line("Lokasi: " . ($this->lowongan->lokasi ?? '-'))
            ->line("Gaji: " . ($this->lowongan->gaji ?? '-'))
            ->line("Batas Akhir Pendaftaran: " . ($this->lowongan->batas_akhir ?? '-'))
            ->action('Lihat Detail Lowongan', url("/lowongan/{$this->lowongan->id_lowongan}"))
            ->line("Segera kirimkan lamaran Anda sebelum terlambat!");
    }

    public function toDatabase($notifiable): array
    {
        $namaKafe = $this->lowongan->perusahaan?->nama_perusahaan ?? 'Kafe Baru';
        return [
            'judul' => "Lowongan Baru: {$this->lowongan->posisi}",
            'pesan' => "Kafe {$namaKafe} sedang membuka lowongan pekerjaan baru untuk posisi {$this->lowongan->posisi}. Anda dipersilakan untuk mengajukan lamaran apabila tertarik.",
            'url'   => "/lowongan/{$this->lowongan->id_lowongan}",
        ];
    }

    public function toFcm($notifiable): FcmMessage
    {
        $namaKafe = $this->lowongan->perusahaan?->nama_perusahaan ?? 'Kafe Baru';

        return new FcmMessage(
            notification: new FcmNotification(
                title: "Lowongan Baru: {$this->lowongan->posisi}",
                body: "Kafe {$namaKafe} sedang membuka lowongan pekerjaan baru."
            ),
            data: [
                'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                'id_lowongan' => (string) $this->lowongan->id_lowongan,
                'tipe' => 'lowongan_baru',
                'route' => "/lowongan/{$this->lowongan->id_lowongan}",
                'url' => "/lowongan/{$this->lowongan->id_lowongan}",
            ]
        );
    }
}

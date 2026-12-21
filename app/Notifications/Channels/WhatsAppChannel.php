<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WhatsAppChannel
{
    /**
     * Kirim notifikasi WhatsApp melalui gateway Fonnte secara terisolasi
     * agar kegagalan WhatsApp tidak menggagalkan channel notifikasi lain.
     */
    public function send($notifiable, Notification $notification): void
    {
        $token = trim((string) config('services.fonnte.token'));
        $url = trim((string) config('services.fonnte.url'));

        if ($token === '' || $url === '') {
            Log::info('WhatsApp dilewati: konfigurasi Fonnte (token/url) belum tersedia', [
                'notification' => get_class($notification),
            ]);
            return;
        }

        // 1. Ambil nomor HP dari model yang dinotifikasi (User / Pelamar)
        $phone = $this->getPhoneNumber($notifiable);

        if (!$phone) {
            Log::warning('Gagal mengirim WhatsApp: Nomor HP tidak ditemukan untuk ' . get_class($notifiable));
            return;
        }

        // 2. Pastikan notifikasi memiliki method 'toWhatsApp'
        if (!method_exists($notification, 'toWhatsApp')) {
            Log::warning('Gagal mengirim WhatsApp: Method toWhatsApp() tidak ditemukan di ' . get_class($notification));
            return;
        }

        // 3. Ambil isi teks pesan dari notifikasi
        $message = $notification->toWhatsApp($notifiable);
        $maskedPhone = $this->maskPhone((string) $phone);

        // 4. Kirim HTTP Request ke API Gateway Fonnte
        try {
            $response = Http::timeout(30)
                ->connectTimeout(15)
                ->withHeaders([
                    'Authorization' => $token,
                ])
                ->asForm()
                ->post($url, [
                    'target'  => $phone,
                    'message' => $message,
                    'countryCode' => '62',
                ]);

            if ($response->successful()) {
                Log::info('WhatsApp berhasil dikirim', [
                    'nomor' => $maskedPhone,
                    'status' => $response->status(),
                ]);
            } else {
                Log::error('WhatsApp gagal dikirim', [
                    'nomor' => $maskedPhone,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Pengecualian WhatsApp: ' . $e->getMessage(), [
                'nomor' => $maskedPhone,
                'notification' => get_class($notification),
            ]);
        }
    }

    /**
     * Helper untuk mencari nomor HP secara fleksibel dari object $notifiable
     */
    protected function getPhoneNumber($notifiable)
    {
        return method_exists($notifiable, 'routeNotificationForWhatsApp')
            ? $notifiable->routeNotificationForWhatsApp()
            : null;
    }

    private function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($phone, 0, 2) . str_repeat('*', max(0, $len - 5)) . substr($phone, -3);
    }
}

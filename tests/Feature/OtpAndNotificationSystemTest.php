<?php

namespace Tests\Feature;

use App\Events\StatusLamaranDiperbarui;
use App\Jobs\SendNotificationEmailJob;
use App\Jobs\SendOtpEmailJob;
use App\Jobs\SendResetPasswordEmailJob;
use App\Mail\Channels\ProtectedMailChannel;
use App\Models\Lamaran;
use App\Models\Lowongan;
use App\Models\Notifikasi;
use App\Models\Pengguna;
use App\Models\ProfilPelamar;
use App\Models\ProfilPerusahaan;
use App\Models\Wawancara;
use App\Notifications\Channels\CustomDbChannel;
use App\Notifications\Channels\SafeFcmChannel;
use App\Notifications\Channels\WhatsAppChannel;
use App\Notifications\CompanyAccountStatusNotification;
use App\Notifications\CompanyRegistrationReceivedNotification;
use App\Notifications\CompanyVerificationStatusNotification;
use App\Notifications\LamaranReviewedNotification;
use App\Notifications\LamaranStatusUpdatedNotification;
use App\Notifications\LamaranSubmittedNotification;
use App\Notifications\NewApplicantRegisteredNotification;
use App\Notifications\NewApplicantRegisteredSuperAdminNotification;
use App\Notifications\NewApplicationNotification;
use App\Notifications\NewCompanyRegisteredNotification;
use App\Notifications\NewVacancyNotification;
use App\Notifications\SuperAdminNewVacancyNotification;
use App\Notifications\WawancaraConfirmedNotification;
use App\Notifications\WawancaraScheduledNotification;
use App\Notifications\WawancaraUpdatedNotification;
use App\Services\EmailCircuitBreaker;
use App\Services\EmailRateLimiter;
use App\Services\EmailSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification as LaravelNotification;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use NotificationChannels\Fcm\FcmChannel;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class OtpAndNotificationSystemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'mail.default' => 'array',
            'mail.from.address' => 'noreply@example.test',
            'mail.from.name' => 'CAFE Test',
        ]);
        Mail::purge('array');
    }

    private function createPelamar(array $overrides = []): array
    {
        $user = Pengguna::create(array_merge([
            'nama_pengguna' => 'Pelamar Uji',
            'email' => 'pelamar-' . Str::random(6) . '@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
            'fcm_token' => 'fcm-token-sample-123',
        ], $overrides));

        $profil = ProfilPelamar::create([
            'id_pengguna' => $user->id_pengguna,
            'nama_lengkap' => $user->nama_pengguna,
            'nomor_telepon' => '081234567890',
        ]);

        return [$user, $profil];
    }

    private function createCompanyFixture(): array
    {
        $admin = Pengguna::create([
            'nama_pengguna' => 'Admin Kafe',
            'email' => 'admin-' . Str::random(6) . '@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Admin_Perusahaan',
            'status_akun' => 'Aktif',
        ]);

        $perusahaan = ProfilPerusahaan::create([
            'id_pengguna' => $admin->id_pengguna,
            'nama_perusahaan' => 'Kopi Nusantara',
            'alamat_perusahaan' => 'Jl. Sudirman No. 10, Indramayu',
            'status_verifikasi' => 'Diterima',
        ]);

        $lowongan = Lowongan::create([
            'id_perusahaan' => $perusahaan->id_perusahaan,
            'posisi' => 'Barista',
            'deskripsi' => 'Menyiapkan minuman kopi.',
            'persyaratan' => 'Berpengalaman di bidang kopi.',
            'gaji' => '3.000.000',
            'lokasi' => 'Indramayu',
            'batas_awal' => now()->toDateString(),
            'batas_akhir' => now()->addDays(14)->toDateString(),
            'status' => 'Active',
        ]);

        [$pelamar, $profilPelamar] = $this->createPelamar();

        $lamaran = Lamaran::create([
            'id_lowongan' => $lowongan->id_lowongan,
            'id_profil' => $profilPelamar->id_profil,
            'status' => 'Wawancara',
        ]);

        $wawancara = Wawancara::create([
            'id_lamaran' => $lamaran->id_lamaran,
            'tanggal_wawancara' => now()->addDays(2),
            'lokasi' => 'Kopi Nusantara Indramayu',
            'catatan' => 'Bawa CV cetak.',
            'status' => 'Terjadwal',
        ]);

        return compact('admin', 'perusahaan', 'lowongan', 'pelamar', 'profilPelamar', 'lamaran', 'wawancara');
    }

    public function test_otp_registrasi_perusahaan_diantrekan_ke_redis_emails_critical(): void
    {
        Bus::fake();

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'KafeBaru@Example.COM',
            'tipe' => 'perusahaan',
            'nama' => 'Owner Kafe',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', "Kode verifikasi telah dikirim ke alamat email Anda.\n\nSilakan periksa kotak masuk atau folder spam. Kode berlaku selama 10 menit.\n\nJangan bagikan kode verifikasi kepada siapa pun.")
            ->assertJsonPath('data.email', 'kafebaru@example.com')
            ->assertJsonPath('data.email_status', 'queued');

        Bus::assertDispatched(SendOtpEmailJob::class, function (SendOtpEmailJob $job) {
            return $job->email === 'kafebaru@example.com'
                && $job->tipe === 'perusahaan'
                && $job->connection === null
                && $job->queue === 'emails-critical'
                && preg_match('/^\d{6}$/', $job->kodeOtp) === 1;
        });
    }

    public function test_otp_registrasi_pelamar_diantrekan_ke_redis_emails_critical(): void
    {
        Bus::fake();

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'pelamarbaru@example.com',
            'tipe' => 'pelamar',
            'nama' => 'Siti',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email_status', 'queued');

        Bus::assertDispatched(SendOtpEmailJob::class, function (SendOtpEmailJob $job) {
            return $job->email === 'pelamarbaru@example.com'
                && $job->tipe === 'pelamar'
                && $job->connection === null
                && $job->queue === 'emails-critical';
        });
    }

    public function test_otp_ditolak_dengan_503_jika_konfigurasi_smtp_belum_lengkap(): void
    {
        Bus::fake();
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.gmail.com',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => '@gmail.com',
            'mail.mailers.smtp.password' => '',
            'mail.from.address' => 'akun-gmail-anda@gmail.com',
        ]);

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'baru@example.com',
            'tipe' => 'perusahaan',
            'nama' => 'Pemilik Kafe',
        ])->assertStatus(503)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Maaf, terjadi kendala saat mengirim kode verifikasi ke email Anda. Silakan coba kembali beberapa saat lagi.')
            ->assertJsonPath('data.email_status', 'failed');

        Bus::assertNothingDispatched(SendOtpEmailJob::class);
    }

    public function test_otp_mengembalikan_202_deferred_saat_circuit_breaker_aktif(): void
    {
        Bus::fake();
        app(EmailCircuitBreaker::class)->pause('550_5_4_5');

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'tertunda@example.com',
            'tipe' => 'pelamar',
            'nama' => 'Budi',
        ])->assertStatus(202)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Maaf, terjadi kendala saat mengirim kode verifikasi ke email Anda. Silakan coba kembali beberapa saat lagi.')
            ->assertJsonPath('data.email_status', 'deferred');

        Bus::assertDispatched(SendOtpEmailJob::class);
        $cacheKey = 'otp_registrasi:pelamar:' . sha1('tertunda@example.com');
        $this->assertSame('deferred', Cache::get($cacheKey)['status']);
    }

    public function test_forgot_password_mengantrekan_ke_redis_emails_critical_dan_reset_case_insensitive(): void
    {
        Bus::fake();

        Pengguna::create([
            'nama_pengguna' => 'Reset User',
            'email' => 'resetuser@example.com',
            'kata_sandi' => Hash::make('oldpassword123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'ResetUser@Example.COM',
        ])->assertOk();

        $capturedToken = null;
        Bus::assertDispatched(SendResetPasswordEmailJob::class, function (SendResetPasswordEmailJob $job) use (&$capturedToken) {
            $capturedToken = $job->token;
            return $job->email === 'resetuser@example.com'
                && $job->connection === null
                && $job->queue === 'emails-critical';
        });

        $this->assertNotNull($capturedToken);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $capturedToken,
            'email' => 'resetuser@example.com',
            'password' => 'newpassword123',
            'password_confirmation' => 'newpassword123',
        ])->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'resetuser@example.com']);
    }

    public function test_send_otp_email_job_idempotensi_dan_status_failed_tanpa_bocor_otp(): void
    {
        Mail::fake();
        Log::spy();

        $email = 'idem@example.com';
        $kodeOtp = '654321';
        $cacheKey = 'otp_registrasi:perusahaan:' . sha1($email);
        Cache::put($cacheKey, [
            'hash' => Hash::make($kodeOtp),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => $email,
            'tipe' => 'perusahaan',
            'status' => 'queued',
        ], now()->addMinutes(10));

        $job = new SendOtpEmailJob($email, 'Owner', $kodeOtp, 'perusahaan', 10);
        $job->handle();
        $job->handle(); // Retry duplikat harus dilewati

        Mail::assertSentCount(1);
        $this->assertSame('sent', Cache::get($cacheKey)['status']);

        // Simulasi kegagalan pada kode OTP baru
        $newOtp = '999888';
        Cache::put($cacheKey, [
            'hash' => Hash::make($newOtp),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => $email,
            'tipe' => 'perusahaan',
            'status' => 'queued',
        ], now()->addMinutes(10));

        $failedJob = new SendOtpEmailJob($email, 'Owner', $newOtp, 'perusahaan', 10);
        $failedJob->failed(new TransportException('SMTP auth failed'));

        $this->assertSame('failed', Cache::get($cacheKey)['status']);
        Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) use ($newOtp) {
            return str_contains($message, 'SendOtpEmailJob gagal')
                && !str_contains(json_encode($context), $newOtp);
        })->once();
    }

    public function test_rate_limiter_tidak_menghitung_ganda_dan_prioritaskan_otp(): void
    {
        Mail::fake();
        $rl = app(EmailRateLimiter::class);

        $notifiable = new DummyNotifiable('notif@example.com', 'User Notif');
        $notification = new class extends LaravelNotification {
            public function via($notifiable): array
            {
                return [ProtectedMailChannel::class];
            }

            public function toMail($notifiable): MailMessage
            {
                return (new MailMessage)
                    ->subject('Notifikasi Tunggal')
                    ->line('Halo dunia');
            }
        };

        // 1 email notifikasi hanya boleh memakai tepat 1 slot kuota (bukan 2)
        $job = new SendNotificationEmailJob($notifiable, $notification);
        $job->handle();
        $this->assertSame(1, $rl->getUsageSnapshot()['minute_count']);
        $this->assertSame(1, $rl->getUsageSnapshot()['day_count']);

        // Tambah 3 email notifikasi lagi -> total 4/min (batas normal tercapai)
        for ($i = 0; $i < 3; $i++) {
            (new SendNotificationEmailJob($notifiable, $notification))->handle();
        }
        $this->assertSame(4, $rl->getUsageSnapshot()['minute_count']);

        // Email notifikasi ke-5 harus ditunda dan TIDAK menaikkan counter
        (new SendNotificationEmailJob($notifiable, $notification))->handle();
        $this->assertSame(4, $rl->getUsageSnapshot()['minute_count']);
        Mail::assertSentCount(4);

        // OTP (prioritas critical) masih dapat menggunakan slot ke-5!
        $expiresAt = now()->addMinutes(10);
        Cache::put('otp_registrasi:pelamar:' . sha1('otp@example.com'), [
            'hash' => Hash::make('123456'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => 'otp@example.com',
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);
        (new SendOtpEmailJob('otp@example.com', 'User OTP', '123456', 'pelamar', 10, $expiresAt->timestamp))->handle();
        $this->assertSame(5, $rl->getUsageSnapshot()['minute_count']);
        Mail::assertSentCount(5);

        // OTP ke-6 barulah ditunda dan counter tetap 5
        Cache::put('otp_registrasi:pelamar:' . sha1('otp2@example.com'), [
            'hash' => Hash::make('234567'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => 'otp2@example.com',
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);
        (new SendOtpEmailJob('otp2@example.com', 'User OTP 2', '234567', 'pelamar', 10, $expiresAt->timestamp))->handle();
        $this->assertSame(5, $rl->getUsageSnapshot()['minute_count']);
        Mail::assertSentCount(5);
    }

    public function test_email_sender_benar_benar_merender_semua_mail_message_dan_markdown(): void
    {
        // Gunakan mailer 'array' nyata (bukan Mail::fake) agar bug render Mailable/Content tertangkap!
        config(['mail.default' => 'array']);
        Mail::mailer('array')->getSymfonyTransport()->flush();

        $fixture = $this->createCompanyFixture();
        $emailSender = app(EmailSender::class);

        $notifications = [
            [$fixture['pelamar'], new LamaranSubmittedNotification($fixture['lamaran'])],
            [$fixture['pelamar'], new LamaranReviewedNotification($fixture['lamaran'])],
            [$fixture['pelamar'], new LamaranStatusUpdatedNotification($fixture['lamaran'], 'Wawancara', 'Kopi Nusantara')],
            [$fixture['pelamar'], new WawancaraScheduledNotification($fixture['wawancara'], 'Kopi Nusantara', 'Barista', $fixture['lamaran']->id_lamaran)],
            [$fixture['pelamar'], new WawancaraUpdatedNotification($fixture['wawancara'], 'Kopi Nusantara', $fixture['lamaran']->id_lamaran)],
            [$fixture['admin'], new WawancaraConfirmedNotification($fixture['lamaran'])],
            [$fixture['admin'], new CompanyVerificationStatusNotification($fixture['perusahaan'], 'Diterima')],
            [$fixture['admin'], new CompanyVerificationStatusNotification($fixture['perusahaan'], 'Ditolak', 'Dokumen buram.')],
            [$fixture['admin'], new CompanyAccountStatusNotification('Aktif')],
            [$fixture['admin'], new CompanyRegistrationReceivedNotification($fixture['perusahaan'])],
            [$fixture['admin'], new NewApplicationNotification($fixture['lamaran'])],
            [$fixture['admin'], new NewCompanyRegisteredNotification($fixture['perusahaan'])],
            [$fixture['pelamar'], new NewVacancyNotification($fixture['lowongan'])],
            [$fixture['admin'], new SuperAdminNewVacancyNotification($fixture['lowongan'])],
            [$fixture['pelamar'], new NewApplicantRegisteredNotification()],
            [$fixture['admin'], new NewApplicantRegisteredSuperAdminNotification($fixture['pelamar'])],
        ];

        foreach ($notifications as $idx => [$notifiable, $notification]) {
            Cache::flush(); // Isolasi uji render dari rate limiter
            $this->assertInstanceOf(ShouldQueue::class, $notification, get_class($notification) . ' harus ShouldQueue');

            $mailMessage = $notification->toMail($notifiable);
            $result = $emailSender->sendNotification($notifiable->email, $notifiable->nama_pengguna, $mailMessage);
            $this->assertSame('sent', $result['result'], 'Gagal render/kirim ' . get_class($notification) . " (#{$idx})");
        }

        $sentMessages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(count($notifications), $sentMessages);

        foreach ($sentMessages as $sentMessage) {
            $from = $sentMessage->getOriginalMessage()->getFrom();
            $this->assertNotEmpty($from);
            $this->assertSame('noreply@example.test', $from[0]->getAddress());
            $this->assertSame('CAFE Test', $from[0]->getName());
        }
    }

    public function test_email_otp_dan_reset_password_dirender_dengan_from_global_tanpa_smtp(): void
    {
        config([
            'mail.default' => 'array',
            'mail.from.address' => 'noreply@example.test',
            'mail.from.name' => 'CAFE Test',
        ]);
        Mail::purge('array');
        Mail::mailer('array')->getSymfonyTransport()->flush();

        $email = 'sender-check@example.test';
        $kodeOtp = '246810';
        $cacheKey = 'otp_registrasi:pelamar:' . sha1($email);
        Cache::put($cacheKey, [
            'hash' => Hash::make($kodeOtp),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => $email,
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], now()->addMinutes(10));

        (new SendOtpEmailJob($email, 'Pengguna Uji', $kodeOtp, 'pelamar', 10))->handle();
        (new SendResetPasswordEmailJob($email, 'token-uji', 'https://example.test/atur-ulang-sandi?token=token-uji'))->handle();

        $sentMessages = Mail::mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(2, $sentMessages);

        foreach ($sentMessages as $sentMessage) {
            $from = $sentMessage->getOriginalMessage()->getFrom();
            $this->assertNotEmpty($from);
            $this->assertSame('noreply@example.test', $from[0]->getAddress());
            $this->assertSame('CAFE Test', $from[0]->getName());
        }
    }

    public function test_send_notification_memprioritaskan_from_khusus_dan_fallback_ke_global(): void
    {
        config([
            'mail.default' => 'array',
            'mail.from.address' => 'noreply@example.test',
            'mail.from.name' => 'CAFE Test',
        ]);
        Mail::purge('array');
        Mail::mailer('array')->getSymfonyTransport()->flush();

        $emailSender = app(EmailSender::class);

        $defaultMessage = (new MailMessage)
            ->subject('Notifikasi Default From')
            ->line('Pesan memakai alamat pengirim global.');

        $customMessage = (new MailMessage)
            ->from('custom-sender@example.test', 'Custom Sender')
            ->subject('Notifikasi Custom From')
            ->line('Pesan memakai alamat pengirim khusus.');

        $this->assertSame('sent', $emailSender->sendNotification('penerima1@example.test', 'Penerima 1', $defaultMessage)['result']);
        $this->assertSame('sent', $emailSender->sendNotification('penerima2@example.test', 'Penerima 2', $customMessage)['result']);

        $sentMessages = array_values(Mail::mailer('array')->getSymfonyTransport()->messages()->all());
        $this->assertCount(2, $sentMessages);

        $defaultFrom = $sentMessages[0]->getOriginalMessage()->getFrom();
        $this->assertSame('noreply@example.test', $defaultFrom[0]->getAddress());
        $this->assertSame('CAFE Test', $defaultFrom[0]->getName());

        $customFrom = $sentMessages[1]->getOriginalMessage()->getFrom();
        $this->assertSame('custom-sender@example.test', $customFrom[0]->getAddress());
        $this->assertSame('Custom Sender', $customFrom[0]->getName());
    }

    public function test_smtp_gagal_550_mengaktifkan_circuit_breaker_dan_rilis_slot(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $rl = app(EmailRateLimiter::class);

        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new TransportException('550 5.4.5 Daily user sending limit exceeded'));

        $result = app(EmailSender::class)->send(
            'user@example.com',
            new \App\Mail\OtpRegistrasiMail('User', '123456', 10),
            EmailSender::PRIORITY_CRITICAL
        );

        $this->assertSame('deferred', $result['result']);
        $this->assertTrue($cb->isPaused());
        $this->assertSame(0, $rl->getUsageSnapshot()['minute_count']);
    }

    public function test_protected_mail_channel_mengirim_ke_antrean_emails(): void
    {
        Bus::fake();
        $notifiable = new DummyNotifiable('notif@example.com', 'User');
        $notification = new DummyNotification();

        (new ProtectedMailChannel())->send($notifiable, $notification);

        Bus::assertDispatched(SendNotificationEmailJob::class, function (SendNotificationEmailJob $job) {
            return $job->connection === null && $job->queue === 'emails';
        });
    }

    public function test_custom_db_channel_tetap_simpan_saat_broadcast_reverb_gagal(): void
    {
        [$pelamar] = $this->createPelamar();

        Event::listen(BroadcastNotificationCreated::class, function () {
            throw new \RuntimeException('Reverb server tidak terjangkau');
        });

        $notification = new NewApplicantRegisteredNotification();
        (new CustomDbChannel())->send($pelamar, $notification);

        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $pelamar->id_pengguna,
            'judul' => 'Registrasi Berhasil! 🎉',
            'dibaca' => false,
        ]);
    }

    public function test_reverb_broadcast_event_dan_otorisasi_channel(): void
    {
        Event::fake([BroadcastNotificationCreated::class, StatusLamaranDiperbarui::class]);
        [$pelamar] = $this->createPelamar();

        (new CustomDbChannel())->send($pelamar, new NewApplicantRegisteredNotification());
        Event::assertDispatched(BroadcastNotificationCreated::class);

        $statusEvent = new StatusLamaranDiperbarui($pelamar->id_pengguna, 'Wawancara', 1, 'Barista', 'Kopi Nusantara');
        $this->assertSame("private-pelamar.{$pelamar->id_pengguna}", $statusEvent->broadcastOn()[0]->name);

        // Verifikasi rute otorisasi channel terdaftar di routes/channels.php
        $channelsSource = file_get_contents(base_path('routes/channels.php'));
        $this->assertStringContainsString("Broadcast::channel('App.Models.Pengguna.{id}'", $channelsSource);
        $this->assertStringContainsString("Broadcast::channel('pelamar.{id}'", $channelsSource);
    }

    public function test_fcm_update_token_dan_isolasi_kegagalan_safe_fcm_channel(): void
    {
        [$pelamar] = $this->createPelamar(['fcm_token' => null]);

        $this->actingAs($pelamar, 'api')
            ->postJson('/api/v1/auth/notifikasi/update-fcm-token', [
                'fcm_token' => 'new-device-fcm-token-xyz',
            ])->assertOk();

        $this->assertSame('new-device-fcm-token-xyz', $pelamar->fresh()->fcm_token);

        // Kegagalan FcmChannel tidak boleh melempar exception
        $mock = $this->mock(FcmChannel::class);
        $mock->shouldReceive('send')->once()->andThrow(new \RuntimeException('FCM unavailable'));

        (new SafeFcmChannel())->send($pelamar->fresh(), new NewApplicantRegisteredNotification());
        $this->assertTrue(true);
    }

    public function test_whatsapp_channel_sukses_skip_tanpa_config_dan_isolasi_error(): void
    {
        $fixture = $this->createCompanyFixture();
        $notification = new LamaranSubmittedNotification($fixture['lamaran']);

        // 1. Tanpa config Fonnte -> dilewati tanpa HTTP call
        config(['services.fonnte.token' => '', 'services.fonnte.url' => '']);
        Http::fake();
        (new WhatsAppChannel())->send($fixture['pelamar'], $notification);
        Http::assertNothingSent();

        // 2. Dengan config Fonnte -> sukses kirim
        config(['services.fonnte.token' => 'fonnte-test-token', 'services.fonnte.url' => 'https://api.fonnte.com/send']);
        Http::fake(['https://api.fonnte.com/send' => Http::response(['status' => true], 200)]);
        (new WhatsAppChannel())->send($fixture['pelamar'], $notification);
        Http::assertSentCount(1);

        // 3. Jika Fonnte error 500 -> tidak melempar exception
        Http::fake(['https://api.fonnte.com/send' => Http::response(['error' => 'gateway down'], 500)]);
        (new WhatsAppChannel())->send($fixture['pelamar'], $notification);
        $this->assertTrue(true);
    }

    public function test_kegagalan_satu_channel_tidak_menggagalkan_channel_lain(): void
    {
        Bus::fake();
        config(['services.fonnte.token' => 'fonnte-test-token', 'services.fonnte.url' => 'https://api.fonnte.com/send']);

        $fixture = $this->createCompanyFixture();

        // Paksa Reverb, FCM, dan WhatsApp semuanya gagal sekaligus
        Event::listen(BroadcastNotificationCreated::class, function () {
            throw new \RuntimeException('Reverb down');
        });
        $this->mock(FcmChannel::class)
            ->shouldReceive('send')
            ->once()
            ->andThrow(new \RuntimeException('FCM down'));
        Http::fake(['https://api.fonnte.com/send' => Http::response('down', 500)]);

        Notification::sendNow(
            $fixture['pelamar'],
            new LamaranSubmittedNotification($fixture['lamaran'])
        );

        // Database notification TETAP tersimpan
        $this->assertDatabaseHas('notifikasi', [
            'id_pengguna' => $fixture['pelamar']->id_pengguna,
        ]);
        // Email job TETAP diantrekan
        Bus::assertDispatched(SendNotificationEmailJob::class);
    }

    public function test_konfigurasi_docker_dan_supervisord_melayani_semua_queue_redis(): void
    {
        $prodCompose = file_get_contents(base_path('docker-compose.yml'));
        $devCompose = file_get_contents(base_path('docker-compose.dev.yml'));
        $sailSupervisor = file_get_contents(base_path('docker/8.2/supervisord.conf'));

        $this->assertStringContainsString('--queue=emails-critical,emails', $prodCompose);
        $this->assertStringContainsString('--queue=default', $prodCompose);

        $this->assertStringContainsString('worker-email:', $devCompose);
        $this->assertStringContainsString('--queue=emails-critical,emails', $devCompose);
        $this->assertStringContainsString('--queue=default', $devCompose);

        $this->assertStringNotContainsString('queue:work database', $sailSupervisor);
        $this->assertStringContainsString('--queue=emails-critical,emails', $sailSupervisor);
        $this->assertStringContainsString('--queue=default', $sailSupervisor);
    }

    public function test_resolusi_koneksi_queue_sync_saat_testing_dan_redis_saat_dikonfigurasi(): void
    {
        // 1. Default testing (phpunit.xml: QUEUE_CONNECTION=sync) harus meresolusi SyncQueue, bukan Redis
        $this->assertSame('sync', config('queue.default'));
        $this->assertInstanceOf(\Illuminate\Queue\SyncQueue::class, app('queue')->connection(null));

        // 2. Saat QUEUE_CONNECTION=redis (lokal/Docker/production), job tanpa hardcode onConnection
        //    tetap otomatis meresolusi RedisQueue sesuai queue.default
        config(['queue.default' => 'redis']);
        $this->assertInstanceOf(\Illuminate\Queue\RedisQueue::class, app('queue')->connection(null));

        // Pastikan job email tidak menghardcode properti $connection
        foreach ([SendOtpEmailJob::class, SendResetPasswordEmailJob::class, SendNotificationEmailJob::class] as $jobClass) {
            $ref = new \ReflectionClass($jobClass);
            $defaultConnection = $ref->hasProperty('connection')
                ? $ref->getProperty('connection')->getDefaultValue()
                : null;
            $this->assertNull($defaultConnection, "{$jobClass} tidak boleh menghardcode koneksi.");
        }
    }

    public function test_otp_tidak_dikirim_jika_kedaluwarsa_atau_data_cache_hilang(): void
    {
        Mail::fake();

        $email = 'expired@example.test';
        $cacheKey = 'otp_registrasi:pelamar:' . sha1($email);

        // 1. Data OTP tidak ada di cache -> berhenti tanpa kirim email
        (new SendOtpEmailJob($email, 'Expired User', '111222', 'pelamar', 10))->handle();
        Mail::assertNothingSent();

        // 2. Data OTP ada tetapi expires_at sudah lewat -> berhenti & hapus dari cache
        $expiredAt = now()->subSecond()->timestamp;
        Cache::put($cacheKey, [
            'hash' => Hash::make('333444'),
            'attempts' => 0,
            'sent_at' => now()->subMinutes(11)->timestamp,
            'expires_at' => $expiredAt,
            'email' => $email,
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], now()->addMinutes(5));

        (new SendOtpEmailJob($email, 'Expired User', '333444', 'pelamar', 10, $expiredAt))->handle();
        Mail::assertNothingSent();
        $this->assertNull(Cache::get($cacheKey));
    }

    public function test_otp_lama_tidak_dikirim_setelah_otp_baru_dibuat(): void
    {
        Mail::fake();

        $email = 'replaced@example.test';
        $cacheKey = 'otp_registrasi:pelamar:' . sha1($email);
        $expiresAt = now()->addMinutes(10);

        // Cache menyimpan OTP baru (999888)
        Cache::put($cacheKey, [
            'hash' => Hash::make('999888'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => $email,
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);

        // Job lama (123456) dijalankan -> harus berhenti tanpa mengirim dan tanpa mengubah status OTP baru
        (new SendOtpEmailJob($email, 'User', '123456', 'pelamar', 10, $expiresAt->timestamp))->handle();
        Mail::assertNothingSent();
        $this->assertSame('queued', Cache::get($cacheKey)['status']);

        // Job baru (999888) dijalankan -> berhasil terkirim dan status menjadi sent
        (new SendOtpEmailJob($email, 'User', '999888', 'pelamar', 10, $expiresAt->timestamp))->handle();
        Mail::assertSentCount(1);
        $this->assertSame('sent', Cache::get($cacheKey)['status']);
    }

    public function test_status_otp_tidak_menjadi_sent_saat_gagal_atau_result_failed(): void
    {
        $email = 'failstatus@example.test';
        $cacheKey = 'otp_registrasi:pelamar:' . sha1($email);
        $expiresAt = now()->addMinutes(10);

        Cache::put($cacheKey, [
            'hash' => Hash::make('555666'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => $email,
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);

        // Simulasi EmailSender mengembalikan RESULT_FAILED tanpa exception
        $mockSender = $this->mock(EmailSender::class);
        $mockSender->shouldReceive('send')
            ->once()
            ->andReturn(['result' => EmailSender::RESULT_FAILED, 'reason' => 'unexpected_error']);

        (new SendOtpEmailJob($email, 'User', '555666', 'pelamar', 10, $expiresAt->timestamp))->handle();
        $this->assertSame('failed', Cache::get($cacheKey)['status']);

        // Reset status ke queued lalu simulasikan exception SMTP non-550
        $data = Cache::get($cacheKey);
        $data['status'] = 'queued';
        Cache::put($cacheKey, $data, $expiresAt);

        $mockSender->shouldReceive('send')
            ->once()
            ->andThrow(new TransportException('535 5.7.8 Username and Password not accepted'));

        $threw = false;
        try {
            (new SendOtpEmailJob($email, 'User', '555666', 'pelamar', 10, $expiresAt->timestamp))->handle();
        } catch (TransportException $e) {
            $threw = true;
        }

        $this->assertTrue($threw);
        $this->assertNotSame('sent', Cache::get($cacheKey)['status']);
    }

    public function test_smtp_error_selain_550_tidak_mengaktifkan_circuit_breaker_dan_dicatat_dengan_kode_smtp(): void
    {
        Log::spy();
        $cb = app(EmailCircuitBreaker::class);

        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new TransportException('535 5.7.8 Username and Password not accepted'));

        $this->expectException(TransportException::class);

        try {
            app(EmailSender::class)->send(
                'secretuser@example.test',
                new \App\Mail\OtpRegistrasiMail('User', '777888', 10),
                EmailSender::PRIORITY_CRITICAL,
                'otp'
            );
        } finally {
            $this->assertFalse($cb->isPaused());
            Log::shouldHaveReceived('error')->withArgs(function (string $message, array $context) {
                return str_contains($message, 'pengiriman SMTP gagal')
                    && ($context['smtp_code'] ?? null) === '535 5.7.8'
                    && ($context['email_type'] ?? null) === 'otp'
                    && ($context['email'] ?? null) === 'se*****@example.test'
                    && !str_contains(json_encode($context), '777888')
                    && !str_contains(json_encode($context), 'secretuser@example.test');
            })->once();
        }
    }

    public function test_circuit_breaker_command_status_dan_unlock_manual_serta_job_diproses_kembali(): void
    {
        Mail::fake();
        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        $status = $cb->getStatus();
        $this->assertTrue($status['active']);
        $this->assertSame('paused', $status['status']);
        $this->assertSame('550_5_4_5', $status['reason']);
        $this->assertNotNull($status['paused_at']);
        $this->assertSame('manual', $status['unlock_mechanism']);

        // Periksa diagnostik tanpa membuka jeda
        $this->artisan('email:circuit-breaker:unlock --status')
            ->expectsOutputToContain('Status aktif: YA (JEDA)')
            ->expectsOutputToContain('Alasan jeda: 550_5_4_5')
            ->expectsOutputToContain('manual')
            ->assertExitCode(0);
        $this->assertTrue($cb->isPaused());

        // Siapkan OTP yang tertunda saat circuit breaker aktif
        $email = 'resume@example.test';
        $cacheKey = 'otp_registrasi:pelamar:' . sha1($email);
        $expiresAt = now()->addMinutes(10);
        Cache::put($cacheKey, [
            'hash' => Hash::make('444555'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => $email,
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);

        $job = new SendOtpEmailJob($email, 'Resume User', '444555', 'pelamar', 10, $expiresAt->timestamp);
        $job->handle();
        Mail::assertNothingSent();
        $this->assertSame('deferred', Cache::get($cacheKey)['status']);

        // Buka jeda secara manual melalui command Artisan
        $this->artisan('email:circuit-breaker:unlock')
            ->expectsConfirmation('Yakin ingin membuka jeda pengiriman email?', 'yes')
            ->assertExitCode(0);
        $this->assertFalse($cb->isPaused());

        // Job yang sama kini diproses kembali dan terkirim tepat satu kali
        $job->handle();
        Mail::assertSentCount(1);
        $this->assertSame('sent', Cache::get($cacheKey)['status']);
    }

    public function test_retry_until_ketiga_job_tetap_sesuai_waktu_asli_saat_waktu_maju(): void
    {
        $otpExpiresAt = now()->addMinutes(10)->timestamp;
        $resetExpiresAt = now()->addMinutes(60)->timestamp;
        $notifRetryUntil = now()->addHours(24)->timestamp;

        $otpJob = new SendOtpEmailJob('a@example.test', 'A', '123456', 'pelamar', 10, $otpExpiresAt);
        $resetJob = new SendResetPasswordEmailJob('b@example.test', 'tok', 'https://example.test/r', $resetExpiresAt);
        $notifJob = new SendNotificationEmailJob(new DummyNotifiable('c@example.test', 'C'), new DummyNotification(), $notifRetryUntil);

        $this->travel(5)->minutes();

        $this->assertSame($otpExpiresAt, $otpJob->retryUntil()->getTimestamp());
        $this->assertSame($resetExpiresAt, $resetJob->retryUntil()->getTimestamp());
        $this->assertSame($notifRetryUntil, $notifJob->retryUntil()->getTimestamp());
    }

    public function test_otp_registration_controller_menyimpan_expires_at_dan_menolak_otp_kedaluwarsa(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'expirycheck@example.test',
            'tipe' => 'pelamar',
            'nama' => 'Expiry Check',
        ])->assertOk();

        $cacheKey = 'otp_registrasi:pelamar:' . sha1('expirycheck@example.test');
        $cached = Cache::get($cacheKey);
        $this->assertIsArray($cached);
        $this->assertArrayHasKey('expires_at', $cached);

        \Illuminate\Support\Facades\Queue::assertPushedOn('emails-critical', SendOtpEmailJob::class, function (SendOtpEmailJob $job) use ($cached) {
            return $job->expiresAt === (int) $cached['expires_at'];
        });

        // Paksa expires_at sudah lewat lalu verifikasi -> harus ditolak sebagai kedaluwarsa
        $cached['expires_at'] = now()->subSecond()->timestamp;
        Cache::put($cacheKey, $cached, now()->addMinutes(5));

        $result = \App\Http\Controllers\Api\V1\Auth\RegistrationOtpController::verifikasiKode(
            'pelamar',
            'expirycheck@example.test',
            '123456'
        );
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('kedaluwarsa', strtolower($result['message']));
    }
}

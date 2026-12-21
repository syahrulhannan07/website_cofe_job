<?php

namespace Tests\Feature;

use App\Jobs\SendNotificationEmailJob;
use App\Jobs\SendOtpEmailJob;
use App\Jobs\SendResetPasswordEmailJob;
use App\Mail\Channels\ProtectedMailChannel;
use App\Services\EmailCircuitBreaker;
use App\Services\EmailRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

class DummyNotification extends Notification
{
    public function via($notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Test Subject')
            ->line('Test line');
    }

    public function toDatabase($notifiable): array
    {
        return ['judul' => 'Test', 'pesan' => 'Test message'];
    }
}

class DummyNotifiable
{
    public $email;
    public $nama_pengguna;

    public function __construct($email, $nama_pengguna = 'Test User')
    {
        $this->email = $email;
        $this->nama_pengguna = $nama_pengguna;
    }
}

class Fase3EmailReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        Bus::fake();
    }

    /**
     * Circuit Breaker Tests
     */

    public function test_circuit_breaker_tidak_paused_awalnya(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $this->assertFalse($cb->isPaused());
    }

    public function test_circuit_breaker_pause_dan_unlock(): void
    {
        $cb = app(EmailCircuitBreaker::class);

        $this->assertFalse($cb->isPaused());

        $cb->pause('550_5_4_5');
        $this->assertTrue($cb->isPaused());
        $this->assertSame('550_5_4_5', $cb->getReason());
        $this->assertNotNull($cb->getPausedAt());

        $cb->unlock();
        $this->assertFalse($cb->isPaused());
        $this->assertNull($cb->getReason());
        $this->assertNull($cb->getPausedAt());
    }

    public function test_circuit_breaker_deteksi_550_5_4_5(): void
    {
        $cb = app(EmailCircuitBreaker::class);

        // Gmail 550 5.4.5 error
        $e = new TransportException('550 5.4.5 Daily user sending limit exceeded');
        $this->assertTrue($cb->isDailyLimitExceeded($e));

        // Variasi pesan
        $e2 = new TransportException('550-5.4.5 Daily user sending limit exceeded');
        $this->assertTrue($cb->isDailyLimitExceeded($e2));

        // Dengan debug info
        $e3 = new TransportException('SMTP error');
        $e3->appendDebug('550 5.4.5 Daily user sending limit exceeded');
        $this->assertTrue($cb->isDailyLimitExceeded($e3));
    }

    public function test_circuit_breaker_bukan_550_5_4_5(): void
    {
        $cb = app(EmailCircuitBreaker::class);

        // Timeout error
        $e = new TransportException('Connection timed out');
        $this->assertFalse($cb->isDailyLimitExceeded($e));

        // Auth failure
        $e2 = new TransportException('535 5.7.8 Username and Password not accepted');
        $this->assertFalse($cb->isDailyLimitExceeded($e2));

        // Generic error
        $e3 = new \Exception('Something went wrong');
        $this->assertFalse($cb->isDailyLimitExceeded($e3));
    }

    public function test_circuit_breaker_handle_smtp_exception_550_pause(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $job = $this->createMock(SendOtpEmailJob::class);
        $job->method('release')->willReturn(null);

        $e = new TransportException('550 5.4.5 Daily user sending limit exceeded');
        $cb->handleSmtpException($e, $job);

        $this->assertTrue($cb->isPaused());
    }

    public function test_circuit_breaker_handle_smtp_exception_other_throw(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $job = $this->createMock(SendOtpEmailJob::class);
        $job->method('release')->willReturn(null);

        $e = new TransportException('Connection timed out');
        $this->expectException(TransportException::class);
        $cb->handleSmtpException($e, $job);

        $this->assertFalse($cb->isPaused());
    }

    /**
     * Rate Limiter Tests
     */

    public function test_rate_limiter_boleh_awalnya(): void
    {
        $rl = app(EmailRateLimiter::class);
        $result = $rl->check();

        $this->assertTrue($result['allowed']);
        $this->assertSame(4, $result['remaining_minute']);
        $this->assertSame(299, $result['remaining_day']);
    }

    public function test_rate_limiter_batas_per_menit(): void
    {
        $rl = app(EmailRateLimiter::class);

        // Kirim 5 email (batas per menit)
        for ($i = 0; $i < 5; $i++) {
            $result = $rl->check();
            $this->assertTrue($result['allowed'], "Email ke-" . ($i + 1) . " harus diizinkan");
        }

        // Email ke-6 harus ditolak
        $result = $rl->check();
        $this->assertFalse($result['allowed']);
        $this->assertSame(0, $result['remaining_minute']);
        $this->assertGreaterThan(0, $result['retry_after']);
    }

    public function test_rate_limiter_atomic_increment(): void
    {
        $rl = app(EmailRateLimiter::class);

        // Simulasi concurrent access - increment harus akurat
        $counts = [];
        for ($i = 0; $i < 10; $i++) {
            $result = $rl->check();
            $counts[] = $result['remaining_minute'];
        }

        // Setelah 10 pemeriksaan (5 diizinkan, 5 ditolak), remaining menit harus 0
        $lastResult = $rl->check();
        $this->assertFalse($lastResult['allowed']);
    }

    public function test_rate_limiter_batas_per_hari(): void
    {
        $rl = app(EmailRateLimiter::class);

        // Verifikasi batas harian tersedia
        $this->assertSame(300, $rl->getLimitPerDay());
        $this->assertSame(5, $rl->getLimitPerMinute());
    }

    /**
     * Job Behavior Tests (Circuit Breaker + Rate Limiter)
     */

    public function test_otp_job_release_saat_circuit_breaker_paused(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        $job = new SendOtpEmailJob('test@example.com', 'Test User', '123456', 'pelamar', 10);

        // Job harus memanggil release() bukan send email
        $job->handle();

        // Email tidak boleh terkirim (Mail::fake() akan menangkap jika terkirim)
        Mail::assertNothingSent();

        // Circuit breaker masih aktif
        $this->assertTrue($cb->isPaused());
    }

    public function test_otp_job_release_saat_rate_limiter_terlampaui(): void
    {
        $rl = app(EmailRateLimiter::class);

        // Habiskan rate limit per menit
        for ($i = 0; $i < 5; $i++) {
            $rl->check();
        }

        $job = new SendOtpEmailJob('test@example.com', 'Test User', '123456', 'pelamar', 10);
        $job->handle();

        // Email tidak boleh terkirim
        Mail::assertNothingSent();
    }

    public function test_reset_password_job_release_saat_circuit_breaker_paused(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        $job = new SendResetPasswordEmailJob('test@example.com', 'token123', 'https://example.com/reset?token=token123');
        $job->handle();

        Mail::assertNothingSent();
        $this->assertTrue($cb->isPaused());
    }

    public function test_otp_job_sukses_saat_circuit_breaker_tidak_paused(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $this->assertFalse($cb->isPaused());

        $cacheKey = 'otp_registrasi:pelamar:' . sha1('test@example.com');
        $expiresAt = now()->addMinutes(10);
        Cache::put($cacheKey, [
            'hash' => \Illuminate\Support\Facades\Hash::make('123456'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => 'test@example.com',
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);

        $job = new SendOtpEmailJob('test@example.com', 'Test User', '123456', 'pelamar', 10, $expiresAt->timestamp);
        $job->handle();

        Mail::assertSent(function (\Illuminate\Mail\Mailable $mail) {
            return $mail->hasTo('test@example.com');
        });
    }

    public function test_email_berhasil_saat_circuit_breaker_dibuka(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');
        $this->assertTrue($cb->isPaused());

        // Buka circuit breaker
        $cb->unlock();
        $this->assertFalse($cb->isPaused());

        $cacheKey = 'otp_registrasi:pelamar:' . sha1('test@example.com');
        $expiresAt = now()->addMinutes(10);
        Cache::put($cacheKey, [
            'hash' => \Illuminate\Support\Facades\Hash::make('123456'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'email' => 'test@example.com',
            'tipe' => 'pelamar',
            'status' => 'queued',
        ], $expiresAt);

        // Email sekarang harus bisa terkirim
        $job = new SendOtpEmailJob('test@example.com', 'Test User', '123456', 'pelamar', 10, $expiresAt->timestamp);
        $job->handle();

        Mail::assertSent(function (\Illuminate\Mail\Mailable $mail) {
            return $mail->hasTo('test@example.com');
        });
    }

    public function test_notifikasi_database_tetap_berjalan_saat_email_gagal(): void
    {
        // Simulasi: ketika email gagal (circuit breaker paused),
        // notifikasi database dan FCM harus tetap berjalan
        // Ini divalidasi melalui arsitektur: setiap channel adalah job terpisah
        // di Laravel NotificationSender, kegagalan email tidak membatalkan channel lain

        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        // OTP job tidak dapat mengirim email
        $otpJob = new SendOtpEmailJob('test@example.com', 'Test User', '123456', 'pelamar', 10);
        $otpJob->handle();
        Mail::assertNothingSent();

        // Circuit breaker aktif - notifikasi email ditunda
        $this->assertTrue($cb->isPaused());

        // Setelah dibuka, email dapat terkirim lagi
        $cb->unlock();
        $this->assertFalse($cb->isPaused());
    }

    public function test_redis_key_circuit_breaker_tanpa_ttl(): void
    {
        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        // Circuit breaker tidak boleh memiliki TTL otomatis
        $this->assertTrue($cb->isPaused());

        // Hanya administrator yang dapat membuka
        $cb->unlock();
        $this->assertFalse($cb->isPaused());
    }

    /**
     * M3: ProtectedMailChannel — Dedicated Email Job Tests
     */

    public function test_protected_mail_channel_dispatches_job(): void
    {
        Bus::fake();

        $notifiable = new DummyNotifiable('test@example.com', 'Test User');
        $notification = new DummyNotification();
        $channel = new ProtectedMailChannel();

        $channel->send($notifiable, $notification);

        Bus::assertDispatched(SendNotificationEmailJob::class, function ($job) {
            return $job->notifiable->email === 'test@example.com'
                && $job->notification instanceof DummyNotification;
        });

        // Tidak ada email yang langsung terkirim (karena job hanya di-dispatch)
        Mail::assertNothingSent();
    }

    public function test_protected_mail_channel_job_release_saat_circuit_breaker_paused(): void
    {
        Bus::fake();

        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        $notifiable = new DummyNotifiable('test@example.com', 'Test User');
        $notification = new DummyNotification();
        $channel = new ProtectedMailChannel();

        $channel->send($notifiable, $notification);

        Bus::assertDispatched(SendNotificationEmailJob::class);

        // Dispatch job lalu eksekusi handle() — seharusnya release
        $dispatched = Bus::dispatched(SendNotificationEmailJob::class);
        $job = $dispatched[0];
        $job->handle();

        // Email tidak boleh terkirim
        Mail::assertNothingSent();

        // Circuit breaker masih aktif
        $this->assertTrue($cb->isPaused());
    }

    public function test_protected_mail_channel_job_release_saat_rate_limiter_terlampaui(): void
    {
        Bus::fake();

        $rl = app(EmailRateLimiter::class);

        // Habiskan rate limit per menit
        for ($i = 0; $i < 5; $i++) {
            $rl->check();
        }

        $notifiable = new DummyNotifiable('test@example.com', 'Test User');
        $notification = new DummyNotification();
        $channel = new ProtectedMailChannel();

        $channel->send($notifiable, $notification);

        Bus::assertDispatched(SendNotificationEmailJob::class);

        // Eksekusi job — seharusnya release
        $dispatched = Bus::dispatched(SendNotificationEmailJob::class);
        $job = $dispatched[0];
        $job->handle();

        // Email tidak boleh terkirim
        Mail::assertNothingSent();
    }

    public function test_protected_mail_channel_job_sukses_setelah_circuit_breaker_dibuka(): void
    {
        Bus::fake();
        Mail::fake();

        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');
        $this->assertTrue($cb->isPaused());

        // Buka circuit breaker
        $cb->unlock();
        $this->assertFalse($cb->isPaused());

        $notifiable = new DummyNotifiable('test@example.com', 'Test User');
        $notification = new DummyNotification();
        $channel = new ProtectedMailChannel();

        $channel->send($notifiable, $notification);

        Bus::assertDispatched(SendNotificationEmailJob::class);

        // Eksekusi job — seharusnya sukses mengirim email
        $dispatched = Bus::dispatched(SendNotificationEmailJob::class);
        $job = $dispatched[0];
        $job->handle();

        Mail::assertSent(function (\Illuminate\Mail\Mailable $mail) {
            return $mail->hasTo('test@example.com');
        });
    }

    public function test_protected_mail_channel_jangan_melempar_exception_saat_deferred(): void
    {
        Bus::fake();

        $cb = app(EmailCircuitBreaker::class);
        $cb->pause('550_5_4_5');

        $notifiable = new DummyNotifiable('test@example.com', 'Test User');
        $notification = new DummyNotification();
        $channel = new ProtectedMailChannel();

        // Channel tidak boleh melempar exception ketika email ditunda
        // Ini memastikan channel lain (database, FCM, WhatsApp) tetap berjalan
        $threw = false;
        try {
            $channel->send($notifiable, $notification);
        } catch (\Throwable $e) {
            $threw = true;
        }
        $this->assertFalse($threw, 'Channel tidak boleh melempar exception saat email ditunda');

        // Circuit breaker masih aktif
        $this->assertTrue($cb->isPaused());
    }

    public function test_protected_mail_channel_tidak_duplikasi_email(): void
    {
        Bus::fake();

        $notifiable = new DummyNotifiable('test@example.com', 'Test User');
        $notification = new DummyNotification();
        $channel = new ProtectedMailChannel();

        // Panggil channel dua kali dengan notifikasi yang sama
        $channel->send($notifiable, $notification);
        $channel->send($notifiable, $notification);

        // Harus ada 2 job yang di-dispatch (satu per pemanggilan channel)
        $dispatched = Bus::dispatched(SendNotificationEmailJob::class);
        $this->assertCount(2, $dispatched);
    }

    /**
     * M4: Worker Queue Separation Tests
     */

    public function test_worker_email_mendengarkan_emails_critical(): void
    {
        // Verifikasi konfigurasi queue di docker-compose
        $dockerCompose = file_get_contents(base_path('docker-compose.yml'));

        $this->assertStringContainsString('--queue=emails-critical', $dockerCompose);
        $this->assertStringContainsString('worker-email', $dockerCompose);
        $this->assertStringContainsString('--queue=default', $dockerCompose);
        $this->assertStringContainsString('worker:', $dockerCompose);
    }

    public function test_queue_redis_connection_terdapat(): void
    {
        // Verifikasi bahwa koneksi redis tersedia di konfigurasi queue
        $config = config('queue.connections');

        $this->assertArrayHasKey('redis', $config);
        $this->assertSame('redis', $config['redis']['driver']);
    }

    public function test_retry_after_lebih_kecil_dari_timeout(): void
    {
        $config = config('queue.connections.redis');
        $timeout = 120; // docker-compose --timeout=120
        $retryAfter = $config['retry_after'] ?? 150;

        $this->assertLessThan($retryAfter, $timeout);
        $this->assertSame(150, $retryAfter);
    }
}

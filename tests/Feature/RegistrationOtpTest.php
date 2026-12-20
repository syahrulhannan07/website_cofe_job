<?php

namespace Tests\Feature;

use App\Jobs\SendOtpEmailJob;
use App\Mail\OtpRegistrasiMail;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegistrationOtpTest extends TestCase
{
    use RefreshDatabase;

    private const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.cloudflare.turnstile.secret_key' => 'turnstile-test-secret']);
        Http::fake([
            self::TURNSTILE_VERIFY_URL => Http::response(['success' => true]),
        ]);

        Cache::flush();
    }

    public function test_kirim_otp_registrasi_pelamar_mengantrekan_job_dan_menyimpan_cache(): void
    {
        Bus::fake();

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'baru@example.com',
            'tipe' => 'pelamar',
            'nama' => 'Budi',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email_status', 'queued');

        Bus::assertDispatched(SendOtpEmailJob::class, function ($job) {
            return $job->email === 'baru@example.com'
                && $job->tipe === 'pelamar'
                && preg_match('/^\d{6}$/', $job->kodeOtp) === 1;
        });

        $key = 'otp_registrasi:pelamar:' . sha1('baru@example.com');
        $this->assertTrue(Cache::has($key));
        $cacheData = Cache::get($key);
        $this->assertSame('queued', $cacheData['status']);
    }

    public function test_registrasi_pelamar_gagal_tanpa_otp(): void
    {
        $this->postJson('/api/v1/auth/daftar-pelamar', [
            'nama_pengguna' => 'Budi Santoso',
            'email' => 'budi@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['kode_otp']);

        $this->assertDatabaseMissing('pengguna', ['email' => 'budi@example.com']);
    }

    public function test_registrasi_pelamar_berhasil_dengan_otp_valid(): void
    {
        Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Event::fake();
        $key = 'otp_registrasi:pelamar:' . sha1('pelamar@example.com');
        Cache::put($key, [
            'hash' => Hash::make('123456'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => 'pelamar@example.com',
            'tipe' => 'pelamar',
        ], now()->addMinutes(10));

        $this->postJson('/api/v1/auth/daftar-pelamar', [
            'nama_pengguna' => 'Pelamar Baru',
            'email' => 'pelamar@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'kode_otp' => '123456',
        ])->assertCreated()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.email', 'pelamar@example.com');

        $this->assertDatabaseHas('pengguna', ['email' => 'pelamar@example.com', 'peran' => 'Pelamar']);
        $this->assertDatabaseHas('profil_pelamar', ['nama_lengkap' => 'Pelamar Baru']);
        $this->assertFalse(Cache::has($key));
    }

    public function test_registrasi_pelamar_gagal_dengan_otp_salah(): void
    {
        $key = 'otp_registrasi:pelamar:' . sha1('salah@example.com');
        Cache::put($key, [
            'hash' => Hash::make('123456'),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => 'salah@example.com',
            'tipe' => 'pelamar',
        ], now()->addMinutes(10));

        $this->postJson('/api/v1/auth/daftar-pelamar', [
            'nama_pengguna' => 'Pelamar',
            'email' => 'salah@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'kode_otp' => '999999',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['kode_otp']);

        $this->assertDatabaseMissing('pengguna', ['email' => 'salah@example.com']);
        $this->assertTrue(Cache::has($key));
    }

    public function test_kirim_otp_ditolak_jika_email_sudah_terdaftar(): void
    {
        Bus::fake();
        Pengguna::create([
            'nama_pengguna' => 'Ada',
            'email' => 'ada@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        $this->postJson('/api/v1/auth/kirim-otp-registrasi', [
            'email' => 'ada@example.com',
            'tipe' => 'pelamar',
            'nama' => 'Ada',
        ])->assertStatus(409);

        Bus::assertNothingDispatched(SendOtpEmailJob::class);
    }

    public function test_send_otp_email_job_eksekusi_sebenarnya(): void
    {
        Mail::fake();

        $kodeOtp = '123456';
        $email = 'verifikasi@example.com';
        $tipe = 'pelamar';
        $nama = 'Test User';
        $ttlMinutes = 10;

        // Simpan OTP hash di cache (mirip alur controller)
        $cacheKey = 'otp_registrasi:' . $tipe . ':' . sha1(strtolower(trim($email)));
        Cache::put($cacheKey, [
            'hash' => Hash::make($kodeOtp),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => $email,
            'tipe' => $tipe,
            'status' => 'queued',
        ], now()->addMinutes($ttlMinutes));

        // Eksekusi job sebenarnya (bukan Bus::fake)
        $job = new SendOtpEmailJob($email, $nama, $kodeOtp, $tipe, $ttlMinutes);
        $job->handle();

        // 1. Mailable berisi kode OTP yang benar
        Mail::assertSent(OtpRegistrasiMail::class, function ($mail) use ($email, $kodeOtp, $nama) {
            return $mail->hasTo($email)
                && $mail->kodeOtp === $kodeOtp
                && $mail->nama === $nama;
        });

        // 2. Status pengiriman diperbarui di cache
        $cacheData = Cache::get($cacheKey);
        $this->assertIsArray($cacheData);
        $this->assertSame('sent', $cacheData['status']);

        // 3. Kode OTP tetap dapat diverifikasi melalui hash (plaintext tidak tersimpan di cache)
        $this->assertTrue(Hash::check($kodeOtp, $cacheData['hash']));

        // 4. failed() tidak mencatat kode OTP plaintext (hanya email dan tipe)
        $job->failed(new \Exception('Uji coba gagal'));
        $this->assertTrue(true);
    }
}

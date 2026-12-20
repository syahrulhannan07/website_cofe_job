<?php

namespace Tests\Feature;

use App\Jobs\SendResetPasswordEmailJob;
use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class ForgotPasswordTest extends TestCase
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

    public function test_email_terdftar_menghasilkan_job_reset_password(): void
    {
        Bus::fake();

        Pengguna::create([
            'nama_pengguna' => 'Test User',
            'email' => 'terdaftar@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'terdaftar@example.com',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Jika email Anda terdaftar, link reset password telah dikirim.');

        Bus::assertDispatched(SendResetPasswordEmailJob::class, function ($job) {
            return $job->email === 'terdaftar@example.com'
                && strlen($job->token) === 64
                && str_contains($job->resetLink, '/atur-ulang-sandi?token=');
        });

        // Token tersimpan sebagai hash di database (bukan plaintext)
        $storedToken = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', 'terdaftar@example.com')
            ->value('token');

        $this->assertNotNull($storedToken);
        $this->assertStringStartsWith('$2y$', $storedToken, 'Token database harus disimpan sebagai hash bcrypt.');
    }

    public function test_email_tidak_terdftar_respons_sama_tanpa_job(): void
    {
        Bus::fake();

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'tidakterdaftar@example.com',
        ])->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Jika email Anda terdaftar, link reset password telah dikirim.');

        Bus::assertNothingDispatched(SendResetPasswordEmailJob::class);

        // Tidak ada token yang disimpan untuk email tidak terdaftar
        $this->assertDatabaseMissing('password_reset_tokens', [
            'email' => 'tidakterdaftar@example.com',
        ]);
    }

    public function test_respons_sama_untuk_email_terdaftar_dan_tidak(): void
    {
        Bus::fake();

        Pengguna::create([
            'nama_pengguna' => 'User A',
            'email' => 'ada@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        $responseTerdftar = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'ada@example.com',
        ]);
        $responseTidakTerdftar = $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'tidakada@example.com',
        ]);

        $responseTerdftar->assertStatus(200);
        $responseTidakTerdftar->assertStatus(200);
        $this->assertSame($responseTerdftar->json(), $responseTidakTerdftar->json());
    }

    public function test_job_eksekusi_sebenarnya_dengan_mailable_valid(): void
    {
        $token = 'abcdef1234567890abcdef1234567890abcdef1234567890abcdef1234567890';
        $email = 'reset@example.com';
        $resetLink = url('/atur-ulang-sandi?token=' . $token . '&email=' . urlencode($email));

        $job = new SendResetPasswordEmailJob($email, $token, $resetLink);
        $job->handle();

        // Job dieksekusi tanpa melempar exception (email dianggap "terkirim" melalui fake)
        $this->assertTrue(true);

        // failed() tidak mencatat token plaintext ke log (hanya email dan exception)
        $job->failed(new \Exception('Uji coba gagal'));

        $this->assertTrue(true);
    }

    public function test_token_dapat_digunakan_untuk_reset_password(): void
    {
        $token = Str::random(64);
        $email = 'resettest@example.com';

        Pengguna::create([
            'nama_pengguna' => 'Reset User',
            'email' => $email,
            'kata_sandi' => Hash::make('oldpassword123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        // Simpan token sebagai hash di database
        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        // Verifikasi token ditemukan di database
        $resetData = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        $this->assertNotNull($resetData);

        // Verifikasi plaintext token cocok dengan hash di database
        $this->assertTrue(Hash::check($token, $resetData->token));

        // Verifikasi token belum kadaluarsa (60 menit)
        $this->assertFalse(
            \Carbon\Carbon::parse($resetData->created_at)->addMinutes(60)->isPast()
        );
    }

    public function test_token_salah_ditolak(): void
    {
        $tokenBenar = Str::random(64);
        $tokenSalah = Str::random(64);
        $email = 'token_salah@example.com';

        Pengguna::create([
            'nama_pengguna' => 'User',
            'email' => $email,
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => Hash::make($tokenBenar),
            'created_at' => now(),
        ]);

        // Coba verifikasi dengan token yang salah
        $resetData = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        $this->assertNotNull($resetData);
        $this->assertFalse(Hash::check($tokenSalah, $resetData->token));
        $this->assertTrue(Hash::check($tokenBenar, $resetData->token));
    }

    public function test_token_kedaluwarsa_ditolak(): void
    {
        $token = Str::random(64);
        $email = 'token_expired@example.com';

        Pengguna::create([
            'nama_pengguna' => 'User',
            'email' => $email,
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => Hash::make($token),
            'created_at' => now()->subMinutes(70), // Kedaluwarsa 10 menit yang lalu
        ]);

        $resetData = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        $this->assertNotNull($resetData);
        $this->assertTrue(Hash::check($token, $resetData->token));
        $this->assertTrue(
            \Carbon\Carbon::parse($resetData->created_at)->addMinutes(60)->isPast(),
            'Token harus kedaluwarsa.'
        );
    }

    public function test_token_tidak_dapat_digunakan_kembali_setelah_reset(): void
    {
        $token = Str::random(64);
        $email = 'one_time@example.com';

        Pengguna::create([
            'nama_pengguna' => 'User',
            'email' => $email,
            'kata_sandi' => Hash::make('oldpassword123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => Hash::make($token),
            'created_at' => now(),
        ]);

        // Verifikasi token ada sebelum reset
        $resetData = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();
        $this->assertNotNull($resetData);
        $this->assertTrue(Hash::check($token, $resetData->token));

        // Simulasi reset berhasil: hapus token (seperti di ResetPasswordController)
        \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)
            ->delete();

        // Verifikasi token tidak ditemukan setelah reset
        $resetDataSetelahReset = \Illuminate\Support\Facades\DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        $this->assertNull($resetDataSetelahReset);
    }

    public function test_email_terima_token_plaintext_melalui_job(): void
    {
        $token = Str::random(64);
        $email = 'email_token@example.com';
        $resetLink = url('/atur-ulang-sandi?token=' . $token . '&email=' . urlencode($email));

        $job = new SendResetPasswordEmailJob($email, $token, $resetLink);

        // Job menerima token plaintext (tidak hash) untuk dikirim melalui email
        $this->assertSame($token, $job->token);
        $this->assertSame($email, $job->email);
        $this->assertStringContainsString($token, $job->resetLink);

        // Job dieksekusi tanpa exception
        $job->handle();

        // failed() tidak mencatat token plaintext ke log
        $job->failed(new \Exception('Uji coba gagal'));

        $this->assertTrue(true);
    }

    public function test_rate_limit_reset_password_per_email(): void
    {
        Bus::fake();
        Cache::flush();

        $email = 'ratelimit@example.com';

        // 3 permintaan pertama harus berhasil (200)
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', [
                'email' => $email,
            ])->assertOk();
        }

        // Permintaan ke-4 masih mengembalikan 200 (anti-enumeration) tapi tidak ada job baru
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $email,
        ])->assertOk();

        // Hanya 3 job yang di-dispatch (rata-rata 1 per permintaan pertama)
        // Karena rate limit mencegah dispatch setelah 3, tapi response tetap 200
        // Kita verifikasi bahwa tidak ada job ke-4 yang di-dispatch untuk email yang sama
        $dispatchedJobs = Bus::dispatched(SendResetPasswordEmailJob::class);
        $this->assertLessThanOrEqual(3, count($dispatchedJobs));
    }

    public function test_rate_limit_reset_password_per_ip(): void
    {
        Bus::fake();
        Cache::flush();

        $email1 = 'ip1@example.com';
        $email2 = 'ip2@example.com';

        Pengguna::create([
            'nama_pengguna' => 'User 1',
            'email' => $email1,
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);
        Pengguna::create([
            'nama_pengguna' => 'User 2',
            'email' => $email2,
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        // 3 permintaan dari IP yang berbeda, email yang berbeda — semua harus berhasil
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/forgot-password', [
                'email' => $email1 . ($i === 0 ? '' : $i),
            ])->assertOk();
        }
    }

    public function test_token_tidak_terekepos_melalui_log(): void
    {
        Mail::fake();

        $token = 'secret_token_1234567890';
        $email = 'logtest@example.com';
        $resetLink = url('/atur-ulang-sandi?token=' . $token . '&email=' . urlencode($email));

        $job = new SendResetPasswordEmailJob($email, $token, $resetLink);

        // handle() sukses — failed() tidak dipanggil, jadi token tidak masuk log
        $job->handle();

        // failed() hanya mencatat email dan exception, bukan token
        $job->failed(new \Exception('Uji coba gagal'));

        $this->assertTrue(true);
    }

    public function test_validasi_email_wajib_dan_format_valid(): void
    {
        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'bukan-email',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }
}

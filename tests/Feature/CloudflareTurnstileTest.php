<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CloudflareTurnstileTest extends TestCase
{
    use RefreshDatabase;

    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.cloudflare.turnstile.secret_key' => 'turnstile-test-secret']);
    }

    private function seedOtp(string $email, string $tipe = 'perusahaan', string $code = '123456'): void
    {
        $key = 'otp_registrasi:' . $tipe . ':' . sha1(strtolower(trim($email)));
        Cache::put($key, [
            'hash' => Hash::make($code),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => strtolower(trim($email)),
            'tipe' => $tipe,
        ], now()->addMinutes(10));
    }

    public function test_password_login_requires_a_turnstile_token(): void
    {
        $this->postJson('/api/v1/auth/login', [
            'email' => 'pelamar@example.com',
            'kata_sandi' => 'password',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_password_login_verifies_turnstile_with_cloudflare(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => true]),
        ]);

        Pengguna::create([
            'nama_pengguna' => 'Pelamar Test',
            'email' => 'pelamar@example.com',
            'kata_sandi' => Hash::make('password'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'pelamar@example.com',
            'kata_sandi' => 'password',
            'turnstile_token' => 'valid-turnstile-token',
        ])->assertStatus(200)
            ->assertJsonPath('status', 'success');

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::VERIFY_URL
                && $request['secret'] === 'turnstile-test-secret'
                && $request['response'] === 'valid-turnstile-token';
        });
    }

    public function test_invalid_turnstile_token_blocks_password_login(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response([
                'success' => false,
                'error-codes' => ['invalid-input-response'],
            ]),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'pelamar@example.com',
            'kata_sandi' => 'password',
            'turnstile_token' => 'invalid-turnstile-token',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_google_login_also_requires_a_valid_turnstile_token(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => false]),
        ]);

        $this->postJson('/api/v1/auth/google-auth', [
            'nama_pengguna' => 'Pelamar Test',
            'email' => 'pelamar@example.com',
            'turnstile_token' => 'invalid-turnstile-token',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_cloudflare_unavailability_blocks_login_with_service_unavailable(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response([], 503),
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'pelamar@example.com',
            'kata_sandi' => 'password',
            'turnstile_token' => 'turnstile-token',
        ])->assertStatus(503);
    }

    public function test_portal_pusat_login_requires_a_turnstile_token(): void
    {
        $this->postJson('/api/v1/auth/portal-pusat/login', [
            'username_email' => 'superadmin@example.com',
            'kata_sandi' => 'password',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_portal_pusat_login_verifies_turnstile_with_cloudflare(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => true]),
        ]);

        Pengguna::create([
            'nama_pengguna' => 'Super Admin',
            'email' => 'superadmin@example.com',
            'kata_sandi' => Hash::make('password'),
            'peran' => 'Super_Admin',
            'status_akun' => 'Aktif',
        ]);

        $this->postJson('/api/v1/auth/portal-pusat/login', [
            'username_email' => 'superadmin@example.com',
            'kata_sandi' => 'password',
            'turnstile_token' => 'valid-portal-token',
        ])->assertStatus(200)
            ->assertJsonPath('status', 'success');

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::VERIFY_URL
                && $request['secret'] === 'turnstile-test-secret'
                && $request['response'] === 'valid-portal-token';
        });
    }

    public function test_invalid_turnstile_token_blocks_portal_pusat_login(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response([
                'success' => false,
                'error-codes' => ['invalid-input-response'],
            ]),
        ]);

        $this->postJson('/api/v1/auth/portal-pusat/login', [
            'username_email' => 'superadmin@example.com',
            'kata_sandi' => 'password',
            'turnstile_token' => 'invalid-portal-token',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_cloudflare_unavailability_blocks_portal_pusat_login_with_service_unavailable(): void
    {
        Http::fake([
            self::VERIFY_URL => Http::response([], 503),
        ]);

        $this->postJson('/api/v1/auth/portal-pusat/login', [
            'username_email' => 'superadmin@example.com',
            'kata_sandi' => 'password',
            'turnstile_token' => 'turnstile-token',
        ])->assertStatus(503);
    }

    public function test_pelamar_registration_requires_a_turnstile_token(): void
    {
        $this->seedOtp('baru@example.com', 'pelamar', '123456');
        $this->postJson('/api/v1/auth/daftar-pelamar', [
            'nama_pengguna' => 'Pelamar Baru',
            'email' => 'baru@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'kode_otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }

    public function test_pelamar_registration_verifies_turnstile_with_cloudflare(): void
    {
        Notification::fake();
        $this->seedOtp('baru@example.com', 'pelamar', '123456');
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => true]),
        ]);

        $this->postJson('/api/v1/auth/daftar-pelamar', [
            'nama_pengguna' => 'Pelamar Baru',
            'email' => 'baru@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'turnstile_token' => 'valid-pelamar-token',
            'kode_otp' => '123456',
        ])->assertStatus(201)
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseHas('pengguna', ['email' => 'baru@example.com']);

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::VERIFY_URL
                && $request['secret'] === 'turnstile-test-secret'
                && $request['response'] === 'valid-pelamar-token';
        });
    }

    public function test_invalid_turnstile_token_blocks_pelamar_registration(): void
    {
        $this->seedOtp('baru@example.com', 'pelamar', '123456');
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => false]),
        ]);

        $this->postJson('/api/v1/auth/daftar-pelamar', [
            'nama_pengguna' => 'Pelamar Baru',
            'email' => 'baru@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'turnstile_token' => 'invalid-pelamar-token',
            'kode_otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);

        $this->assertDatabaseMissing('pengguna', ['email' => 'baru@example.com']);
    }

    public function test_company_registration_requires_a_turnstile_token(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->seedOtp('kafe-turnstile@example.com', 'perusahaan', '123456');

        $this->postJson('/api/v1/auth/register/perusahaan', [
            'nama_kafe' => 'Kafe Turnstile',
            'nama_pengelola' => 'Pengelola Kafe',
            'email' => 'kafe-turnstile@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'alamat' => 'Jalan Kartini No. 5, Indramayu',
            'dokumen_legalitas' => UploadedFile::fake()->create('nib.pdf', 10, 'application/pdf'),
            'kode_otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_invalid_turnstile_token_blocks_company_registration_before_storing_files(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $this->seedOtp('kafe-turnstile@example.com', 'perusahaan', '123456');
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => false]),
        ]);

        $this->postJson('/api/v1/auth/register/perusahaan', [
            'nama_kafe' => 'Kafe Turnstile',
            'nama_pengelola' => 'Pengelola Kafe',
            'email' => 'kafe-turnstile@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'alamat' => 'Jalan Kartini No. 5, Indramayu',
            'dokumen_legalitas' => UploadedFile::fake()->create('nib.pdf', 10, 'application/pdf'),
            'turnstile_token' => 'invalid-company-token',
            'kode_otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_company_registration_verifies_turnstile_with_cloudflare(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        Event::fake();
        Notification::fake();
        $this->seedOtp('kafe-turnstile@example.com', 'perusahaan', '123456');
        Http::fake([
            self::VERIFY_URL => Http::response(['success' => true]),
        ]);

        $this->postJson('/api/v1/auth/register/perusahaan', [
            'nama_kafe' => 'Kafe Turnstile',
            'nama_pengelola' => 'Pengelola Kafe',
            'email' => 'kafe-turnstile@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'alamat' => 'Jalan Kartini No. 5, Indramayu',
            'dokumen_legalitas' => UploadedFile::fake()->create('nib.pdf', 10, 'application/pdf'),
            'turnstile_token' => 'valid-company-token',
            'kode_otp' => '123456',
        ])->assertStatus(201)
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('pengguna', ['email' => 'kafe-turnstile@example.com']);

        Http::assertSent(function (ClientRequest $request) {
            return $request->url() === self::VERIFY_URL
                && $request['secret'] === 'turnstile-test-secret'
                && $request['response'] === 'valid-company-token';
        });
    }

    public function test_legacy_company_registration_requires_turnstile_token(): void
    {
        Storage::fake('public');
        $this->seedOtp('legacy-kafe@example.com', 'perusahaan', '123456');

        $this->postJson('/api/v1/auth/daftar-perusahaan', [
            'nama_pengguna' => 'Pengelola Kafe',
            'email' => 'legacy-kafe@example.com',
            'kata_sandi' => 'password123',
            'nama_perusahaan' => 'Kafe Legacy',
            'alamat_perusahaan' => 'Jalan Ahmad Yani No. 1, Indramayu',
            'dokumen_izin' => UploadedFile::fake()->create('izin.pdf', 10, 'application/pdf'),
            'kode_otp' => '123456',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);
    }
}

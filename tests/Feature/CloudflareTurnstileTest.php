<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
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
}

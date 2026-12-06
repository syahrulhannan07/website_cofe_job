<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FirebaseGoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    private const JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';

    private string $privateKeyPem;
    private array $jwks;
    private string $kid = 'test-kid-1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.firebase.project_id' => 'cafejob-6a969,cofe-job']);

        $this->privateKeyPem = <<<PEM
-----BEGIN PRIVATE KEY-----
MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQDGP55hTX8dGrSf
uzaI+Z7IBr/YucVC/sAXORe6itHhW2uNG3ueSp7OGGnr8T1OEdvG4zub2hzsfawD
8cPQPn7Kko8G6CRn1JtLFGMMjeUpj0o0ndw0RjMQlZI0NrwWHgpIr8JTH+SGV5Sw
/wm/QW1SLRepIjPG9wi66r94xawG4ecPhOZGWKODXexvSsa8yxqw3daHE/Mztf5Y
PoapgQVaB1clvfMosHRhObtxTgmqW1STUsK9QbSIj579VTZs/5DxWVhlur/Ha75c
scOfrg0ElZyBYzs7AiOQKu5Gz3xmEXcb3VYDEbCqBMZvFCciCYEy/12Zj33X4yQq
fKWBFtNXAgMBAAECggEAEDbDzVF5Q/gbLbUyEKHZyqJCrocDCyeqrjuNJUSVRckk
UrYctiWEN3bnstRYHzp2rx2GkoiUNQNSPkBXs4Bo/kheSkJSN+u7h7hzIWO5ilyd
xQ/kIqJbKtAQ1RRk7aonTSqSyhmhpxsinhc9xNalCkOF299gPLWXkTIB1u7T0vwh
ujTqJvouvrEmczaeoHP8z0F5D1p3wgZfYHb7RbsSfug/AjD8Y6zlsWiPCjurs26E
OcaUsiJcWLrJEJrF2ZyUZcBz6YbbFJ1vje4g02zbo8i6n69VavULqC98aSLaX7NZ
6kvfDilvzcZWOnwyvzuUB1oy0WRRP1oZbcEWfDB8gQKBgQD+acI02pfI3kWljA8p
LuTW5bx+NFaQie3xn541izkTf0mS0Ixd5Xw/cARC+huZJl3GytstazLVvNg91mGy
wWZ6MIemvrvy0UxAm+n7vkEnV8uxByLEuq5+UILeGVKfZuPumy+S8SfG2gLi3mS6
bYIzoWnkTgzdtmMopyQpZGOpXQKBgQDHfC14Tb5JyotsH74zwoDCfge63ONBNPOK
e/PQ5KohhWeDpKsnwyR5zJydA0tfvxvBWejBOggQs6+m6aIz/HwlKUeuHnUHQV64
DU8ZktNXgck7UIKz6IUAUXbvq5zKiNa4wh8tk2soIXszw8T0LuCOYkoZOBCjAyeu
uFX9Y2+AQwKBgACRF7+qZQArjpgp0bbTxeq8pEjbsP2tcPxC0MVpw/zJIc7T7Bwh
cL9rbnb/u6QBs9/Hf+l//aMAQrMQkTMmvyWyifrTHfQSh0r1jfXjnJ2L0oZYb7lk
eRMK9t+rysVUI1nauqZnJyGIRs1elXbc25dl2qiJi/nKeDoU9T2qXZZ5AoGASauf
cz1q1/+YK88xRBZBzRIUMrtepfczNeJ+8ZdxCT4mM2S93MphjyW0dPwBexOt4WMd
5TZUQi7J4N+Jip9lDahIE5Kl748BtwEbRDuIF1oUAfbCvkRR0gND5FFBbz7H5aWz
M/asbT6oLD7RXshtH8hGyzd8VWdV4V2sTA7L39cCgYEA0nKmdzRwZ/pg/se1RCeH
8LSx5FX/jjSCLGFTd/9bdBMKMOxbGvS128Ji1rPTiEyiNiads7j70/gcZLkA8PA7
nvdBwJMlBf8cHx3dvc6nkt4d36ohjoiItnknQaBHFQXAc2hC59l72Kaq7cV9Blwz
ZXtK24U0IxICFenZua5Lsc8=
-----END PRIVATE KEY-----
PEM;

        $n = 'xj-eYU1_HRq0n7s2iPmeyAa_2LnFQv7AFzkXuorR4VtrjRt7nkqezhhp6_E9ThHbxuM7m9oc7H2sA_HD0D5-ypKPBugkZ9SbSxRjDI3lKY9KNJ3cNEYzEJWSNDa8Fh4KSK_CUx_khleUsP8Jv0FtUi0XqSIzxvcIuuq_eMWsBuHnD4TmRlijg13sb0rGvMsasN3WhxPzM7X-WD6GqYEFWgdXJb3zKLB0YTm7cU4JqltUk1LCvUG0iI-e_VU2bP-Q8VlYZbq_x2u-XLHDn64NBJWcgWM7OwIjkCruRs98ZhF3G91WAxGwqgTGbxQnIgmBMv9dmY991-MkKnylgRbTVw';
        $e = 'AQAB';
        $this->jwks = ['keys' => [[
            'kty' => 'RSA',
            'alg' => 'RS256',
            'use' => 'sig',
            'kid' => $this->kid,
            'n' => $n,
            'e' => $e,
        ]]];
    }

    private function fakeJwks(): void
    {
        Http::fake([
            self::JWKS_URL => Http::response($this->jwks),
        ]);
    }

    private function makeToken(array $claims = [], array $headerOverrides = []): string
    {
        $now = time();
        $payload = array_merge([
            'iss' => 'https://securetoken.google.com/cafejob-6a969',
            'aud' => 'cafejob-6a969',
            'auth_time' => $now - 100,
            'user_id' => 'uid-123',
            'sub' => 'uid-123',
            'iat' => $now - 100,
            'exp' => $now + 3600,
            'email' => 'mobile@example.com',
            'email_verified' => true,
            'firebase' => ['identities' => ['google.com' => ['123'], 'email' => ['mobile@example.com']], 'sign_in_provider' => 'google.com'],
        ], $claims);

        $header = array_merge(['alg' => 'RS256', 'kid' => $this->kid, 'typ' => 'JWT'], $headerOverrides);
        $segments = [];
        $segments[] = $this->b64(json_encode($header, JSON_UNESCAPED_SLASHES));
        $segments[] = $this->b64(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $signingInput = implode('.', $segments);
        $signature = '';
        openssl_sign($signingInput, $signature, $this->privateKeyPem, OPENSSL_ALGO_SHA256);
        $segments[] = $this->b64($signature);
        return implode('.', $segments);
    }

    private function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public function test_google_auth_menerima_firebase_id_token_dari_aplikasi_mobile(): void
    {
        $this->fakeJwks();
        $token = $this->makeToken(['email' => 'mobile@example.com']);

        $this->postJson('/api/v1/auth/google-auth', [
            'nama_pengguna' => 'Pengguna Mobile',
            'email' => 'mobile@example.com',
            'id_token' => $token,
        ])->assertStatus(200)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.email', 'mobile@example.com');

        $this->assertDatabaseHas('pengguna', ['email' => 'mobile@example.com', 'peran' => 'Pelamar']);
    }

    public function test_google_auth_menolak_id_token_yang_tidak_valid(): void
    {
        $this->fakeJwks();

        $this->postJson('/api/v1/auth/google-auth', [
            'nama_pengguna' => 'Pengguna Mobile',
            'email' => 'mobile@example.com',
            'id_token' => 'token-palsu',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['id_token']);
    }

    public function test_google_auth_menolak_email_yang_tidak_cocok_dengan_token(): void
    {
        $this->fakeJwks();
        $token = $this->makeToken(['email' => 'asli@example.com']);

        $this->postJson('/api/v1/auth/google-auth', [
            'nama_pengguna' => 'Pengguna Mobile',
            'email' => 'korban@example.com',
            'id_token' => $token,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseMissing('pengguna', ['email' => 'korban@example.com']);
    }

    public function test_google_auth_tetap_menolak_permintaan_tanpa_verifikasi_keamanan(): void
    {
        Http::fake();

        $this->postJson('/api/v1/auth/google-auth', [
            'nama_pengguna' => 'Tanpa Verifikasi',
            'email' => 'tanpa@example.com',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['turnstile_token']);

        $this->assertDatabaseMissing('pengguna', ['email' => 'tanpa@example.com']);
    }
}

<?php

namespace App\Services\V1\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Memverifikasi Firebase ID token yang dikirim klien native (aplikasi mobile).
 *
 * Verifikasi dilakukan secara lokal menggunakan public key Google (JWKS)
 * untuk Firebase Secure Token, tanpa memerlukan service account.
 */
class FirebaseTokenService
{
    private const JWKS_URL = 'https://www.googleapis.com/service_accounts/v1/jwk/securetoken@system.gserviceaccount.com';
    private const ISSUER_PREFIX = 'https://securetoken.google.com/';

    /**
     * @return string|null Email terverifikasi, atau null jika token tidak valid.
     */
    public function emailFromIdToken(string $idToken): ?string
    {
        $idToken = trim($idToken);
        if ($idToken === '') {
            return null;
        }

        $projectId = (string) config('services.firebase.project_id', '');
        $allowedAudiences = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $projectId) ?: [])));
        if ($allowedAudiences === []) {
            Log::error('Firebase project id is not configured.');
            return null;
        }

        try {
            $keys = $this->getKeys();
            if ($keys === []) {
                return null;
            }

            $payload = (array) JWT::decode($idToken, $keys);
        } catch (\Throwable $e) {
            Log::warning('Firebase ID token verification failed.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
            return null;
        }

        $email = is_string($payload['email'] ?? null) ? trim($payload['email']) : '';
        $emailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $audience = is_string($payload['aud'] ?? null) ? $payload['aud'] : '';
        $issuer = is_string($payload['iss'] ?? null) ? $payload['iss'] : '';
        $sub = is_string($payload['sub'] ?? null) ? trim($payload['sub']) : '';

        if ($email === '' || !$emailVerified || $sub === '') {
            return null;
        }

        if (!in_array($audience, $allowedAudiences, true)) {
            Log::warning('Firebase token audience does not match configured project.', ['audience' => $audience]);
            return null;
        }

        $validIssuers = array_map(fn ($p) => self::ISSUER_PREFIX . $p, $allowedAudiences);
        if (!in_array($issuer, $validIssuers, true)) {
            Log::warning('Firebase token issuer mismatch.', ['issuer' => $issuer]);
            return null;
        }

        return $email;
    }

    /**
     * @return array<string, \Firebase\JWT\Key>
     */
    private function getKeys(): array
    {
        $jwks = Cache::remember('firebase_securetoken_jwks', 3600, function () {
            try {
                $response = Http::acceptJson()->timeout(5)->get(self::JWKS_URL);
                if (!$response->successful()) {
                    Log::warning('Failed to fetch Firebase JWKS.', ['status' => $response->status()]);
                    return null;
                }
                $data = $response->json();
                return is_array($data) ? $data : null;
            } catch (\Throwable $e) {
                Log::warning('Firebase JWKS fetch error.', ['exception' => $e::class]);
                return null;
            }
        });

        if (!is_array($jwks) || !isset($jwks['keys'])) {
            Cache::forget('firebase_securetoken_jwks');
            return [];
        }

        try {
            return JWK::parseKeySet($jwks);
        } catch (\Throwable $e) {
            Cache::forget('firebase_securetoken_jwks');
            Log::warning('Firebase JWKS parse failed.', ['exception' => $e::class]);
            return [];
        }
    }
}

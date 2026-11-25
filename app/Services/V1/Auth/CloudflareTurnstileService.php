<?php

namespace App\Services\V1\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class CloudflareTurnstileService
{
    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public function verify(string $token): ?bool
    {
        $secret = config('services.cloudflare.turnstile.secret_key');

        if (!is_string($secret) || $secret === '') {
            Log::error('Cloudflare Turnstile secret key is not configured.');

            return null;
        }

        try {
            $response = Http::asForm()
                ->acceptJson()
                ->timeout(5)
                ->post(self::VERIFY_URL, [
                    'secret' => $secret,
                    'response' => $token,
                ]);
        } catch (ConnectionException $exception) {
            Log::warning('Cloudflare Turnstile verification request failed.', [
                'exception_class' => $exception::class,
            ]);

            return null;
        }

        if (!$response->successful()) {
            Log::warning('Cloudflare Turnstile returned an unsuccessful HTTP status.', [
                'status' => $response->status(),
            ]);

            return null;
        }

        return $response->json('success') === true;
    }
}

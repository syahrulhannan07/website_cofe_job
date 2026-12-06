<?php

namespace App\Traits;

use App\Services\V1\Auth\CloudflareTurnstileService;
use Illuminate\Http\JsonResponse;

trait VerifiesTurnstile
{
    protected function turnstileError(string $token, CloudflareTurnstileService $turnstileService): ?JsonResponse
    {
        $verified = $turnstileService->verify($token);

        if ($verified === null) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Layanan verifikasi Cloudflare sedang tidak tersedia. Silakan coba lagi.',
            ], 503);
        }

        if (!$verified) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Verifikasi CAPTCHA gagal. Silakan selesaikan kembali.',
                'errors'  => [
                    'turnstile_token' => ['Token Cloudflare tidak valid atau sudah kedaluwarsa.'],
                ],
            ], 422);
        }

        return null;
    }
}

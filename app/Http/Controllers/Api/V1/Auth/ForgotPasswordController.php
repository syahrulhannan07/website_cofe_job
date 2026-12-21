<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SendResetPasswordEmailJob;
use App\Models\Pengguna;
use App\Services\EmailSender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Carbon\Carbon;

class ForgotPasswordController extends Controller
{
    /**
     * Mengirim email link reset password.
     */
    public function sendResetLinkEmail(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255',
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Email harus berupa alamat email yang valid.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validasi gagal',
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower(trim((string) $request->input('email')));

        // Rate limit: maksimal 3 permintaan reset password per 15 menit per email (atomic)
        $emailRateKey = 'reset_rate_email:' . sha1($email);
        $emailInitialized = Cache::add($emailRateKey, 1, now()->addMinutes(15));
        if (!$emailInitialized) {
            $emailCount = (int) Cache::increment($emailRateKey);
            if ($emailCount > 3) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Jika email Anda terdaftar, link reset password telah dikirim.',
                ], 200);
            }
        }

        // Rate limit: maksimal 3 permintaan reset password per 15 menit per IP (atomic)
        $ip = $request->ip();
        $ipRateKey = 'reset_rate_ip:' . sha1($ip);
        $ipInitialized = Cache::add($ipRateKey, 1, now()->addMinutes(15));
        if (!$ipInitialized) {
            $ipCount = (int) Cache::increment($ipRateKey);
            if ($ipCount > 3) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Jika email Anda terdaftar, link reset password telah dikirim.',
                ], 200);
            }
        }

        // Cek apakah email terdaftar — hanya simpan token dan kirim email jika ada
        $userExists = Pengguna::whereRaw('LOWER(email) = ?', [$email])->exists();

        if ($userExists) {
            $token = Str::random(64);

            $tokenStored = false;
            try {
                DB::table('password_reset_tokens')->updateOrInsert(
                    ['email' => $email],
                    [
                        'token' => Hash::make($token),
                        'created_at' => Carbon::now(),
                    ]
                );
                $tokenStored = true;
            } catch (\Throwable $e) {
                Log::error('Reset password token storage failed', [
                    'email' => EmailSender::maskEmail($email),
                    'email_type' => 'reset_password',
                    'status' => 'failed',
                    'reason' => 'token_storage_failed',
                    'exception_class' => get_class($e),
                ]);
            }

            if ($tokenStored) {
                $resetLink = url('/atur-ulang-sandi?token=' . $token . '&email=' . urlencode($email));
                $expiresAtTimestamp = now()->addMinutes(60)->timestamp;

                try {
                    // Jangan hardcode koneksi 'redis' agar environment testing (QUEUE_CONNECTION=sync)
                    // tidak membocorkan job ke Redis lokal. Pada lokal/Docker/production
                    // (QUEUE_CONNECTION=redis), Laravel otomatis meresolusi koneksi Redis.
                    SendResetPasswordEmailJob::dispatch($email, $token, $resetLink, $expiresAtTimestamp)
                        ->onQueue('emails-critical');
                } catch (\Throwable $e) {
                    Log::error('SendResetPasswordEmailJob dispatch failed', [
                        'email' => EmailSender::maskEmail($email),
                        'email_type' => 'reset_password',
                        'status' => 'dispatch_failed',
                        'reason' => 'queue_dispatch_error',
                        'exception_class' => get_class($e),
                    ]);
                }
            }
        }

        // Respons seragam untuk email terdaftar maupun tidak terdaftar (anti enumeration)
        return response()->json([
            'status' => 'success',
            'message' => 'Jika email Anda terdaftar, link reset password telah dikirim.',
        ], 200);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Jobs\SendOtpEmailJob;
use App\Models\Pengguna;
use App\Services\EmailCircuitBreaker;
use App\Services\EmailSender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class RegistrationOtpController extends Controller
{
    private const TTL_MINUTES = 10;
    private const RESEND_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;
    private const MAX_REQUESTS_PER_WINDOW = 3;

    public function kirim(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|string|email|max:255',
            'tipe' => 'required|string|in:pelamar,perusahaan',
            'nama' => 'nullable|string|max:255',
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Email harus berupa alamat email yang valid.',
            'tipe.required' => 'Tipe pendaftaran wajib diisi.',
            'tipe.in' => 'Tipe pendaftaran tidak valid.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower(trim((string) $request->input('email')));
        $tipe = (string) $request->input('tipe');
        $nama = trim((string) $request->input('nama', ''));
        if ($nama === '') {
            $nama = $tipe === 'perusahaan' ? 'Calon Admin Kafe' : 'Calon Pelamar';
        }

        if (Pengguna::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            $message = $tipe === 'perusahaan'
                ? 'Email ini sudah digunakan. Silakan gunakan email yang berbeda.'
                : 'Email sudah digunakan';
            $status = $tipe === 'perusahaan' ? 422 : 409;
            $payload = ['status' => 'error', 'message' => $message];
            if ($status === 422) {
                $payload['errors'] = ['email' => [$message]];
            }
            return response()->json($payload, $status);
        }

        // Validasi kelengkapan SMTP lebih awal agar tidak mengantrekan OTP pada mailer yang tidak siap
        $smtpCheck = app(EmailSender::class)->checkSmtpConfiguration();
        if (!$smtpCheck['ok']) {
            Log::error('OTP request rejected: SMTP configuration incomplete', [
                'email' => EmailSender::maskEmail($email),
                'email_type' => 'otp',
                'tipe' => $tipe,
                'status' => 'failed',
                'reason' => 'smtp_config_incomplete',
                'missing' => $smtpCheck['missing'],
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'Maaf, terjadi kendala saat mengirim kode verifikasi ke email Anda. Silakan coba kembali beberapa saat lagi.',
                'data' => [
                    'email' => $email,
                    'email_status' => 'failed',
                ],
            ], 503);
        }

        // Rate limit: maksimal 3 permintaan OTP per 15 menit per email (atomic)
        $emailRateKey = 'otp_rate_email:' . $tipe . ':' . sha1($email);
        $emailInitialized = Cache::add($emailRateKey, 1, now()->addMinutes(15));
        if (!$emailInitialized) {
            $emailCount = (int) Cache::increment($emailRateKey);
            if ($emailCount > self::MAX_REQUESTS_PER_WINDOW) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Terlalu banyak permintaan OTP untuk email ini. Silakan coba lagi dalam 15 menit.',
                ], 429);
            }
        }

        // Rate limit: maksimal 3 permintaan OTP per 15 menit per IP (atomic)
        $ip = $request->ip();
        $ipRateKey = 'otp_rate_ip:' . $tipe . ':' . sha1($ip);
        $ipInitialized = Cache::add($ipRateKey, 1, now()->addMinutes(15));
        if (!$ipInitialized) {
            $ipCount = (int) Cache::increment($ipRateKey);
            if ($ipCount > self::MAX_REQUESTS_PER_WINDOW) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Terlalu banyak permintaan OTP dari IP ini. Silakan coba lagi dalam 15 menit.',
                ], 429);
            }
        }

        // Cooldown resend
        $cacheKey = $this->cacheKey($tipe, $email);
        $existing = Cache::get($cacheKey);
        if (is_array($existing) && isset($existing['sent_at'])) {
            $sentAt = (int) $existing['sent_at'];
            $elapsed = now()->timestamp - $sentAt;
            if ($elapsed < self::RESEND_SECONDS) {
                $sisa = self::RESEND_SECONDS - $elapsed;
                return response()->json([
                    'status' => 'error',
                    'message' => "Tunggu {$sisa} detik sebelum meminta kode OTP baru.",
                    'errors' => ['email' => ["Tunggu {$sisa} detik sebelum meminta kode OTP baru."]],
                ], 429);
            }
        }

        // Race condition prevention: atomic mutex lock (5 detik)
        $lockKey = 'otp_lock:' . $tipe . ':' . sha1($email);
        if (!Cache::add($lockKey, 1, now()->addSeconds(5))) {
            return response()->json([
                'status' => 'error',
                'message' => 'Permintaan OTP sedang diproses. Silakan tunggu sebentar.',
            ], 429);
        }

        try {
            $kodeOtp = (string) random_int(100000, 999999);
            $now = now();
            $expiresAt = $now->copy()->addMinutes(self::TTL_MINUTES);
            $expiresAtTimestamp = $expiresAt->timestamp;

            $circuitBreaker = app(EmailCircuitBreaker::class);
            $isCircuitBreakerPaused = $circuitBreaker->isPaused();

            Cache::put($cacheKey, [
                'hash' => Hash::make($kodeOtp),
                'attempts' => 0,
                'sent_at' => $now->timestamp,
                'expires_at' => $expiresAtTimestamp,
                'email' => $email,
                'tipe' => $tipe,
                'status' => $isCircuitBreakerPaused ? 'deferred' : 'queued',
            ], $expiresAt);

            try {
                // Jangan hardcode koneksi 'redis' agar environment testing (QUEUE_CONNECTION=sync)
                // tidak membocorkan job ke Redis lokal. Pada lokal/Docker/production
                // (QUEUE_CONNECTION=redis), Laravel otomatis meresolusi koneksi Redis.
                SendOtpEmailJob::dispatch($email, $nama, $kodeOtp, $tipe, self::TTL_MINUTES, $expiresAtTimestamp)
                    ->onQueue('emails-critical');
            } catch (\Throwable $e) {
                $data = Cache::get($cacheKey);
                if (is_array($data)) {
                    $data['status'] = 'dispatch_failed';
                    Cache::put($cacheKey, $data, $expiresAt);
                }
                Cache::forget($lockKey);
                Log::error('SendOtpEmailJob dispatch failed', [
                    'email' => EmailSender::maskEmail($email),
                    'email_type' => 'otp',
                    'tipe' => $tipe,
                    'status' => 'dispatch_failed',
                    'reason' => 'queue_dispatch_error',
                    'exception_class' => get_class($e),
                ]);
                return response()->json([
                    'status' => 'error',
                    'message' => 'Maaf, terjadi kendala saat mengirim kode verifikasi ke email Anda. Silakan coba kembali beberapa saat lagi.',
                    'data' => [
                        'email' => $email,
                        'email_status' => 'failed',
                    ],
                ], 500);
            }

            Cache::forget($lockKey);

            if ($isCircuitBreakerPaused) {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Maaf, terjadi kendala saat mengirim kode verifikasi ke email Anda. Silakan coba kembali beberapa saat lagi.',
                    'data' => [
                        'email' => $email,
                        'email_status' => 'deferred',
                        'kadaluarsa_menit' => self::TTL_MINUTES,
                        'kirim_ulang_detik' => self::RESEND_SECONDS,
                    ],
                ], 202);
            }

            return response()->json([
                'status' => 'success',
                'message' => "Kode verifikasi telah dikirim ke alamat email Anda.\n\nSilakan periksa kotak masuk atau folder spam. Kode berlaku selama 10 menit.\n\nJangan bagikan kode verifikasi kepada siapa pun.",
                'data' => [
                    'email' => $email,
                    'email_status' => 'queued',
                    'kadaluarsa_menit' => self::TTL_MINUTES,
                    'kirim_ulang_detik' => self::RESEND_SECONDS,
                ],
            ], 200);

        } catch (\Throwable $e) {
            Cache::forget($lockKey);
            Log::error('OTP processing failed', [
                'email' => EmailSender::maskEmail($email),
                'email_type' => 'otp',
                'tipe' => $tipe,
                'status' => 'failed',
                'reason' => 'otp_processing_error',
                'exception_class' => get_class($e),
            ]);
            return response()->json([
                'status' => 'error',
                'message' => 'Maaf, terjadi kendala saat mengirim kode verifikasi ke email Anda. Silakan coba kembali beberapa saat lagi.',
            ], 500);
        }
    }

    public static function verifikasiKode(string $tipe, string $email, string $kodeOtp): array
    {
        $email = strtolower(trim($email));
        $cacheKey = self::buildCacheKey($tipe, $email);
        $data = Cache::get($cacheKey);

        if (!is_array($data) || empty($data['hash'])) {
            return ['ok' => false, 'message' => 'Kode OTP tidak ditemukan atau sudah kedaluwarsa. Silakan minta kode baru.'];
        }

        if (isset($data['expires_at']) && now()->timestamp >= (int) $data['expires_at']) {
            Cache::forget($cacheKey);
            return ['ok' => false, 'message' => 'Kode OTP sudah kedaluwarsa. Silakan minta kode baru.'];
        }

        $attempts = (int) ($data['attempts'] ?? 0);
        if ($attempts >= self::MAX_ATTEMPTS) {
            Cache::forget($cacheKey);
            return ['ok' => false, 'message' => 'Terlalu banyak percobaan OTP. Silakan minta kode baru.'];
        }

        if (!Hash::check($kodeOtp, $data['hash'])) {
            $data['attempts'] = $attempts + 1;
            $expiresAt = isset($data['expires_at'])
                ? \Illuminate\Support\Carbon::createFromTimestamp((int) $data['expires_at'])
                : now()->addMinutes(self::TTL_MINUTES);
            if ($expiresAt->isFuture()) {
                Cache::put($cacheKey, $data, $expiresAt);
            } else {
                Cache::forget($cacheKey);
            }
            return ['ok' => false, 'message' => 'Kode OTP salah.'];
        }

        return ['ok' => true, 'cache_key' => $cacheKey];
    }

    public static function hapusKode(string $tipe, string $email): void
    {
        Cache::forget(self::buildCacheKey($tipe, strtolower(trim($email))));
    }

    private function cacheKey(string $tipe, string $email): string
    {
        return self::buildCacheKey($tipe, $email);
    }

    private static function buildCacheKey(string $tipe, string $email): string
    {
        return 'otp_registrasi:' . $tipe . ':' . sha1(strtolower(trim($email)));
    }
}

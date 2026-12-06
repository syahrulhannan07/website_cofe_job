<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Mail\OtpRegistrasiMail;
use App\Models\Pengguna;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;

class RegistrationOtpController extends Controller
{
    private const TTL_MINUTES = 10;
    private const RESEND_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;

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

        $kodeOtp = (string) random_int(100000, 999999);

        Cache::put($cacheKey, [
            'hash' => Hash::make($kodeOtp),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => $email,
            'tipe' => $tipe,
        ], now()->addMinutes(self::TTL_MINUTES));

        try {
            Mail::to($email)->send(new OtpRegistrasiMail($nama, $kodeOtp, self::TTL_MINUTES));
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);
            report($e);
            return response()->json([
                'status' => 'error',
                'message' => 'Gagal mengirim kode OTP. Pastikan email aktif dan coba lagi.',
            ], 500);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kode OTP telah dikirim ke email Anda.',
            'data' => [
                'email' => $email,
                'kadaluarsa_menit' => self::TTL_MINUTES,
                'kirim_ulang_detik' => self::RESEND_SECONDS,
            ],
        ], 200);
    }

    public static function verifikasiKode(string $tipe, string $email, string $kodeOtp): array
    {
        $email = strtolower(trim($email));
        $cacheKey = self::buildCacheKey($tipe, $email);
        $data = Cache::get($cacheKey);

        if (!is_array($data) || empty($data['hash'])) {
            return ['ok' => false, 'message' => 'Kode OTP tidak ditemukan atau sudah kedaluwarsa. Silakan minta kode baru.'];
        }

        $attempts = (int) ($data['attempts'] ?? 0);
        if ($attempts >= self::MAX_ATTEMPTS) {
            Cache::forget($cacheKey);
            return ['ok' => false, 'message' => 'Terlalu banyak percobaan OTP. Silakan minta kode baru.'];
        }

        if (!Hash::check($kodeOtp, $data['hash'])) {
            $data['attempts'] = $attempts + 1;
            Cache::put($cacheKey, $data, now()->addMinutes(self::TTL_MINUTES));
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

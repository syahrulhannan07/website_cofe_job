<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Auth\LoginRequest;
use App\Services\V1\Auth\AuthService;
use App\Services\V1\Auth\CloudflareTurnstileService;
use App\Traits\ApiResponse;
use App\Models\Pengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use App\Models\ProfilPelamar;

class LoginController extends Controller
{
    use ApiResponse;

    /**
     * Injeksi AuthService melalui konstruktor.
     */
    public function __construct(
        protected AuthService $authService,
        protected CloudflareTurnstileService $turnstileService
    ) {}

    /**
     * Menangani proses login pengguna.
     */
    public function login(LoginRequest $request)
    {
        if ($captchaError = $this->turnstileError($request->turnstile_token)) {
            return $captchaError;
        }

        $hasil = $this->authService->prosesMasuk(
            $request->email,
            $request->kata_sandi
        );

        if (!$hasil['sukses']) {
            return $this->errorResponse($hasil['pesan'], $hasil['kode']);
        }

        return $this->successResponse($hasil['data'], $hasil['pesan']);
    }

    /**
     * Logout pengguna.
     */
    public function logout()
    {
        auth('api')->logout();

        return $this->successResponse(null, 'Berhasil logout.');
    }

    /**
     * Mengambil data profil pengguna yang sedang login.
     */
    public function me()
    {
        return $this->successResponse(auth('api')->user());
    }

    public function googleAuth(Request $request) 
    {
        $request->validate([
            'nama_pengguna' => 'required|string',
            'email'         => 'required|email',
            'fcm_token'     => 'nullable|string',
            'turnstile_token' => 'required|string|max:2048',
        ]);

        if ($captchaError = $this->turnstileError($request->turnstile_token)) {
            return $captchaError;
        }

        try {
            // 1. Cek apakah email pengguna sudah terdaftar di database
            $user = Pengguna::where('email', $request->email)->first();

            if (!$user) {
                // 2. Jika BELUM terdaftar, buat data baru
                $user = Pengguna::create([
                    'nama_pengguna' => $request->nama_pengguna,
                    'email'         => $request->email,
                    'kata_sandi'    => Hash::make(Str::random(16)), // Diisi string acak
                    'peran'         => 'Pelamar', // Otomatis diset sebagai Pelamar
                    'status_akun'   => 'Aktif',
                    'fcm_token'     => $request->fcm_token,
                ]);
                
                ProfilPelamar::create([
                    'id_pengguna' => $user->id_pengguna,
                    'nama_lengkap' => $user->nama_pengguna,
                ]);

                $message = 'Registrasi akun Google berhasil';
            } else {
                // 3. Jika SUDAH terdaftar, cek status
                if ($user->status_akun === 'Diblokir') {
                    return response()->json([
                        'status'  => false,
                        'message' => 'Akun Anda telah ditangguhkan. Silakan hubungi bantuan.'
                    ], 403);
                }

                if ($request->filled('fcm_token')) {
                    $user->update(['fcm_token' => $request->fcm_token]);
                }

                // Pastikan profil ada
                if ($user->peran === 'Pelamar' && !$user->profilPelamar) {
                    ProfilPelamar::create([
                        'id_pengguna' => $user->id_pengguna,
                        'nama_lengkap' => $user->nama_pengguna,
                    ]);
                }

                $message = 'Login dengan Google berhasil';
            }

            // 4. Generate Token Otentikasi
            $token = JWTAuth::fromUser($user);

            return response()->json([
                'status'  => true,
                'message' => $message,
                'token'   => $token,
                'data'    => [
                    'id_pengguna'   => $user->id_pengguna,
                    'nama_pengguna' => $user->nama_pengguna,
                    'email'         => $user->email,
                    'peran'         => $user->peran,
                    'status_akun'   => $user->status_akun
                ]
            ], 200);

        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Terjadi kesalahan pada server saat autentikasi Google.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    private function turnstileError(string $token): ?JsonResponse
    {
        $verified = $this->turnstileService->verify($token);

        if ($verified === null) {
            return $this->errorResponse(
                'Layanan verifikasi Cloudflare sedang tidak tersedia. Silakan coba lagi.',
                503
            );
        }

        if (!$verified) {
            return $this->errorResponse(
                'Verifikasi CAPTCHA gagal. Silakan selesaikan kembali.',
                422,
                ['turnstile_token' => ['Token Cloudflare tidak valid atau sudah kedaluwarsa.']]
            );
        }

        return null;
    }
}

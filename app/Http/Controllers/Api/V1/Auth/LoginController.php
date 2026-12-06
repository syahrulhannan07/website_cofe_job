<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\V1\Auth\LoginRequest;
use App\Services\V1\Auth\AuthService;
use App\Services\V1\Auth\CloudflareTurnstileService;
use App\Services\V1\Auth\FirebaseTokenService;
use App\Traits\ApiResponse;
use App\Traits\VerifiesTurnstile;
use App\Models\Pengguna;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use App\Models\ProfilPelamar;

class LoginController extends Controller
{
    use ApiResponse;
    use VerifiesTurnstile;

    /**
     * Injeksi AuthService melalui konstruktor.
     */
    public function __construct(
        protected AuthService $authService,
        protected CloudflareTurnstileService $turnstileService,
        protected FirebaseTokenService $firebaseTokenService
    ) {}

    /**
     * Menangani proses login pengguna.
     */
    public function login(LoginRequest $request)
    {
        $turnstileToken = trim((string) $request->input('turnstile_token', ''));
        if ($turnstileToken !== '') {
            if ($captchaError = $this->turnstileError($turnstileToken, $this->turnstileService)) {
                return $captchaError;
            }
        } elseif (!$request->boolean('skip_turnstile')) {
            // Web tetap wajib turnstile; klien mobile mengirim skip_turnstile=true
            // karena tidak dapat memuat widget Cloudflare Turnstile.
            return $this->errorResponse(
                'Verifikasi keamanan wajib diselesaikan.',
                422,
                ['turnstile_token' => ['Verifikasi Cloudflare wajib diselesaikan.']]
            );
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
            'turnstile_token' => 'nullable|string|max:2048',
            'id_token'        => 'nullable|string|max:4096',
        ]);

        // Klien web mengirim turnstile_token, klien native (mobile) mengirim
        // Firebase ID token karena tidak dapat memuat widget Turnstile.
        $turnstileToken = trim((string) $request->input('turnstile_token', ''));
        $idToken = trim((string) $request->input('id_token', ''));

        $verifiedEmail = null;
        if ($idToken !== '') {
            $verifiedEmail = $this->firebaseTokenService->emailFromIdToken($idToken);

            if ($verifiedEmail === null) {
                return $this->errorResponse(
                    'Verifikasi akun Google gagal. Silakan masuk kembali.',
                    422,
                    ['id_token' => ['Token Google tidak valid atau sudah kedaluwarsa.']]
                );
            }

            if (strcasecmp($verifiedEmail, (string) $request->email) !== 0) {
                return $this->errorResponse(
                    'Email akun Google tidak cocok dengan data yang dikirim.',
                    422,
                    ['email' => ['Email tidak cocok dengan akun Google.']]
                );
            }
        }

        if ($turnstileToken !== '') {
            if ($captchaError = $this->turnstileError($turnstileToken, $this->turnstileService)) {
                return $captchaError;
            }
        } elseif ($verifiedEmail === null) {
            return $this->errorResponse(
                'Verifikasi keamanan wajib diselesaikan.',
                422,
                ['turnstile_token' => ['The turnstile token field is required.']]
            );
        }

        try {
            // 1. Cek apakah email pengguna sudah terdaftar di database.
            // Email dari Firebase ID token yang terverifikasi selalu diutamakan.
            $email = $verifiedEmail ?? $request->email;
            $user = Pengguna::where('email', $email)->first();

            if (!$user) {
                // 2. Jika BELUM terdaftar, buat data baru
                $user = Pengguna::create([
                    'nama_pengguna' => $request->nama_pengguna,
                    'email'         => $email,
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
}

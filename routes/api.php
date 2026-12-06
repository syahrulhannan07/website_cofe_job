<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\SuperAdminAuthController;
use App\Http\Controllers\Api\V1\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\V1\Auth\ResetPasswordController;
use App\Http\Controllers\Api\V1\Auth\RegistrationOtpController;
use App\Http\Controllers\Api\V1\SuperAdmin\VerifikasiPerusahaanController; // [UPDATE LOGIC]
use App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminKafeController; // [UPDATE LOGIC]
use App\Http\Controllers\Api\V1\SuperAdmin\NibDocumentController;
use App\Http\Controllers\Api\V1\SuperAdmin\NibScreeningController;

use App\Http\Controllers\Api\V1\Pelamar\ProfilController;
use App\Http\Controllers\Api\V1\NotifikasiController;

Route::prefix('v1')->group(function () {
    Route::get('/lokasi/cari', [\App\Http\Controllers\Api\V1\LokasiController::class, 'cari'])
        ->middleware('throttle:geocoding');
    Route::prefix('auth')->group(function () {
        Route::post('/daftar-pelamar', [RegisterController::class, 'daftarPelamar']);
        Route::post('/daftar-perusahaan', [RegisterController::class, 'daftarPerusahaan']);
        Route::post('/register/perusahaan', [RegisterController::class, 'registrasiPerusahaan']);
        Route::post('/kirim-otp-registrasi', [RegistrationOtpController::class, 'kirim'])->middleware('throttle:10,1');
        Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:login');
        Route::post('/portal-pusat/login', [SuperAdminAuthController::class, 'login'])->middleware('throttle:login'); // [UPDATE LOGIC]
        Route::post('/google-auth', [LoginController::class, 'googleAuth']);
        
        // Forgot Password (Laravel Native)
        Route::post('/forgot-password', [ForgotPasswordController::class, 'sendResetLinkEmail']);
        Route::post('/reset-password', [ResetPasswordController::class, 'reset']);

        Route::middleware('auth:api')->group(function () {
            Route::post('/logout', [LoginController::class, 'logout']);
            Route::get('/me', [LoginController::class, 'me']);
            Route::get('/notifikasi', [NotifikasiController::class, 'index']);
            Route::post('/notifikasi/update-fcm-token', [NotifikasiController::class, 'updateFcmToken']);
        });
    });

    Broadcast::routes(['middleware' => ['auth:api']]);

    // Jenis Dokumen
    Route::get('/jenis-dokumen', [\App\Http\Controllers\Api\V1\JenisDokumenController::class, 'index']);
    Route::post('/jenis-dokumen', [\App\Http\Controllers\Api\V1\JenisDokumenController::class, 'store'])->middleware(['auth:api', 'role:Admin_Perusahaan']);

    // Notifikasi (Protected - Semua Peran)
    Route::middleware(['auth:api'])->prefix('notifikasi')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\NotifikasiController::class, 'index']);
        Route::put('/baca-semua', [\App\Http\Controllers\Api\V1\NotifikasiController::class, 'bacaSemua']);
        Route::put('/{id}/baca', [\App\Http\Controllers\Api\V1\NotifikasiController::class, 'baca']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\V1\NotifikasiController::class, 'destroy']);
    });

    // Fallback login route for authentication failures
    Route::get('/login', function () {
        return response()->json([
            'status' => 'error',
            'message' => 'Unauthenticated. Silakan login terlebih dahulu atau gunakan header Accept: application/json.'
        ], 401);
    })->name('login');

    // Profil Pelamar
    Route::middleware(['auth:api', 'role:Pelamar'])->prefix('pelamar/profil')->group(function () {
        Route::get('/', [ProfilController::class, 'index']);
        Route::post('/update', [ProfilController::class, 'update']);
        Route::post('/update-password', [ProfilController::class, 'updatePassword']);
        
        // Skill
        Route::post('/skill', [ProfilController::class, 'storeSkill']);
        Route::delete('/skill/{id}', [ProfilController::class, 'deleteSkill']);

        // Pendidikan
        Route::post('/pendidikan', [ProfilController::class, 'storePendidikan']);
        Route::put('/pendidikan/{id}', [ProfilController::class, 'updatePendidikan']);
        Route::delete('/pendidikan/{id}', [ProfilController::class, 'deletePendidikan']);

        // Pengalaman Kerja
        Route::post('/pengalaman', [ProfilController::class, 'storePengalaman']);
        Route::put('/pengalaman/{id}', [ProfilController::class, 'updatePengalaman']);
        Route::delete('/pengalaman/{id}', [ProfilController::class, 'deletePengalaman']);
    });

    // Beranda
    Route::get('/beranda', [\App\Http\Controllers\Api\V1\Pelamar\BerandaController::class, 'index']);

    // Lowongan (Public/Optional Auth)
    Route::prefix('lowongan')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\Pelamar\LowonganController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\Pelamar\LowonganController::class, 'show']);
    });

    // Perusahaan (Public)
    Route::prefix('perusahaan')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\Pelamar\PerusahaanController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\Pelamar\PerusahaanController::class, 'show']);
    });

    // Lamaran (Protected)
    Route::middleware(['auth:api', 'role:Pelamar'])->prefix('lamaran')->group(function () {
        Route::post('/mulai', [\App\Http\Controllers\Api\V1\Pelamar\LamaranController::class, 'mulai']);
        Route::post('/{id}/dokumen', [\App\Http\Controllers\Api\V1\Pelamar\LamaranController::class, 'uploadDokumen']);
        Route::post('/{id}/jawaban', [\App\Http\Controllers\Api\V1\Pelamar\LamaranController::class, 'simpanJawaban']);
        Route::post('/{id}/verifikasi-wajah', [\App\Http\Controllers\Api\V1\Pelamar\LamaranController::class, 'verifikasiWajah'])->middleware('throttle:face-verification');
        Route::post('/{id}/kirim', [\App\Http\Controllers\Api\V1\Pelamar\LamaranController::class, 'kirim']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Pelamar\LamaranController::class, 'batalkan']);
    });

    // Chatbot AI (Protected)
    Route::middleware(['auth:api', 'role:Pelamar'])->group(function () {
        Route::post('/chatbot/ask', [\App\Http\Controllers\Api\V1\Pelamar\ChatBotController::class, 'ask']);
    });

    // Tracking Lamaran & Wawancara (Protected)
    Route::middleware(['auth:api', 'role:Pelamar'])->prefix('pelamar/lamaran')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\V1\Pelamar\StatusLamaranController::class, 'index']);
        Route::get('/{id}', [\App\Http\Controllers\Api\V1\Pelamar\StatusLamaranController::class, 'show']);
        Route::get('/{id}/wawancara', [\App\Http\Controllers\Api\V1\Pelamar\StatusLamaranController::class, 'detailWawancara']);
        Route::post('/{id}/konfirmasi-wawancara', [\App\Http\Controllers\Api\V1\Pelamar\StatusLamaranController::class, 'konfirmasiWawancara'])->middleware('throttle:face-verification');
    });

    Route::middleware(['auth:api', 'role:Admin_Perusahaan'])->prefix('admin')->group(function () {
        // Dashboard
        Route::get('/dashboard', [\App\Http\Controllers\Api\V1\Admin\DashboardController::class, 'index']);

        // Profil Perusahaan
        Route::prefix('profil-perusahaan')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Admin\ProfilPerusahaanController::class, 'index']);
            Route::post('/', [\App\Http\Controllers\Api\V1\Admin\ProfilPerusahaanController::class, 'update']);
            Route::post('/ajukan-ulang', [\App\Http\Controllers\Api\V1\Admin\ProfilPerusahaanController::class, 'ajukanUlang']);
            Route::post('/update-password', [\App\Http\Controllers\Api\V1\Admin\ProfilPerusahaanController::class, 'updatePassword']);
        });

        // Manajemen Lowongan
        Route::prefix('lowongan')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'index']);
            Route::post('/', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'store']);
            Route::get('/{id}', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'show']);
            Route::put('/{id}', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'update']);
            Route::delete('/{id}', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'destroy']);
            Route::post('/{id}/publish', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'publish']);
            Route::post('/{id}/tutup', [\App\Http\Controllers\Api\V1\Admin\LowonganController::class, 'tutup']);

            // Seleksi Lamaran: daftar kandidat per lowongan
            Route::get('/{id_lowongan}/pelamar', [\App\Http\Controllers\Api\V1\Admin\SeleksiLamaranController::class, 'daftarPelamar']);
        });

        // Seleksi Lamaran: detail & update status kandidat
        Route::prefix('lamaran')->group(function () {
            Route::get('/{id_lamaran}', [\App\Http\Controllers\Api\V1\Admin\SeleksiLamaranController::class, 'detailLamaran']);
            Route::put('/{id_lamaran}/status', [\App\Http\Controllers\Api\V1\Admin\SeleksiLamaranController::class, 'updateStatus']);
            Route::get('/status/wawancara', [\App\Http\Controllers\Api\V1\Admin\SeleksiLamaranController::class, 'kandidatWawancara']);

            // Wawancara Scheduling: buat jadwal untuk kandidat
            Route::post('/{id_lamaran}/wawancara', [\App\Http\Controllers\Api\V1\Admin\WawancaraController::class, 'store']);
        });

        // Manajemen Wawancara
        Route::prefix('wawancara')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\Admin\WawancaraController::class, 'index']);
            Route::put('/{id_wawancara}', [\App\Http\Controllers\Api\V1\Admin\WawancaraController::class, 'update']);
            Route::delete('/{id_wawancara}', [\App\Http\Controllers\Api\V1\Admin\WawancaraController::class, 'destroy']);
            Route::post('/{id_wawancara}/selesai', [\App\Http\Controllers\Api\V1\Admin\WawancaraController::class, 'selesai']);
        });
    });

    Route::middleware(['auth:api', 'role:Super_Admin'])->prefix('super-admin')->group(function () {
        Route::prefix('verifikasi')->group(function () {
            Route::get('/statistik', [VerifikasiPerusahaanController::class, 'statistik']); // Statistik kartu metrik
            Route::get('/', [VerifikasiPerusahaanController::class, 'index']);
            Route::get('/{id}', [VerifikasiPerusahaanController::class, 'detail']);
            Route::put('/{id}/setuju', [VerifikasiPerusahaanController::class, 'approve']);
            Route::put('/{id}/tolak', [VerifikasiPerusahaanController::class, 'reject']);
        });
        Route::get('/akun-kafe', [SuperAdminKafeController::class, 'index']);
        Route::get('/akun-kafe/{id}', [SuperAdminKafeController::class, 'show']);
        Route::get('/akun-kafe/{id}/dokumen', [SuperAdminKafeController::class, 'dokumen']);         // Dokumen legacy (auth required)
        Route::get('/nib/{id_nib}/dokumen', [NibDocumentController::class, 'show']);      // Akses dokumen NIB (private storage)
        Route::post('/nib/{id_nib}/screening', [NibScreeningController::class, 'start']); // Mulai screening NIB
        Route::get('/nib/{id_nib}/screening', [NibScreeningController::class, 'show']);   // Ambil hasil screening
        Route::post('/nib/{id_nib}/screening/ulang', [NibScreeningController::class, 'resend']); // Screening ulang NIB
        Route::put('/akun-kafe/{id}/suspend', [SuperAdminKafeController::class, 'suspend']);
        Route::get('/lowongan/{id}', [SuperAdminKafeController::class, 'showLowongan']); // Detail satu lowongan
        Route::put('/lowongan/{id}/status', [SuperAdminKafeController::class, 'updateLowonganStatus']); // Update status lowongan

    });

    Route::middleware(['auth:api', 'role:Super_Admin'])->prefix('superadmin')->group(function () {
        // Verifikasi Perusahaan
        Route::prefix('verifikasi')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'daftarVerifikasi']);
            Route::get('/{id}', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'detailVerifikasi']);
            Route::post('/{id}/setujui', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'setujuiVerifikasi']);
            Route::post('/{id}/tolak', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'tolakVerifikasi']);
        });

        // Kelola Akun Admin
        Route::prefix('admin')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'daftarAdmin']);
            Route::get('/{id}', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'detailAdmin']);
            Route::post('/{id}/nonaktifkan', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'nonaktifkanAdmin']);
            Route::post('/{id}/aktifkan', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'aktifkanAdmin']);
        });

        // Dashboard
        Route::get('/dashboard', [\App\Http\Controllers\Api\V1\SuperAdmin\SuperAdminController::class, 'dashboard']);
    });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

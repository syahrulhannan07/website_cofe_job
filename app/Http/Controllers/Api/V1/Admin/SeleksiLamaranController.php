<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\Admin\LamaranResource;
use App\Repositories\V1\Admin\LamaranRepository;
use App\Repositories\V1\Admin\LowonganRepository;
use App\Services\V1\Admin\LamaranService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class SeleksiLamaranController extends Controller
{
    use ApiResponse;

    protected $service;
    protected $repository;
    protected $lowonganRepository;

    public function __construct(
        LamaranService $service,
        LamaranRepository $repository,
        LowonganRepository $lowonganRepository
    ) {
        $this->service = $service;
        $this->repository = $repository;
        $this->lowonganRepository = $lowonganRepository;
    }

    /**
     * Daftar semua kandidat per lowongan.
     */
    public function daftarPelamar(Request $request, $id_lowongan)
    {
        $profil = auth('api')->user()->profilPerusahaan;
        if (!$profil) return $this->errorResponse('Profil perusahaan tidak ditemukan', 404);

        $lowongan = $this->lowonganRepository->findByIdAndPerusahaan((int) $id_lowongan, $profil->id_perusahaan);
        if (!$lowongan) return $this->errorResponse('Lowongan tidak ditemukan', 404);

        $lamaran = $this->repository->getByLowongan($lowongan->id_lowongan, $request->all());

        // Statistics for this specific vacancy
        $statistik = \App\Models\Lamaran::where('id_lowongan', $lowongan->id_lowongan)
            ->selectRaw('status, COUNT(*) as jumlah')
            ->groupBy('status')
            ->pluck('jumlah', 'status');

        return LamaranResource::collection($lamaran)->additional([
            'meta' => [
                'statistik' => [
                    'total' => $statistik->sum(),
                    'diproses' => $statistik['Diproses'] ?? 0,
                    'diterima' => $statistik['Diterima'] ?? 0,
                    'ditolak' => $statistik['Ditolak'] ?? 0,
                    'wawancara' => $statistik['Wawancara'] ?? 0,
                ]
            ]
        ]);
    }

    /**
     * Detail lengkap satu kandidat.
     */
    public function detailLamaran($id_lamaran)
    {
        $profil = auth('api')->user()->profilPerusahaan;
        if (!$profil) return $this->errorResponse('Profil perusahaan tidak ditemukan', 404);

        $lamaran = $this->repository->findByIdAndPerusahaan($id_lamaran, $profil->id_perusahaan, [
            'profil.pendidikan',
            'profil.skills',
            'profil.pengalamanKerja',
            'lamaranDokumen.jenisDokumen',
            'jawabanPertanyaan.pertanyaan',
            'lowongan',
            'lowongan.dokumenDibutuhkan.jenisDokumen'
        ]);

        if (!$lamaran) return $this->errorResponse('Lamaran tidak ditemukan', 404);

        if ($lamaran->status === 'Diproses') {
            $exists = \App\Models\LogStatusLamaran::where('id_lamaran', $lamaran->id_lamaran)
                ->where('status_baru', 'Dalam Review')
                ->exists();
            if (!$exists) {
                \App\Models\LogStatusLamaran::create([
                    'id_lamaran' => $lamaran->id_lamaran,
                    'status_lama' => 'Diproses',
                    'status_baru' => 'Dalam Review',
                    'keterangan' => 'Dalam review.',
                    'dibuat_pada' => now(),
                ]);

                event(new \App\Events\LamaranReviewed($lamaran->load(['lowongan.perusahaan', 'profil.pengguna'])));
            }
        }

        return $this->successResponse(new LamaranResource($lamaran));
    }

    /**
     * Update status lamaran.
     */
    public function updateStatus(Request $request, $id_lamaran)
    {
        $profil = auth('api')->user()->profilPerusahaan;
        if (!$profil) return $this->errorResponse('Profil perusahaan tidak ditemukan', 404);

        $validator = Validator::make($request->all(), [
            'status' => 'required|in:Diproses,Wawancara,Diterima,Ditolak',
        ]);

        if ($validator->fails()) return $this->errorResponse('Validasi gagal', 422, $validator->errors());

        $lamaran = $this->repository->findByIdAndPerusahaan($id_lamaran, $profil->id_perusahaan, ['lowongan', 'profil', 'profil.pengguna']);
        if (!$lamaran) return $this->errorResponse('Lamaran tidak ditemukan', 404);

        try {
            $this->service->updateStatus($lamaran, $request->status, $profil->nama_perusahaan);

            // [UPDATE LOGIC] - Refresh lamaran dari DB dan kembalikan data terbaru agar frontend dapat update state reaktif
            $lamaran->refresh();

            return $this->successResponse([
                'id_lamaran' => $lamaran->id_lamaran,
                'status'     => $lamaran->status,  // [UPDATE LOGIC]
            ], 'Status lamaran berhasil diperbarui');
        } catch (\Exception $e) {
            return $this->errorResponse('Terjadi kesalahan saat memperbarui status', 500, $e->getMessage());
        }
    }

    /**
     * Daftar kandidat yang berstatus Wawancara (untuk scheduling).
     */
    public function kandidatWawancara()
    {
        $profil = auth('api')->user()->profilPerusahaan;
        if (!$profil) return $this->errorResponse('Profil perusahaan tidak ditemukan', 404);

        $lamaran = $this->repository->getKandidatSiapWawancara($profil->id_perusahaan);

        return LamaranResource::collection($lamaran);
    }
}


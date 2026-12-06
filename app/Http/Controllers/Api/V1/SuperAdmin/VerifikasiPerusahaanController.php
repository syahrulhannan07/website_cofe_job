<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\ProfilPerusahaan;
use App\Events\CompanyVerificationStatusChanged;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

// [UPDATE LOGIC] - Controller baru untuk menangani verifikasi profil perusahaan
class VerifikasiPerusahaanController extends Controller
{
    /**
     * Tampilkan daftar perusahaan yang berstatus 'Pending'.
     */
    /**
     * Kembalikan 4 angka statistik untuk kartu metrik di halaman verifikasi.
     */
    public function statistik()
    {
        return response()->json([
            'status' => 'success',
            'data' => [
                'total_perusahaan' => ProfilPerusahaan::count(),
                'pending'          => ProfilPerusahaan::where('status_verifikasi', 'Pending')->count(),
                'ditolak'          => ProfilPerusahaan::where('status_verifikasi', 'Ditolak')->count(),
                'diterima'         => ProfilPerusahaan::where('status_verifikasi', 'Diterima')->count(),
            ]
        ], 200);
    }

    public function index()
    {
        // Ambil semua kafe Pending, urut dari yang terlama (FIFO/ASC) agar antrian verifikasi terasa adil
        $pendingPerusahaan = ProfilPerusahaan::with(['pengguna', 'nib'])
            ->where('status_verifikasi', 'Pending')
            ->orderBy('created_at', 'asc')
            ->get();

        // Pemetaan data agar formatnya sesuai kebutuhan tabel frontend
        $data = $pendingPerusahaan->map(function ($p) {
            return [
                'id'               => $p->id_perusahaan,
                'id_perusahaan'    => $p->id_perusahaan,
                'nama_perusahaan'  => $p->nama_perusahaan,
                'nama_pengguna'    => $p->pengguna?->nama_pengguna,
                'email'            => $p->pengguna?->email,
                'alamat_perusahaan'=> $p->alamat_perusahaan,
                'kecamatan'        => $p->kecamatan,
                'deskripsi'        => $p->deskripsi,
                'dokumen_izin'     => $p->dokumen_izin,
                'created_at'       => $p->created_at?->toIso8601String(),
                'status_verifikasi'=> $p->status_verifikasi,
                'nib' => $p->nib ? [
                    'id_nib'        => $p->nib->id_nib,
                    'nomor_nib'     => $p->nib->nomor_nib,
                    'dokumen_nib'   => $p->nib->dokumen_nib,
                    'status_screening' => $p->nib->status_screening?->value,
                    'diperiksa_pada'  => $p->nib->diperiksa_pada?->toIso8601String(),
                ] : null,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data'   => $data
        ], 200);
    }

    /**
     * Detail satu perusahaan untuk verifikasi.
     */
    public function detail($id)
    {
        $perusahaan = ProfilPerusahaan::with(['pengguna', 'nib'])->find($id);

        if (!$perusahaan) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil perusahaan tidak ditemukan'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data'   => [
                'id_perusahaan'         => $perusahaan->id_perusahaan,
                'nama_perusahaan'       => $perusahaan->nama_perusahaan,
                'email_admin'           => $perusahaan->pengguna?->email,
                'alamat'                => $perusahaan->alamat_perusahaan,
                'dibuat_pada'           => $perusahaan->created_at?->toDateTimeString(),
                'dokumen_legalitas_url' => $perusahaan->dokumen_legalitas ? asset('storage/' . $perusahaan->dokumen_legalitas) : null,
                'dokumen_izin_url'      => $perusahaan->dokumen_izin ? asset('storage/' . $perusahaan->dokumen_izin) : null,
                'logo_url'              => $perusahaan->logo_perusahaan ? asset('storage/' . $perusahaan->logo_perusahaan) : null,
                'foto_outlet_url'       => $perusahaan->foto_outlet ? asset('storage/' . $perusahaan->foto_outlet) : null,
                'status_verifikasi'     => $perusahaan->status_verifikasi,
                'alasan_penolakan'      => $perusahaan->alasan_penolakan,
                'nib'                   => $perusahaan->nib ? [
                    'id_nib'               => $perusahaan->nib->id_nib,
                    'nomor_nib'            => $perusahaan->nib->nomor_nib,
                    'dokumen_nib'          => $perusahaan->nib->dokumen_nib,
                    'status_screening'     => $perusahaan->nib->status_screening?->value,
                    'diperiksa_pada'       => $perusahaan->nib->diperiksa_pada?->toIso8601String(),
                ] : null,
            ]
        ], 200);
    }

    /**
     * Setujui pendaftaran akun kafe.
     */
    public function approve($id)
    {
        // [UPDATE LOGIC] - Mengambil profil kafe beserta penggunanya
        $perusahaan = ProfilPerusahaan::with('pengguna')->find($id);

        if (!$perusahaan) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil perusahaan tidak ditemukan'
            ], 404);
        }

        // Ubah status_verifikasi menjadi 'Diterima'
        $perusahaan->status_verifikasi = 'Diterima';
        $perusahaan->alasan_penolakan = null;
        $perusahaan->save();

        // Ubah status_akun pengguna terkait menjadi 'Aktif'
        if ($perusahaan->pengguna) {
            $perusahaan->pengguna->status_akun = 'Aktif';
            $perusahaan->pengguna->save();
        }

        // Dispatch CompanyVerificationStatusChanged event
        event(new CompanyVerificationStatusChanged($perusahaan, 'Diterima'));

        return response()->json([
            'status' => 'success',
            'message' => 'Pendaftaran perusahaan berhasil disetujui'
        ], 200);
    }

    /**
     * Tolak pendaftaran akun kafe.
     */
    public function reject(Request $request, $id)
    {
        // [UPDATE LOGIC] - Validasi alasan penolakan
        $validator = Validator::make($request->all(), [
            'alasan' => 'required|string|min:5'
        ], [
            'alasan.required' => 'Alasan penolakan wajib diisi',
            'alasan.min' => 'Alasan penolakan minimal berisi 5 karakter'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validasi gagal',
                'errors' => $validator->errors()
            ], 422);
        }

        $perusahaan = ProfilPerusahaan::with('pengguna')->find($id);

        if (!$perusahaan) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil perusahaan tidak ditemukan'
            ], 404);
        }

        // Ubah status_verifikasi menjadi 'Ditolak' dan simpan alasan penolakan
        $perusahaan->status_verifikasi = 'Ditolak';
        $perusahaan->alasan_penolakan = $request->alasan;
        $perusahaan->save();

        // Dispatch CompanyVerificationStatusChanged event
        event(new CompanyVerificationStatusChanged($perusahaan, 'Ditolak', $request->alasan));

        return response()->json([
            'status' => 'success',
            'message' => 'Pendaftaran perusahaan telah ditolak'
        ], 200);
    }
}

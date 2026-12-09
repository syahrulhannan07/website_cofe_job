<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\StatusScreening;
use App\Http\Controllers\Controller;
use App\Models\Nib;
use App\Rules\NotCoordinatePair;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;

class ProfilPerusahaanController extends Controller
{
    public function index()
    {
        $admin = auth('api')->user();
        $profil = $admin->profilPerusahaan;

        if (!$profil) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil perusahaan tidak ditemukan'
            ], 404);
        }

        // Keep response-only user fields off the persisted company model.
        $data = $profil->toArray();
        $data['nama_pengguna'] = $admin->nama_pengguna;
        $data['email'] = $admin->email;

        return response()->json([
            'status' => 'success',
            'data' => $data
        ]);
    }

    public function update(Request $request)
    {
        $admin = auth('api')->user();
        $profil = $admin->profilPerusahaan;

        if (!$profil) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil perusahaan tidak ditemukan'
            ], 404);
        }

        $hasCoordinates = $request->hasAny(['latitude', 'longitude']);

        // Validasi
        $validator = Validator::make($request->all(), [
            'nama_perusahaan' => 'nullable|string|max:255',
            'nama_pengguna' => 'nullable|string|max:255',
            'email' => 'nullable|email|unique:pengguna,email,' . $admin->id_pengguna . ',id_pengguna',
            'alamat_perusahaan' => ['nullable', 'string', new NotCoordinatePair()],
            'latitude' => [$hasCoordinates ? 'required' : 'sometimes', 'numeric', 'between:-90,90'],
            'longitude' => [$hasCoordinates ? 'required' : 'sometimes', 'numeric', 'between:-180,180'],
            'kecamatan' => 'nullable|string|max:255',
            'deskripsi' => 'nullable|string',
            'tanggal_berdiri' => 'nullable|date',
            'logo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:10240',
            'dokumen_izin' => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ], [
            'logo.max' => 'Gagal mengunggah: Ukuran gambar terlalu besar',
            'logo.mimes' => 'Format file logo tidak valid',
            'logo.image' => 'Format file logo tidak valid',
            'dokumen_izin.max' => 'Gagal mengunggah: Ukuran dokumen terlalu besar',
            'dokumen_izin.mimes' => 'Format file dokumen tidak valid',
            'dokumen_izin.file' => 'Format file dokumen tidak valid',
        ]);

        if ($validator->fails()) {
            // [UPDATE LOGIC]
            $message = $validator->errors()->first();
            if ($validator->errors()->has('logo')) {
                $message = $validator->errors()->first('logo');
            } elseif ($validator->errors()->has('dokumen_izin')) {
                $message = $validator->errors()->first('dokumen_izin');
            }
            return response()->json([
                'status' => 'error',
                'message' => $message,
                'errors' => $validator->errors()
            ], 422);
        }

        // Update User Data
        if ($request->has('nama_pengguna')) {
            $admin->nama_pengguna = $request->nama_pengguna;
        }
        if ($request->has('email')) {
            $admin->email = $request->email;
        }
        $admin->save();

        // Update Profil Data
        if ($request->has('nama_perusahaan')) {
            $profil->nama_perusahaan = $request->nama_perusahaan;
        }
        if ($request->has('alamat_perusahaan')) {
            $profil->alamat_perusahaan = $request->alamat_perusahaan;
        }
        if ($hasCoordinates) {
            $profil->latitude = $request->latitude;
            $profil->longitude = $request->longitude;
        }
        if ($request->has('kecamatan')) {
            $profil->kecamatan = $request->kecamatan;
        }
        if ($request->has('deskripsi')) {
            $profil->deskripsi = $request->deskripsi;
        }
        if ($request->has('tanggal_berdiri')) {
            $profil->tanggal_berdiri = $request->tanggal_berdiri;
        }

        // Handle logo upload
        if ($request->hasFile('logo')) {
            if ($profil->logo_perusahaan) {
                Storage::disk('public')->delete($profil->logo_perusahaan);
            }

            $file = $request->file('logo');
            $fileName = time() . '_logo_' . $file->getClientOriginalName();
            $path = $file->storeAs('logo_kafe', $fileName, 'public');
            $profil->logo_perusahaan = $path;
        }

        // Handle Dokumen Izin upload.
        // NIB yang diperiksa Super Admin memakai disk private, jadi berkas baru
        // harus ditulis ke kedua disk dan referensi Nib ikut diperbarui.
        if ($request->hasFile('dokumen_izin')) {
            $file = $request->file('dokumen_izin');
            $fileName = time() . '_izin_' . $file->getClientOriginalName();

            $oldPublicPath = $profil->dokumen_izin;
            $nib = $profil->nib ?: new Nib(['id_perusahaan' => $profil->id_perusahaan]);
            $oldLocalPath = $nib->dokumen_nib;

            $newPublicPath = $file->storeAs('legalitas', $fileName, 'public');
            try {
                $newLocalPath = $file->storeAs('legalitas', $fileName, 'local');
            } catch (\Throwable $e) {
                Storage::disk('public')->delete($newPublicPath);
                throw $e;
            }

            $profil->dokumen_izin = $newPublicPath;

            $nib->dokumen_nib = $newLocalPath;
            $nib->data_qr = null;
            $nib->hasil_screening = null;
            $nib->status_screening = StatusScreening::Belum_Diperiksa;
            $nib->status_proses_screening = 'Belum_Dimulai';
            $nib->diperiksa_pada = null;
            $nib->save();

            if ($oldPublicPath && $oldPublicPath !== $newPublicPath) {
                Storage::disk('public')->delete($oldPublicPath);
            }
            if ($oldLocalPath && $oldLocalPath !== $newLocalPath) {
                Storage::disk('local')->delete($oldLocalPath);
            }
        }

        $profil->save();

        // Keep response-only user fields off the persisted company model.
        $data = $profil->toArray();
        $data['nama_pengguna'] = $admin->nama_pengguna;
        $data['email'] = $admin->email;

        return response()->json([
            'status' => 'success',
            'message' => 'Profil berhasil diperbarui',
            'data' => $data
        ]);
    }

    /**
     * Ajukan ulang verifikasi perusahaan setelah ditolak oleh Super Admin.
     */
    public function ajukanUlang()
    {
        $admin = auth('api')->user();
        $profil = $admin->profilPerusahaan;

        if (!$profil) {
            return response()->json([
                'status' => 'error',
                'message' => 'Profil perusahaan tidak ditemukan',
            ], 404);
        }

        if ($profil->status_verifikasi !== 'Ditolak') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pengajuan ulang verifikasi hanya dapat dilakukan jika status verifikasi ditolak.',
            ], 422);
        }

        $profil->status_verifikasi = 'Pending';
        $profil->alasan_penolakan = null;
        $profil->save();

        // Keep response-only user fields off the persisted company model.
        $data = $profil->toArray();
        $data['nama_pengguna'] = $admin->nama_pengguna;
        $data['email'] = $admin->email;

        return response()->json([
            'status' => 'success',
            'message' => 'Pengajuan verifikasi ulang berhasil dikirim',
            'data' => $data,
        ]);
    }

    /**
     * Ganti password perusahaan menggunakan password lama.
     */
    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = auth('api')->user();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Sesi berakhir atau user tidak dikenali.'
            ], 401);
        }

        // Cek password lama
        if (!Hash::check(trim($request->current_password), $user->kata_sandi)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Password saat ini salah.'
            ], 422);
        }

        // Update password baru
        $user->update([
            'kata_sandi' => Hash::make(trim($request->password))
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Password berhasil diubah.'
        ], 200);
    }
}

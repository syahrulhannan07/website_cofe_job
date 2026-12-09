<?php

namespace Tests\Feature;

use App\Enums\StatusScreening;
use App\Models\Nib;
use App\Models\Pengguna;
use App\Models\ProfilPerusahaan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class NibUpdateAfterProfileSaveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
    }

    public function test_simpan_profil_menyelaraskan_dokumen_nib_dan_dapat_dimuat_super_admin(): void
    {
        $admin = Pengguna::create([
            'nama_pengguna' => 'Owner Kafe',
            'email' => 'owner-nib@test.local',
            'kata_sandi' => Hash::make('rahasia123'),
            'peran' => 'Admin_Perusahaan',
            'status_akun' => 'Aktif',
        ]);

        $superAdmin = Pengguna::create([
            'nama_pengguna' => 'Super Admin',
            'email' => 'super-nib@test.local',
            'kata_sandi' => Hash::make('rahasia123'),
            'peran' => 'Super_Admin',
            'status_akun' => 'Aktif',
        ]);

        $profil = ProfilPerusahaan::create([
            'id_pengguna' => $admin->id_pengguna,
            'nama_perusahaan' => 'Kafe NIB',
            'alamat_perusahaan' => 'Jl. Uji No. 1',
            'status_verifikasi' => 'Ditolak',
            'alasan_penolakan' => 'Dokumen NIB buram.',
        ]);

        $oldPublic = 'legalitas/lama_publik.pdf';
        $oldLocal = 'legalitas/lama_private.pdf';
        Storage::disk('public')->put($oldPublic, 'dokumen lama publik');
        Storage::disk('local')->put($oldLocal, 'dokumen lama privat');
        $profil->update(['dokumen_izin' => $oldPublic]);

        $nib = Nib::create([
            'id_perusahaan' => $profil->id_perusahaan,
            'nomor_nib' => '8120001234567',
            'dokumen_nib' => $oldLocal,
            'hasil_screening' => 'KBLI lama',
            'status_screening' => StatusScreening::Ditolak,
            'status_proses_screening' => 'Selesai',
        ]);

        $response = $this->actingAs($admin, 'api')->post('/api/v1/admin/profil-perusahaan', [
            'dokumen_izin' => UploadedFile::fake()->create('nib-baru.pdf', 50, 'application/pdf'),
        ]);

        $response->assertStatus(200)->assertJsonPath('status', 'success');

        $profil->refresh();
        $nib->refresh();

        $this->assertNotSame($oldPublic, $profil->dokumen_izin);
        $this->assertNotSame($oldLocal, $nib->dokumen_nib);
        $this->assertTrue(Storage::disk('public')->exists($profil->dokumen_izin));
        $this->assertTrue(Storage::disk('local')->exists($nib->dokumen_nib));
        $this->assertFalse(Storage::disk('public')->exists($oldPublic));
        $this->assertFalse(Storage::disk('local')->exists($oldLocal));
        $this->assertNull($nib->hasil_screening);
        $this->assertSame(StatusScreening::Belum_Diperiksa, $nib->status_screening);
        $this->assertSame('Belum_Dimulai', $nib->status_proses_screening);

        $this->app['auth']->forgetGuards();

        $token = JWTAuth::fromUser($superAdmin);
        $detail = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson("/api/v1/superadmin/verifikasi/{$profil->id_perusahaan}");
        $detail->assertStatus(200)
            ->assertJsonPath('data.nib.dokumen_nib', $nib->dokumen_nib);

        $dokumen = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->get("/api/v1/super-admin/nib/{$nib->id_nib}/dokumen");
        $dokumen->assertStatus(200)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(
            Storage::disk('local')->get($nib->dokumen_nib),
            $dokumen->getContent()
        );

        $ajukanUlang = $this->actingAs($admin, 'api')
            ->postJson('/api/v1/admin/profil-perusahaan/ajukan-ulang');
        $ajukanUlang->assertStatus(200)
            ->assertJsonPath('data.status_verifikasi', 'Pending');
    }
}

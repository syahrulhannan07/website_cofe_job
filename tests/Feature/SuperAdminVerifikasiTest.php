<?php

namespace Tests\Feature;

use App\Models\Pengguna;
use App\Models\ProfilPerusahaan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Tests\TestCase;

class SuperAdminVerifikasiTest extends TestCase
{
    use RefreshDatabase;

    private Pengguna $superAdmin;

    private Pengguna $adminPerusahaan;

    private ProfilPerusahaan $profilPerusahaan;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['services.cloudflare.turnstile.secret_key' => 'turnstile-test-secret']);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
        ]);

        $this->superAdmin = Pengguna::create([
            'nama_pengguna' => 'Super Admin',
            'email' => 'superadmin-verifikasi@test.local',
            'kata_sandi' => Hash::make('rahasia123'),
            'peran' => 'Super_Admin',
            'status_akun' => 'Aktif',
        ]);

        $this->adminPerusahaan = Pengguna::create([
            'nama_pengguna' => 'Owner Kafe Uji',
            'email' => 'owner-verifikasi@test.local',
            'kata_sandi' => Hash::make('rahasia123'),
            'peran' => 'Admin_Perusahaan',
            'status_akun' => 'Nonaktif',
        ]);

        $this->profilPerusahaan = ProfilPerusahaan::create([
            'id_pengguna' => $this->adminPerusahaan->id_pengguna,
            'nama_perusahaan' => 'Kafe Uji Verifikasi',
            'alamat_perusahaan' => 'Jl. Uji No. 1',
            'status_verifikasi' => 'Pending',
        ]);
    }

    private function loginSuperAdmin(): string
    {
        $response = $this->postJson('/api/v1/auth/portal-pusat/login', [
            'username_email' => $this->superAdmin->email,
            'kata_sandi' => 'rahasia123',
            'turnstile_token' => 'turnstile-test-token',
        ]);

        $response->assertStatus(200);

        return $response->json('data.token');
    }

    public function test_super_admin_dapat_menyetujui_verifikasi(): void
    {
        $token = $this->loginSuperAdmin();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/superadmin/verifikasi/{$this->profilPerusahaan->id_perusahaan}/setujui");

        $response->assertStatus(200);

        $this->assertDatabaseHas('profil_perusahaan', [
            'id_perusahaan' => $this->profilPerusahaan->id_perusahaan,
            'status_verifikasi' => 'Diterima',
        ]);

        $this->assertDatabaseHas('pengguna', [
            'id_pengguna' => $this->adminPerusahaan->id_pengguna,
            'status_akun' => 'Aktif',
        ]);
    }

    public function test_super_admin_dapat_menolak_verifikasi_dengan_alasan_minimal_lima_karakter(): void
    {
        $token = $this->loginSuperAdmin();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/superadmin/verifikasi/{$this->profilPerusahaan->id_perusahaan}/tolak", [
                'alasan' => 'Data tidak valid',
            ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('profil_perusahaan', [
            'id_perusahaan' => $this->profilPerusahaan->id_perusahaan,
            'status_verifikasi' => 'Ditolak',
            'alasan_penolakan' => 'Data tidak valid',
        ]);
    }

    public function test_penolakan_dengan_alasan_kurang_dari_lima_karakter_ditolak(): void
    {
        $token = $this->loginSuperAdmin();

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson("/api/v1/superadmin/verifikasi/{$this->profilPerusahaan->id_perusahaan}/tolak", [
                'alasan' => 'abc',
            ]);

        $response->assertStatus(422);
    }

    public function test_admin_perusahaan_dapat_melihat_catatan_penolakan_dan_mengajukan_ulang_verifikasi(): void
    {
        $this->adminPerusahaan->update(['status_akun' => 'Aktif']);

        $superAdminToken = $this->loginSuperAdmin();
        $adminToken = JWTAuth::fromUser($this->adminPerusahaan);

        // 1. Super Admin menolak dengan catatan
        $rejectResponse = $this->withHeader('Authorization', 'Bearer ' . $superAdminToken)
            ->putJson("/api/v1/super-admin/verifikasi/{$this->profilPerusahaan->id_perusahaan}/tolak", [
                'alasan' => 'Dokumen NIB buram, silakan unggah ulang.',
            ]);
        $rejectResponse->assertStatus(200);

        // Pastikan tidak muncul di daftar pending Super Admin
        $pendingAfterReject = $this->withHeader('Authorization', 'Bearer ' . $superAdminToken)
            ->getJson('/api/v1/super-admin/verifikasi');
        $pendingAfterReject->assertStatus(200);
        $this->assertEmpty($pendingAfterReject->json('data'));

        // 2. Admin Perusahaan melihat status Ditolak & catatan penolakan di profil dan dashboard
        $profilResponse = $this->actingAs($this->adminPerusahaan, 'api')
            ->getJson('/api/v1/admin/profil-perusahaan');
        $profilResponse->assertStatus(200)
            ->assertJsonPath('data.status_verifikasi', 'Ditolak')
            ->assertJsonPath('data.alasan_penolakan', 'Dokumen NIB buram, silakan unggah ulang.');

        $dashboardResponse = $this->actingAs($this->adminPerusahaan, 'api')
            ->getJson('/api/v1/admin/dashboard');
        $dashboardResponse->assertStatus(200)
            ->assertJsonPath('data.identitas.status_verifikasi', 'Ditolak')
            ->assertJsonPath('data.identitas.alasan_penolakan', 'Dokumen NIB buram, silakan unggah ulang.');

        // 3. Admin Perusahaan menekan tombol ajukan ulang
        $resubmitResponse = $this->actingAs($this->adminPerusahaan, 'api')
            ->postJson('/api/v1/admin/profil-perusahaan/ajukan-ulang');
        $resubmitResponse->assertStatus(200)
            ->assertJsonPath('data.status_verifikasi', 'Pending')
            ->assertJsonPath('data.alasan_penolakan', null);

        $this->assertDatabaseHas('profil_perusahaan', [
            'id_perusahaan' => $this->profilPerusahaan->id_perusahaan,
            'status_verifikasi' => 'Pending',
            'alasan_penolakan' => null,
        ]);

        // 4. Perusahaan muncul kembali di halaman verifikasi Super Admin
        $pendingAfterResubmit = $this->actingAs($this->superAdmin, 'api')
            ->getJson('/api/v1/super-admin/verifikasi');
        $pendingAfterResubmit->assertStatus(200);
        $this->assertCount(1, $pendingAfterResubmit->json('data'));
        $this->assertSame(
            $this->profilPerusahaan->id_perusahaan,
            $pendingAfterResubmit->json('data.0.id_perusahaan')
        );
    }

    public function test_ajukan_ulang_ditolak_jika_status_bukan_ditolak(): void
    {
        $this->adminPerusahaan->update(['status_akun' => 'Aktif']);
        $adminToken = JWTAuth::fromUser($this->adminPerusahaan);

        $response = $this->withHeader('Authorization', 'Bearer ' . $adminToken)
            ->postJson('/api/v1/admin/profil-perusahaan/ajukan-ulang');

        $response->assertStatus(422);
    }
}

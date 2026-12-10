<?php

namespace Tests\Feature;

use App\Models\Lowongan;
use App\Models\ProfilPerusahaan;
use Database\Factories\LowonganFactory;
use Database\Factories\PenggunaFactory;
use Database\Factories\ProfilPerusahaanFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class LowonganPlacementLocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_creating_vacancy_without_lokasi_defaults_to_company_registered_address(): void
    {
        $company = $this->createCompany([
            'alamat_perusahaan' => 'Jl. Jenderal Sudirman No. 10, Indramayu',
        ]);

        $response = $this->actingAs($company->pengguna, 'api')
            ->postJson('/api/v1/admin/lowongan', [
                'posisi' => 'Barista Pusat',
                'deskripsi' => 'Menyiapkan kopi harian',
                'persyaratan' => 'Minimal 1 tahun pengalaman',
                'batas_awal' => now()->subDay()->format('Y-m-d'),
                'batas_akhir' => now()->addDays(14)->format('Y-m-d'),
                'status' => 'Active',
                'lokasi' => '   ',
            ])
            ->assertCreated()
            ->assertJsonPath('data.lokasi', 'Jl. Jenderal Sudirman No. 10, Indramayu');

        $idLowongan = $response->json('data.id');

        $this->assertDatabaseHas('lowongan', [
            'id_lowongan' => $idLowongan,
            'lokasi' => 'Jl. Jenderal Sudirman No. 10, Indramayu',
        ]);

        $this->getJson('/api/v1/lowongan')
            ->assertOk()
            ->assertJsonPath('data.0.lokasi', 'Jl. Jenderal Sudirman No. 10, Indramayu');

        $this->getJson("/api/v1/lowongan/{$idLowongan}")
            ->assertOk()
            ->assertJsonPath('data.lokasi', 'Jl. Jenderal Sudirman No. 10, Indramayu');
    }

    public function test_creating_vacancy_with_branch_location_displays_branch_location_to_applicants(): void
    {
        $company = $this->createCompany([
            'alamat_perusahaan' => 'Jl. Pusat No. 1, Indramayu',
            'kecamatan' => 'Indramayu',
        ]);
        $branchLocation = 'Jl. Raya Jatibarang No. 88 (Cabang Jatibarang)';

        $response = $this->actingAs($company->pengguna, 'api')
            ->postJson('/api/v1/admin/lowongan', [
                'posisi' => 'Barista Cabang',
                'deskripsi' => 'Mengelola operasional bar cabang',
                'persyaratan' => 'Bersedia ditempatkan di cabang',
                'lokasi' => $branchLocation,
                'batas_awal' => now()->subDay()->format('Y-m-d'),
                'batas_akhir' => now()->addDays(14)->format('Y-m-d'),
                'status' => 'Active',
            ])
            ->assertCreated()
            ->assertJsonPath('data.lokasi', $branchLocation);

        $idLowongan = $response->json('data.id');

        $this->getJson('/api/v1/lowongan')
            ->assertOk()
            ->assertJsonPath('data.0.lokasi', $branchLocation)
            ->assertJsonPath('data.0.perusahaan.alamat_perusahaan', 'Jl. Pusat No. 1, Indramayu');

        $this->getJson("/api/v1/lowongan/{$idLowongan}")
            ->assertOk()
            ->assertJsonPath('data.lokasi', $branchLocation)
            ->assertJsonPath('data.perusahaan.alamat_perusahaan', 'Jl. Pusat No. 1, Indramayu');

        $this->getJson('/api/v1/beranda')
            ->assertOk()
            ->assertJsonPath('data.lowongan_terbaru.0.lokasi', $branchLocation);

        $this->getJson("/api/v1/perusahaan/{$company->id_perusahaan}")
            ->assertOk()
            ->assertJsonPath('data.alamat_perusahaan', 'Jl. Pusat No. 1, Indramayu')
            ->assertJsonPath('data.lowongan.0.lokasi', $branchLocation);
    }

    public function test_updating_status_preserves_branch_location_and_blank_lokasi_falls_back_to_company_address(): void
    {
        $company = $this->createCompany([
            'alamat_perusahaan' => 'Jl. Pusat No. 1, Indramayu',
        ]);
        $lowongan = LowonganFactory::new()->create([
            'id_perusahaan' => $company->id_perusahaan,
            'lokasi' => 'Cabang Karangampel',
            'status' => 'Draft',
            'batas_awal' => now()->subDay()->format('Y-m-d'),
            'batas_akhir' => now()->addDays(10)->format('Y-m-d'),
        ]);

        // Status-only update keeps existing branch location
        $this->actingAs($company->pengguna, 'api')
            ->putJson("/api/v1/admin/lowongan/{$lowongan->id_lowongan}", [
                'status' => 'Active',
            ])
            ->assertOk()
            ->assertJsonPath('data.lokasi', 'Cabang Karangampel');

        $this->assertDatabaseHas('lowongan', [
            'id_lowongan' => $lowongan->id_lowongan,
            'lokasi' => 'Cabang Karangampel',
            'status' => 'Active',
        ]);

        // Clearing lokasi falls back to company HQ address
        $this->actingAs($company->pengguna, 'api')
            ->putJson("/api/v1/admin/lowongan/{$lowongan->id_lowongan}", [
                'lokasi' => '',
            ])
            ->assertOk()
            ->assertJsonPath('data.lokasi', 'Jl. Pusat No. 1, Indramayu');
    }

    public function test_legacy_vacancy_with_null_lokasi_falls_back_to_company_address_in_resources(): void
    {
        $company = $this->createCompany([
            'alamat_perusahaan' => 'Jl. Utama Kafe No. 5, Indramayu',
        ]);
        $lowongan = LowonganFactory::new()->create([
            'id_perusahaan' => $company->id_perusahaan,
            'lokasi' => null,
            'status' => 'Active',
            'batas_awal' => now()->subDay()->format('Y-m-d'),
            'batas_akhir' => now()->addDays(10)->format('Y-m-d'),
        ]);

        $this->actingAs($company->pengguna, 'api')
            ->getJson("/api/v1/admin/lowongan/{$lowongan->id_lowongan}")
            ->assertOk()
            ->assertJsonPath('data.lowongan.lokasi', 'Jl. Utama Kafe No. 5, Indramayu');

        $this->getJson('/api/v1/lowongan')
            ->assertOk()
            ->assertJsonPath('data.0.lokasi', 'Jl. Utama Kafe No. 5, Indramayu');

        $this->getJson("/api/v1/lowongan/{$lowongan->id_lowongan}")
            ->assertOk()
            ->assertJsonPath('data.lokasi', 'Jl. Utama Kafe No. 5, Indramayu');
    }

    private function createCompany(array $attributes = []): ProfilPerusahaan
    {
        $admin = PenggunaFactory::new()->create([
            'peran' => 'Admin_Perusahaan',
            'status_akun' => 'Aktif',
        ]);

        return ProfilPerusahaanFactory::new()->create(array_merge([
            'id_pengguna' => $admin->id_pengguna,
            'status_verifikasi' => 'Diterima',
            'logo_perusahaan' => 'logo/kafe.png',
        ], $attributes));
    }
}

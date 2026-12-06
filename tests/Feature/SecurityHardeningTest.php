<?php

namespace Tests\Feature;

use Database\Factories\LamaranFactory;
use Database\Factories\LowonganFactory;
use Database\Factories\PenggunaFactory;
use Database\Factories\ProfilPerusahaanFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_tidak_dapat_melihat_pelamar_lowongan_perusahaan_lain(): void
    {
        $adminA = PenggunaFactory::new()->create(['peran' => 'Admin_Perusahaan']);
        $perusahaanA = ProfilPerusahaanFactory::new()->create(['id_pengguna' => $adminA->id_pengguna]);

        $adminB = PenggunaFactory::new()->create(['peran' => 'Admin_Perusahaan']);
        $perusahaanB = ProfilPerusahaanFactory::new()->create(['id_pengguna' => $adminB->id_pengguna]);
        $lowonganB = LowonganFactory::new()->create(['id_perusahaan' => $perusahaanB->id_perusahaan]);
        LamaranFactory::new()->create(['id_lowongan' => $lowonganB->id_lowongan]);

        $this->actingAs($adminA, 'api')
            ->getJson("/api/v1/admin/lowongan/{$lowonganB->id_lowongan}/pelamar")
            ->assertStatus(404);
    }

    public function test_admin_masih_dapat_melihat_pelamar_lowongannya_sendiri(): void
    {
        $admin = PenggunaFactory::new()->create(['peran' => 'Admin_Perusahaan']);
        $perusahaan = ProfilPerusahaanFactory::new()->create(['id_pengguna' => $admin->id_pengguna]);
        $lowongan = LowonganFactory::new()->create(['id_perusahaan' => $perusahaan->id_perusahaan]);
        LamaranFactory::new()->create(['id_lowongan' => $lowongan->id_lowongan]);

        $this->actingAs($admin, 'api')
            ->getJson("/api/v1/admin/lowongan/{$lowongan->id_lowongan}/pelamar")
            ->assertOk();
    }

    public function test_dokumen_lamaran_wajib_memuat_url_bertanda_tangan(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('lamaran_dokumen/11/cv.pdf', 'isi dokumen rahasia');

        $url = URL::temporarySignedRoute('lamaran.dokumen', now()->addMinutes(5), [
            'id_lamaran' => 11,
            'filename' => 'cv.pdf',
        ]);

        $this->get($url)->assertOk();
        $this->get('/storage/lamaran_dokumen/11/cv.pdf')->assertForbidden();
        $this->get(str_replace('cv.pdf', 'cv-lain.pdf', $url))->assertForbidden();
    }

    public function test_login_dibatasi_lima_kali_per_menit_per_ip_dan_identitas(): void
    {
        config([
            'cache.default' => 'array',
            'services.cloudflare.turnstile.secret_key' => 'turnstile-test-secret',
        ]);
        Http::fake([
            'https://challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(['success' => true]),
        ]);
        Cache::flush();

        $pengguna = PenggunaFactory::new()->create([
            'email' => 'brute@example.com',
            'kata_sandi' => Hash::make('kata-sandi-benar'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => $pengguna->email,
                'kata_sandi' => 'tebakan-salah',
                'turnstile_token' => 'token-uji',
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'email' => $pengguna->email,
            'kata_sandi' => 'tebakan-salah',
            'turnstile_token' => 'token-uji',
        ])->assertStatus(429)->assertJsonPath('status', 'error');

        $this->postJson('/api/v1/auth/portal-pusat/login', [
            'username_email' => 'admin@example.com',
            'kata_sandi' => 'tebakan-salah',
            'turnstile_token' => 'token-uji',
        ])->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'orang-lain@example.com',
                'kata_sandi' => 'tebakan-salah',
                'turnstile_token' => 'token-uji',
            ])->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'email' => $pengguna->email,
            'kata_sandi' => 'tebakan-salah',
            'turnstile_token' => 'token-uji',
        ])->assertStatus(429);
    }
}

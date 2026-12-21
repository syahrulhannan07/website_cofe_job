<?php

namespace Tests\Feature;

use App\Events\LamaranSubmitted;
use App\Models\JenisDokumen;
use App\Models\Lamaran;
use App\Models\LamaranDokumen;
use App\Models\LogStatusLamaran;
use App\Models\Lowongan;
use App\Models\LowonganDokumen;
use App\Models\Pengguna;
use App\Models\ProfilPelamar;
use App\Models\ProfilPerusahaan;
use App\Models\VerifikasiWajah;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class TimelineTimestampTest extends TestCase
{
    use RefreshDatabase;

    private Pengguna $pelamar;
    private ProfilPelamar $profil;
    private Lowongan $lowongan;
    private JenisDokumen $jenisDokumen;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Jakarta']);
        Event::fake([LamaranSubmitted::class]);

        $admin = Pengguna::create([
            'nama_pengguna' => 'Owner Test',
            'email' => 'owner-timeline@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Admin_Perusahaan',
            'status_akun' => 'Aktif',
        ]);

        $perusahaan = ProfilPerusahaan::create([
            'id_pengguna' => $admin->id_pengguna,
            'nama_perusahaan' => 'Kafe Timeline',
            'alamat_perusahaan' => 'Jl. Indramayu No. 1',
            'status_verifikasi' => 'Diterima',
        ]);

        $this->lowongan = Lowongan::create([
            'id_perusahaan' => $perusahaan->id_perusahaan,
            'posisi' => 'Barista',
            'deskripsi' => 'Membuat kopi spesialti.',
            'persyaratan' => 'Pengalaman minimal 1 tahun.',
            'batas_awal' => '2026-12-01',
            'batas_akhir' => '2027-01-31',
            'status' => 'Active',
        ]);

        $this->jenisDokumen = JenisDokumen::create([
            'nama_dokumen' => 'CV',
            'keterangan' => 'Curriculum Vitae',
        ]);

        LowonganDokumen::create([
            'id_lowongan' => $this->lowongan->id_lowongan,
            'id_jenis_dokumen' => $this->jenisDokumen->id_jenis_dokumen,
            'wajib' => true,
        ]);

        $this->pelamar = Pengguna::create([
            'nama_pengguna' => 'Pelamar Timeline',
            'email' => 'pelamar-timeline@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
            'status_akun' => 'Aktif',
        ]);

        $this->profil = ProfilPelamar::create([
            'id_pengguna' => $this->pelamar->id_pengguna,
            'nama_lengkap' => 'Budi Santoso',
            'nomor_telepon' => '081234567890',
            'alamat' => 'Indramayu',
            'foto_profil' => 'profil/budi.jpg',
        ]);
    }

    private function buatLamaranSiapKirim(Carbon $waktuInisiasi, Carbon $waktuVerifikasi): Lamaran
    {
        $this->travelTo($waktuInisiasi);
        $lamaran = Lamaran::create([
            'id_lowongan' => $this->lowongan->id_lowongan,
            'id_profil' => $this->profil->id_profil,
            'status' => 'Diproses',
        ]);

        LamaranDokumen::create([
            'id_lamaran' => $lamaran->id_lamaran,
            'id_jenis_dokumen' => $this->jenisDokumen->id_jenis_dokumen,
            'lokasi_file' => 'lamaran_dokumen/test-cv.pdf',
        ]);

        $this->travelTo($waktuVerifikasi);
        VerifikasiWajah::create([
            'id_pengguna' => $this->pelamar->id_pengguna,
            'id_lamaran' => $lamaran->id_lamaran,
            'jenis_verifikasi' => 'Lamaran',
            'referensi_wajah' => $this->profil->foto_profil,
            'skor_kemiripan' => 94.5,
            'ambang_batas' => 85,
            'status_verifikasi' => 'Berhasil',
        ]);

        return $lamaran;
    }

    public function test_kirim_lamaran_creates_log_with_backend_timestamp_distinct_from_initiation(): void
    {
        $waktuInisiasi = Carbon::parse('2026-12-19 09:15:00', 'Asia/Jakarta');
        $waktuVerifikasi = Carbon::parse('2026-12-21 13:40:00', 'Asia/Jakarta');
        $waktuKirim = Carbon::parse('2026-12-21 13:45:00', 'Asia/Jakarta');

        $lamaran = $this->buatLamaranSiapKirim($waktuInisiasi, $waktuVerifikasi);

        $this->travelTo($waktuKirim);
        $this->actingAs($this->pelamar, 'api')
            ->postJson("/api/v1/lamaran/{$lamaran->id_lamaran}/kirim")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $log = LogStatusLamaran::where('id_lamaran', $lamaran->id_lamaran)->firstOrFail();
        $this->assertSame('Diproses', $log->status_baru);
        $this->assertSame('Lamaran berhasil dikirim.', $log->keterangan);
        $this->assertSame('2026-12-21T13:45:00+07:00', $log->dibuat_pada->toIso8601String());

        // Waktu inisiasi (lamaran.created_at) tidak berubah.
        $this->assertSame('2026-12-19T09:15:00+07:00', $lamaran->fresh()->created_at->toIso8601String());
        $this->assertNotEmpty($lamaran->fresh()->snapshot_profil);

        // Membaca detail dan list di waktu berbeda tidak mengubah timestamp.
        $this->travelTo(Carbon::parse('2026-12-22 20:00:00', 'Asia/Jakarta'));
        $detail = $this->actingAs($this->pelamar, 'api')
            ->getJson("/api/v1/pelamar/lamaran/{$lamaran->id_lamaran}")
            ->assertOk();

        $this->assertSame('2026-12-21T13:45:00+07:00', $detail->json('data.timeline.0.waktu'));

        $list = $this->actingAs($this->pelamar, 'api')
            ->getJson('/api/v1/pelamar/lamaran')
            ->assertOk();

        $this->assertSame('2026-12-21T13:45:00+07:00', $list->json('data.0.dikirim_pada'));
        $this->assertSame('2026-12-19T09:15:00+07:00', $list->json('data.0.dibuat_pada'));
    }

    public function test_resubmitting_lamaran_does_not_create_duplicate_log_or_change_timestamp(): void
    {
        $waktuKirim = Carbon::parse('2026-12-21 13:45:00', 'Asia/Jakarta');
        $lamaran = $this->buatLamaranSiapKirim(
            Carbon::parse('2026-12-20 10:00:00', 'Asia/Jakarta'),
            Carbon::parse('2026-12-21 13:40:00', 'Asia/Jakarta')
        );

        $this->travelTo($waktuKirim);
        $this->actingAs($this->pelamar, 'api')
            ->postJson("/api/v1/lamaran/{$lamaran->id_lamaran}/kirim")
            ->assertOk();

        $this->travelTo(Carbon::parse('2026-12-21 15:30:00', 'Asia/Jakarta'));
        $this->actingAs($this->pelamar, 'api')
            ->postJson("/api/v1/lamaran/{$lamaran->id_lamaran}/kirim")
            ->assertStatus(403);

        $logs = LogStatusLamaran::where('id_lamaran', $lamaran->id_lamaran)->get();
        $this->assertCount(1, $logs);
        $this->assertSame('2026-12-21T13:45:00+07:00', $logs->first()->dibuat_pada->toIso8601String());
    }

    public function test_failed_submission_does_not_create_success_log(): void
    {
        $lamaran = Lamaran::create([
            'id_lowongan' => $this->lowongan->id_lowongan,
            'id_profil' => $this->profil->id_profil,
            'status' => 'Diproses',
        ]);

        $this->actingAs($this->pelamar, 'api')
            ->postJson("/api/v1/lamaran/{$lamaran->id_lamaran}/kirim")
            ->assertStatus(422);

        $this->assertDatabaseCount('log_status_lamaran', 0);
        $this->assertNull($lamaran->fresh()->snapshot_profil);
        Event::assertNotDispatched(LamaranSubmitted::class);
    }

    public function test_log_status_lamaran_model_defaults_to_backend_timezone_instead_of_db_current_timestamp(): void
    {
        $waktu = Carbon::parse('2026-12-21 13:45:00', 'Asia/Jakarta');
        $this->travelTo($waktu);

        $lamaran = Lamaran::create([
            'id_lowongan' => $this->lowongan->id_lowongan,
            'id_profil' => $this->profil->id_profil,
            'status' => 'Diproses',
        ]);

        $log = LogStatusLamaran::create([
            'id_lamaran' => $lamaran->id_lamaran,
            'status_baru' => 'Dalam Review',
            'keterangan' => 'Dalam review.',
        ]);

        $this->assertSame('2026-12-21T13:45:00+07:00', $log->fresh()->dibuat_pada->toIso8601String());
    }
}

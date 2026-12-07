<?php

namespace Tests\Feature;

use App\Events\CompanyRegistered;
use App\Models\Nib;
use App\Models\Pengguna;
use App\Models\ProfilPerusahaan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CompanyRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = '/api/v1/auth/register/perusahaan';
    private const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Storage::fake('public');
        Storage::fake('local');
        Event::fake([CompanyRegistered::class]);
        Notification::fake();
        config(['services.cloudflare.turnstile.secret_key' => 'turnstile-test-secret']);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake([
            self::TURNSTILE_VERIFY_URL => Http::response(['success' => true]),
        ]);
    }

    private function seedOtp(string $email, string $tipe = 'perusahaan', string $code = '123456'): void
    {
        $key = 'otp_registrasi:' . $tipe . ':' . sha1(strtolower(trim($email)));
        Cache::put($key, [
            'hash' => Hash::make($code),
            'attempts' => 0,
            'sent_at' => now()->timestamp,
            'email' => strtolower(trim($email)),
            'tipe' => $tipe,
        ], now()->addMinutes(10));
    }

    public function test_registration_persists_document_and_atomic_records(): void
    {
        $this->postJson(self::ROUTE, $this->payload() + [

            'latitude' => '-6.4',
            'longitude' => '108.3',
        ])->assertCreated()->assertJsonPath('success', true);

        $user = Pengguna::sole();
        $company = ProfilPerusahaan::sole();
        $nib = Nib::sole();
        $this->assertTrue(Hash::check('password123', $user->kata_sandi));
        $this->assertSame('Admin_Perusahaan', $user->peran);
        $this->assertSame($user->id_pengguna, $company->id_pengguna);
        $this->assertSame('Pending', $company->status_verifikasi);
        $this->assertSame('Jalan Uji No. 10, Indramayu', $company->alamat_perusahaan);
        $this->assertSame(-6.4, $company->latitude);
        $this->assertSame(108.3, $company->longitude);
        $this->assertSame($company->id_perusahaan, $nib->id_perusahaan);
        $this->assertSame($company->dokumen_izin, $nib->dokumen_nib);
        Storage::disk('local')->assertExists($company->dokumen_izin);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        Event::assertDispatched(CompanyRegistered::class);
        Notification::assertSentTo($user, \App\Notifications\CompanyRegistrationReceivedNotification::class);
        Http::assertNotSent(fn ($request) => $request->url() !== self::TURNSTILE_VERIFY_URL);
    }


    #[DataProvider('acceptedFiles')]
    public function test_supported_document_formats_at_size_limit_are_accepted(string $extension, string $mime): void
    {
        $payload = $this->payload();
        $payload['dokumen_legalitas'] = UploadedFile::fake()->create('legalitas.'.$extension, 5120, $mime);
        $this->postJson(self::ROUTE, $payload)->assertCreated();
        $company = ProfilPerusahaan::sole();
        Storage::disk('local')->assertExists($company->dokumen_izin);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public static function acceptedFiles(): array
    {
        return [
            ['pdf', 'application/pdf'],
            ['jpg', 'image/jpeg'],
            ['jpeg', 'image/jpeg'],
            ['png', 'image/png'],
        ];
    }

    #[DataProvider('invalidInputs')]
    public function test_validation_returns_first_indonesian_error_and_field_details(string $field, string $kind, string $message): void
    {
        $value = match ($kind) {
            'missing' => null,
            'email' => 'not-an-email',
            'short' => 'short',
            'short-name' => 'ab',
            'long-name' => str_repeat('a', 256),
            'array' => ['not a string'],
            default => throw new \RuntimeException('Unknown case: '.$kind),
        };
        $payload = $this->payload();
        if ($value === null) {
            unset($payload[$field]);
        } else {
            $payload[$field] = $value;
        }
        $response = $this->postJson(self::ROUTE, $payload)->assertStatus(422)->assertJsonPath('status', 'error');

        $this->assertSame($message, $response->json('message'));
        $this->assertSame($message, $response->json('errors.'.$field.'.0'));
        $this->assertDatabaseCount('pengguna', 0);
        $this->assertDatabaseCount('profil_perusahaan', 0);
        $this->assertDatabaseCount('nib', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function invalidInputs(): array
    {
        return [
            ['nama_kafe', 'missing', 'Nama kafe wajib diisi.'],
            ['nama_kafe', 'short-name', 'Nama kafe minimal 3 karakter.'],
            ['nama_pengelola', 'missing', 'Nama pengelola wajib diisi.'],
            ['email', 'missing', 'Email wajib diisi.'],
            ['email', 'email', 'Email harus berupa alamat email yang valid.'],
            ['kata_sandi', 'missing', 'Kata sandi wajib diisi.'],
            ['kata_sandi', 'short', 'Kata sandi minimal 8 karakter.'],
            ['alamat', 'missing', 'Alamat wajib diisi.'],
            ['dokumen_legalitas', 'missing', 'Dokumen wajib diunggah untuk keperluan verifikasi'],
        ];
    }

    public function test_invalid_mime_returns_format_error_and_rolls_back(): void
    {
        $payload = $this->payload();
        $payload['dokumen_legalitas'] = UploadedFile::fake()->create('legalitas.txt', 10, 'text/plain');

        $this->postJson(self::ROUTE, $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Format dokumen tidak valid')
            ->assertJsonPath('errors.dokumen_legalitas.0', 'Format dokumen tidak valid');

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_oversized_file_returns_size_error_and_rolls_back(): void
    {
        $payload = $this->payload();
        $payload['dokumen_legalitas'] = UploadedFile::fake()->create('legalitas.pdf', 5121, 'application/pdf');

        $this->postJson(self::ROUTE, $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ukuran dokumen maksimal 5MB')
            ->assertJsonPath('errors.dokumen_legalitas.0', 'Ukuran dokumen maksimal 5MB');

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_duplicate_email_returns_specific_message_without_files(): void
    {
        Pengguna::create([
            'nama_pengguna' => 'Existing',
            'email' => 'cafe@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Pelamar',
        ]);

        $this->postJson(self::ROUTE, $this->payload())
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Email ini sudah digunakan. Silakan gunakan email yang berbeda.')
            ->assertJsonPath('errors.email.0', 'Email ini sudah digunakan. Silakan gunakan email yang berbeda.');

        $this->assertDatabaseCount('pengguna', 1);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function test_migration_guard_rejects_unmigrated_nib_schema_before_storage(): void
    {
        $original = config('database.connections.sqlite.database');
        config(['database.connections.sqlite.database' => database_path('missing-company-registration.sqlite')]);
        DB::purge('sqlite');

        try {
            $this->assertFileDoesNotExist(database_path('missing-company-registration.sqlite'));

            $this->postJson(self::ROUTE, $this->payload())
                ->assertStatus(500)
                ->assertJsonPath('status', 'error')
                ->assertJsonPath('message', 'Gagal menyimpan data ke database. Pastikan MySQL berjalan dan sudah menjalankan `php artisan migrate`.');

            $this->assertFileDoesNotExist(database_path('missing-company-registration.sqlite'));
            $this->assertSame([], Storage::disk('local')->allFiles());
        } finally {
            DB::disconnect('sqlite');
            config(['database.connections.sqlite.database' => $original]);
            DB::purge('sqlite');
        }
    }

    public function test_storage_failure_returns_idempotent_safe_response(): void
    {
        $disk = Mockery::mock();
        $disk->shouldReceive('putFileAs')->once()->andThrow(new \RuntimeException('disk unavailable'));
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::shouldReceive('disk')->with('public')->andReturn($disk);
        Storage::shouldReceive('disk')->with('local')->andReturn($local = Mockery::mock());
        $local->shouldReceive('allFiles')->andReturn([]);

        $response = $this->postJson(self::ROUTE, $this->payload())->assertStatus(500)->json();

        $this->assertSame([
            'status' => 'error',
            'message' => 'Gagal menyimpan berkas ke storage publik. Pastikan `php artisan storage:link` sudah dijalankan dan folder storage writable.',
        ], $response);
        $this->assertDatabaseCount('pengguna', 0);
        $this->assertDatabaseCount('profil_perusahaan', 0);
        $this->assertDatabaseCount('nib', 0);
    }

    public function test_company_registration_failure_does_not_leave_stored_files(): void
    {
        $payload = $this->payload();
        $payload['latitude'] = 'not-a-number';

        $this->postJson(self::ROUTE, $payload)
            ->assertStatus(422)
            ->assertJsonPath('message', 'Latitude harus berupa angka.');

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertDatabaseCount('profil_perusahaan', 0);
        $this->assertDatabaseCount('nib', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_database_failure_rolls_back_stored_file(): void
    {
        Pengguna::creating(function () {
            throw new \PDOException('SQLSTATE[HY000]: simulated database failure');
        });

        $this->postJson(self::ROUTE, $this->payload())
            ->assertStatus(500)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Gagal menyimpan data ke database. Pastikan MySQL berjalan dan sudah menjalankan `php artisan migrate`.');

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertDatabaseCount('profil_perusahaan', 0);
        $this->assertDatabaseCount('nib', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_nib_insert_failure_does_not_leave_user_or_public_document(): void
    {
        Nib::creating(function () {
            throw new \PDOException('SQLSTATE[HY000]: simulated nib insert failure');
        });

        $this->postJson(self::ROUTE, $this->payload())
            ->assertStatus(500)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'Gagal menyimpan data ke database. Pastikan MySQL berjalan dan sudah menjalankan `php artisan migrate`.');

        $this->assertDatabaseCount('pengguna', 0);
        $this->assertDatabaseCount('profil_perusahaan', 0);
        $this->assertDatabaseCount('nib', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_unexpected_exception_returns_controlled_error_without_artifacts(): void
    {
        Pengguna::creating(function () {
            throw new \RuntimeException('boom');
        });

        $response = $this->postJson(self::ROUTE, $this->payload())->assertStatus(500)->json();

        $this->assertSame(['status' => 'error', 'message' => 'Terjadi kesalahan saat pendaftaran'], $response);
        $this->assertDatabaseCount('pengguna', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_existing_registration_row_survives_failed_retry(): void
    {
        Pengguna::create([
            'nama_pengguna' => 'Kafe Lama',
            'email' => 'existing@example.com',
            'kata_sandi' => Hash::make('password123'),
            'peran' => 'Admin_Perusahaan',
        ]);

        $payload = $this->payload();
        $payload['email'] = 'existing@example.com';

        $this->postJson(self::ROUTE, $payload)->assertStatus(422);

        $this->assertDatabaseCount('pengguna', 1);
        $this->assertDatabaseCount('profil_perusahaan', 0);
        $this->assertDatabaseCount('nib', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertTrue(Hash::check('password123', Pengguna::sole()->kata_sandi));
    }

    private function payload(): array
    {
        $this->seedOtp('cafe@example.com', 'perusahaan', '123456');
        return [
            'nama_kafe' => 'Kafe Uji',
            'nama_pengelola' => 'Pengelola Uji',
            'email' => 'cafe@example.com',
            'kata_sandi' => 'password123',
            'konfirmasi_kata_sandi' => 'password123',
            'alamat' => 'Jalan Uji No. 10, Indramayu',
            'dokumen_legalitas' => UploadedFile::fake()->create('legalitas.pdf', 10, 'application/pdf'),
            'kode_otp' => '123456',
        ];
    }
}

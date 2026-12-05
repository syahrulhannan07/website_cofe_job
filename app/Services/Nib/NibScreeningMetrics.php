<?php

namespace App\Services\Nib;

use Illuminate\Support\Facades\Log;

/**
 * Konteks run dan pengukur durasi tahap screening NIB.
 *
 * Menyimpan id_nib dan run_id aktif agar service yang dipanggil berlapis
 * dapat mencatat log durasi tanpa mengubah tanda tangan method mereka.
 *
 * Log yang dihasilkan hanya memuat id_nib, run_id, nama tahap, dan
 * duration_ms (plus metadata non-sensitif seperti dpi/nama strategi).
 * Tidak pernah mencatat isi dokumen, NIK, alamat, atau token QR.
 */
final class NibScreeningMetrics
{
    private static ?string $idNib = null;

    private static ?string $runId = null;

    /**
     * Mulai konteks run (dipanggil oleh job sebelum generate()).
     */
    public static function begin(string $idNib, ?string $runId): void
    {
        self::$idNib = $idNib;
        self::$runId = $runId;
    }

    /**
     * Akhiri konteks run dan bersihkan state statis.
     */
    public static function end(): void
    {
        self::$idNib = null;
        self::$runId = null;
    }

    /**
     * Apakah konteks run sedang aktif.
     */
    public static function isActive(): bool
    {
        return self::$idNib !== null;
    }

    public static function idNib(): ?string
    {
        return self::$idNib;
    }

    /**
     * Ambil penanda waktu monotonic (nanosecond).
     *
     * @return int|float
     */
    public static function start()
    {
        return hrtime(true);
    }

    /**
     * Hitung durasi dari penanda waktu dalam milidetik.
     *
     * @param  int|float  $startedAt
     */
    public static function durationMs($startedAt): float
    {
        return round((hrtime(true) - $startedAt) / 1_000_000, 2);
    }

    /**
     * Catat durasi satu tahap sebagai log terstruktur.
     *
     * @param  string  $stage  Nama tahap (mis. pdf_text_extraction, qr_strategy).
     * @param  int|float  $startedAt  Hasil dari NibScreeningMetrics::start().
     * @param  array<string, mixed>  $context  Metadata tambahan non-sensitif;
     *                                         menimpa id_nib/run_id bila disediakan.
     */
    public static function log(string $stage, $startedAt, array $context = []): void
    {
        Log::info('NIB screening duration', array_merge([
            'id_nib' => self::$idNib,
            'run_id' => self::$runId,
            'stage' => $stage,
            'duration_ms' => self::durationMs($startedAt),
        ], $context));
    }
}

<?php

namespace Tests\Feature;

use App\Services\Nib\NibScreeningMetrics;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class NibScreeningMetricsTest extends TestCase
{
    protected function tearDown(): void
    {
        NibScreeningMetrics::end();
        parent::tearDown();
    }

    /**
     * Test: Log durasi memuat id_nib, run_id, stage, dan duration_ms.
     */
    public function test_log_durasi_memuat_konteks_run(): void
    {
        NibScreeningMetrics::begin('NIB-123', 'run_abc');
        Log::spy();

        $startedAt = NibScreeningMetrics::start();
        usleep(1000);
        NibScreeningMetrics::log('pdf_text_extraction', $startedAt, ['dpi' => 200]);

        $captured = null;

        Log::shouldHaveReceived('info')->withArgs(function ($message, array $context = []) use (&$captured): bool {
            if ($message !== 'NIB screening duration') {
                return false;
            }

            $captured = $context;

            return ($context['stage'] ?? null) === 'pdf_text_extraction';
        });

        $this->assertIsArray($captured, 'Log durasi NIB screening harus dikeluarkan.');
        $this->assertSame('NIB-123', $captured['id_nib']);
        $this->assertSame('run_abc', $captured['run_id']);
        $this->assertSame('pdf_text_extraction', $captured['stage']);
        $this->assertSame(200, $captured['dpi']);
        $this->assertIsNumeric($captured['duration_ms']);
        $this->assertGreaterThanOrEqual(0, $captured['duration_ms']);
    }

    /**
     * Test: Log durasi tidak memuat data dokumen atau data pribadi.
     */
    public function test_log_durasi_tidak_memuat_data_sensitif(): void
    {
        NibScreeningMetrics::begin('NIB-123', 'run_abc');
        Log::spy();

        $startedAt = NibScreeningMetrics::start();
        NibScreeningMetrics::log('ocr', $startedAt, ['status' => 'OCR_COMPLETED']);

        $sensitiveKeys = ['nik', 'nama_pemohon', 'alamat', 'dokumen', 'hasil_screening', 'konten', 'bukti_teks'];

        foreach ($sensitiveKeys as $key) {
            Log::shouldNotHaveReceived('info', function ($message, array $context = []) use ($key): bool {
                return array_key_exists($key, $context);
            });
        }
    }

    /**
     * Test: Tanpa konteks run, metadata dari pemanggil tetap tercatat.
     */
    public function test_log_tanpa_konteks_memakai_metadata_pemanggil(): void
    {
        NibScreeningMetrics::end();
        Log::spy();

        $startedAt = NibScreeningMetrics::start();
        NibScreeningMetrics::log('structural_analysis', $startedAt, [
            'id_nib' => 'NIB-999',
            'extraction_source' => 'provided',
        ]);

        $captured = null;

        Log::shouldHaveReceived('info')->withArgs(function ($message, array $context = []) use (&$captured): bool {
            if (($context['stage'] ?? null) !== 'structural_analysis') {
                return false;
            }

            $captured = $context;

            return true;
        });

        $this->assertIsArray($captured);
        $this->assertSame('NIB-999', $captured['id_nib']);
        $this->assertNull($captured['run_id']);
        $this->assertSame('provided', $captured['extraction_source']);
    }
}

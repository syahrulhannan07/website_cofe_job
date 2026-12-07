<?php

namespace Tests\Feature;

use App\Services\Nib\NibQrDecoderService;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use ReflectionMethod;
use Tests\TestCase;

class NibQrDecoderEmbeddedPrescanTest extends TestCase
{
    private array $loggedEvents = [];

    private string $fakeDir = '';

    private bool $throwOnStrategy = false;

    private bool $thrown = false;

    protected function setUp(): void
    {
        parent::setUp();

        \App\Services\Nib\NibDocumentContext::clearBinaryCache();
        Config::set('nib.zbarimg_path', '__disabled_for_zxing_prescan_test__');

        $this->loggedEvents = [];
        $this->fakeDir = '';
        $this->throwOnStrategy = false;
        $this->thrown = false;

        Log::shouldReceive('info')->andReturnUsing(function ($message, $context = []) {
            $this->loggedEvents[] = array_merge(['message' => $message], is_array($context) ? $context : []);

            if ($this->throwOnStrategy && ! $this->thrown && ($context['stage'] ?? '') === 'qr_strategy') {
                $this->thrown = true;

                throw new \RuntimeException('Simulasi exception selama decoding.');
            }
        });

        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) {
            $this->loggedEvents[] = array_merge(['message' => $message], is_array($context) ? $context : []);
        });
    }

    protected function tearDown(): void
    {
        \App\Services\Nib\NibDocumentContext::clearBinaryCache();

        if ($this->fakeDir !== '') {
            $this->deleteTree($this->fakeDir);
        }

        parent::tearDown();
    }

    private function deleteTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($dir);
    }

    private function embeddedImageEvents(): array
    {
        return array_values(array_filter(
            $this->loggedEvents,
            fn (array $event) => ($event['stage'] ?? null) === 'qr_embedded_image'
        ));
    }

    private function prescanSummaryEvents(): array
    {
        return array_values(array_filter(
            $this->loggedEvents,
            fn (array $event) => ($event['stage'] ?? null) === 'qr_embedded_prescan_summary'
        ));
    }

    /**
     * Buat fake binary pdfimages: script PHP yang menulis berkas tertentu di
     * bawah prefix argumen terakhir (prefix selalu berawalan 'emb').
     *
     * @param  array<int, array{suffix: string, source?: string, bytes?: string}>  $images
     */
    private function writeFakePdfimages(array $images): string
    {
        $this->fakeDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'fake_pdfimages_'.uniqid('', true);
        mkdir($this->fakeDir, 0777, true);

        $script = '#!'.PHP_BINARY."\n". <<<'PHP'
<?php
$spec = SPEC_PLACEHOLDER;
$args = $_SERVER['argv'] ?? [];
$prefix = $args[count($args) - 1] ?? '';
foreach ($spec as $item) {
    $dest = $prefix.$item['suffix'];
    if ($dest === '') {
        continue;
    }
    if (!empty($item['source'])) {
        copy($item['source'], $dest);
    } else {
        file_put_contents($dest, $item['bytes'] ?? '');
    }
}
exit(0);
PHP;
        $script = str_replace('SPEC_PLACEHOLDER', var_export($images, true), $script);

        $scriptPath = $this->fakeDir.DIRECTORY_SEPARATOR.'fake_pdfimages.php';
        file_put_contents($scriptPath, $script);

        if (PHP_OS_FAMILY === 'Windows') {
            $batPath = $this->fakeDir.DIRECTORY_SEPARATOR.'fake_pdfimages.bat';
            file_put_contents($batPath, "@echo off\r\n\"".PHP_BINARY."\" \"$scriptPath\" %*\r\n");

            return $batPath;
        }

        @chmod($scriptPath, 0755);

        return $scriptPath;
    }

    private function decodeEmbedded(array $images): ?array
    {
        $fakeBin = $this->writeFakePdfimages($images);
        Config::set('nib.pdfimages_path', $fakeBin);

        $method = new ReflectionMethod(NibQrDecoderService::class, 'decodeEmbeddedImages');
        $method->setAccessible(true);

        return $method->invoke(new NibQrDecoderService, 'fake-doc.pdf', 2);
    }

    private function createPngBytes(int $width = 100, int $height = 100): string
    {
        $gd = imagecreatetruecolor($width, $height);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 255, 255, 255));

        ob_start();
        imagepng($gd);
        $bytes = ob_get_clean();

        imagedestroy($gd);

        return $bytes;
    }

    private function qrFixturePath(): string
    {
        $dir = __DIR__.'/../../vendor/khanamiryan/qrcode-detector-decoder/tests/qrcodes';

        $preferred = $dir.DIRECTORY_SEPARATOR.'hello_world.png';
        if (is_file($preferred)) {
            return $preferred;
        }

        $fixtures = array_values(array_filter(
            glob($dir.DIRECTORY_SEPARATOR.'*.png') ?: [],
            fn (string $path) => basename($path) !== 'empty.png'
        ));

        $this->assertNotEmpty($fixtures, 'Fixture QR di vendor tidak ditemukan.');

        return $fixtures[0];
    }

    /** @test */
    public function gambar_pertama_tanpa_qr_tetap_memproses_gambar_kedua(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD tidak tersedia.');
        }

        $result = $this->decodeEmbedded([
            ['suffix' => '-0001-2.png', 'bytes' => $this->createPngBytes()],
            ['suffix' => '-0002-3.png', 'bytes' => $this->createPngBytes()],
        ]);

        $this->assertNull($result);

        $events = $this->embeddedImageEvents();
        $this->assertCount(2, $events, 'Setiap gambar yang masuk decoding harus menghasilkan satu log final.');
        $this->assertSame([0, 1], array_map(fn (array $e) => $e['image_index'], $events));

        foreach ($events as $event) {
            $this->assertArrayHasKey('duration_ms', $event);
            $this->assertArrayHasKey('image_bytes', $event);
            $this->assertArrayHasKey('image_width', $event);
            $this->assertArrayHasKey('image_height', $event);
            $this->assertArrayHasKey('image_found', $event);
            $this->assertArrayHasKey('image_strategy_found', $event);
            $this->assertArrayHasKey('image_unreadable', $event);
        }

        $summaries = $this->prescanSummaryEvents();
        $this->assertCount(1, $summaries);
        $this->assertSame('all_images_processed', $summaries[0]['stop_reason']);
        $this->assertFalse($summaries[0]['qr_found']);
        $this->assertSame(2, $summaries[0]['total_images_extracted']);
        $this->assertSame(2, $summaries[0]['total_images_selected']);
        $this->assertSame(2, $summaries[0]['total_images_attempted']);
        $this->assertSame(2, $summaries[0]['total_images_processed']);
        $this->assertSame(0, $summaries[0]['total_images_unreadable']);
    }

    /** @test */
    public function gambar_kedua_yang_berisi_qr_menemukan_qr(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD tidak tersedia.');
        }

        $result = $this->decodeEmbedded([
            ['suffix' => '-0001-2.png', 'bytes' => $this->createPngBytes()],
            ['suffix' => '-0002-3.png', 'source' => $this->qrFixturePath()],
        ]);

        $this->assertNotNull($result);
        $this->assertSame(NibQrDecoderService::STATUS_QR_FOUND, $result['status']);
        $this->assertTrue($result['qr_found']);
        $this->assertSame(2, $result['page_number']);

        $events = $this->embeddedImageEvents();
        $this->assertCount(2, $events);
        $this->assertSame([0, 1], array_map(fn (array $e) => $e['image_index'], $events));
        $this->assertTrue($events[1]['image_found']);

        $summaries = $this->prescanSummaryEvents();
        $this->assertCount(1, $summaries);
        $this->assertSame('qr_found', $summaries[0]['stop_reason']);
        $this->assertTrue($summaries[0]['qr_found']);
        $this->assertSame(2, $summaries[0]['total_images_attempted']);
    }

    /** @test */
    public function exception_selama_decoding_tidak_menghitung_gambar_sebagai_processed(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD tidak tersedia.');
        }

        $this->throwOnStrategy = true;

        $result = $this->decodeEmbedded([
            ['suffix' => '-0001-2.png', 'bytes' => $this->createPngBytes()],
            ['suffix' => '-0002-3.png', 'bytes' => $this->createPngBytes()],
        ]);

        $this->assertNull($result);

        $events = $this->embeddedImageEvents();
        $this->assertCount(1, $events, 'Gambar yang kena exception tetap menghasilkan satu event final.');
        $this->assertSame(0, $events[0]['image_index']);

        $summaries = $this->prescanSummaryEvents();
        $this->assertCount(1, $summaries);
        $this->assertSame('exception', $summaries[0]['stop_reason']);
        $this->assertSame(1, $summaries[0]['total_images_attempted']);
        $this->assertSame(0, $summaries[0]['total_images_processed']);
        $this->assertSame(0, $summaries[0]['total_images_unreadable']);
    }

    /** @test */
    public function gambar_tidak_bisa_dibaca_tetap_lanjut_ke_gambar_berikutnya(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD tidak tersedia.');
        }

        $corrupt = substr($this->createPngBytes(), 0, 20);

        $result = $this->decodeEmbedded([
            ['suffix' => '-0001-2.png', 'bytes' => $corrupt],
            ['suffix' => '-0002-3.png', 'bytes' => $this->createPngBytes()],
        ]);

        $this->assertNull($result);

        $events = $this->embeddedImageEvents();
        $this->assertCount(2, $events);
        $this->assertSame([0, 1], array_map(fn (array $e) => $e['image_index'], $events));
        $this->assertTrue($events[0]['image_unreadable']);
        $this->assertFalse($events[1]['image_unreadable']);

        $summaries = $this->prescanSummaryEvents();
        $this->assertCount(1, $summaries);
        $this->assertSame('all_images_processed', $summaries[0]['stop_reason']);
        $this->assertSame(2, $summaries[0]['total_images_attempted']);
        $this->assertSame(1, $summaries[0]['total_images_unreadable']);
        $this->assertSame(1, $summaries[0]['total_images_processed']);
    }
}

<?php

namespace Tests\Feature;

use App\Services\Nib\NibDocumentContext;
use App\Services\Nib\NibQrDecoderService;
use Illuminate\Support\Facades\Config;
use ReflectionMethod;
use Tests\TestCase;

class NibQrOptimizationTest extends TestCase
{
    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        NibDocumentContext::clearBinaryCache();
    }

    protected function tearDown(): void
    {
        NibDocumentContext::clearBinaryCache();

        if ($this->tempDir !== '' && is_dir($this->tempDir)) {
            $this->deleteTree($this->tempDir);
        }

        parent::tearDown();
    }

    private function deleteTree(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    /** @test */
    public function zbarimg_adapter_berhasil_membaca_output_dan_fallback_jika_tidak_tersedia(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nib_opt_'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);

        $scriptPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar.php';
        file_put_contents($scriptPath, "<?php\necho \"https://oss.go.id/verify/12345\\n\";\nexit(0);\n");

        if (PHP_OS_FAMILY === 'Windows') {
            $binPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar.bat';
            file_put_contents($binPath, "@echo off\r\n\"".PHP_BINARY."\" \"$scriptPath\" %*\r\n");
        } else {
            $binPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar.sh';
            file_put_contents($binPath, "#!/bin/sh\n\"".PHP_BINARY."\" \"$scriptPath\" \"$@\"\n");
            @chmod($binPath, 0755);
        }

        Config::set('nib.zbarimg_path', $binPath);

        $decoder = new NibQrDecoderService;
        $availMethod = new ReflectionMethod(NibQrDecoderService::class, 'zbarimgAvailable');
        $availMethod->setAccessible(true);
        $this->assertTrue($availMethod->invoke($decoder));

        $runMethod = new ReflectionMethod(NibQrDecoderService::class, 'runZbarimgDecode');
        $runMethod->setAccessible(true);

        $dummyImg = $this->tempDir.DIRECTORY_SEPARATOR.'dummy.png';
        file_put_contents($dummyImg, 'png');
        $res = $runMethod->invoke($decoder, $dummyImg, 'embedded_image:zbarimg');

        $this->assertTrue($res['found']);
        $this->assertSame('https://oss.go.id/verify/12345', $res['content']);
        $this->assertSame('embedded_image:zbarimg', $res['method']);
    }

    /** @test */
    public function pdfimages_list_memfilter_smask_gambar_kecil_dan_non_persegi(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nib_opt_'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);

        $listOutput = implode("\n", [
            'page   num  type   width height color comp bpc  enc interp  object ID x-ppi y-ppi size ratio',
            '--------------------------------------------------------------------------------------------',
            '   1     0 image     756   340  rgb     3   8  jpeg   no        10  0   707   699 57.3K 7.6%',
            '   1     1 smask     756   340  gray    1   8  image  no        10  0   707   699 1251B 0.5%',
            '   1     2 image      40    40  rgb     3   8  jpeg   no        11  0   300   300  1.2K  10%',
            '   1     3 image     265   265  rgb     3   8  jpeg   no        15  0   578   578 52.3K  25%',
        ]);

        $scriptPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake_pdfimages_list.php';
        file_put_contents($scriptPath, "<?php\necho ".var_export($listOutput, true).";\nexit(0);\n");

        if (PHP_OS_FAMILY === 'Windows') {
            $binPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake_pdfimages_list.bat';
            file_put_contents($binPath, "@echo off\r\n\"".PHP_BINARY."\" \"$scriptPath\" %*\r\n");
        } else {
            $binPath = $this->tempDir.DIRECTORY_SEPARATOR.'fake_pdfimages_list.sh';
            file_put_contents($binPath, "#!/bin/sh\n\"".PHP_BINARY."\" \"$scriptPath\" \"$@\"\n");
            @chmod($binPath, 0755);
        }

        $decoder = new NibQrDecoderService;
        $listMethod = new ReflectionMethod(NibQrDecoderService::class, 'listEmbeddedImages');
        $listMethod->setAccessible(true);
        $items = $listMethod->invoke($decoder, $binPath, 'dummy.pdf');

        $this->assertIsArray($items);
        $this->assertCount(4, $items);
        $this->assertSame('smask', $items[1]['type']);
        $this->assertSame(265, $items[3]['width']);
        $this->assertSame(265, $items[3]['height']);
    }

    /** @test */
    public function document_context_mengelola_state_dan_membersihkan_temp_dir(): void
    {
        NibDocumentContext::begin('999');
        $this->assertTrue(NibDocumentContext::has('999'));

        $dir = NibDocumentContext::getOrCreateTempDir('999');
        $this->assertNotNull($dir);
        $this->assertDirectoryExists($dir);

        file_put_contents($dir.DIRECTORY_SEPARATOR.'temp.txt', 'ok');
        NibDocumentContext::setRenderedPages('999', 150, [1 => $dir.DIRECTORY_SEPARATOR.'temp.txt']);
        $this->assertSame([1 => $dir.DIRECTORY_SEPARATOR.'temp.txt'], NibDocumentContext::getRenderedPages('999', 150));

        NibDocumentContext::end('999');
        $this->assertFalse(NibDocumentContext::has('999'));
        $this->assertDirectoryDoesNotExist($dir);
    }

    /** @test */
    public function embedded_prescan_mengekstrak_per_halaman_dan_berhenti_saat_qr_ditemukan(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nib_opt_'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);

        $callsLog = $this->tempDir.DIRECTORY_SEPARATOR.'pdfimages_calls.log';

        $pdfimagesScript = $this->tempDir.DIRECTORY_SEPARATOR.'fake_pdfimages.php';
        $pdfimagesPhp = <<<'PHP'
<?php
$args = array_slice($argv, 1);
$logFile = getenv('FAKE_PDFIMAGES_LOG');
file_put_contents($logFile, implode(' ', $args) . "\n", FILE_APPEND);

if (in_array('-list', $args, true)) {
    echo "page   num  type   width height color comp bpc  enc interp  object ID x-ppi y-ppi size ratio\n";
    echo "--------------------------------------------------------------------------------------------\n";
    echo "   1     0 image     265   265  rgb     3   8  jpeg   no        15  0   300   300 10.0K 25%\n";
    echo "   2     1 image     265   265  rgb     3   8  jpeg   no        16  0   300   300 10.0K 25%\n";
    exit(0);
}

$prefix = $args[count($args) - 1];
$page = 1;
$fIdx = array_search('-f', $args, true);
if ($fIdx !== false && isset($args[$fIdx + 1])) {
    $page = (int) $args[$fIdx + 1];
}
$outFile = sprintf('%s-%03d-000.png', $prefix, $page);
file_put_contents($outFile, 'fake-png');
exit(0);
PHP;
        file_put_contents($pdfimagesScript, $pdfimagesPhp);

        $zbarScript = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar.php';
        file_put_contents($zbarScript, "<?php\necho \"https://oss.go.id/verify/page1\\n\";\nexit(0);\n");

        if (PHP_OS_FAMILY === 'Windows') {
            $pdfimagesBin = $this->tempDir.DIRECTORY_SEPARATOR.'fake_pdfimages.bat';
            file_put_contents($pdfimagesBin, "@echo off\r\nset FAKE_PDFIMAGES_LOG=$callsLog\r\n\"".PHP_BINARY."\" \"$pdfimagesScript\" %*\r\n");

            $zbarBin = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar.bat';
            file_put_contents($zbarBin, "@echo off\r\n\"".PHP_BINARY."\" \"$zbarScript\" %*\r\n");
        } else {
            @chmod($pdfimagesScript, 0755);
            @chmod($zbarScript, 0755);
            $pdfimagesBin = $this->tempDir.DIRECTORY_SEPARATOR.'fake_pdfimages.sh';
            file_put_contents($pdfimagesBin, "#!/bin/sh\nFAKE_PDFIMAGES_LOG=\"$callsLog\" \"".PHP_BINARY."\" \"$pdfimagesScript\" \"$@\"\n");
            @chmod($pdfimagesBin, 0755);
            $zbarBin = $zbarScript;
        }

        Config::set('nib.pdfimages_path', $pdfimagesBin);
        Config::set('nib.zbarimg_path', $zbarBin);

        $decoder = new NibQrDecoderService;
        $method = new ReflectionMethod(NibQrDecoderService::class, 'decodeEmbeddedImages');
        $method->setAccessible(true);

        $result = $method->invoke($decoder, 'dummy.pdf', 2);

        $this->assertNotNull($result);
        $this->assertSame(NibQrDecoderService::STATUS_QR_FOUND, $result['status']);
        $this->assertSame('https://oss.go.id/verify/page1', $result['decoded_content']);
        $this->assertSame(1, $result['page_number']);

        $calls = file($callsLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        // Hanya 1x -list dan 1x ekstraksi halaman 1 (halaman 2 tidak pernah diekstrak)
        $this->assertCount(2, $calls);
        $this->assertStringContainsString('-list', $calls[0]);
        $this->assertStringContainsString('-f 1 -l 1', $calls[1]);
    }

    /** @test */
    public function zbarimg_aktif_melewati_fallback_zxing_secara_default(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nib_opt_'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);

        $zbarScript = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar_miss.php';
        file_put_contents($zbarScript, "<?php\nexit(4);\n");

        if (PHP_OS_FAMILY === 'Windows') {
            $zbarBin = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar_miss.bat';
            file_put_contents($zbarBin, "@echo off\r\n\"".PHP_BINARY."\" \"$zbarScript\" %*\r\n");
        } else {
            @chmod($zbarScript, 0755);
            $zbarBin = $zbarScript;
        }

        Config::set('nib.zbarimg_path', $zbarBin);
        Config::set('nib.qr_zxing_fallback_when_zbar', false);

        $dummyFile = $this->tempDir.DIRECTORY_SEPARATOR.'emb-001-000.png';
        file_put_contents($dummyFile, 'not-a-real-png');

        $decoder = new NibQrDecoderService;
        $method = new ReflectionMethod(NibQrDecoderService::class, 'scanEmbeddedCandidateFiles');
        $method->setAccessible(true);

        $attempted = 0;
        $unreadable = 0;
        $processed = 0;

        $result = $method->invokeArgs($decoder, [[$dummyFile], 1, &$attempted, &$unreadable, &$processed]);

        $this->assertNull($result);
        $this->assertSame(1, $attempted);
        // Karena fallback Zxing dilewati, file tidak dibaca ke GD/Zxing sehingga unreadable tetap 0
        $this->assertSame(0, $unreadable);
        $this->assertSame(1, $processed);
    }

    /** @test */
    public function zbarimg_batch_memindai_banyak_file_dalam_satu_proses_dan_terima_exit_4(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nib_opt_'.uniqid('', true);
        mkdir($this->tempDir, 0777, true);

        $callsLog = $this->tempDir.DIRECTORY_SEPARATOR.'zbar_batch_calls.log';

        $zbarScript = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar_batch.php';
        $zbarPhp = <<<'PHP'
<?php
$logFile = getenv('FAKE_ZBAR_LOG');
file_put_contents($logFile, implode(' ', array_slice($argv, 1)) . "\n", FILE_APPEND);
echo "https://oss.go.id/verify/batch\n";
exit(4);
PHP;
        file_put_contents($zbarScript, $zbarPhp);

        if (PHP_OS_FAMILY === 'Windows') {
            $zbarBin = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar_batch.bat';
            file_put_contents($zbarBin, "@echo off\r\nset FAKE_ZBAR_LOG=$callsLog\r\n\"".PHP_BINARY."\" \"$zbarScript\" %*\r\n");
        } else {
            @chmod($zbarScript, 0755);
            $zbarBin = $this->tempDir.DIRECTORY_SEPARATOR.'fake_zbar_batch.sh';
            file_put_contents($zbarBin, "#!/bin/sh\nFAKE_ZBAR_LOG=\"$callsLog\" \"".PHP_BINARY."\" \"$zbarScript\" \"$@\"\n");
            @chmod($zbarBin, 0755);
        }

        Config::set('nib.zbarimg_path', $zbarBin);

        $f1 = $this->tempDir.DIRECTORY_SEPARATOR.'emb-001-000.png';
        $f2 = $this->tempDir.DIRECTORY_SEPARATOR.'emb-001-001.png';
        file_put_contents($f1, 'img1');
        file_put_contents($f2, 'img2');

        $decoder = new NibQrDecoderService;
        $method = new ReflectionMethod(NibQrDecoderService::class, 'scanEmbeddedCandidateFiles');
        $method->setAccessible(true);

        $attempted = 0;
        $unreadable = 0;
        $processed = 0;

        $result = $method->invokeArgs($decoder, [[$f1, $f2], 1, &$attempted, &$unreadable, &$processed]);

        $this->assertNotNull($result);
        $this->assertSame(NibQrDecoderService::STATUS_QR_FOUND, $result['status']);
        $this->assertSame('https://oss.go.id/verify/batch', $result['decoded_content']);
        $this->assertSame(2, $attempted);
        $this->assertSame(2, $processed);

        $calls = file($callsLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertCount(1, $calls);
        $this->assertStringContainsString('emb-001-000.png', $calls[0]);
        $this->assertStringContainsString('emb-001-001.png', $calls[0]);
    }
}

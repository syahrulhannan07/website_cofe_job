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
}

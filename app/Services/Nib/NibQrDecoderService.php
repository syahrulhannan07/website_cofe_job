<?php

namespace App\Services\Nib;

use App\Models\Nib;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessTimeoutException;
use Symfony\Component\Process\Process;
use Zxing\QrReader;

/**
 * Dekode QR Code dari dokumen NIB (PDF, JPEG, atau PNG) menggunakan
 * khanamiryan/qrcode-detector-decoder (Zxing\QrReader).
 *
 * Tanggung jawab hanya membaca isi QR Code. Tidak melakukan:
 * - Validasi URL OSS atau keaslian dokumen
 * - HTTP request / DNS lookup berdasarkan isi QR
 * - Structural comparison, analisis kemiripan, keputusan screening
 * - Penyimpanan hasil ke Nib.hasil_screening
 *
 * Service terpisah dari NibPdfExtractorService dan NibOcrService.
 */
class NibQrDecoderService
{
    public const STATUS_QR_FOUND = 'QR_FOUND';

    public const STATUS_QR_NOT_FOUND = 'QR_NOT_FOUND';

    public const STATUS_QR_UNREADABLE = 'QR_UNREADABLE';

    public const STATUS_INVALID_DOCUMENT = 'INVALID_DOCUMENT';

    public const STATUS_QR_FAILED = 'QR_FAILED';

    public const STATUS_QR_UNAVAILABLE = 'QR_UNAVAILABLE';

    // Alias konseptual (tetap konsisten dengan status yang ada).
    public const STATUS_QR_DECODE_ERROR = self::STATUS_QR_FAILED;

    private int $embeddedZxingCalls = 0;

    private ?int $currentImageIndex = null;

    private const MAX_FILE_SIZE_BYTES = 5 * 1024 * 1024;

    private const MAX_PAGE_COUNT = 50;

    private const STORAGE_DISK = 'local';

    private const PDFINFO_TIMEOUT = 60;

    private const RENDER_TIMEOUT = 300;

    private const PDFIMAGES_TIMEOUT = 120;

    /**
     * Dekode QR Code dari dokumen NIB yang dimiloki oleh record NIB.
     *
     * @param  string  $id_nib  Primary key record NIB (bukan path file sembarang)
     * @return array{
     *     status: string,
     *     page_count: int|null,
     *     qr_found: bool|null,
     *     decoded_content: string|null,
     *     page_number: int|null,
     *     error: string|null,
     *     decode_method: string|null,
     *     render_dpi: int|null
     * }
     */
    public function decode(string $id_nib): array
    {
        $tempDir = null;
        $usesSharedDir = false;

        try {
            $nib = NibDocumentContext::get($id_nib, 'nib') ?? Nib::where('id_nib', $id_nib)->first();

            if (! $nib) {
                return $this->failedResult('Record NIB tidak ditemukan.', null, null);
            }

            $path = $nib->dokumen_nib ?? null;

            if (! $path) {
                return $this->failedResult('Dokumen NIB tidak tersedia.', null, null);
            }

            $fileContents = NibDocumentContext::get($id_nib, 'file_contents');
            if ($fileContents === null) {
                if (! Storage::disk(self::STORAGE_DISK)->exists($path)) {
                    return $this->failedResult('Berkas dokumen NIB tidak ditemukan di private storage.', null, null);
                }

                $fileSize = Storage::disk(self::STORAGE_DISK)->size($path);
                if ($fileSize === false || $fileSize > self::MAX_FILE_SIZE_BYTES) {
                    return $this->failedResult('File terlalu besar untuk diproses.', null, null);
                }

                $fileContents = Storage::disk(self::STORAGE_DISK)->get($path);

                if ($fileContents === false) {
                    return $this->failedResult('Gagal membaca berkas dari private storage.', null, null);
                }

                NibDocumentContext::set($id_nib, 'file_contents', $fileContents);
            }

            $format = $this->detectFormat($fileContents);

            if ($format === null) {
                return $this->invalidDocumentResult('Format dokumen tidak didukung (PDF, JPEG, atau PNG).');
            }

            if (! $this->qrDecoderAvailable()) {
                return $this->unavailableResult('Decoder QR Code atau dukungan gambir (GD/Imagick) tidak tersedia.');
            }

            if ($format === 'pdf') {
                $pdfinfoBin = config('nib.pdfinfo_path', 'pdfinfo');
                $pdftoppmBin = config('nib.pdftoppm_path', 'pdftoppm');

                if (! $this->binaryAvailable($pdfinfoBin) || ! $this->binaryAvailable($pdftoppmBin)) {
                    return $this->unavailableResult('Binary Poppler (pdfinfo/pdftoppm) tidak tersedia untuk PDF.');
                }

                $sharedDir = NibDocumentContext::getOrCreateTempDir($id_nib);
                if ($sharedDir !== null) {
                    $usesSharedDir = true;
                    $tempDir = $sharedDir;
                    $inputPath = NibDocumentContext::get($id_nib, 'pdf_path');
                    if (! is_string($inputPath) || ! is_file($inputPath)) {
                        $inputPath = $sharedDir.DIRECTORY_SEPARATOR.'source.pdf';
                        file_put_contents($inputPath, $fileContents);
                        NibDocumentContext::set($id_nib, 'pdf_path', $inputPath);
                    }
                } else {
                    $tempDir = $this->createTempDir();
                    $inputPath = $tempDir.DIRECTORY_SEPARATOR.'source.pdf';
                    file_put_contents($inputPath, $fileContents);
                }

                $pageCount = NibDocumentContext::get($id_nib, 'page_count') ?? $this->countPages($inputPath);

                if ($pageCount === null || $pageCount === 0) {
                    return $this->invalidDocumentResult('PDF tidak memiliki halaman atau tidak dapat dibaca.');
                }

                NibDocumentContext::set($id_nib, 'page_count', $pageCount);

                if ($pageCount > self::MAX_PAGE_COUNT) {
                    return $this->failedResult('PDF melebihi batas jumlah halaman yang dapat diproses.', null, null);
                }

                // Pra-pindai gambar tertanam: QR OSS sering disimpan sebagai
                // gambar terpisah sehingga jauh lebih cepat dan akurat dibaca
                // langsung tanpa merender seluruh halaman.
                $startedAtEmbedded = NibScreeningMetrics::start();
                $embeddedResult = $this->decodeEmbeddedImages($inputPath, $pageCount);
                NibScreeningMetrics::log('qr_pdfimages_prescan', $startedAtEmbedded, [
                    'id_nib' => $id_nib,
                ]);

                if ($embeddedResult !== null) {
                    return $embeddedResult;
                }

                $baseDpi = (int) config('nib.dpi', 200);
                $fallbackDpis = (array) config('nib.qr_dpi_fallbacks', [300]);

                $unreadable = false;

                // Pass 1: resolusi awal (render bertahap halaman demi halaman).
                $renderDir = $usesSharedDir ? $this->createTempDir() : $tempDir;
                try {
                    $result = $this->scanPdfProgressive(
                        $id_nib,
                        $inputPath,
                        $renderDir,
                        $pageCount,
                        $baseDpi,
                        'base',
                        $unreadable
                    );

                    if ($result !== null) {
                        return $result;
                    }
                } finally {
                    if ($usesSharedDir && $renderDir !== $tempDir) {
                        $this->cleanupTempDir($renderDir);
                    }
                }

                // Pass fallback: resolusi lebih tinggi (hanya jika belum ditemukan).
                $fallbackStartedAt = null;

                try {
                    foreach ($fallbackDpis as $fallbackDpi) {
                        $fallbackDpi = (int) $fallbackDpi;
                        if ($fallbackDpi <= 0 || $fallbackDpi === $baseDpi) {
                            continue;
                        }

                        if ($fallbackStartedAt === null) {
                            $fallbackStartedAt = NibScreeningMetrics::start();
                        }

                        $fallbackDir = $this->createTempDir();
                        try {
                            $fallbackUnreadable = false;
                            $fallbackResult = $this->scanPdfProgressive(
                                $id_nib,
                                $inputPath,
                                $fallbackDir,
                                $pageCount,
                                $fallbackDpi,
                                'fallback',
                                $fallbackUnreadable
                            );

                            if ($fallbackResult !== null) {
                                return $fallbackResult;
                            }

                            if ($fallbackUnreadable) {
                                $unreadable = true;
                            }
                        } finally {
                            $this->cleanupTempDir($fallbackDir);
                        }
                    }
                } finally {
                    if ($fallbackStartedAt !== null) {
                        NibScreeningMetrics::log('qr_dpi_fallback', $fallbackStartedAt, [
                            'id_nib' => $id_nib,
                            'fallback_dpi_count' => count($fallbackDpis),
                        ]);
                    }
                }

                if ($unreadable) {
                    return $this->unreadableResult('Salah satu halaman tidak dapat dibaca oleh decoder QR.', $pageCount);
                }

                return [
                    'status' => self::STATUS_QR_NOT_FOUND,
                    'page_count' => $pageCount,
                    'qr_found' => false,
                    'decoded_content' => null,
                    'page_number' => null,
                    'error' => null,
                    'decode_method' => null,
                    'render_dpi' => $baseDpi,
                ];
            }

            // JPEG / PNG: coba zbarimg terlebih dahulu bila tersedia, lalu fallback Zxing.
            if ($this->zbarimgAvailable()) {
                $blobDir = $this->createTempDir();
                try {
                    $ext = $format === 'jpeg' ? 'jpg' : 'png';
                    $blobPath = $blobDir.DIRECTORY_SEPARATOR.'image.'.$ext;
                    file_put_contents($blobPath, $fileContents);

                    $zbarResult = $this->decodeWithZbarimgInstrumented($blobPath, 'original_blob:zbarimg');
                    if ($zbarResult['found']) {
                        return [
                            'status' => self::STATUS_QR_FOUND,
                            'page_count' => 1,
                            'qr_found' => true,
                            'decoded_content' => $zbarResult['content'],
                            'page_number' => 1,
                            'error' => null,
                            'decode_method' => $zbarResult['method'],
                            'render_dpi' => null,
                        ];
                    }
                } finally {
                    $this->cleanupTempDir($blobDir);
                }
            }

            if (! $this->zxingAvailable()) {
                return [
                    'status' => self::STATUS_QR_NOT_FOUND,
                    'page_count' => 1,
                    'qr_found' => false,
                    'decoded_content' => null,
                    'page_number' => null,
                    'error' => null,
                    'decode_method' => null,
                    'render_dpi' => null,
                ];
            }

            $decoded = $this->decodeImageBytesWithVariants($fileContents, 0, 'original_blob');

            if ($decoded['found']) {
                return [
                    'status' => self::STATUS_QR_FOUND,
                    'page_count' => 1,
                    'qr_found' => true,
                    'decoded_content' => $decoded['content'],
                    'page_number' => 1,
                    'error' => null,
                    'decode_method' => $decoded['method'],
                    'render_dpi' => null,
                ];
            }

            if ($decoded['unreadable']) {
                return $this->unreadableResult('Gambir tidak dapat dibaca oleh decoder QR.', 1);
            }

            return [
                'status' => self::STATUS_QR_NOT_FOUND,
                'page_count' => 1,
                'qr_found' => false,
                'decoded_content' => null,
                'page_number' => null,
                'error' => null,
                'decode_method' => null,
                'render_dpi' => null,
            ];
        } catch (ProcessTimeoutException $e) {
            Log::error('NIB QR decode timeout', [
                'id_nib' => $id_nib,
                'error' => $e->getMessage(),
            ]);

            return $this->failedResult('Proses decoding QR melebihi batas waktu.', null, null);
        } catch (\Throwable $e) {
            Log::error('NIB QR decode failed', [
                'id_nib' => $id_nib,
                'error' => $e->getMessage(),
            ]);

            return $this->failedResult('Proses decoding QR gagal.', null, null);
        } finally {
            if (! $usesSharedDir) {
                $this->cleanupTempDir($tempDir);
            }
        }
    }

    /**
     * Pindai halaman PDF secara bertahap (mulai halaman 1) agar berhenti
     * segera begitu QR ditemukan tanpa merender halaman berikutnya.
     */
    private function scanPdfProgressive(
        string $idNib,
        string $pdfPath,
        string $renderDir,
        int $pageCount,
        int $dpi,
        string $pass,
        bool &$unreadable
    ): ?array {
        $cachedPages = NibDocumentContext::getRenderedPages($idNib, $dpi);

        if ($cachedPages !== null && count($cachedPages) > 0) {
            foreach ($cachedPages as $pageNumber => $imagePath) {
                if (! is_file($imagePath)) {
                    continue;
                }
                $hit = $this->scanSingleRenderedPage($imagePath, (int) $pageNumber, $pageCount, $dpi, $unreadable);
                if ($hit !== null) {
                    return $hit;
                }
            }

            return null;
        }

        $renderedCount = 0;

        for ($pageNumber = 1; $pageNumber <= $pageCount; $pageNumber++) {
            $startedAtRender = NibScreeningMetrics::start();
            $imagePath = $this->renderPage($pdfPath, $renderDir, $dpi, $pageNumber);
            NibScreeningMetrics::log('qr_pdf_render', $startedAtRender, [
                'id_nib' => $idNib,
                'dpi' => $dpi,
                'pass' => $pass,
                'page' => $pageNumber,
            ]);

            if ($imagePath === null) {
                $unreadable = true;

                continue;
            }

            $renderedCount++;
            $hit = $this->scanSingleRenderedPage($imagePath, $pageNumber, $pageCount, $dpi, $unreadable);
            if ($hit !== null) {
                return $hit;
            }
        }

        if ($renderedCount === 0 && $pass === 'base') {
            Log::warning('NIB QR decode: No images rendered', ['id_nib' => $idNib]);
            $unreadable = true;
        }

        return null;
    }

    private function scanSingleRenderedPage(
        string $imagePath,
        int $pageNumber,
        int $pageCount,
        int $dpi,
        bool &$unreadable
    ): ?array {
        if ($this->zbarimgAvailable()) {
            $zbarResult = $this->decodeWithZbarimgInstrumented($imagePath, 'page_render:zbarimg');
            if ($zbarResult['found']) {
                Log::info('NIB QR decode: QR found', [
                    'id_nib' => NibScreeningMetrics::idNib(),
                    'page' => $pageNumber,
                    'method' => $zbarResult['method'],
                    'dpi' => $dpi,
                ]);

                return [
                    'status' => self::STATUS_QR_FOUND,
                    'page_count' => $pageCount,
                    'qr_found' => true,
                    'decoded_content' => $zbarResult['content'],
                    'page_number' => $pageNumber,
                    'error' => null,
                    'decode_method' => $zbarResult['method'],
                    'render_dpi' => $dpi,
                ];
            }

            // Fast-crop fallback untuk zbarimg pada pojok kanan/kiri bawah OSS
            $zbarCropResult = $this->decodeZbarimgPriorityRegions($imagePath);
            if ($zbarCropResult !== null && $zbarCropResult['found']) {
                Log::info('NIB QR decode: QR found', [
                    'id_nib' => NibScreeningMetrics::idNib(),
                    'page' => $pageNumber,
                    'method' => $zbarCropResult['method'],
                    'dpi' => $dpi,
                ]);

                return [
                    'status' => self::STATUS_QR_FOUND,
                    'page_count' => $pageCount,
                    'qr_found' => true,
                    'decoded_content' => $zbarCropResult['content'],
                    'page_number' => $pageNumber,
                    'error' => null,
                    'decode_method' => $zbarCropResult['method'],
                    'render_dpi' => $dpi,
                ];
            }
        }

        if ($this->zbarimgAvailable() && ! (bool) config('nib.qr_zxing_fallback_when_zbar', false)) {
            return null;
        }

        if (! $this->zxingAvailable()) {
            return null;
        }

        $imageBytes = @file_get_contents($imagePath);

        if ($imageBytes === false) {
            $unreadable = true;

            return null;
        }

        $decoded = $this->decodeImageBytesWithVariants($imageBytes, $dpi, 'page_render');

        if ($decoded['found']) {
            Log::info('NIB QR decode: QR found', [
                'id_nib' => NibScreeningMetrics::idNib(),
                'page' => $pageNumber,
                'method' => $decoded['method'],
                'dpi' => $dpi,
            ]);

            return [
                'status' => self::STATUS_QR_FOUND,
                'page_count' => $pageCount,
                'qr_found' => true,
                'decoded_content' => $decoded['content'],
                'page_number' => $pageNumber,
                'error' => null,
                'decode_method' => $decoded['method'],
                'render_dpi' => $dpi,
            ];
        }

        if ($decoded['unreadable']) {
            $unreadable = true;
        }

        return null;
    }

    /**
     * Deteksi format dokumen berdasarkan magic bytes (isi file), bukan ekstensi.
     */
    private function detectFormat(string $contents): ?string
    {
        if (str_starts_with($contents, '%PDF-')) {
            return 'pdf';
        }

        if (str_starts_with($contents, "\xFF\xD8\xFF")) {
            return 'jpeg';
        }

        if (str_starts_with($contents, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }

        return null;
    }

    private function zbarimgAvailable(): bool
    {
        return NibDocumentContext::binaryAvailable($this->resolveZbarimgBinary());
    }

    private function resolveZbarimgBinary(): string
    {
        $configured = (string) config('nib.zbarimg_path', 'zbarimg');

        if ($this->binaryAvailable($configured)) {
            return $configured;
        }

        if (PHP_OS_FAMILY === 'Windows' && $configured === 'zbarimg') {
            $candidates = [
                'C:\\msys64\\ucrt64\\bin\\zbarimg.exe',
                'C:\\msys64\\mingw64\\bin\\zbarimg.exe',
                'C:\\Program Files (x86)\\ZBar\\bin\\zbarimg.exe',
            ];

            foreach ($candidates as $candidate) {
                if ($this->binaryAvailable($candidate)) {
                    return $candidate;
                }
            }
        }

        return $configured;
    }

    private function zxingAvailable(): bool
    {
        return class_exists(QrReader::class)
            && (extension_loaded('gd') || extension_loaded('imagick'));
    }

    /**
     * Periksa ketersediaan decoder QR (zbarimg native atau Zxing + GD/Imagick).
     */
    private function qrDecoderAvailable(): bool
    {
        return $this->zbarimgAvailable() || $this->zxingAvailable();
    }

    /**
     * Periksa ketersediaan binary eksternal dengan cache proses worker.
     */
    private function binaryAvailable(string $binary): bool
    {
        return NibDocumentContext::binaryAvailable($binary);
    }

    /**
     * Hitung jumlah halaman PDF menggunakan pdfinfo.
     */
    private function countPages(string $pdfPath): ?int
    {
        $pdfinfoBin = config('nib.pdfinfo_path', 'pdfinfo');
        $process = new Process([$pdfinfoBin, $pdfPath]);
        $process->setTimeout(self::PDFINFO_TIMEOUT);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        if (preg_match('/Pages:\s*(\d+)/i', $process->getOutput(), $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    /**
     * Render satu halaman PDF menjadi gambar JPEG pada DPI tertentu via pdftoppm.
     */
    private function renderPage(string $pdfPath, string $tempDir, int $dpi, int $pageNumber): ?string
    {
        $prefix = $tempDir.DIRECTORY_SEPARATOR.'page_'.$pageNumber;
        $pdftoppmBin = config('nib.pdftoppm_path', 'pdftoppm');

        $process = new Process([
            $pdftoppmBin,
            '-gray',
            '-f', (string) $pageNumber,
            '-l', (string) $pageNumber,
            '-r', (string) $dpi,
            '-jpeg',
            $pdfPath,
            $prefix,
        ]);
        $process->setTimeout(self::RENDER_TIMEOUT);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new \RuntimeException('pdftoppm gagal: '.$process->getErrorOutput());
        }

        $files = glob($prefix.'-*.jpg') ?: [];
        if (count($files) === 0) {
            return null;
        }

        return $files[0];
    }

    /**
     * Pra-pindai gambar tertanam pada PDF via pdfimages, lalu decode QR dari
     * setiap gambar. Mengembalikan hasil QR_FOUND atau null bila tidak ada.
     */
    private function decodeEmbeddedImages(string $pdfPath, int $pageCount): ?array
    {
        $pdfimagesBin = $this->resolvePdfimagesBinary();

        $maxImages = (int) config('nib.qr_embedded_max_images', 10);
        $tempDir = $this->createTempDir();

        $this->embeddedZxingCalls = 0;
        $this->currentImageIndex = null;

        $files = [];
        $selectedFiles = [];
        $attempted = 0;
        $unreadable = 0;
        $processed = 0;

        try {
            $prefix = $tempDir.DIRECTORY_SEPARATOR.'emb';

            $extractStart = NibScreeningMetrics::start();
            $listedImages = $this->listEmbeddedImages($pdfimagesBin, $pdfPath);
            $extraArgs = [];
            $selectedCandidates = null;

            if ($listedImages !== null) {
                $minDim = (int) config('nib.qr_embedded_min_dimension', 60);
                $maxRatio = (float) config('nib.qr_embedded_max_aspect_ratio', 1.35);

                $candidates = array_values(array_filter($listedImages, function (array $item) use ($minDim, $maxRatio): bool {
                    if ($item['type'] !== 'image') {
                        return false;
                    }
                    $w = $item['width'];
                    $h = $item['height'];
                    if ($w <= 0 || $h <= 0 || min($w, $h) < $minDim) {
                        return false;
                    }
                    $ratio = max($w / $h, $h / $w);

                    return $ratio <= $maxRatio;
                }));

                if (count($candidates) === 0) {
                    NibScreeningMetrics::log('qr_embedded_extract', $extractStart, [
                        'total_images_extracted' => 0,
                        'total_images_selected' => 0,
                        'total_images_listed' => count($listedImages),
                    ]);

                    $this->logEmbeddedPrescanSummary(
                        [],
                        [],
                        0,
                        0,
                        0,
                        false,
                        null,
                        'no_qr_candidates'
                    );

                    return null;
                }

                // Urutkan: kedekatan rasio 1:1 -> halaman terkecil -> ukuran piksel terkecil
                // (QR OSS umumnya berukuran ~150-400px, sedangkan stempel/background sering >1000px).
                usort($candidates, function (array $a, array $b): int {
                    $ratioA = round(abs(($a['width'] / $a['height']) - 1.0), 3);
                    $ratioB = round(abs(($b['width'] / $b['height']) - 1.0), 3);
                    if ($ratioA !== $ratioB) {
                        return $ratioA <=> $ratioB;
                    }
                    if ($a['page'] !== $b['page']) {
                        return $a['page'] <=> $b['page'];
                    }

                    return ($a['width'] * $a['height']) <=> ($b['width'] * $b['height']);
                });

                $selectedCandidates = $maxImages > 0 ? array_slice($candidates, 0, $maxImages) : $candidates;
            }

            // Jika daftar kandidat diketahui, ekstrak bertahap per halaman (mulai halaman
            // dengan kandidat terbaik) agar halaman berikutnya tidak perlu diekstrak bila QR
            // sudah ditemukan di halaman awal.
            if ($selectedCandidates !== null) {
                $candidatesByPage = [];
                foreach ($selectedCandidates as $candidate) {
                    $candidatesByPage[(int) $candidate['page']][] = $candidate;
                }

                $extractionSucceeded = false;
                $extractDurationMs = 0.0;

                foreach ($candidatesByPage as $targetPage => $pageCandidates) {
                    $pageExtractStart = NibScreeningMetrics::start();
                    $pagePrefix = $tempDir.DIRECTORY_SEPARATOR.'emb_p'.$targetPage;
                    $process = new Process([
                        $pdfimagesBin,
                        '-png',
                        '-p',
                        '-f', (string) $targetPage,
                        '-l', (string) $targetPage,
                        $pdfPath,
                        $pagePrefix,
                    ]);
                    $process->setTimeout(self::PDFIMAGES_TIMEOUT);
                    $process->run();

                    $pageFiles = [];
                    if ($process->isSuccessful()) {
                        $extractionSucceeded = true;
                        $pageFiles = glob($pagePrefix.'-*.png') ?: [];
                    }

                    $pageSelected = count($pageFiles) > 0
                        ? $this->matchEmbeddedCandidateFiles($pageFiles, $pageCandidates, count($pageCandidates))
                        : [];

                    $extractDurationMs += NibScreeningMetrics::durationMs($pageExtractStart);
                    $files = array_merge($files, $pageFiles);
                    $selectedFiles = array_merge($selectedFiles, $pageSelected);

                    if (count($pageSelected) === 0) {
                        continue;
                    }

                    $hit = $this->scanEmbeddedCandidateFiles(
                        $pageSelected,
                        $pageCount,
                        $attempted,
                        $unreadable,
                        $processed
                    );

                    if ($hit !== null) {
                        NibScreeningMetrics::log('qr_embedded_extract', $extractStart, [
                            'total_images_extracted' => count($files),
                            'total_images_selected' => count($selectedFiles),
                            'extract_process_ms' => round($extractDurationMs, 2),
                        ]);

                        $this->logEmbeddedPrescanSummary(
                            $files,
                            $selectedFiles,
                            $attempted,
                            $unreadable,
                            $processed,
                            true,
                            $hit['decode_method'],
                            'qr_found'
                        );

                        $this->currentImageIndex = null;

                        return $hit;
                    }
                }

                NibScreeningMetrics::log('qr_embedded_extract', $extractStart, [
                    'total_images_extracted' => count($files),
                    'total_images_selected' => count($selectedFiles),
                    'extract_process_ms' => round($extractDurationMs, 2),
                ]);

                $stopReason = count($selectedFiles) === 0
                    ? ($extractionSucceeded ? 'no_images_extracted' : 'extraction_failed')
                    : 'all_images_processed';

                $this->logEmbeddedPrescanSummary(
                    $files,
                    $selectedFiles,
                    $attempted,
                    $unreadable,
                    $processed,
                    false,
                    null,
                    $stopReason
                );

                $this->currentImageIndex = null;

                return null;
            }

            $process = new Process([
                $pdfimagesBin,
                '-png',
                '-p',
                $pdfPath,
                $prefix,
            ]);
            $process->setTimeout(self::PDFIMAGES_TIMEOUT);
            $process->run();

            $files = [];
            if ($process->isSuccessful()) {
                $files = glob($tempDir.DIRECTORY_SEPARATOR.'emb-*.png') ?: [];
            }

            $selectedFiles = $maxImages > 0 ? array_slice($files, 0, $maxImages) : $files;

            NibScreeningMetrics::log('qr_embedded_extract', $extractStart, [
                'total_images_extracted' => count($files),
                'total_images_selected' => count($selectedFiles),
            ]);

            if (count($selectedFiles) === 0) {
                $this->logEmbeddedPrescanSummary(
                    $files,
                    $selectedFiles,
                    0,
                    0,
                    0,
                    false,
                    null,
                    $process->isSuccessful() ? 'no_images_extracted' : 'extraction_failed'
                );

                return null;
            }

            $hit = $this->scanEmbeddedCandidateFiles(
                $selectedFiles,
                $pageCount,
                $attempted,
                $unreadable,
                $processed
            );

            if ($hit !== null) {
                $this->logEmbeddedPrescanSummary(
                    $files,
                    $selectedFiles,
                    $attempted,
                    $unreadable,
                    $processed,
                    true,
                    $hit['decode_method'],
                    'qr_found'
                );

                $this->currentImageIndex = null;

                return $hit;
            }

            $this->logEmbeddedPrescanSummary(
                $files,
                $selectedFiles,
                $attempted,
                $unreadable,
                $processed,
                false,
                null,
                'all_images_processed'
            );

            $this->currentImageIndex = null;

            return null;
        } catch (\Throwable $e) {
            $this->currentImageIndex = null;

            Log::warning('NIB QR decode: embedded image extraction failed', [
                'error' => $e->getMessage(),
            ]);

            $this->logEmbeddedPrescanSummary(
                $files,
                $selectedFiles,
                $attempted,
                $unreadable,
                $processed,
                false,
                null,
                'exception'
            );

            return null;
        } finally {
            $this->cleanupTempDir($tempDir);
        }
    }

    /**
     * Pindai daftar file gambar tertanam yang sudah diekstrak; hentikan segera
     * begitu QR ditemukan.
     *
     * @param  list<string>  $candidateFiles
     */
    private function scanEmbeddedCandidateFiles(
        array $candidateFiles,
        int $pageCount,
        int &$attempted,
        int &$unreadable,
        int &$processed
    ): ?array {
        $hasZbar = $this->zbarimgAvailable();
        $allowZxingFallback = ! $hasZbar || (bool) config('nib.qr_zxing_fallback_when_zbar', false);

        if ($hasZbar && count($candidateFiles) > 1) {
            $this->currentImageIndex = $attempted;
            $attempted += count($candidateFiles);
            $zbarResult = $this->decodeWithZbarimgBatchInstrumented($candidateFiles, 'embedded_image:zbarimg');
            $processed += count($candidateFiles);

            if ($zbarResult['found']) {
                return [
                    'status' => self::STATUS_QR_FOUND,
                    'page_count' => $pageCount,
                    'qr_found' => true,
                    'decoded_content' => $zbarResult['content'],
                    'page_number' => $this->embeddedImagePageNumber($candidateFiles[0]),
                    'error' => null,
                    'decode_method' => $zbarResult['method'],
                    'render_dpi' => null,
                ];
            }

            // Batch gagal: coba ulang per gambar dengan pembesaran (upscale)
            // karena QR kecil/berkualitas rendah sering hanya terbaca setelah
            // diperbesar (mis. 228px hanya terbaca pada faktor 3x).
            foreach ($candidateFiles as $file) {
                $upscaleResult = $this->decodeZbarimgUpscaleRetry($file);
                if ($upscaleResult['found']) {
                    return [
                        'status' => self::STATUS_QR_FOUND,
                        'page_count' => $pageCount,
                        'qr_found' => true,
                        'decoded_content' => $upscaleResult['content'],
                        'page_number' => $this->embeddedImagePageNumber($file),
                        'error' => null,
                        'decode_method' => $upscaleResult['method'],
                        'render_dpi' => null,
                    ];
                }
            }

            if (! $allowZxingFallback || ! $this->zxingAvailable()) {
                return null;
            }
        }

        foreach ($candidateFiles as $file) {
            $this->currentImageIndex = $attempted;
            $attempted++;

            if ($hasZbar && count($candidateFiles) === 1) {
                $zbarResult = $this->decodeWithZbarimgInstrumented($file, 'embedded_image:zbarimg');
                if (! $zbarResult['found']) {
                    $zbarResult = $this->decodeZbarimgUpscaleRetry($file);
                }
                if ($zbarResult['found']) {
                    $processed++;

                    return [
                        'status' => self::STATUS_QR_FOUND,
                        'page_count' => $pageCount,
                        'qr_found' => true,
                        'decoded_content' => $zbarResult['content'],
                        'page_number' => $this->embeddedImagePageNumber($file),
                        'error' => null,
                        'decode_method' => $zbarResult['method'],
                        'render_dpi' => null,
                    ];
                }
            }

            if (! $allowZxingFallback || ! $this->zxingAvailable()) {
                $processed++;

                continue;
            }

            $imageBytes = @file_get_contents($file);

            if ($imageBytes === false) {
                $unreadable++;

                NibScreeningMetrics::log('qr_embedded_image', NibScreeningMetrics::start(), [
                    'image_index' => $this->currentImageIndex,
                    'image_bytes' => 0,
                    'image_width' => null,
                    'image_height' => null,
                    'image_found' => false,
                    'image_strategy_found' => null,
                    'image_unreadable' => true,
                    'stage' => 'qr_embedded_image',
                ]);

                continue;
            }

            $decoded = $this->decodeEmbeddedImageBytes($imageBytes);

            if ($decoded['unreadable']) {
                $unreadable++;
            } else {
                $processed++;
            }

            if ($decoded['found']) {
                return [
                    'status' => self::STATUS_QR_FOUND,
                    'page_count' => $pageCount,
                    'qr_found' => true,
                    'decoded_content' => $decoded['content'],
                    'page_number' => $this->embeddedImagePageNumber($file),
                    'error' => null,
                    'decode_method' => $decoded['method'],
                    'render_dpi' => null,
                ];
            }
        }

        return null;
    }

    /**
     * Catat ringkasan prescan embedded image: satu log per prescan, tercatat
     * juga untuk kondisi tidak ada gambar yang diekstrak, extraction gagal,
     * atau exception terjadi.
     *
     * @param  list<string>  $files  Daftar file yang diekstrak
     * @param  list<string>  $selectedFiles  Daftar file yang masuk pada prescan
     * @param  int  $attempted  Jumlah gambar yang masuk pada loop prescan
     * @param  int  $unreadable  Jumlah gambar yang gagal dibaca
     * @param  int  $processed  Jumlah gambar yang selesai di decoding (found atau tidak-found)
     * @param  bool  $qrFound  Apakah QR ditemukan
     * @param  string|null  $strategyThatFound  Strategi yang menemukan QR
     * @param  string  $stopReason  Alasan penghentian prescan
     */
    private function logEmbeddedPrescanSummary(
        array $files,
        array $selectedFiles,
        int $attempted,
        int $unreadable,
        int $processed,
        bool $qrFound,
        ?string $strategyThatFound,
        string $stopReason
    ): void {
        NibScreeningMetrics::log('qr_embedded_prescan_summary', NibScreeningMetrics::start(), [
            'total_images_extracted' => count($files),
            'total_images_selected' => count($selectedFiles),
            'total_images_attempted' => $attempted,
            'total_images_processed' => $processed,
            'total_images_unreadable' => $unreadable,
            'total_zxing_calls' => $this->embeddedZxingCalls,
            'qr_found' => $qrFound,
            'strategy_that_found' => $strategyThatFound,
            'stop_reason' => $stopReason,
        ]);
    }

    /**
     * Tentukan path binary pdfimages. Jika tidak dikonfigurasi eksplisit,
     * turunkan dari direktori pdftoppm agar tetap satu paket Poppler.
     */
    private function resolvePdfimagesBinary(): string
    {
        $configured = (string) config('nib.pdfimages_path', 'pdfimages');

        if ($this->binaryAvailable($configured)) {
            return $configured;
        }

        $pdftoppm = (string) config('nib.pdftoppm_path', 'pdftoppm');
        $directory = dirname($pdftoppm);

        if ($directory !== '.' && $directory !== '') {
            $candidate = $directory.DIRECTORY_SEPARATOR.'pdfimages'
                .(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');

            if ($this->binaryAvailable($candidate)) {
                return $candidate;
            }
        }

        return $configured;
    }

    /**
     * Decode QR dari satu gambar tertanam dengan strategi ringan (tanpa
     * rotasi/region) karena QR tertanam umumnya bersih dan berorientasi tegak.
     *
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function decodeEmbeddedImageBytes(string $imageBytes): array
    {
        $imageStart = NibScreeningMetrics::start();

        $gd = null;
        $scaled = null;
        $grayBase = null;
        $width = null;
        $height = null;
        $result = null;
        $foundStrategy = null;

        try {
            $gd = @imagecreatefromstring($imageBytes);

            if ($gd === false) {
                $gd = null;

                return ['found' => false, 'content' => null, 'unreadable' => true, 'method' => null];
            }

            $width = imagesx($gd);
            $height = imagesy($gd);
            $maxPixels = (int) config('nib.qr_max_pixels', 4000000);

            if ($maxPixels > 0 && ($width * $height) > $maxPixels) {
                $ratio = sqrt($maxPixels / ($width * $height));
                $newWidth = max(1, (int) floor($width * $ratio));
                $newHeight = max(1, (int) floor($height * $ratio));
                $candidate = imagescale($gd, $newWidth, $newHeight, IMG_BICUBIC);

                if ($candidate !== false) {
                    $scaled = $candidate;
                }
            }

            $work = $scaled ?? $gd;

            $result = $this->decodeGdImage($work, 0, 'embedded_image:original');
            if ($result['found']) {
                $foundStrategy = 'embedded_image:original';

                return $result;
            }

            $grayBase = $this->toGrayscale($work);
            $threshold = $this->copyGdImage($grayBase);
            @imagefilter($threshold, IMG_FILTER_CONTRAST, -100);
            $result = $this->decodeGdImage($threshold, 0, 'embedded_image:threshold');
            imagedestroy($threshold);
            if ($result['found']) {
                $foundStrategy = 'embedded_image:threshold';

                return $result;
            }

            $w = imagesx($work);
            $h = imagesy($work);

            if ($w <= 400 && $h <= 400) {
                foreach ($this->upscaleFactors() as $factor) {
                    $upscaled = imagescale($work, $w * $factor, $h * $factor, IMG_BICUBIC);
                    if ($upscaled === false) {
                        continue;
                    }

                    $result = $this->decodeGdImage($upscaled, 0, 'embedded_image:upscale_'.$factor.'x');
                    imagedestroy($upscaled);
                    if ($result['found']) {
                        $foundStrategy = 'embedded_image:upscale_'.$factor.'x';

                        return $result;
                    }
                }
            }

            return ['found' => false, 'content' => null, 'unreadable' => false, 'method' => null];
        } finally {
            NibScreeningMetrics::log('qr_embedded_image', $imageStart, [
                'image_index' => $this->currentImageIndex ?? -1,
                'image_bytes' => strlen($imageBytes),
                'image_width' => $width,
                'image_height' => $height,
                'image_found' => $result['found'] ?? false,
                'image_strategy_found' => $foundStrategy,
                'image_unreadable' => $result['unreadable'] ?? true,
                'stage' => 'qr_embedded_image',
            ]);

            if ($grayBase !== null) {
                imagedestroy($grayBase);
            }
            if ($scaled !== null) {
                imagedestroy($scaled);
            }
            if ($gd !== null) {
                imagedestroy($gd);
            }
        }
    }

    /**
     * Decode QR pada satu blob gambir dengan strategi bertahap:
     * asli -> preprocessing -> candidate regions.
     *
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function decodeImageBytesWithVariants(string $imageBytes, int $dpi, string $baseMethod): array
    {
        $gd = @imagecreatefromstring($imageBytes);

        if ($gd === false) {
            return ['found' => false, 'content' => null, 'unreadable' => true, 'method' => null];
        }

        $scaled = null;
        $maxPixels = (int) config('nib.qr_max_pixels', 4000000);

        if ($maxPixels > 0) {
            $width = imagesx($gd);
            $height = imagesy($gd);
            $pixels = $width * $height;

            if ($pixels > $maxPixels) {
                $ratio = sqrt($maxPixels / $pixels);
                $newWidth = max(1, (int) floor($width * $ratio));
                $newHeight = max(1, (int) floor($height * $ratio));
                $candidate = imagescale($gd, $newWidth, $newHeight, IMG_BICUBIC);

                if ($candidate !== false) {
                    $scaled = $candidate;
                }
            }
        }

        $work = $scaled ?? $gd;
        $deadline = $this->pageDeadline((int) config('nib.qr_page_time_budget', 120));

        try {
            return $this->decodeGdWithVariants($work, $dpi, $baseMethod, $deadline);
        } finally {
            if ($scaled !== null) {
                imagedestroy($scaled);
            }
            imagedestroy($gd);
        }
    }

    /**
     * Tentukan batas waktu decode untuk satu halaman/gambar.
     */
    private function pageDeadline(int $seconds): ?float
    {
        return $seconds > 0 ? microtime(true) + $seconds : null;
    }

    /**
     * Apakah anggaran waktu decode sudah habis.
     */
    private function timeBudgetExceeded(?float $deadline): bool
    {
        return $deadline !== null && microtime(true) >= $deadline;
    }

    /**
     * Strategi decoding bertahap pada GD image (diringkas untuk kecepatan).
     */
    private function decodeGdWithVariants(\GdImage $base, int $dpi, string $baseMethod, ?float $deadline = null): array
    {
        $unreadable = false;
        $w = imagesx($base);
        $h = imagesy($base);

        // Untuk render halaman penuh, prioritaskan crop region OSS terlebih dahulu
        // (ukuran ~4x lebih kecil -> ~4x lebih cepat di Zxing) sebelum full-page.
        if ($baseMethod === 'page_render' && $w >= 400 && $h >= 400) {
            $regionResult = $this->decodeCandidateRegions($base, $dpi, $baseMethod, $deadline);
            if ($regionResult !== null && $regionResult['found']) {
                return $regionResult;
            }
            if ($regionResult !== null && $regionResult['unreadable']) {
                $unreadable = true;
            }

            if ($this->timeBudgetExceeded($deadline)) {
                return ['found' => false, 'content' => null, 'unreadable' => $unreadable, 'method' => null];
            }
        }

        // 1. Asli
        $r = $this->decodeGdImage($base, $dpi, $baseMethod.':original');
        if ($r['found']) {
            return $r;
        }
        if ($r['unreadable']) {
            $unreadable = true;
        }

        if ($this->timeBudgetExceeded($deadline)) {
            return ['found' => false, 'content' => null, 'unreadable' => $unreadable, 'method' => null];
        }

        // 2. Threshold binarization (kontras ekstrem, langsung dari grayscale)
        $grayBase = $this->toGrayscale($base);
        try {
            $thrImg = $this->copyGdImage($grayBase);
            @imagefilter($thrImg, IMG_FILTER_CONTRAST, -100);
            $r = $this->decodeGdImage($thrImg, $dpi, $baseMethod.':threshold');
            imagedestroy($thrImg);
            if ($r['found']) {
                return $r;
            }
            if ($r['unreadable']) {
                $unreadable = true;
            }
        } finally {
            imagedestroy($grayBase);
        }

        if ($this->timeBudgetExceeded($deadline)) {
            return ['found' => false, 'content' => null, 'unreadable' => $unreadable, 'method' => null];
        }

        // 3. Candidate regions untuk non-page_render (atau gambar kecil)
        if ($baseMethod !== 'page_render' || $w < 400 || $h < 400) {
            $regionResult = $this->decodeCandidateRegions($base, $dpi, $baseMethod, $deadline);
            if ($regionResult !== null && $regionResult['found']) {
                return $regionResult;
            }
            if ($regionResult !== null && $regionResult['unreadable']) {
                $unreadable = true;
            }
        }

        if ($this->timeBudgetExceeded($deadline)) {
            return ['found' => false, 'content' => null, 'unreadable' => $unreadable, 'method' => null];
        }

        // 4. Pembesaran (upscale) hanya pada gambar kecil
        if ($w <= 800 && $h <= 800) {
            // Batas keamanan piksel hasil upscale (zxing lambat pada gambar raksasa).
            $maxUpscaledPixels = 6000000;
            foreach ($this->upscaleFactors() as $factor) {
                if (($w * $factor) * ($h * $factor) > $maxUpscaledPixels) {
                    break;
                }

                $upscaled = imagescale($base, $w * $factor, $h * $factor, IMG_BICUBIC);
                if ($upscaled === false) {
                    continue;
                }

                $r = $this->decodeGdImage($upscaled, $dpi, $baseMethod.':upscale_'.$factor.'x');
                imagedestroy($upscaled);
                if ($r['found']) {
                    return $r;
                }
                if ($r['unreadable']) {
                    $unreadable = true;
                }
            }
        }

        // 5. Rotasi (orientasi) - coba 90/180/270
        foreach ([90, 180, 270] as $angle) {
            if ($this->timeBudgetExceeded($deadline)) {
                return ['found' => false, 'content' => null, 'unreadable' => $unreadable, 'method' => null];
            }

            $rotated = imagerotate($base, $angle, 0);
            if ($rotated !== false) {
                $r = $this->decodeGdImage($rotated, $dpi, $baseMethod.':rotate_'.$angle);
                imagedestroy($rotated);
                if ($r['found']) {
                    return $r;
                }
                if ($r['unreadable']) {
                    $unreadable = true;
                }
            }
        }

        return [
            'found' => false,
            'content' => null,
            'unreadable' => $unreadable,
            'method' => null,
        ];
    }

    /**
     * Decode candidate regions (grid 2x2 dengan overlap), diprioritaskan dari
     * kanan bawah dan kiri bawah sesuai tata letak standar dokumen NIB OSS.
     */
    private function decodeCandidateRegions(\GdImage $base, int $dpi, string $baseMethod, ?float $deadline = null): ?array
    {
        $w = imagesx($base);
        $h = imagesy($base);

        $cols = 2;
        $rows = 2;
        $overlap = 0.4;

        $tileW = (int) ceil($w / $cols * (1 + $overlap));
        $tileH = (int) ceil($h / $rows * (1 + $overlap));
        $stepX = max(1, (int) floor($w / $cols));
        $stepY = max(1, (int) floor($h / $rows));

        $unreadable = false;
        // Urutan prioritas OSS: kanan bawah, kiri bawah, kanan atas, kiri atas.
        $order = [[1, 1], [1, 0], [0, 1], [0, 0]];

        foreach ($order as [$ri, $ci]) {
            $x = $ci * $stepX;
            $y = $ri * $stepY;
            $x2 = min($w, $x + $tileW);
            $y2 = min($h, $y + $tileH);
            $rw = $x2 - $x;
            $rh = $y2 - $y;
            if ($rw < 40 || $rh < 40) {
                continue;
            }

            if ($this->timeBudgetExceeded($deadline)) {
                return $unreadable
                    ? ['found' => false, 'content' => null, 'unreadable' => true, 'method' => null]
                    : null;
            }

            $crop = imagecreatetruecolor($rw, $rh);
            imagecopy($crop, $base, 0, 0, $x, $y, $rw, $rh);

            $r = $this->decodeGdImage($crop, $dpi, $baseMethod.':region');
            imagedestroy($crop);

            if ($r['found']) {
                return $r;
            }
            if ($r['unreadable']) {
                $unreadable = true;
            }
        }

        return $unreadable
            ? ['found' => false, 'content' => null, 'unreadable' => true, 'method' => null]
            : null;
    }

    /**
     * Decode satu GD image dengan Zxing, sambil mencatat durasi per strategi.
     */
    private function decodeGdImage(\GdImage $gd, int $dpi, string $method): array
    {
        $isEmbeddedImage = str_starts_with($method, 'embedded_image:');
        if ($isEmbeddedImage) {
            $this->embeddedZxingCalls++;
        }

        $startedAt = NibScreeningMetrics::start();
        $result = $this->runZxingDecode($gd, $method);

        $strategyContext = [
            'strategy' => $method,
            'found' => $result['found'],
            'unreadable' => $result['unreadable'],
        ];
        if ($isEmbeddedImage && $this->currentImageIndex !== null) {
            $strategyContext['image_index'] = $this->currentImageIndex;
        }

        NibScreeningMetrics::log('qr_strategy', $startedAt, $strategyContext);

        return $result;
    }

    /**
     * Jalankan Zxing pada satu GD image (tanpa instrumentasi).
     *
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function runZxingDecode(\GdImage $gd, string $method): array
    {
        try {
            $reader = new QrReader($gd, QrReader::SOURCE_TYPE_RESOURCE, false);
            $reader->decode();

            $result = $reader->getResult();

            if ($result !== false && $result !== null && method_exists($result, 'getText')) {
                $content = $result->getText();

                if ($content !== null && $content !== '') {
                    return ['found' => true, 'content' => $content, 'unreadable' => false, 'method' => $method];
                }
            }

            return ['found' => false, 'content' => null, 'unreadable' => false, 'method' => null];
        } catch (\InvalidArgumentException $e) {
            return ['found' => false, 'content' => null, 'unreadable' => true, 'method' => null];
        } catch (\Throwable $e) {
            return ['found' => false, 'content' => null, 'unreadable' => true, 'method' => null];
        }
    }

    /**
     * Daftar metadata gambar tertanam via `pdfimages -list` (<10 ms).
     * Mengembalikan null jika perintah gagal atau output tidak berformat standar
     * (mis. fake binary di pengujian), sehingga pemanggil bisa fallback penuh.
     *
     * @return list<array{page: int, num: int, type: string, width: int, height: int}>|null
     */
    private function listEmbeddedImages(string $pdfimagesBin, string $pdfPath): ?array
    {
        try {
            $process = new Process([$pdfimagesBin, '-list', $pdfPath]);
            $process->setTimeout(15);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $output = $process->getOutput();
            if (! is_string($output) || trim($output) === '') {
                return null;
            }

            $lines = preg_split('/\r\n|\r|\n/', $output) ?: [];
            $hasHeader = false;
            $items = [];

            foreach ($lines as $line) {
                if (preg_match('/^\s*page\s+num\s+type\s+width\s+height/i', $line)) {
                    $hasHeader = true;

                    continue;
                }

                if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\S+)\s+(\d+)\s+(\d+)\s+/', $line, $m)) {
                    $items[] = [
                        'page' => (int) $m[1],
                        'num' => (int) $m[2],
                        'type' => strtolower($m[3]),
                        'width' => (int) $m[4],
                        'height' => (int) $m[5],
                    ];
                }
            }

            return $hasHeader ? $items : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Cocokkan file hasil `pdfimages -png -p` (pola `emb-<page>-<num>.png`)
     * dengan urutan kandidat terbaik dari `listEmbeddedImages`.
     *
     * @param  list<string>  $files
     * @param  list<array{page: int, num: int, type: string, width: int, height: int}>  $candidates
     * @return list<string>
     */
    private function matchEmbeddedCandidateFiles(array $files, array $candidates, int $maxImages): array
    {
        $byPageNum = [];
        foreach ($files as $file) {
            if (preg_match('/-(\d+)-(\d+)\.png$/i', basename($file), $m)) {
                $key = ((int) $m[1]).':'.((int) $m[2]);
                $byPageNum[$key] = $file;
            }
        }

        $matched = [];
        foreach ($candidates as $cand) {
            $key = $cand['page'].':'.$cand['num'];
            if (isset($byPageNum[$key])) {
                $matched[] = $byPageNum[$key];
            }
        }

        if (count($matched) === 0) {
            return $maxImages > 0 ? array_slice($files, 0, $maxImages) : $files;
        }

        return $maxImages > 0 ? array_slice($matched, 0, $maxImages) : $matched;
    }

    /**
     * Fast-crop fallback untuk zbarimg pada pojok kanan bawah & kiri bawah OSS.
     */
    private function decodeZbarimgPriorityRegions(string $imagePath): ?array
    {
        if (! extension_loaded('gd')) {
            return null;
        }

        $bytes = @file_get_contents($imagePath);
        if ($bytes === false) {
            return null;
        }

        $gd = @imagecreatefromstring($bytes);
        if ($gd === false) {
            return null;
        }

        $cropDir = $this->createTempDir();
        try {
            $w = imagesx($gd);
            $h = imagesy($gd);
            $tileW = (int) ceil($w * 0.65);
            $tileH = (int) ceil($h * 0.65);

            // Kanan bawah, lalu kiri bawah
            $coords = [
                [max(0, $w - $tileW), max(0, $h - $tileH)],
                [0, max(0, $h - $tileH)],
            ];

            $cropPaths = [];
            foreach ($coords as $idx => [$x, $y]) {
                $rw = min($tileW, $w - $x);
                $rh = min($tileH, $h - $y);
                if ($rw < 60 || $rh < 60) {
                    continue;
                }

                $crop = imagecreatetruecolor($rw, $rh);
                imagecopy($crop, $gd, 0, 0, $x, $y, $rw, $rh);
                $cropPath = $cropDir.DIRECTORY_SEPARATOR.'zbar_crop_'.$idx.'.jpg';
                imagejpeg($crop, $cropPath, 90);
                imagedestroy($crop);
                $cropPaths[] = $cropPath;
            }

            if (count($cropPaths) > 0) {
                $res = $this->decodeWithZbarimgBatchInstrumented($cropPaths, 'page_render:zbarimg_region');
                if ($res['found']) {
                    return $res;
                }
            }

            return null;
        } finally {
            imagedestroy($gd);
            $this->cleanupTempDir($cropDir);
        }
    }

    /**
     * Jalankan zbarimg untuk satu gambar dengan pencatatan metrik `qr_strategy`.
     *
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function decodeWithZbarimgInstrumented(string $imagePath, string $method): array
    {
        return $this->decodeWithZbarimgBatchInstrumented([$imagePath], $method);
    }

    /**
     * Jalankan zbarimg secara batch untuk satu atau lebih gambar dalam satu proses.
     *
     * @param  list<string>  $imagePaths
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function decodeWithZbarimgBatchInstrumented(array $imagePaths, string $method): array
    {
        $startedAt = NibScreeningMetrics::start();
        $result = $this->runZbarimgBatchDecode($imagePaths, $method);

        $strategyContext = [
            'strategy' => $method,
            'found' => $result['found'],
            'unreadable' => $result['unreadable'],
            'batch_size' => count($imagePaths),
        ];
        if (str_starts_with($method, 'embedded_image:') && $this->currentImageIndex !== null) {
            $strategyContext['image_index'] = $this->currentImageIndex;
        }

        NibScreeningMetrics::log('qr_strategy', $startedAt, $strategyContext);

        return $result;
    }

    /**
     * Dekode QR menggunakan native binary `zbarimg` (~5-30 ms).
     *
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function runZbarimgDecode(string $imagePath, string $method): array
    {
        return $this->runZbarimgBatchDecode([$imagePath], $method);
    }

    /**
     * Dekode QR menggunakan native binary `zbarimg` (~5-30 ms) untuk satu atau lebih file.
     *
     * @param  list<string>  $imagePaths
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function runZbarimgBatchDecode(array $imagePaths, string $method): array
    {
        if (count($imagePaths) === 0) {
            return ['found' => false, 'content' => null, 'unreadable' => false, 'method' => null];
        }

        $zbarimgBin = $this->resolveZbarimgBinary();

        try {
            $process = new Process(array_merge([
                $zbarimgBin,
                '--raw',
                '-q',
                '--oneshot',
                '-Sdisable',
                '-Sqrcode.enable',
            ], $imagePaths));
            $process->setTimeout(10);
            $process->run();

            // Saat batch berisi gambar tanpa QR + gambar ber-QR, zbarimg tetap
            // menulis hasil ke stdout meski exit code bisa 4 (sebagian tanpa QR).
            if ($process->isSuccessful() || $process->getExitCode() === 4) {
                $content = trim($process->getOutput());
                if ($content !== '') {
                    return [
                        'found' => true,
                        'content' => $content,
                        'unreadable' => false,
                        'method' => $method,
                    ];
                }
            }

            return ['found' => false, 'content' => null, 'unreadable' => false, 'method' => null];
        } catch (\Throwable $e) {
            return ['found' => false, 'content' => null, 'unreadable' => false, 'method' => null];
        }
    }

    /**
     * Faktor pembesaran yang dicoba berurutan (mulai dari konfigurasi).
     *
     * @return list<int>
     */
    private function upscaleFactors(): array
    {
        $base = max(2, (int) config('nib.qr_upscale_factor', 2));
        $factors = array_values(array_unique([$base, $base + 1, $base + 2]));
        sort($factors);

        return $factors;
    }

    /**
     * Coba decode ulang satu gambar tertanam kecil dengan zbarimg setelah
     * diperbesar pada beberapa faktor. QR kecil (mis. 228px) sering hanya
     * terbaca pada faktor tertentu (mis. 3x), bukan 2x maupun 4x.
     *
     * @return array{found: bool, content: string|null, unreadable: bool, method: string|null}
     */
    private function decodeZbarimgUpscaleRetry(string $imagePath): array
    {
        $notFound = ['found' => false, 'content' => null, 'unreadable' => false, 'method' => null];

        if (! extension_loaded('gd')) {
            return $notFound;
        }

        $bytes = @file_get_contents($imagePath);
        if ($bytes === false) {
            return $notFound;
        }

        $gd = @imagecreatefromstring($bytes);
        if ($gd === false) {
            return $notFound;
        }

        try {
            $w = imagesx($gd);
            $h = imagesy($gd);

            // Hanya gambar kecil: QR tertanam umumnya <= 400px, sedangkan
            // gambar besar (stempel/foto) tidak efisien diperbesar.
            if ($w < 40 || $h < 40 || max($w, $h) > 500) {
                return $notFound;
            }

            $tempDir = $this->createTempDir();
            try {
                foreach ($this->upscaleFactors() as $factor) {
                    $scaled = imagescale($gd, $w * $factor, $h * $factor, IMG_BICUBIC);
                    if ($scaled === false) {
                        continue;
                    }

                    $scaledPath = $tempDir.DIRECTORY_SEPARATOR.'upscale_'.$factor.'x.png';
                    imagepng($scaled, $scaledPath);
                    imagedestroy($scaled);

                    $result = $this->decodeWithZbarimgInstrumented($scaledPath, 'embedded_image:upscale_'.$factor.'x');
                    if ($result['found']) {
                        return $result;
                    }
                }

                return $notFound;
            } finally {
                $this->cleanupTempDir($tempDir);
            }
        } finally {
            imagedestroy($gd);
        }
    }

    /**
     * Konversi GD image ke grayscale (clone baru).
     */
    private function toGrayscale(\GdImage $src): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $dst = imagecreatetruecolor($w, $h);
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
        @imagefilter($dst, IMG_FILTER_GRAYSCALE);

        return $dst;
    }

    /**
     * Buat salinan independen dari GD image sehingga salinan dapat dimodifikasi
     * (mis. filter kontras/threshold) tanpa memengaruhi objek sumber grayscale
     * dasar yang masih dibutuhkan strategi berikutnya.
     */
    private function copyGdImage(\GdImage $src): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $dst = imagecreatetruecolor($w, $h);
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);

        return $dst;
    }

    /**
     * Binarisasi (threshold) GD image.
     */
    private function thresholdImage(\GdImage $src, int $threshold): \GdImage
    {
        $w = imagesx($src);
        $h = imagesy($src);
        $gray = $this->toGrayscale($src);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($gray, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $lum = (int) round(($r + $g + $b) / 3);
                $color = $lum >= $threshold ? 0xFFFFFF : 0x000000;
                imagesetpixel($gray, $x, $y, $color);
            }
        }

        return $gray;
    }

    /**
     * Ekstrak nomor halaman dari nama file gambir hasil pdftoppm (page-N.png).
     */
    private function imagePageNumber(string $path): int
    {
        $basename = basename($path);

        if (preg_match('/page-(\d+)\.png$/i', $basename, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Ekstrak nomor halaman dari nama file hasil pdfimages -p (emb-001-003.png
     * atau emb_p1-001-003.png).
     */
    private function embeddedImagePageNumber(string $path): int
    {
        $basename = basename($path);

        if (preg_match('/emb(?:_p\d+)?-(\d+)-\d+\.png$/i', $basename, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Buat direktori sementara yang aman dan unik (bukan dari nama file pengguna).
     */
    private function createTempDir(): string
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cafe_nib_qr_'.uniqid('', true);

        @mkdir($dir, 0700, true);

        return $dir;
    }

    /**
     * Bersihkan direktori sementara dan seluruh isinya dalam kondisi sukses
     * maupun gagal/exception.
     */
    private function cleanupTempDir(?string $dir): void
    {
        if (! $dir || ! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($dir);
    }

    private function failedResult(string $error, ?int $pageCount, ?bool $qrFound): array
    {
        return [
            'status' => self::STATUS_QR_FAILED,
            'page_count' => $pageCount,
            'qr_found' => $qrFound,
            'decoded_content' => null,
            'page_number' => null,
            'error' => $error,
            'decode_method' => null,
            'render_dpi' => null,
        ];
    }

    private function invalidDocumentResult(string $error): array
    {
        return [
            'status' => self::STATUS_INVALID_DOCUMENT,
            'page_count' => null,
            'qr_found' => null,
            'decoded_content' => null,
            'page_number' => null,
            'error' => $error,
            'decode_method' => null,
            'render_dpi' => null,
        ];
    }

    private function unavailableResult(string $error): array
    {
        return [
            'status' => self::STATUS_QR_UNAVAILABLE,
            'page_count' => null,
            'qr_found' => null,
            'decoded_content' => null,
            'page_number' => null,
            'error' => $error,
            'decode_method' => null,
            'render_dpi' => null,
        ];
    }

    private function unreadableResult(string $error, ?int $pageCount): array
    {
        return [
            'status' => self::STATUS_QR_UNREADABLE,
            'page_count' => $pageCount,
            'qr_found' => false,
            'decoded_content' => null,
            'page_number' => null,
            'error' => $error,
            'decode_method' => null,
            'render_dpi' => null,
        ];
    }
}

<?php

namespace App\Services\Nib;

use App\Models\Nib;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\Process;

/**
 * Ekstraksi teks dari dokumen NIB (PDF digital) yang disimpan di private storage.
 *
 * Komponen ini hanya bertanggung jawab atas ekstraksi teks PDF dan klasifikasi
 * hasil ekstraksi. Tidak melakukan OCR, QR decoding, validasi URL OSS,
 * structural comparison, atau keputusan status screening.
 */
class NibPdfExtractorService
{
    /**
     * Status ekstraksi yang可能.
     */
    public const STATUS_TEXT_EXTRACTED = 'TEXT_EXTRACTED';
    public const STATUS_OCR_REQUIRED = 'OCR_REQUIRED';
    public const STATUS_INVALID_PDF = 'INVALID_PDF';
    public const STATUS_EXTRACTION_FAILED = 'EXTRACTION_FAILED';

    /**
     * Ukuran maksimal file PDF yang dapat diproses (5 MB).
     */
    private const MAX_FILE_SIZE_BYTES = 5 * 1024 * 1024;

    /**
     * Jumlah maksimal halaman yang dapat diproses.
     */
    private const MAX_PAGE_COUNT = 50;

    /**
     * Disk penyimpanan yang digunakan untuk dokumen NIB privat.
     */
    private const STORAGE_DISK = 'local';

    /**
     * Ekstrak teks dari dokumen NIB yang dimiliki oleh record NIB.
     *
     * @param  string $id_nib  Primary key record NIB (bukan path file sembarang)
     * @return array{
     *     status: string,
     *     page_count: int|null,
     *     has_extractable_text: bool|null,
     *     pages: list<array{page: int, text: string}>|null,
     *     full_text: string|null,
     *     error: string|null
     * }
     */
    public function extract(string $id_nib): array
    {
        // Ambil record NIB dari konteks atau database (tidak menerima path file sembarang)
        $nib = NibDocumentContext::get($id_nib, 'nib') ?? Nib::where('id_nib', $id_nib)->first();

        if (!$nib) {
            return $this->failedResult('Record NIB tidak ditemukan.');
        }

        $path = $nib->dokumen_nib;

        if (!$path) {
            return $this->failedResult('Dokumen NIB tidak tersedia.');
        }

        $fileContents = NibDocumentContext::get($id_nib, 'file_contents');
        if ($fileContents === null) {
            // Validasi file ada di private storage
            if (!Storage::disk(self::STORAGE_DISK)->exists($path)) {
                return $this->failedResult('Berkas dokumen NIB tidak ditemukan di private storage.');
            }

            // Validasi ukuran file
            $fileSize = Storage::disk(self::STORAGE_DISK)->size($path);
            if ($fileSize === false || $fileSize > self::MAX_FILE_SIZE_BYTES) {
                return $this->failedResult('File terlalu besar untuk diproses.');
            }

            // Baca isi file
            $fileContents = Storage::disk(self::STORAGE_DISK)->get($path);

            if ($fileContents === false) {
                return $this->failedResult('Gagal membaca berkas dari private storage.');
            }

            NibDocumentContext::set($id_nib, 'file_contents', $fileContents);
        }

        // Validasi header PDF
        if (! $this->isValidPdfHeader($fileContents)) {
            return $this->invalidPdfResult('File bukan PDF yang didukung.');
        }

        // Jalur cepat: Poppler pdftotext (~10-40 ms) jika tersedia, fallback ke Smalot\PdfParser.
        $nativeResult = $this->extractWithPdftotext($id_nib, $fileContents);
        if ($nativeResult !== null) {
            return $nativeResult;
        }

        // Ekstrak teks menggunakan Smalot PdfParser
        try {
            $parser = new Parser();
            $pdf = $parser->parseContent($fileContents);

            $pages = $pdf->getPages();
            $pageCount = count($pages);

            if ($pageCount === 0) {
                return $this->invalidPdfResult('PDF tidak memiliki halaman.');
            }

            if ($pageCount > self::MAX_PAGE_COUNT) {
                return $this->failedResult('PDF melebihi batas jumlah halaman yang dapat diproses.');
            }

            $extractedPages = [];
            $fullTextParts = [];
            $hasExtractableText = false;

            foreach ($pages as $page) {
                // Smalot getPageNumber() bersifat 0-based; normalisasi ke 1-based
                // agar konsisten dengan nomor halaman Poppler/OCR.
                $pageNumber = $page->getPageNumber() + 1;
                $text = $page->getText() ?? '';

                $extractedPages[] = [
                    'page' => $pageNumber,
                    'text' => $text,
                ];

                if (trim($text) !== '') {
                    $hasExtractableText = true;
                }

                $fullTextParts[] = $text;
            }

            $fullText = implode("\n", $fullTextParts);

            if ($hasExtractableText) {
                return [
                    'status' => self::STATUS_TEXT_EXTRACTED,
                    'page_count' => $pageCount,
                    'has_extractable_text' => true,
                    'pages' => $extractedPages,
                    'full_text' => $fullText,
                    'error' => null,
                ];
            }

            // PDF valid dan dapat dibaca, tetapi tidak ada teks yang cukup
            return [
                'status' => self::STATUS_OCR_REQUIRED,
                'page_count' => $pageCount,
                'has_extractable_text' => false,
                'pages' => $extractedPages,
                'full_text' => '',
                'error' => null,
            ];
        } catch (\Throwable $e) {
            // Log error teknis untuk debugging, jangan kirim ke pengguna
            \Illuminate\Support\Facades\Log::error('PDF extraction failed', [
                'id_nib' => $id_nib,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            return $this->failedResult('Gagal mengekstrak teks dari PDF.');
        }
    }

    /**
     * Ekstrak teks cepat menggunakan Poppler `pdftotext` (~10-40 ms).
     * Mengembalikan null jika binary tidak tersedia atau gagal sehingga
     * pemanggil otomatis fallback ke Smalot\PdfParser.
     */
    private function extractWithPdftotext(string $idNib, string $fileContents): ?array
    {
        $pdftotextBin = $this->resolvePdftotextBinary();
        if (! NibDocumentContext::binaryAvailable($pdftotextBin)) {
            return null;
        }

        $tempFile = null;

        try {
            $sharedDir = NibDocumentContext::getOrCreateTempDir($idNib);
            if ($sharedDir !== null) {
                $pdfPath = NibDocumentContext::get($idNib, 'pdf_path');
                if (! is_string($pdfPath) || ! is_file($pdfPath)) {
                    $pdfPath = $sharedDir . DIRECTORY_SEPARATOR . 'source.pdf';
                    file_put_contents($pdfPath, $fileContents);
                    NibDocumentContext::set($idNib, 'pdf_path', $pdfPath);
                }
            } else {
                $tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'nib_txt_' . uniqid('', true) . '.pdf';
                file_put_contents($tempFile, $fileContents);
                $pdfPath = $tempFile;
            }

            $process = new Process([
                $pdftotextBin,
                '-layout',
                '-enc', 'UTF-8',
                $pdfPath,
                '-',
            ]);
            $process->setTimeout(30);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            $output = $process->getOutput();
            $rawPages = explode("\f", $output);
            if (count($rawPages) > 1 && end($rawPages) === '') {
                array_pop($rawPages);
            }

            $pageCount = count($rawPages);
            if ($pageCount === 0) {
                return null;
            }

            if ($pageCount > self::MAX_PAGE_COUNT) {
                return $this->failedResult('PDF melebihi batas jumlah halaman yang dapat diproses.');
            }

            NibDocumentContext::set($idNib, 'page_count', $pageCount);

            $extractedPages = [];
            $fullTextParts = [];
            $hasExtractableText = false;

            foreach ($rawPages as $idx => $text) {
                $extractedPages[] = [
                    'page' => $idx + 1,
                    'text' => $text,
                ];

                if (trim($text) !== '') {
                    $hasExtractableText = true;
                }

                $fullTextParts[] = $text;
            }

            $fullText = implode("\n", $fullTextParts);

            if ($hasExtractableText) {
                return [
                    'status' => self::STATUS_TEXT_EXTRACTED,
                    'page_count' => $pageCount,
                    'has_extractable_text' => true,
                    'pages' => $extractedPages,
                    'full_text' => $fullText,
                    'error' => null,
                ];
            }

            // Jika pdftotext tidak menemukan teks (mis. PDF sintetis atau scan),
            // kembalikan null agar Smalot\PdfParser ikut memeriksa sebelum memicu OCR.
            return null;
        } catch (\Throwable $e) {
            return null;
        } finally {
            if ($tempFile !== null && is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    private function resolvePdftotextBinary(): string
    {
        $configured = (string) config('nib.pdftotext_path', 'pdftotext');

        if ($configured !== '' && $configured !== 'pdftotext') {
            return $configured;
        }

        $pdftoppm = (string) config('nib.pdftoppm_path', 'pdftoppm');
        if ($pdftoppm !== '' && (str_contains($pdftoppm, '/') || str_contains($pdftoppm, '\\'))) {
            $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';
            $sibling = dirname($pdftoppm) . DIRECTORY_SEPARATOR . 'pdftotext' . $ext;
            if (is_file($sibling)) {
                return $sibling;
            }
        }

        return $configured !== '' ? $configured : 'pdftotext';
    }

    /**
     * Buat hasil ekstraksi gagal.
     */
    private function failedResult(string $error): array
    {
        return [
            'status' => self::STATUS_EXTRACTION_FAILED,
            'page_count' => null,
            'has_extractable_text' => null,
            'pages' => null,
            'full_text' => null,
            'error' => $error,
        ];
    }

    /**
     * Buat hasil PDF tidak valid.
     */
    private function invalidPdfResult(string $error): array
    {
        return [
            'status' => self::STATUS_INVALID_PDF,
            'page_count' => null,
            'has_extractable_text' => null,
            'pages' => null,
            'full_text' => null,
            'error' => $error,
        ];
    }

    /**
     * Validasi header PDF (%PDF-).
     */
    private function isValidPdfHeader(string $contents): bool
    {
        return str_starts_with($contents, '%PDF-');
    }
}

<?php

namespace App\Services\Nib;

use App\Models\Nib;

/**
 * Konteks dokumen dan cache binary dalam satu proses/run screening NIB.
 *
 * Menghindari query DB berulang, pembacaan ulang file dari storage,
 * penulisan ulang source.pdf, pemanggilan pdfinfo/pdftoppm ganda, serta
 * pengecekan where/which berulang antar service (PdfExtractor, Ocr, QrDecoder).
 */
final class NibDocumentContext
{
    /** @var array<string, array<string, mixed>> */
    private static array $contexts = [];

    /** @var array<string, bool> */
    private static array $binaryCache = [];

    public static function begin(string $idNib, ?Nib $nib = null): void
    {
        self::$contexts[$idNib] = [
            'nib' => $nib,
            'file_contents' => null,
            'pdf_path' => null,
            'page_count' => null,
            'rendered_pages' => [],
            'temp_dir' => null,
        ];
    }

    public static function has(string $idNib): bool
    {
        return isset(self::$contexts[$idNib]);
    }

    public static function get(string $idNib, string $key, mixed $default = null): mixed
    {
        return self::$contexts[$idNib][$key] ?? $default;
    }

    public static function set(string $idNib, string $key, mixed $value): void
    {
        if (! isset(self::$contexts[$idNib])) {
            return;
        }

        self::$contexts[$idNib][$key] = $value;
    }

    /**
     * Dapatkan direktori sementara bersama untuk dokumen ini (dibuat malas).
     */
    public static function getOrCreateTempDir(string $idNib): ?string
    {
        if (! isset(self::$contexts[$idNib])) {
            return null;
        }

        $dir = self::$contexts[$idNib]['temp_dir'] ?? null;
        if (is_string($dir) && is_dir($dir)) {
            return $dir;
        }

        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nib_ctx_'.uniqid('', true);
        if (! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            return null;
        }

        self::$contexts[$idNib]['temp_dir'] = $dir;

        return $dir;
    }

    /**
     * Simpan daftar halaman ter-render untuk DPI tertentu agar bisa dipakai ulang.
     *
     * @param  array<int, string>  $pages  Map 1-based page_number => image_path
     */
    public static function setRenderedPages(string $idNib, int $dpi, array $pages): void
    {
        if (! isset(self::$contexts[$idNib])) {
            return;
        }

        self::$contexts[$idNib]['rendered_pages'][$dpi] = $pages;
    }

    /**
     * @return array<int, string>|null
     */
    public static function getRenderedPages(string $idNib, int $dpi): ?array
    {
        $pages = self::$contexts[$idNib]['rendered_pages'][$dpi] ?? null;

        return is_array($pages) ? $pages : null;
    }

    public static function end(string $idNib): void
    {
        $dir = self::$contexts[$idNib]['temp_dir'] ?? null;
        unset(self::$contexts[$idNib]);

        if (is_string($dir) && is_dir($dir)) {
            self::cleanupDir($dir);
        }
    }

    /**
     * Cek ketersediaan binary eksternal dengan cache memori proses worker.
     */
    public static function binaryAvailable(string $binary): bool
    {
        if ($binary === '') {
            return false;
        }

        if (array_key_exists($binary, self::$binaryCache)) {
            return self::$binaryCache[$binary];
        }

        $available = false;
        if (file_exists($binary) && is_file($binary)) {
            $available = is_executable($binary) || PHP_OS_FAMILY === 'Windows';
        } else {
            $cmd = PHP_OS_FAMILY === 'Windows'
                ? 'where '.escapeshellarg($binary).' 2>nul'
                : 'which '.escapeshellarg($binary).' 2>/dev/null';

            $output = shell_exec($cmd);
            $available = is_string($output) && trim($output) !== '';
        }

        self::$binaryCache[$binary] = $available;

        return $available;
    }

    public static function clearBinaryCache(): void
    {
        self::$binaryCache = [];
    }

    private static function cleanupDir(string $dir): void
    {
        $items = @scandir($dir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir.DIRECTORY_SEPARATOR.$item;
                if (is_dir($path)) {
                    self::cleanupDir($path);
                } else {
                    @unlink($path);
                }
            }
        }

        @rmdir($dir);
    }
}

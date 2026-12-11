<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Exception;
use finfo;

/**
 * Verwaltet den geschützten Speicherort für Tagebuch-Fotos unter storage/dog/journal/
 * inklusive serverseitiger Skalierung (max. 1280 px) und sicherer Bereinigung beim Löschen.
 */
class JournalPhotoStorageService
{
    private const MAX_UPLOAD_BYTES = 5 * 1024 * 1024; // 5 MB Roh-Upload-Limit
    private const MAX_DIMENSION_PX = 1280;
    private const JPEG_QUALITY = 82;

    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private string $storageDir;

    public function __construct(?string $storageDir = null)
    {
        $this->storageDir = $storageDir ?? (dirname(__DIR__, 2) . '/storage/dog/journal');
    }

    /**
     * Speichert ein Base64-kodiertes Foto platzsparend (skaliert auf max. 1280 px)
     * und löscht auf Wunsch eine vorherige Bilddatei.
     *
     * @throws Exception
     */
    public function saveBase64Photo(string $base64Data, ?string $previousFilename = null): string
    {
        $cleanBase64 = preg_replace('/^data:image\/[a-zA-Z0-9.+-]+;base64,/', '', trim($base64Data));
        $binary = base64_decode((string)$cleanBase64, true);

        if (!is_string($binary) || $binary === '') {
            throw new Exception('Ungültige Bilddaten.');
        }

        if (strlen($binary) > self::MAX_UPLOAD_BYTES) {
            throw new Exception('Das Foto ist zu groß (maximal 5 MB erlaubt).');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)$finfo->buffer($binary);

        if (!isset(self::ALLOWED_MIMES[$detectedMime])) {
            throw new Exception('Es sind nur JPG-, PNG- oder WebP-Fotos erlaubt.');
        }

        if (!is_dir($this->storageDir) && !mkdir($this->storageDir, 0755, true) && !is_dir($this->storageDir)) {
            throw new Exception('Speicherverzeichnis für Tagebuch-Fotos konnte nicht erstellt werden.');
        }

        $processed = $this->resizeToCompactJpeg($binary);
        if ($processed !== null) {
            $binaryToWrite = $processed;
            $ext = 'jpg';
        } else {
            $binaryToWrite = $binary;
            $ext = self::ALLOWED_MIMES[$detectedMime];
        }

        $filename = 'journal_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $targetPath = $this->storageDir . '/' . $filename;

        if (file_put_contents($targetPath, $binaryToWrite) === false) {
            throw new Exception('Tagebuch-Foto konnte nicht gespeichert werden.');
        }

        if ($previousFilename !== null && $previousFilename !== '') {
            $this->deleteFile($previousFilename);
        }

        return $filename;
    }

    /**
     * Löscht eine gespeicherte Tagebuch-Bilddatei sicher, damit keine Dateileichen bleiben.
     */
    public function deleteFile(?string $filename): void
    {
        if ($filename === null || trim($filename) === '') {
            return;
        }
        $path = $this->resolveExistingPath($filename);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Prüft den Dateinamen gegen Whitelist und liefert Pfad + MIME-Typ zurück.
     *
     * @return array{path: string, mime: string}|null
     */
    public function getFileForDelivery(string $filename): ?array
    {
        $path = $this->resolveExistingPath($filename);
        if ($path === null || !is_file($path)) {
            return null;
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($path);
        if (!isset(self::ALLOWED_MIMES[$mime])) {
            return null;
        }

        return [
            'path' => $path,
            'mime' => $mime,
        ];
    }

    /**
     * Skaliert das Bild serverseitig via GD auf max. 1280 px Kantenlänge und speichert als kompaktes JPEG.
     */
    private function resizeToCompactJpeg(string $binary): ?string
    {
        if (!extension_loaded('gd') || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return null;
        }

        $src = @imagecreatefromstring($binary);
        if ($src === false) {
            return null;
        }

        $origW = imagesx($src);
        $origH = imagesy($src);
        if ($origW <= 0 || $origH <= 0) {
            imagedestroy($src);
            return null;
        }

        $ratio = min(self::MAX_DIMENSION_PX / $origW, self::MAX_DIMENSION_PX / $origH, 1.0);
        $targetW = max(1, (int)round($origW * $ratio));
        $targetH = max(1, (int)round($origH * $ratio));

        $dst = imagecreatetruecolor($targetW, $targetH);
        if ($dst === false) {
            imagedestroy($src);
            return null;
        }

        // Weißer Hintergrund für transparente PNGs/WebPs beim Konvertieren zu JPEG
        $white = imagecolorallocate($dst, 255, 255, 255);
        if ($white !== false) {
            imagefilledrectangle($dst, 0, 0, $targetW, $targetH, $white);
        }

        imagecopyresampled($dst, $src, 0, 0, 0, 0, $targetW, $targetH, $origW, $origH);

        ob_start();
        $ok = imagejpeg($dst, null, self::JPEG_QUALITY);
        $jpegBinary = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        return ($ok && is_string($jpegBinary) && $jpegBinary !== '') ? $jpegBinary : null;
    }

    private function resolveExistingPath(string $filename): ?string
    {
        $safeName = basename(trim($filename));
        if ($safeName === '' || preg_match('/^journal_[a-f0-9]{24}\.(jpg|png|webp)$/', $safeName) !== 1) {
            return null;
        }

        $fullPath = $this->storageDir . '/' . $safeName;
        $realDir = realpath($this->storageDir);
        $realFile = realpath($fullPath);

        if ($realDir === false || $realFile === false || !str_starts_with($realFile, $realDir)) {
            return null;
        }

        return $realFile;
    }
}

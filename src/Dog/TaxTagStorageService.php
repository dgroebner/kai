<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Exception;
use finfo;

/**
 * Verwaltet den geschützten Speicherort für die digitale Hundesteuermarke
 * außerhalb des öffentlichen Webroots (storage/dog/).
 */
class TaxTagStorageService
{
    private const MAX_FILE_SIZE_BYTES = 8 * 1024 * 1024; // 8 MB
    private const ALLOWED_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    private string $storageDir;

    public function __construct(?string $storageDir = null)
    {
        $this->storageDir = $storageDir ?? (dirname(__DIR__, 2) . '/storage/dog');
    }

    /**
     * Speichert ein Base64-kodiertes Bild der digitalen Steuermarke geschützt ab
     * und gibt den erzeugten Dateinamen zurück.
     *
     * @throws Exception
     */
    public function saveBase64Image(string $base64Data, ?string $previousFilename = null): string
    {
        $cleanBase64 = preg_replace('/^data:image\/[a-zA-Z0-9.+-]+;base64,/', '', trim($base64Data));
        $binary = base64_decode((string)$cleanBase64, true);

        if (!is_string($binary) || $binary === '') {
            throw new Exception('Ungültige Bilddaten.');
        }

        if (strlen($binary) > self::MAX_FILE_SIZE_BYTES) {
            throw new Exception('Die Datei ist zu groß (maximal 8 MB erlaubt).');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = (string)$finfo->buffer($binary);

        if (!isset(self::ALLOWED_MIMES[$detectedMime])) {
            throw new Exception('Es sind nur JPG-, PNG- oder WebP-Bilder erlaubt.');
        }

        if (!is_dir($this->storageDir) && !mkdir($this->storageDir, 0755, true) && !is_dir($this->storageDir)) {
            throw new Exception('Upload-Verzeichnis konnte nicht erstellt werden.');
        }

        $ext = self::ALLOWED_MIMES[$detectedMime];
        $filename = 'tax_tag_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $targetPath = $this->storageDir . '/' . $filename;

        if (file_put_contents($targetPath, $binary) === false) {
            throw new Exception('Steuermarken-Bild konnte nicht gespeichert werden.');
        }

        if ($previousFilename !== null && $previousFilename !== '') {
            $this->deleteFile($previousFilename);
        }

        return $filename;
    }

    /**
     * Löscht eine gespeicherte Steuermarken-Datei sicher (ohne Path Traversal).
     */
    public function deleteFile(string $filename): void
    {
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

    private function resolveExistingPath(string $filename): ?string
    {
        $safeName = basename(trim($filename));
        if ($safeName === '' || preg_match('/^tax_tag_[a-f0-9]{24}\.(jpg|png|webp)$/', $safeName) !== 1) {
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

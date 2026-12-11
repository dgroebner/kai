<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';

use Kai\Tools\Dog\DogRepository;
use Kai\Tools\Dog\JournalPhotoStorageService;
use Kai\Tools\Dog\JournalRepository;
use Kai\Tools\Dog\TaxTagStorageService;
use Kai\Tools\Shared\Log\Logger;
use Kai\Tools\Shared\Security\Auth;

// 1. Auth-Check — nur angemeldete Benutzer mit Leserecht
Auth::requireApi('dog_read');
Auth::requireMethod('GET');

try {
    $dogRepo = new DogRepository();
    $profile = $dogRepo->getPrimaryProfile();

    if ($profile === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Kein Hundeprofil gefunden.';
        exit;
    }

    $type = trim((string)($_GET['type'] ?? 'tax_tag'));
    $file = null;

    if ($type === 'journal') {
        $entryId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$entryId) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Ungültige Eintrags-ID.';
            exit;
        }

        $journalRepo = new JournalRepository();
        $entry = $journalRepo->getEntryById((int)$entryId, (int)$profile['id']);
        if ($entry === null || empty($entry['photo_path'])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Kein Foto vorhanden.';
            exit;
        }

        $file = (new JournalPhotoStorageService())->getFileForDelivery((string)$entry['photo_path']);
    } else {
        if (empty($profile['tax_tag_image_path'])) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Kein Steuermarken-Bild vorhanden.';
            exit;
        }

        $file = (new TaxTagStorageService())->getFileForDelivery((string)$profile['tax_tag_image_path']);
    }

    if ($file === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Datei nicht gefunden.';
        exit;
    }

    header('Content-Type: ' . $file['mime']);
    header('Content-Length: ' . (string)filesize($file['path']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    readfile($file['path']);
} catch (\Throwable $e) {
    (new Logger())->error('dog/media.php: Fehler beim Ausliefern des Bildes.', [
        'error' => $e->getMessage(),
    ]);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Interner Fehler.';
}

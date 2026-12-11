<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';

use Kai\Tools\Dog\DogRepository;
use Kai\Tools\Dog\FeedingCalculatorService;
use Kai\Tools\Dog\FoodLabelParserService;
use Kai\Tools\Dog\FoodRepository;
use Kai\Tools\Dog\JournalAiService;
use Kai\Tools\Dog\JournalPhotoStorageService;
use Kai\Tools\Dog\JournalRepository;
use Kai\Tools\Dog\TaxTagStorageService;
use Kai\Tools\Shared\Db\Database;
use Kai\Tools\Shared\Log\ActivityLogger;
use Kai\Tools\Shared\Log\Logger;
use Kai\Tools\Shared\Security\Auth;

header('Content-Type: application/json; charset=utf-8');

// 1. Auth-Check — immer zuerst
Auth::requireApi('dog_read');

// 2. HTTP-Methoden-Check
Auth::requireMethod('POST');

// 3. Input validieren & CSRF-Token prüfen
$input = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($input)) {
    Auth::sendJsonError(400, 'Ungültige Anfrage');
}
Auth::requireCsrfToken($input);

$action = trim((string)($input['action'] ?? ''));
if ($action === '') {
    Auth::sendJsonError(400, 'Keine Aktion angegeben');
}

$writeActions = [
    'save_profile',
    'upload_tax_tag',
    'delete_tax_tag',
    'add_weight',
    'delete_weight',
    'update_feeding_settings',
    'save_food',
    'delete_food',
    'parse_food_label',
    'save_health_event',
    'delete_health_event',
    'save_insurance',
    'delete_insurance',
];

$journalActions = [
    'save_journal_entry',
    'delete_journal_entry',
    'polish_journal_text',
];

if (in_array($action, $writeActions, true)) {
    Auth::requireApi('dog_write');
} elseif (in_array($action, $journalActions, true)) {
    if (!Auth::hasPermission('dog_journal_write') && !Auth::hasPermission('dog_write')) {
        Auth::sendJsonError(403, 'Fehlendes Recht: dog_journal_write');
    }
}

$logger = new Logger();
$activityLogger = new ActivityLogger(Database::getInstance(), $logger);
$dogRepo = new DogRepository();
$foodRepo = new FoodRepository();
$calculator = new FeedingCalculatorService();

try {
    switch ($action) {
        case 'save_profile': {
            $name = trim((string)($input['name'] ?? ''));
            if ($name === '') {
                Auth::sendJsonError(400, 'Bitte gib einen Namen für den Hund ein.');
            }

            $existing = $dogRepo->getPrimaryProfile();
            $existingId = $existing ? (int)$existing['id'] : null;

            if ($existing !== null && !array_key_exists('active_food_id', $input)) {
                $input['active_food_id'] = $existing['active_food_id'];
            }
            if ($existing !== null && !array_key_exists('meals_per_day', $input)) {
                $input['meals_per_day'] = $existing['meals_per_day'];
            }

            $savedId = $dogRepo->saveProfile($input, $existingId);
            $activityLogger->log('dog', 'Hundeprofil gespeichert: ' . $name, '/dog/index.php', $savedId);

            echo json_encode([
                'success' => true,
                'dog_id' => $savedId,
                'message' => 'Hundeprofil gespeichert.',
            ]);
            break;
        }

        case 'upload_tax_tag': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(400, 'Bitte lege zuerst ein Hundeprofil an.');
            }

            $base64Data = trim((string)($input['base64_data'] ?? ''));
            if ($base64Data === '') {
                Auth::sendJsonError(400, 'Kein Bild übermittelt.');
            }

            $storage = new TaxTagStorageService();
            try {
                $filename = $storage->saveBase64Image(
                    $base64Data,
                    $profile['tax_tag_image_path'] ? (string)$profile['tax_tag_image_path'] : null
                );
            } catch (\Exception $e) {
                Auth::sendJsonError(400, $e->getMessage());
            }

            $dogRepo->updateTaxTagImagePath((int)$profile['id'], $filename);
            $activityLogger->log('dog', 'Digitale Hundesteuermarke aktualisiert', '/dog/index.php', (int)$profile['id']);

            echo json_encode([
                'success' => true,
                'image_url' => 'media.php?v=' . time(),
                'message' => 'Digitale Steuermarke erfolgreich gespeichert.',
            ]);
            break;
        }

        case 'delete_tax_tag': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(404, 'Kein Hundeprofil gefunden.');
            }

            if (!empty($profile['tax_tag_image_path'])) {
                (new TaxTagStorageService())->deleteFile((string)$profile['tax_tag_image_path']);
            }
            $dogRepo->updateTaxTagImagePath((int)$profile['id'], null);

            echo json_encode([
                'success' => true,
                'message' => 'Steuermarken-Bild wurde entfernt.',
            ]);
            break;
        }

        case 'add_weight': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(400, 'Bitte lege zuerst ein Hundeprofil an.');
            }

            $measuredAt = trim((string)($input['measured_at'] ?? date('Y-m-d')));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $measuredAt) !== 1) {
                Auth::sendJsonError(400, 'Ungültiges Datum.');
            }

            $weightStr = str_replace(',', '.', trim((string)($input['weight_kg'] ?? '')));
            $weightKg = filter_var($weightStr, FILTER_VALIDATE_FLOAT);
            if ($weightKg === false || $weightKg <= 0.1 || $weightKg > 150.0) {
                Auth::sendJsonError(400, 'Bitte gib ein gültiges Gewicht in kg ein (0,1 – 150 kg).');
            }

            $note = trim((string)($input['note'] ?? ''));
            $weightId = $dogRepo->addWeight((int)$profile['id'], $measuredAt, (float)$weightKg, $note !== '' ? $note : null);
            $activityLogger->log('dog', sprintf('Gewicht erfasst: %.2f kg (%s)', (float)$weightKg, $measuredAt), '/dog/index.php', $weightId);

            $latestWeight = $dogRepo->getLatestWeight((int)$profile['id']);
            $activeFood = !empty($profile['active_food_id'])
                ? $foodRepo->getFoodById((int)$profile['active_food_id'])
                : null;
            $feedingPlan = $calculator->calculateFeedingPlan($profile, $latestWeight, $activeFood);

            echo json_encode([
                'success' => true,
                'weight_id' => $weightId,
                'feeding_plan' => $feedingPlan,
                'message' => 'Gewicht eingetragen und Futtermenge aktualisiert.',
            ]);
            break;
        }

        case 'delete_weight': {
            $profile = $dogRepo->getPrimaryProfile();
            $weightId = filter_var($input['weight_id'] ?? null, FILTER_VALIDATE_INT);
            if ($profile === null || !$weightId) {
                Auth::sendJsonError(400, 'Ungültige Parameter.');
            }

            $dogRepo->deleteWeight((int)$weightId, (int)$profile['id']);
            echo json_encode(['success' => true, 'message' => 'Gewichtseintrag gelöscht.']);
            break;
        }

        case 'update_feeding_settings': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(400, 'Bitte lege zuerst ein Hundeprofil an.');
            }

            $mealsPerDay = filter_var($input['meals_per_day'] ?? $profile['meals_per_day'] ?? 4, FILTER_VALIDATE_INT);
            if ($mealsPerDay === false || $mealsPerDay < 1 || $mealsPerDay > 6) {
                Auth::sendJsonError(400, 'Mahlzeiten pro Tag müssen zwischen 1 und 6 liegen.');
            }

            $activeFoodIdRaw = $input['active_food_id'] ?? null;
            $activeFoodId = ($activeFoodIdRaw !== null && $activeFoodIdRaw !== '')
                ? filter_var($activeFoodIdRaw, FILTER_VALIDATE_INT)
                : null;
            if ($activeFoodId === false) {
                Auth::sendJsonError(400, 'Ungültige Futter-ID.');
            }

            $adultWeight = $profile['expected_adult_weight_kg'] !== null
                ? (float)$profile['expected_adult_weight_kg']
                : null;
            if (array_key_exists('expected_adult_weight_kg', $input)) {
                $rawAdult = str_replace(',', '.', trim((string)($input['expected_adult_weight_kg'] ?? '')));
                if ($rawAdult === '') {
                    $adultWeight = null;
                } else {
                    $parsedAdult = filter_var($rawAdult, FILTER_VALIDATE_FLOAT);
                    if ($parsedAdult === false || $parsedAdult < 0.5 || $parsedAdult > 120.0) {
                        Auth::sendJsonError(400, 'Ungültiges erwartetes Endgewicht.');
                    }
                    $adultWeight = (float)$parsedAdult;
                }
            }

            $dogRepo->updateFeedingSettings(
                (int)$profile['id'],
                (int)$mealsPerDay,
                $activeFoodId ?: null,
                $adultWeight
            );

            $updatedProfile = $dogRepo->getProfileById((int)$profile['id']);
            $latestWeight = $dogRepo->getLatestWeight((int)$profile['id']);
            $activeFood = !empty($updatedProfile['active_food_id'])
                ? $foodRepo->getFoodById((int)$updatedProfile['active_food_id'])
                : null;
            $feedingPlan = $calculator->calculateFeedingPlan($updatedProfile, $latestWeight, $activeFood);

            echo json_encode([
                'success' => true,
                'feeding_plan' => $feedingPlan,
                'message' => 'Fütterungseinstellungen aktualisiert.',
            ]);
            break;
        }

        case 'parse_food_label': {
            $mimeType = trim((string)($input['mime_type'] ?? ''));
            $base64Data = trim((string)($input['base64_data'] ?? ''));
            $cleanBase64 = preg_replace('/^data:image\/[a-zA-Z0-9.+-]+;base64,/', '', $base64Data);

            if ($mimeType === '' || $cleanBase64 === '') {
                Auth::sendJsonError(400, 'Bitte wähle ein Foto der Fütterungstabelle aus.');
            }

            $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
            if (!in_array($mimeType, $allowedMimes, true)) {
                Auth::sendJsonError(400, 'Nur JPG-, PNG- oder WebP-Bilder werden unterstützt.');
            }

            $parser = new FoodLabelParserService(null, $logger);
            try {
                $parsed = $parser->parseLabelImage($mimeType, (string)$cleanBase64);
            } catch (\Exception $e) {
                Auth::sendJsonError(422, $e->getMessage());
            }

            echo json_encode([
                'success' => true,
                'parsed' => $parsed,
                'message' => count($parsed['rations']) . ' Tabellenzeile(n) erkannt. Bitte vor dem Speichern prüfen.',
            ]);
            break;
        }

        case 'save_food': {
            $name = trim((string)($input['name'] ?? ''));
            if ($name === '') {
                Auth::sendJsonError(400, 'Bitte gib einen Futternamen ein.');
            }

            $foodId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $rations = is_array($input['rations'] ?? null) ? $input['rations'] : [];

            $savedFoodId = $foodRepo->saveFoodWithRations($input, $rations, $foodId);

            if (!empty($input['set_as_active'])) {
                $profile = $dogRepo->getPrimaryProfile();
                if ($profile !== null) {
                    $dogRepo->updateFeedingSettings(
                        (int)$profile['id'],
                        (int)($profile['meals_per_day'] ?? 4),
                        $savedFoodId,
                        $profile['expected_adult_weight_kg'] !== null ? (float)$profile['expected_adult_weight_kg'] : null
                    );
                }
            }

            $activityLogger->log('dog', 'Futtersorte gespeichert: ' . $name, '/dog/index.php', $savedFoodId);

            echo json_encode([
                'success' => true,
                'food_id' => $savedFoodId,
                'message' => 'Futter und Rationsstufen erfolgreich gespeichert.',
            ]);
            break;
        }

        case 'delete_food': {
            $foodId = filter_var($input['food_id'] ?? null, FILTER_VALIDATE_INT);
            if (!$foodId) {
                Auth::sendJsonError(400, 'Ungültige Futter-ID.');
            }

            $foodRepo->deleteFood((int)$foodId);
            echo json_encode(['success' => true, 'message' => 'Futtersorte gelöscht.']);
            break;
        }

        case 'save_health_event': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(400, 'Bitte lege zuerst ein Hundeprofil an.');
            }

            $title = trim((string)($input['title'] ?? ''));
            if ($title === '') {
                Auth::sendJsonError(400, 'Bitte gib eine Bezeichnung für den Gesundheitseintrag an.');
            }

            $eventId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $savedId = $dogRepo->saveHealthEvent((int)$profile['id'], $input, $eventId);
            $activityLogger->log('dog', 'Gesundheitseintrag gespeichert: ' . $title, '/dog/index.php', $savedId);

            echo json_encode([
                'success' => true,
                'event_id' => $savedId,
                'message' => 'Gesundheitseintrag gespeichert.',
            ]);
            break;
        }

        case 'delete_health_event': {
            $profile = $dogRepo->getPrimaryProfile();
            $eventId = filter_var($input['event_id'] ?? null, FILTER_VALIDATE_INT);
            if ($profile === null || !$eventId) {
                Auth::sendJsonError(400, 'Ungültige Parameter.');
            }

            $dogRepo->deleteHealthEvent((int)$eventId, (int)$profile['id']);
            echo json_encode(['success' => true, 'message' => 'Gesundheitseintrag gelöscht.']);
            break;
        }

        case 'save_insurance': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(400, 'Bitte lege zuerst ein Hundeprofil an.');
            }

            $provider = trim((string)($input['provider'] ?? ''));
            $bankContractId = filter_var($input['bank_contract_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            if ($provider === '' && $bankContractId === null) {
                Auth::sendJsonError(400, 'Bitte gib den Versicherer an oder verknüpfe einen Bank-Vertrag.');
            }

            $insuranceId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $savedId = $dogRepo->saveInsurance((int)$profile['id'], $input, $insuranceId);
            $logLabel = $provider !== '' ? $provider : ('Vertrag #' . $bankContractId);
            $activityLogger->log('dog', 'Hundeversicherung gespeichert: ' . $logLabel, '/dog/index.php', $savedId);

            echo json_encode([
                'success' => true,
                'insurance_id' => $savedId,
                'message' => 'Versicherungspolice gespeichert.',
            ]);
            break;
        }

        case 'delete_insurance': {
            $profile = $dogRepo->getPrimaryProfile();
            $insuranceId = filter_var($input['insurance_id'] ?? null, FILTER_VALIDATE_INT);
            if ($profile === null || !$insuranceId) {
                Auth::sendJsonError(400, 'Ungültige Parameter.');
            }

            $dogRepo->deleteInsurance((int)$insuranceId, (int)$profile['id']);
            echo json_encode(['success' => true, 'message' => 'Versicherungspolice gelöscht.']);
            break;
        }

        case 'save_journal_entry': {
            $profile = $dogRepo->getPrimaryProfile();
            if ($profile === null) {
                Auth::sendJsonError(400, 'Bitte lege zuerst ein Hundeprofil an.');
            }

            $content = trim((string)($input['content'] ?? ''));
            if ($content === '') {
                Auth::sendJsonError(400, 'Bitte beschreibe diesen Moment kurz.');
            }

            $journalRepo = new JournalRepository();
            $photoStorage = new JournalPhotoStorageService();
            $entryId = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $existingEntry = $entryId ? $journalRepo->getEntryById($entryId, (int)$profile['id']) : null;
            if ($entryId !== null && $existingEntry === null) {
                Auth::sendJsonError(404, 'Tagebuch-Eintrag nicht gefunden.');
            }

            $keepPhotoIds = [];
            if (is_array($input['keep_photo_ids'] ?? null)) {
                foreach ($input['keep_photo_ids'] as $pid) {
                    $validPid = filter_var($pid, FILTER_VALIDATE_INT);
                    if ($validPid !== false && $validPid > 0) {
                        $keepPhotoIds[] = (int)$validPid;
                    }
                }
            }

            $newPhotosBase64 = [];
            if (is_array($input['new_photos_base64'] ?? null)) {
                foreach ($input['new_photos_base64'] as $b64) {
                    $clean = trim((string)$b64);
                    if ($clean !== '') {
                        $newPhotosBase64[] = $clean;
                    }
                }
            }

            $existingPhotos = $existingEntry['photos'] ?? [];
            $keptPaths = [];
            $pathsToDelete = [];

            foreach ($existingPhotos as $ep) {
                $epId = (int)($ep['id'] ?? 0);
                $epPath = (string)($ep['photo_path'] ?? '');
                if ($epPath === '') {
                    continue;
                }
                if ($epId > 0 && in_array($epId, $keepPhotoIds, true)) {
                    $keptPaths[] = $epPath;
                } else {
                    $pathsToDelete[] = $epPath;
                }
            }

            if (count($keptPaths) + count($newPhotosBase64) > JournalRepository::MAX_PHOTOS_PER_ENTRY) {
                Auth::sendJsonError(400, 'Es sind maximal ' . JournalRepository::MAX_PHOTOS_PER_ENTRY . ' Bilder pro Eintrag erlaubt.');
            }

            $savedNewPaths = [];
            try {
                foreach ($newPhotosBase64 as $b64) {
                    $savedNewPaths[] = $photoStorage->saveBase64Photo($b64);
                }
            } catch (\Exception $e) {
                foreach ($savedNewPaths as $tmpPath) {
                    $photoStorage->deleteFile($tmpPath);
                }
                Auth::sendJsonError(400, $e->getMessage());
            }

            $finalPhotoPaths = array_merge($keptPaths, $savedNewPaths);
            $leadPhotoPath = $finalPhotoPaths[0] ?? null;

            $authorEmail = isset($_SESSION['user_email']) ? (string)$_SESSION['user_email'] : null;
            $authorName = isset($_SESSION['user_name']) && trim((string)$_SESSION['user_name']) !== ''
                ? (string)$_SESSION['user_name']
                : $authorEmail;

            $savedId = $journalRepo->saveEntry(
                (int)$profile['id'],
                $input,
                $leadPhotoPath,
                $authorEmail,
                $authorName,
                $entryId
            );
            $journalRepo->syncEntryPhotos($savedId, $finalPhotoPaths);

            foreach ($pathsToDelete as $oldPath) {
                $photoStorage->deleteFile($oldPath);
            }

            $title = trim((string)($input['title'] ?? ''));
            $logMsg = $title !== '' ? ('Neuer Tagebuch-Moment: ' . $title) : 'Neuer Tagebuch-Moment festgehalten';
            $activityLogger->log('dog', $logMsg, '/dog/index.php', $savedId);

            echo json_encode([
                'success' => true,
                'entry_id' => $savedId,
                'message' => 'Moment im Tagebuch gespeichert.',
            ]);
            break;
        }

        case 'polish_journal_text': {
            $profile = $dogRepo->getPrimaryProfile();
            $rawContent = trim((string)($input['content'] ?? ''));
            if ($rawContent === '') {
                Auth::sendJsonError(400, 'Bitte schreibe zuerst ein paar Stichpunkte oder einen Satz.');
            }

            $entryDate = trim((string)($input['entry_date'] ?? date('Y-m-d')));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate) !== 1) {
                $entryDate = date('Y-m-d');
            }

            $mood = trim((string)($input['mood'] ?? 'happy'));
            $rawTitle = trim((string)($input['title'] ?? ''));

            $aiService = new JournalAiService(null, $logger);
            try {
                $suggestion = $aiService->polishEntry($rawContent, $rawTitle, $entryDate, $mood, $profile);
            } catch (\Exception $e) {
                Auth::sendJsonError(422, $e->getMessage());
            }

            echo json_encode([
                'success' => true,
                'suggestion' => $suggestion,
            ]);
            break;
        }

        case 'delete_journal_entry': {
            $profile = $dogRepo->getPrimaryProfile();
            $entryId = filter_var($input['entry_id'] ?? null, FILTER_VALIDATE_INT);
            if ($profile === null || !$entryId) {
                Auth::sendJsonError(400, 'Ungültige Parameter.');
            }

            $journalRepo = new JournalRepository();
            $entry = $journalRepo->getEntryById((int)$entryId, (int)$profile['id']);
            if ($entry === null) {
                Auth::sendJsonError(404, 'Tagebuch-Eintrag nicht gefunden.');
            }

            if ($journalRepo->deleteEntry((int)$entryId, (int)$profile['id'])) {
                $photoStorage = new JournalPhotoStorageService();
                foreach ($entry['photos'] ?? [] as $p) {
                    if (!empty($p['photo_path'])) {
                        $photoStorage->deleteFile((string)$p['photo_path']);
                    }
                }
                if (!empty($entry['photo_path'])) {
                    $photoStorage->deleteFile((string)$entry['photo_path']);
                }
            }

            echo json_encode(['success' => true, 'message' => 'Tagebuch-Eintrag inkl. Fotos gelöscht.']);
            break;
        }

        default:
            Auth::sendJsonError(400, 'Unbekannte Aktion');
    }
} catch (\Throwable $e) {
    $logger->error('dog/api.php: Unerwarteter Fehler.', [
        'action' => $action,
        'error' => $e->getMessage(),
    ]);
    Auth::sendJsonError(500, 'Interner Fehler');
}

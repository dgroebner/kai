<?php
require_once __DIR__ . '/../../bootstrap.php';

use Kai\Tools\Shared\Log\Logger;
use Kai\Tools\Shared\Security\Auth;
use Kai\Tools\System\ActivityLogRepository;
use Kai\Tools\System\BriefingService;
use Kai\Tools\System\DailyWisdomService;

header('Content-Type: application/json; charset=utf-8');

// 1. Auth-Check: Mindestens angemeldeter Benutzer erforderlich
Auth::requireApi();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = filter_input(INPUT_GET, 'action', FILTER_DEFAULT)
    ?? filter_input(INPUT_POST, 'action', FILTER_DEFAULT);

try {
    // -------------------------------------------------------------------------
    // ACTION: Briefing-Payload abrufen
    // -------------------------------------------------------------------------
    if ($action === 'briefing') {
        $currentUserEmail = $_SESSION['user_email'] ?? '';
        if ($currentUserEmail === '') {
            Auth::sendJsonError(401, 'Nicht angemeldet');
        }

        $briefingService = new BriefingService();
        $payload = $briefingService->getBriefingForUser($currentUserEmail);

        echo json_encode([
            'success' => true,
            'data' => $payload,
        ]);
        exit;
    }

    // -------------------------------------------------------------------------
    // ACTION: Briefing-Präferenzen speichern
    // -------------------------------------------------------------------------
    if ($action === 'save_briefing_preferences') {
        Auth::requireMethod('POST');
        $currentUserEmail = $_SESSION['user_email'] ?? '';
        if ($currentUserEmail === '') {
            Auth::sendJsonError(401, 'Nicht angemeldet');
        }

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        Auth::requireCsrfToken($input);

        $preferences = $input['preferences'] ?? [];
        if (!is_array($preferences)) {
            Auth::sendJsonError(400, 'Ungültige Präferenzdaten');
        }

        $popupEnabled = isset($input['popup_enabled']) ? (bool)$input['popup_enabled'] : null;
        $cooldownHours = isset($input['cooldown_hours']) && is_numeric($input['cooldown_hours']) ? (int)$input['cooldown_hours'] : null;

        $briefingService = new BriefingService();
        $briefingService->savePreferencesForUser($currentUserEmail, $preferences, $popupEnabled, $cooldownHours);

        echo json_encode(['success' => true]);
        exit;
    }

    // -------------------------------------------------------------------------
    // ACTION: Heutige Weisheit neu generieren (Admin / system_write)
    // -------------------------------------------------------------------------
    if ($action === 'regenerate_wisdom') {
        Auth::requireApi('system_write');
        Auth::requireMethod('POST');

        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) {
            $input = $_POST;
        }
        Auth::requireCsrfToken($input);

        $wisdomService = new DailyWisdomService();
        $wisdom = $wisdomService->generateAndSaveWisdom(date('Y-m-d'), true, 30);
        if ($wisdom === null || $wisdom === '') {
            Auth::sendJsonError(500, 'Weisheit konnte nicht neu generiert werden');
        }

        $cleanText = $wisdom;
        if (str_starts_with($wisdom, 'Konfuzius sagt:')) {
            $cleanText = trim(substr($wisdom, strlen('Konfuzius sagt:')));
        }

        echo json_encode([
            'success' => true,
            'wisdom' => $wisdom,
            'clean_text' => $cleanText,
        ]);
        exit;
    }

    // -------------------------------------------------------------------------
    // Standard-Aktivitäten-Log (erfordert weiterhin system_write)
    // -------------------------------------------------------------------------
    Auth::requireApi('system_write');

    if ($method === 'GET') {
        $lastId = filter_input(INPUT_GET, 'last_id', FILTER_VALIDATE_INT) ?? 0;

        $activityRepo = new ActivityLogRepository();
        $newEntries = $activityRepo->getEntriesAfter($lastId);

        echo json_encode([
            'success' => true,
            'activities' => $newEntries,
        ]);
        exit;
    }

    Auth::sendJsonError(405, 'Method not allowed');

} catch (Throwable $e) {
    (new Logger())->error('system/api.php: Interner Fehler', ['error' => $e->getMessage()]);
    Auth::sendJsonError(500, 'Interner Fehler');
}
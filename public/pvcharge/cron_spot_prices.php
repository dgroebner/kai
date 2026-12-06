<?php
require_once __DIR__ . '/../../bootstrap.php';

use Kai\Tools\PVCharge\SpotPriceService;
use Kai\Tools\Shared\Log\Logger;
use Kai\Tools\Shared\Security\Auth;

Auth::requireCronToken('pvcharge/cron_spot_prices.php');

$logger = new Logger();

try {
    $service = new SpotPriceService(logger: $logger);
    $doBackfill = isset($_GET['backfill']) && $_GET['backfill'] === '1';

    $logger->info('Cronjob (SpotPrices): Starte Abruf der Börsenstrompreise...', [
        'backfill' => $doBackfill,
    ]);

    $syncResult = $service->syncUpcomingAndToday();
    $message = "OK - Börsenstrompreise aktualisiert ({$syncResult['synced_slots']} Slots via {$syncResult['source']}).";

    if ($doBackfill) {
        $backfillResult = $service->backfillHistory(365);
        $message .= " Backfill: {$backfillResult['synced_slots']} Slots ({$backfillResult['chunks_fetched']} Blöcke).";
    }

    $logger->info('Cronjob (SpotPrices): Abruf abgeschlossen.', ['sync' => $syncResult]);
    echo $message;
} catch (Throwable $e) {
    $logger->error('Cronjob (SpotPrices): Kritischer Fehler!', [
        'error' => $e->getMessage(),
    ]);
    http_response_code(500);
    echo 'FEHLER - Details im Log.';
}

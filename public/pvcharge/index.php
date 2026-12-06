<?php
require_once __DIR__ . '/../../bootstrap.php';

use Kai\Tools\PVCharge\DynamicTariffService;
use Kai\Tools\PVCharge\PvDashboardService;
use Kai\Tools\PVCharge\PvForecastRepository;
use Kai\Tools\PVCharge\PvTelemetryRepository;
use Kai\Tools\PVCharge\SpotPriceService;
use Kai\Tools\Shared\Log\Logger;
use Kai\Tools\Shared\Security\Auth;

// Auth-Check — immer zuerst
Auth::requirePage('pv_read');

$logger = new Logger();

// CSRF-Token für das Formular bereitstellen
$csrfToken = Auth::csrfToken();

$telemetryRepository = new PvTelemetryRepository();
$forecastRepository = new PvForecastRepository();
$dashboardService = new PvDashboardService($telemetryRepository);
$settingsService = new \Kai\Tools\System\SystemSettingsService();

$tab = $_GET['tab'] ?? 'live';
if (!in_array($tab, ['live', 'history', 'dynamic'], true)) {
    $tab = 'live';
}
$importPrice = $settingsService->getGridImportPrice();
$exportPrice = $settingsService->getGridExportPrice();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = $_POST['action'] ?? '';
    if (in_array($postAction, ['save_real_yield', 'save_dynamic_tariff_settings', 'sync_spot_prices'], true)) {
        if (!Auth::isValidCsrfToken($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            exit("Ungültiger CSRF-Token.");
        }

        if ($postAction === 'save_real_yield') {
            $yieldData = is_array($_POST['real_yield'] ?? null) ? $_POST['real_yield'] : [];
            try {
                $forecastRepository->saveRealYields($yieldData);
                $successMessage = "Tatsächliche Erträge erfolgreich gespeichert.";
            } catch (Throwable $e) {
                $logger->error("PVCharge index.php: Fehler beim Speichern der echten Erträge.", ['error' => $e->getMessage()]);
                $errorMessage = "Fehler beim Speichern. Bitte versuche es später erneut.";
            }
        } elseif ($postAction === 'save_dynamic_tariff_settings') {
            $tab = 'dynamic';
            try {
                $settingsService->saveDynamicTariffSettings($_POST);
                $successMessage = "Parameter für den dynamischen Tarif gespeichert.";
            } catch (Throwable $e) {
                $logger->error("PVCharge index.php: Fehler beim Speichern der Tarif-Parameter.", ['error' => $e->getMessage()]);
                $errorMessage = "Fehler beim Speichern der Parameter.";
            }
        } elseif ($postAction === 'sync_spot_prices') {
            $tab = 'dynamic';
            try {
                $spotService = new SpotPriceService(logger: $logger);
                $syncRes = $spotService->syncUpcomingAndToday();
                $backfillRes = $spotService->backfillHistory(365);
                $totalNew = (int)$syncRes['synced_slots'] + (int)$backfillRes['synced_slots'];
                $successMessage = "Börsenstrompreise synchronisiert ({$totalNew} Slots aktualisiert).";
            } catch (Throwable $e) {
                $logger->error("PVCharge index.php: Fehler beim Synchronisieren der Börsenpreise.", ['error' => $e->getMessage()]);
                $errorMessage = "Fehler beim Abruf der Börsenpreise.";
            }
        }
    }
}

$dashboardData = [];
$liveData = [];
if ($tab === 'live') {
    // --- Live-Daten & Tages-Kennzahlen ---
$dashboardData = $dashboardService->getDashboardData();
$liveData = $dashboardData['live'];
$todayPeakW = $dashboardData['kpis']['todayPeakW'];
$gridImportKwh = $dashboardData['kpis']['gridImportKwh'];
$gridImportCost = $dashboardData['kpis']['gridImportCost'];
$gridExportKwh = $dashboardData['kpis']['gridExportKwh'];
$gridExportRevenue = $dashboardData['kpis']['gridExportRevenue'];
$yieldDailyKwh = $dashboardData['kpis']['yieldDailyKwh'];
$yieldRevenue = $dashboardData['kpis']['yieldRevenue'];

// --- Systemabweichung zwischen Prognose und Realertrag ---
$systemBias = $forecastRepository->getSystemBiasPercent();
$biasFactor = ($systemBias !== null) ? (1 + ($systemBias / 100)) : 1.0;

// --- Tagesprognosen (nächste 7 Tage) ---
$dailyForecasts = $forecastRepository->getDailyForecasts();

// --- Prognose-Daten für heute (Stunden/Halbstunden aufbereiten) ---
$hourlyForecasts = $forecastRepository->getTodayHourlyForecasts();

$hourlyLabels = [];
$forecastValues = [];
$correctedForecastValues = []; // Neu: Korrigierte Prognose-Werte mit Bias-Faktor
foreach ($hourlyForecasts as $row) {
    $timeKey = date('H:i', strtotime($row['forecast_time']));
    $hourlyLabels[] = $timeKey;

    $rawWatts = (float)$row['watts'];
    $forecastValues[] = $rawWatts;

    // Anwendung des Bias-Faktors (Aufschlag bei positivem Bias)
    $correctedForecastValues[] = $rawWatts * $biasFactor;
}

// --- Reale Telemetrie-Werte für heute passend zu den Prognose-Zeitpunkten holen ---
$telemetryTodayRows = $telemetryRepository->getTodayPowerCurve();

// Realwerte in eine Map nach "H:i" (auf die Minute genau oder nächste halbe Stunde) mappen
$actualMap = [];
foreach ($telemetryTodayRows as $tRow) {
    $timeKey = date('H:i', strtotime($tRow['last_update']));
    $actualMap[$timeKey] = (float)$tRow['pv_power_w'];
}

// Werte für das Chart exakt an den Labels ausrichten
$actualValues = [];
foreach ($hourlyLabels as $timeStr) {
    // Wenn es einen exakten Treffer gibt, diesen nehmen, sonst prüfen ob es nah dran ist oder null
    $actualValues[] = $actualMap[$timeStr] ?? null;
}

// --- Historische Telemetrie-Daten mit Filter & Paginierung ---
$telemetryFilter = PvTelemetryRepository::normalizeFilter($_GET['tel_filter'] ?? null);

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;

$totalTelemetryRecords = $telemetryRepository->countRecords($telemetryFilter);
$totalPages = max(1, (int)ceil($totalTelemetryRecords / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$telemetryRecords = $telemetryRepository->getRecords($telemetryFilter, $perPage, $offset);

// Datensätze für das Chart chronologisch aufbereiten
$chartRows = $telemetryRepository->getChartRows($telemetryFilter);

$chartLabels = [];
$chartPv = [];
$chartHouse = [];
$chartGridImport = [];
$chartGridExport = [];
$chartSoc = [];
$chartBatCharge = [];
$chartBatDischarge = [];

foreach ($chartRows as $r) {
    $chartLabels[] = $r['last_update'];
    $chartPv[] = (float)$r['pv_power_w'];
    $chartHouse[] = (float)$r['house_load_w'];

    $grid = (float)$r['grid_total_w'];
    $chartGridImport[] = max($grid, 0);
    $chartGridExport[] = $grid < 0 ? abs($grid) : 0;

    $chartSoc[] = (int)$r['battery_soc_pct'];

    $bat = (float)$r['battery_power_w'];
    $chartBatCharge[] = $bat < 0 ? abs($bat) : 0;
    $chartBatDischarge[] = $bat > 0 ? abs($bat) : 0;
}

// --- Metadaten ---
$lastUpdate = $forecastRepository->getLastForecastUpdate();

$todayWh = 0;
foreach ($dailyForecasts as $day) {
    if ($day['forecast_date'] === date('Y-m-d')) {
        $todayWh = (int)$day['watt_hours_day'];
        break;
    }
}
$todayKwh = round($todayWh / 1000, 2);
$peakWatts = empty($hourlyForecasts) ? 0 : max(array_column($hourlyForecasts, 'watts'));

function getWeatherLabel(float $kwh): array
{
    if ($kwh > 16) return ['icon' => '☀️', 'label' => 'Sehr sonnig'];
    if ($kwh > 10) return ['icon' => '🌤️', 'label' => 'Heiter'];
    if ($kwh > 5) return ['icon' => '⛅', 'label' => 'Bewölkt'];
    return ['icon' => '🌧️', 'label' => 'Stark bewölkt'];
}

function getBatteryColorClass(int $soc): string
{
    if ($soc < 20) return 'text-danger';
    if ($soc <= 50) return 'text-warning';
    return 'text-success';
}

// --- AJAX-Request Handler für Telemetrie-Updates ---
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json');

    echo json_encode([
            'records' => $telemetryRecords,
            'chart' => $chartRows,
            'kpis' => $dashboardData['kpis']
    ]);
    exit;
}
} // End if ($tab === 'live')

// --- Daten für den Tab "Historie" laden ---
$historyPage = max(1, (int)($_GET['hpage'] ?? 1));
$historyPerPage = 10;
$historyInterval = $_GET['interval'] ?? 'day';
if (!in_array($historyInterval, ['day', 'week', 'month', 'year'])) {
    $historyInterval = 'day';
}

$totalHistoryDays = 0;
$historyDays = [];
$historyTotalPages = 1;

if ($tab === 'history') {
    $totalHistoryDays = $telemetryRepository->countHistoryAggregates($historyInterval);
    $historyTotalPages = max(1, (int)ceil($totalHistoryDays / $historyPerPage));
    $historyPage = min($historyPage, $historyTotalPages);
    $historyOffset = ($historyPage - 1) * $historyPerPage;

    $historyDays = $telemetryRepository->getHistoryAggregates($historyInterval, $historyPerPage, $historyOffset);
}

// --- Daten für den Tab "Dynamischer Tarif" laden ---
$dynamicPeriod = $_GET['period'] ?? 'day';
if (!in_array($dynamicPeriod, ['day', 'week', 'month', 'year'], true)) {
    $dynamicPeriod = 'day';
}
$dynamicRefDate = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : null;
$dynamicData = [];
if ($tab === 'dynamic') {
    try {
        $dynamicService = new DynamicTariffService(settingsService: $settingsService);
        $dynamicData = $dynamicService->analyzePeriod($dynamicPeriod, $dynamicRefDate, true);
    } catch (Throwable $e) {
        $logger->error("PVCharge index.php: Fehler bei der Auswertung des dynamischen Tarifs.", ['error' => $e->getMessage()]);
        $errorMessage = "Die Auswertung konnte nicht vollständig geladen werden.";
    }
}

?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= Auth::csrfToken() ?>">
    <title>Energie-Dashboard – Kai</title>
    <link rel="stylesheet" href="../css/style.css?v=<?= APP_VERSION ?>">
    <?php include __DIR__ . '/../shared/head-pwa.php'; ?>
    <!-- Lokale Chart.js Einbindung konform zur 'self'-CSP -->
    <script src="../js/chart.min.js?v=<?= APP_VERSION ?>"></script>
</head>
<?php include __DIR__ . '/../shared/body-tag.php'; ?>
<div class="container">

    <header>
        <div class="page-header">
            <h1>⚡ Energie-Dashboard</h1>
            <div class="page-header-actions">
                <?php if ($tab === 'live' && !empty($liveData['last_update'])): ?>
                    <span class="last-update">Live-Daten: <?= date('d.m.Y H:i:s', strtotime($liveData['last_update'])) ?></span>
                <?php endif; ?>
                <a href="../index.php" class="btn btn-outline">&larr; Zurück zur Übersicht</a>
            </div>
        </div>
        <div class="subtitle">
            Live-Telemetrie & Ertragsprognose für die 4,2-kWp-Anlage am Standort 51.30°N / 12.45°O
        </div>
    </header>

    <!-- Tab-Switcher -->
    <div class="period-switcher" style="justify-content: flex-start; margin-bottom: 1.5rem;">
        <a href="index.php?tab=live" class="btn <?= $tab === 'live' ? '' : 'btn-outline' ?>">⚡ Live & Prognose</a>
        <a href="index.php?tab=history" class="btn <?= $tab === 'history' ? '' : 'btn-outline' ?>">📅 Tageswerte (Historie)</a>
        <a href="index.php?tab=dynamic" class="btn <?= $tab === 'dynamic' ? '' : 'btn-outline' ?>">📉 Dynamischer Tarif</a>
    </div>

    <?php if (!empty($successMessage)): ?>
        <div class="alert alert-success u-mb-md" style="padding: 0.75rem 1rem; border-radius: 8px; background: rgba(16, 185, 129, 0.15); border: 1px solid var(--pv-green); color: var(--pv-green); margin-bottom: 1rem;">
            <?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($errorMessage)): ?>
        <div class="alert alert-danger u-mb-md" style="padding: 0.75rem 1rem; border-radius: 8px; background: rgba(239, 68, 68, 0.15); border: 1px solid var(--color-red); color: var(--color-red); margin-bottom: 1rem;">
            <?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <main>
        <?php if ($tab === 'dynamic'): ?>
            <div class="section-title">Dynamischer Stromtarif vs. Festtarif (Stadtwerke Leipzig Simulation)</div>

            <!-- Zeitraum-Auswahl -->
            <div class="period-switcher" style="margin-bottom: 1rem; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem;">
                <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                    <?php $refParam = $dynamicData['ref_date'] ?? date('Y-m-d'); ?>
                    <a href="index.php?tab=dynamic&period=day&ref=<?= urlencode($refParam) ?>" class="btn <?= $dynamicPeriod === 'day' ? '' : 'btn-outline' ?>">Tag</a>
                    <a href="index.php?tab=dynamic&period=week&ref=<?= urlencode($refParam) ?>" class="btn <?= $dynamicPeriod === 'week' ? '' : 'btn-outline' ?>">Woche</a>
                    <a href="index.php?tab=dynamic&period=month&ref=<?= urlencode($refParam) ?>" class="btn <?= $dynamicPeriod === 'month' ? '' : 'btn-outline' ?>">Monat</a>
                    <a href="index.php?tab=dynamic&period=year&ref=<?= urlencode($refParam) ?>" class="btn <?= $dynamicPeriod === 'year' ? '' : 'btn-outline' ?>">Jahr</a>
                </div>
                <?php if (!empty($dynamicData)): ?>
                    <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                        <a href="index.php?tab=dynamic&period=<?= htmlspecialchars($dynamicPeriod, ENT_QUOTES, 'UTF-8') ?>&ref=<?= urlencode($dynamicData['prev_date']) ?>" class="btn btn-outline">&larr; Zurück</a>
                        <span style="font-weight: 600; padding: 0 0.5rem;"><?= htmlspecialchars($dynamicData['period_label'], ENT_QUOTES, 'UTF-8') ?></span>
                        <a href="index.php?tab=dynamic&period=<?= htmlspecialchars($dynamicPeriod, ENT_QUOTES, 'UTF-8') ?>&ref=<?= urlencode($dynamicData['next_date']) ?>" class="btn btn-outline">Weiter &rarr;</a>
                        <a href="index.php?tab=dynamic&period=<?= htmlspecialchars($dynamicPeriod, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline">Heute</a>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($dynamicData)):
                $costs = $dynamicData['costs'];
                $energy = $dynamicData['energy'];
                $pStats = $dynamicData['price_stats'];
                $opt = $dynamicData['optimization'];
                $dynSet = $dynamicData['settings'];
                $chart = $dynamicData['chart'];
                $cacheStats = $dynamicData['cache_stats'];

                $fmtEur = static fn(float $v): string => number_format($v, 2, ',', '.') . ' €';
                $fmtSignedEur = static fn(float $v): string => ($v > 0 ? '+' : '') . number_format($v, 2, ',', '.') . ' €';
                $fmtSignedPct = static fn(float $v): string => ($v > 0 ? '+' : '') . number_format($v, 1, ',', '.') . ' %';
                $fmtCt = static fn(?float $v): string => $v !== null ? number_format($v, 2, ',', '.') . ' ct/kWh' : '–';
            ?>

            <!-- Drei Kostenberechnungen -->
            <div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; margin-bottom: 1.5rem;">
                <div class="card" style="padding: 1.25rem;">
                    <div class="kpi-label">1. Festtarif (Ist-Kosten)</div>
                    <div style="font-size: 1.6rem; font-weight: 700; margin: 0.35rem 0;">
                        <?= $fmtEur((float)$costs['fixed_eur']) ?>
                    </div>
                    <div style="font-size: 0.85rem; color: var(--color-text-muted);">
                        Arbeitspreis: <?= $fmtCt((float)$pStats['fixed_ct']) ?><br>
                        Netzbezug: <?= number_format((float)$energy['total_grid_kwh'], 1, ',', '.') ?> kWh
                    </div>
                </div>

                <div class="card" style="padding: 1.25rem;">
                    <div class="kpi-label">2. Dynamisch 1:1 (ohne Optimierung)</div>
                    <div style="font-size: 1.6rem; font-weight: 700; margin: 0.35rem 0; color: <?= $costs['diff_1to1_vs_fixed_eur'] <= 0 ? 'var(--pv-green)' : 'var(--color-red)' ?>;">
                        <?= $fmtEur((float)$costs['dynamic_1to1_eur']) ?>
                    </div>
                    <div style="font-size: 0.85rem; color: var(--color-text-muted);">
                        vs. Festtarif:
                        <strong style="color: <?= $costs['diff_1to1_vs_fixed_eur'] <= 0 ? 'var(--pv-green)' : 'var(--color-red)' ?>;">
                            <?= $fmtSignedEur((float)$costs['diff_1to1_vs_fixed_eur']) ?> (<?= $fmtSignedPct((float)$costs['diff_1to1_vs_fixed_pct']) ?>)
                        </strong><br>
                        Ø Preis: <?= $fmtCt($pStats['avg_ct']) ?>
                    </div>
                </div>

                <div class="card" style="padding: 1.25rem; border: 1px solid rgba(16, 185, 129, 0.35);">
                    <div class="kpi-label">3. Dynamisch (optimiert)</div>
                    <div style="font-size: 1.6rem; font-weight: 700; margin: 0.35rem 0; color: <?= $costs['diff_opt_vs_fixed_eur'] <= 0 ? 'var(--pv-green)' : 'var(--color-red)' ?>;">
                        <?= $fmtEur((float)$costs['dynamic_opt_eur']) ?>
                    </div>
                    <div style="font-size: 0.85rem; color: var(--color-text-muted);">
                        vs. Festtarif:
                        <strong style="color: <?= $costs['diff_opt_vs_fixed_eur'] <= 0 ? 'var(--pv-green)' : 'var(--color-red)' ?>;">
                            <?= $fmtSignedEur((float)$costs['diff_opt_vs_fixed_eur']) ?> (<?= $fmtSignedPct((float)$costs['diff_opt_vs_fixed_pct']) ?>)
                        </strong><br>
                        vs. 1:1:
                        <strong style="color: var(--pv-green);">
                            <?= $fmtSignedEur((float)$costs['diff_opt_vs_1to1_eur']) ?> (<?= $fmtSignedPct((float)$costs['diff_opt_vs_1to1_pct']) ?>)
                        </strong>
                    </div>
                </div>
            </div>

            <!-- Preisverlauf-Chart -->
            <div class="card u-mb-lg" style="padding: 1.25rem 1.5rem; margin-bottom: 1.5rem;">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.75rem;">
                    <h3 style="margin: 0; font-size: 1.05rem;">Preisverlauf (Brutto-Haushaltspreis inkl. <?= number_format((float)$dynSet['vat_pct'], 0, ',', '.') ?> % USt.)</h3>
                    <div style="font-size: 0.85rem; color: var(--color-text-muted); display: flex; gap: 1rem; flex-wrap: wrap;">
                        <span>Min: <strong><?= $fmtCt($pStats['min_ct']) ?></strong></span>
                        <span>Ø: <strong><?= $fmtCt($pStats['avg_ct']) ?></strong></span>
                        <span>Max: <strong><?= $fmtCt($pStats['max_ct']) ?></strong></span>
                        <span>Unter Festtarif: <strong><?= number_format((float)$pStats['below_fixed_pct'], 0, ',', '.') ?> %</strong> der Zeit</span>
                    </div>
                </div>
                <div style="position: relative; height: 300px; width: 100%;">
                    <canvas id="dynamicPriceChart"
                            data-labels="<?= htmlspecialchars(json_encode($chart['labels']), ENT_QUOTES, 'UTF-8') ?>"
                            data-dynamic="<?= htmlspecialchars(json_encode($chart['dynamic_ct']), ENT_QUOTES, 'UTF-8') ?>"
                            data-fixed="<?= htmlspecialchars(json_encode($chart['fixed_ct']), ENT_QUOTES, 'UTF-8') ?>"
                            data-grid-import="<?= htmlspecialchars(json_encode($chart['grid_import_kwh'] ?? []), ENT_QUOTES, 'UTF-8') ?>">
                    </canvas>
                </div>
                <?php if ($energy['coverage_pct'] < 99.0): ?>
                    <div style="margin-top: 0.75rem; font-size: 0.8rem; color: var(--color-text-muted);">
                        Hinweis: Für <?= number_format((float)$energy['coverage_pct'], 1, ',', '.') ?> % des Netzbezugs lagen gecachte Börsenpreise vor (Lücken werden mit dem Festtarif bewertet).
                    </div>
                <?php endif; ?>
            </div>

            <!-- Optimierungs-Aufschlüsselung -->
            <?php
                $totalOptSavings = (float)$opt['total_savings_eur'];
                $evSavings = (float)$opt['ev']['savings_eur'];
                $dwSavings = (float)$opt['dishwasher']['savings_eur'];
                $evSharePct = $totalOptSavings > 0 ? ($evSavings / $totalOptSavings) * 100.0 : 0.0;
                $dwSharePct = $totalOptSavings > 0 ? ($dwSavings / $totalOptSavings) * 100.0 : 0.0;
            ?>
            <div class="card" style="padding: 1.25rem 1.5rem; margin-bottom: 1.5rem;">
                <h3 style="margin-top: 0; font-size: 1.05rem;">Realistische Lastverschiebung (Optimierungsanteile)</h3>
                <div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; margin-bottom: 1rem;">
                    <div style="background: var(--bg-surface-hover); padding: 0.9rem; border-radius: 8px;">
                        <div class="kpi-label">🚗 Hebel 1: E-Auto (Wallbox)</div>
                        <div style="font-size: 1.25rem; font-weight: 700; color: var(--pv-green); margin: 0.25rem 0;">
                            -<?= $fmtEur($evSavings) ?>
                        </div>
                        <div style="font-size: 0.8rem; color: var(--color-text-muted);">
                            Anteil: <?= number_format($evSharePct, 0, ',', '.') ?> % &middot;
                            <?= (int)$opt['ev']['shifted_charges'] ?>/<?= (int)$opt['ev']['charges_count'] ?> Ladevorgänge &middot;
                            <?= number_format((float)$opt['ev']['shifted_kwh'], 1, ',', '.') ?> kWh verlagert
                        </div>
                    </div>
                    <div style="background: var(--bg-surface-hover); padding: 0.9rem; border-radius: 8px;">
                        <div class="kpi-label">🍽️ Hebel 2: Geschirrspüler (10–12 Uhr)</div>
                        <div style="font-size: 1.25rem; font-weight: 700; color: var(--pv-green); margin: 0.25rem 0;">
                            -<?= $fmtEur($dwSavings) ?>
                        </div>
                        <div style="font-size: 0.8rem; color: var(--color-text-muted);">
                            Anteil: <?= number_format($dwSharePct, 0, ',', '.') ?> % &middot;
                            <?= (int)$opt['dishwasher']['shifted_days'] ?>/<?= (int)$opt['dishwasher']['detected_days'] ?> Spültage &middot;
                            <?= number_format((float)$opt['dishwasher']['shifted_kwh'], 1, ',', '.') ?> kWh verlagert
                        </div>
                    </div>
                </div>
                <div style="font-size: 0.82rem; color: var(--color-text-muted); line-height: 1.45;">
                    <strong>Modell-Annahmen:</strong> Kochen (ca. 17–20 Uhr), Backen (ca. 13–16 Uhr), Waschmaschine/Trockner sowie der reale PV-Eigenverbrauch und die Hausbatterie bleiben unverändert im historischen Netzbezugsprofil. Verschoben werden ausschließlich Heim-Ladevorgänge (max. <?= number_format((float)$dynSet['wallbox_kw'], 1, ',', '.') ?> kW, Fenster <?= (int)$dynSet['ev_window_h'] ?> h) sowie erkannte Geschirrspüler-Spitzen (10–12 Uhr, <?= number_format((float)$dynSet['dishwasher_kwh'], 1, ',', '.') ?> kWh/Spülgang).
                </div>
            </div>

            <!-- Konfiguration & Börsenpreis-Cache -->
            <div class="card" style="padding: 1.25rem 1.5rem;">
                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem; margin-bottom: 1rem;">
                    <h3 style="margin: 0; font-size: 1.05rem;">Tarif- & Simulationsparameter</h3>
                    <form method="post" action="index.php?tab=dynamic&period=<?= htmlspecialchars($dynamicPeriod, ENT_QUOTES, 'UTF-8') ?>&ref=<?= urlencode($dynamicData['ref_date']) ?>" style="margin: 0;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="sync_spot_prices">
                        <button type="submit" class="btn btn-outline">🔄 Börsenpreise synchronisieren / Historie laden</button>
                    </form>
                </div>

                <form method="post" action="index.php?tab=dynamic&period=<?= htmlspecialchars($dynamicPeriod, ENT_QUOTES, 'UTF-8') ?>&ref=<?= urlencode($dynamicData['ref_date']) ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_dynamic_tariff_settings">

                    <div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 0.9rem; margin-bottom: 1rem;">
                        <div>
                            <label for="fixed_fee_net_kwh" style="display: block; font-size: 0.8rem; color: var(--color-text-muted); margin-bottom: 0.25rem;">Fixblock netto (€/kWh)</label>
                            <input type="number" step="0.0001" min="0" max="1" id="fixed_fee_net_kwh" name="fixed_fee_net_kwh" value="<?= htmlspecialchars(number_format((float)$dynSet['fixed_fee_net_kwh'], 4, '.', ''), ENT_QUOTES, 'UTF-8') ?>" class="yield-input" style="width: 100%;">
                        </div>
                        <div>
                            <label for="vat_pct" style="display: block; font-size: 0.8rem; color: var(--color-text-muted); margin-bottom: 0.25rem;">Umsatzsteuer (%)</label>
                            <input type="number" step="0.1" min="0" max="50" id="vat_pct" name="vat_pct" value="<?= htmlspecialchars(number_format((float)$dynSet['vat_pct'], 1, '.', ''), ENT_QUOTES, 'UTF-8') ?>" class="yield-input" style="width: 100%;">
                        </div>
                        <div>
                            <label for="wallbox_kw" style="display: block; font-size: 0.8rem; color: var(--color-text-muted); margin-bottom: 0.25rem;">Max. Wallbox-Leistung (kW)</label>
                            <input type="number" step="0.1" min="1" max="50" id="wallbox_kw" name="wallbox_kw" value="<?= htmlspecialchars(number_format((float)$dynSet['wallbox_kw'], 1, '.', ''), ENT_QUOTES, 'UTF-8') ?>" class="yield-input" style="width: 100%;">
                        </div>
                        <div>
                            <label for="ev_window_h" style="display: block; font-size: 0.8rem; color: var(--color-text-muted); margin-bottom: 0.25rem;">E-Auto Verschiebefenster (h)</label>
                            <input type="number" step="1" min="1" max="48" id="ev_window_h" name="ev_window_h" value="<?= (int)$dynSet['ev_window_h'] ?>" class="yield-input" style="width: 100%;">
                        </div>
                        <div>
                            <label for="dishwasher_kwh" style="display: block; font-size: 0.8rem; color: var(--color-text-muted); margin-bottom: 0.25rem;">Geschirrspüler Bedarf (kWh)</label>
                            <input type="number" step="0.1" min="0.2" max="5" id="dishwasher_kwh" name="dishwasher_kwh" value="<?= htmlspecialchars(number_format((float)$dynSet['dishwasher_kwh'], 1, '.', ''), ENT_QUOTES, 'UTF-8') ?>" class="yield-input" style="width: 100%;">
                        </div>
                        <div>
                            <label for="dishwasher_min_advantage_ct" style="display: block; font-size: 0.8rem; color: var(--color-text-muted); margin-bottom: 0.25rem;">Min. Vorteil Spüler (ct)</label>
                            <input type="number" step="0.5" min="0" max="100" id="dishwasher_min_advantage_ct" name="dishwasher_min_advantage_ct" value="<?= htmlspecialchars(number_format((float)$dynSet['dishwasher_min_advantage_ct'], 1, '.', ''), ENT_QUOTES, 'UTF-8') ?>" class="yield-input" style="width: 100%;">
                        </div>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.75rem;">
                        <span style="font-size: 0.8rem; color: var(--color-text-muted);">
                            Preis-Cache: <?= (int)($cacheStats['total_slots'] ?? 0) ?> Slots
                            <?php if (!empty($cacheStats['min_slot']) && !empty($cacheStats['max_slot'])): ?>
                                (<?= date('d.m.Y', strtotime($cacheStats['min_slot'])) ?> – <?= date('d.m.Y', strtotime($cacheStats['max_slot'])) ?>)
                            <?php endif; ?>
                        </span>
                        <button type="submit" class="btn">💾 Parameter speichern</button>
                    </div>
                </form>
            </div>
            <?php endif; ?>

        <?php elseif ($tab === 'history'): ?>
            <div class="section-title">Aggregierte Werte der Vergangenheit</div>
            
            <!-- Interval-Switcher -->
            <div class="period-switcher" style="margin-bottom: 1.5rem; justify-content: flex-start;">
                <a href="index.php?tab=history&interval=day" class="btn <?= $historyInterval === 'day' ? '' : 'btn-outline' ?>">Täglich</a>
                <a href="index.php?tab=history&interval=week" class="btn <?= $historyInterval === 'week' ? '' : 'btn-outline' ?>">Wöchentlich</a>
                <a href="index.php?tab=history&interval=month" class="btn <?= $historyInterval === 'month' ? '' : 'btn-outline' ?>">Monatlich</a>
                <a href="index.php?tab=history&interval=year" class="btn <?= $historyInterval === 'year' ? '' : 'btn-outline' ?>">Jährlich</a>
            </div>

            <div style="display: grid; gap: 1rem;">
                <?php if (empty($historyDays)): ?>
                    <div class="no-data">Keine historischen Daten gefunden.</div>
                <?php else: 
                    $months = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
                    foreach ($historyDays as $day): 
                        $ts = strtotime($day['period_start']);
                        $dateLabel = match ($historyInterval) {
                            'week' => 'KW ' . date('W, o', $ts),
                            'month' => $months[(int)date('n', $ts)] . ' ' . date('Y', $ts),
                            'year' => date('Y', $ts),
                            default => date('d.m.Y', $ts),
                        };
                        
                        $yieldKwh = (float)$day['yield_kwh'];
                        $importKwh = (float)$day['grid_import_kwh'];
                        $exportKwh = (float)$day['grid_export_kwh'];
                        $houseLoadKwh = (float)$day['house_load_kwh'];
                        
                        $cost = $importKwh * $importPrice;
                        $revenue = $exportKwh * $exportPrice;
                        $netto = $revenue - $cost;
                    ?>
                        <div class="card" style="padding: 1rem 1.5rem;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem; flex-wrap: wrap; gap: 0.5rem;">
                                <h3 style="margin: 0; font-size: 1.1rem;">
                                    📅 <?= htmlspecialchars($dateLabel, ENT_QUOTES, 'UTF-8') ?>
                                </h3>
                                <div style="font-weight: bold; <?= $netto >= 0 ? 'color: var(--pv-green);' : 'color: var(--color-red);' ?>">
                                    Bilanz: <?= $netto >= 0 ? '+' : '' ?><?= number_format($netto, 2, ',', '.') ?> €
                                </div>
                            </div>
                            
                            <div class="kpi-grid" style="grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 0.5rem;">
                                <div style="background: var(--bg-surface-hover); padding: 0.75rem; border-radius: 8px;">
                                    <div class="kpi-label" style="font-size: 0.8rem; margin-bottom: 0.25rem;">☀️ PV-Ertrag</div>
                                    <div style="font-weight: 600; font-size: 1rem; color: var(--pv-green);">
                                        <?= number_format($yieldKwh, 1, ',', '.') ?> kWh
                                    </div>
                                </div>
                                <div style="background: var(--bg-surface-hover); padding: 0.75rem; border-radius: 8px;">
                                    <div class="kpi-label" style="font-size: 0.8rem; margin-bottom: 0.25rem;">🏠 Verbrauch</div>
                                    <div style="font-weight: 600; font-size: 1rem; color: var(--color-text);">
                                        <?= number_format($houseLoadKwh, 1, ',', '.') ?> kWh
                                    </div>
                                </div>
                                <div style="background: var(--bg-surface-hover); padding: 0.75rem; border-radius: 8px;">
                                    <div class="kpi-label" style="font-size: 0.8rem; margin-bottom: 0.25rem;">⚡ Netzbezug</div>
                                    <div style="font-weight: 600; font-size: 1rem; color: var(--color-red);">
                                        <?= number_format($importKwh, 1, ',', '.') ?> kWh
                                    </div>
                                    <div style="font-size: 0.75rem; color: var(--color-text-muted);">
                                        (~<?= number_format($cost, 2, ',', '.') ?> €)
                                    </div>
                                </div>
                                <div style="background: var(--bg-surface-hover); padding: 0.75rem; border-radius: 8px;">
                                    <div class="kpi-label" style="font-size: 0.8rem; margin-bottom: 0.25rem;">📤 Netzeinspeisung</div>
                                    <div style="font-weight: 600; font-size: 1rem; color: var(--pv-green);">
                                        <?= number_format($exportKwh, 1, ',', '.') ?> kWh
                                    </div>
                                    <div style="font-size: 0.75rem; color: var(--color-text-muted);">
                                        (~<?= number_format($revenue, 2, ',', '.') ?> €)
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <!-- Paginierung Historie -->
            <div class="pagination" style="margin-top: 2rem;">
                <?php if ($historyPage > 1): ?>
                    <a href="?tab=history&interval=<?= htmlspecialchars($historyInterval, ENT_QUOTES, 'UTF-8') ?>&hpage=<?= $historyPage - 1 ?>" class="btn btn-outline">&larr; Zurück</a>
                <?php else: ?>
                    <span class="btn btn-outline disabled">&larr; Zurück</span>
                <?php endif; ?>

                <span class="page-info">Seite <?= $historyPage ?> von <?= $historyTotalPages ?></span>

                <?php if ($historyPage < $historyTotalPages): ?>
                    <a href="?tab=history&interval=<?= htmlspecialchars($historyInterval, ENT_QUOTES, 'UTF-8') ?>&hpage=<?= $historyPage + 1 ?>" class="btn btn-outline">Weiter &rarr;</a>
                <?php else: ?>
                    <span class="btn btn-outline disabled">Weiter &rarr;</span>
                <?php endif; ?>
            </div>

        <?php else: // $tab === 'live' ?>

        <!-- Sektion 1: Live-Energiefluss-Diagramm -->
        <div class="section-title">Live-Energiefluss</div>
        <div class="energy-flow-card">
            <div class="energy-flow-container">
                <svg class="flow-svg" viewBox="0 0 650 260">
                    <path id="line-pv-house" class="flow-line" d="M 325 65 L 325 195" stroke="var(--bg-surface-hover)"/>
                    <path id="line-bat-house" class="flow-line" d="M 108 195 L 325 195"
                          stroke="var(--bg-surface-hover)"/>
                    <path id="line-grid-house" class="flow-line" d="M 542 195 L 325 195"
                          stroke="var(--bg-surface-hover)"/>
                </svg>

                <?php
                // Stündliche Prognose-Map für das Frontend aufbereiten (z. B. ["12:00" => 2500, "13:00" => 3100, ...])
                $frontendForecastMap = [];
                foreach ($hourlyForecasts as $row) {
                    $timeKey = date('H', strtotime($row['forecast_time'])); // Auf volle Stunde runden oder H:i nutzen
                    $frontendForecastMap[$timeKey] = (float)$row['watts'] * $biasFactor;
                }
                ?>
                <div class="flow-node node-pv state-gray" id="node-pv"
                     data-forecast="<?= htmlspecialchars(json_encode($frontendForecastMap), ENT_QUOTES, 'UTF-8') ?>">
                    <div class="flow-node-icon" id="pv-icon">☀️</div>
                    <div class="flow-node-title">Solar (PV)</div>
                    <div class="flow-node-value val-gray" data-flow="pv_power">0 W</div>
                    <div class="flow-node-subtext" id="pv-subtext"></div>
                </div>

                <div class="flow-node node-battery state-gray" id="node-battery">
                    <div class="flow-node-icon">
                        <!-- Dynamisches SVG-Batterie-Icon -->
                        <svg class="battery-icon" viewBox="0 0 24 24" width="28" height="28">
                            <!-- Äußerer Rahmen der Batterie -->
                            <rect x="2" y="5" width="16" height="14" rx="2" fill="none" stroke="currentColor"
                                  stroke-width="2"/>
                            <!-- Batterie-Pol -->
                            <path d="M 18 9 L 21 9 L 21 15 L 18 15 Z" fill="currentColor"/>
                            <!-- Füllstand -->
                            <rect class="battery-level-fill" x="4" y="7" width="12" height="10" rx="1"
                                  fill="currentColor"/>
                        </svg>
                    </div>
                    <div class="flow-node-title">Batterie (<span data-live="battery_soc">0</span>%)</div>
                    <div class="flow-node-value val-gray" data-flow="battery_power">0 W</div>
                    <div class="flow-node-subtext" id="bat-subtext"></div>
                </div>

                <div class="flow-node node-house">
                    <div class="flow-node-icon">🏠</div>
                    <div class="flow-node-title">Hauslast</div>
                    <div class="flow-node-value text-info" data-flow="house_load">
                        <?= isset($liveData['house_load_w']) ? number_format($liveData['house_load_w'], 0, ',', '.') : '0' ?>
                        W
                    </div>
                </div>

                <div class="flow-node node-grid state-gray" id="node-grid">
                    <div class="flow-node-icon">⚡</div>
                    <div class="flow-node-title">Öff. Netz</div>
                    <div class="flow-node-value val-gray" data-flow="grid_total_w">0 W</div>
                    <div class="flow-node-subtext" id="grid-subtext"></div>
                </div>
            </div>
        </div>

        <!-- Zusätzliche Live-KPIs unter dem Energiefluss -->
        <!-- Zusätzliche Live-KPIs unter dem Energiefluss -->
        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="kpi-label">Ertrag Heute</div>
                <div class="kpi-value kpi-value-sm text-warning">
                    <span id="kpi-yield-kwh"><?= number_format($yieldDailyKwh, 2, ',', '.') ?></span>
                    <span class="kpi-unit">kWh</span>
                </div>
                <div class="kpi-note kpi-note-muted">
                    (~<span id="kpi-yield-rev"><?= number_format($yieldRevenue, 2, ',', '.') ?></span> €)
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Peak-Leistung Heute</div>
                <div class="kpi-value kpi-value-sm">
                    <span id="kpi-peak-w"><?= number_format($todayPeakW, 0, ',', '.') ?></span>
                    <span class="kpi-unit">W</span>
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Netzbezug (Heute)</div>
                <div class="kpi-value kpi-value-sm text-danger">
                    <span id="kpi-import-kwh"><?= number_format($gridImportKwh, 2, ',', '.') ?></span> <span
                            class="kpi-unit">kWh</span>
                </div>
                <div class="kpi-note kpi-note-muted">
                    (~<span id="kpi-import-cost"><?= number_format($gridImportCost, 2, ',', '.') ?></span> €)
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Netzeinspeisung (Heute)</div>
                <div class="kpi-value kpi-value-sm text-success">
                    <span id="kpi-export-kwh"><?= number_format($gridExportKwh, 2, ',', '.') ?></span> <span
                            class="kpi-unit">kWh</span>
                </div>
                <div class="kpi-note kpi-note-muted">
                    (~<span id="kpi-export-rev"><?= number_format($gridExportRevenue, 2, ',', '.') ?></span> €)
                </div>
            </div>
        </div>

        <!-- Sektion 2: Prognose & Abweichung KPI-Karten -->
        <div class="section-title">Prognose & KPI</div>
        <div class="kpi-grid">
            <div class="kpi-card">
                <div class="kpi-label">Prognose Heute</div>
                <div class="kpi-value kpi-value-sm">
                    <?php
                    $correctedTodayKwh = $todayKwh * $biasFactor;
                    echo $correctedTodayKwh > 0 ? number_format($correctedTodayKwh, 1, ',', '.') : '–';
                    ?>
                    <span class="kpi-unit">kWh</span>
                </div>
                <?php if ($systemBias !== null): ?>
                    <div class="kpi-note kpi-note-muted">
                        (<?= number_format($todayKwh, 1, ',', '.') ?> kWh)
                    </div>
                <?php endif; ?>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Peak-Leistung Heute</div>
                <div class="kpi-value kpi-value-sm">
                    <?= $peakWatts > 0 ? number_format($peakWatts, 0, ',', '.') : '–' ?>
                    <span class="kpi-unit">W</span>
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Wetter Heute</div>
                <?php $wx = getWeatherLabel($todayKwh); ?>
                <div class="kpi-value kpi-value-sm">
                    <?= $wx['icon'] ?> <span class="kpi-unit"><?= $wx['label'] ?></span>
                </div>
            </div>
            <div class="kpi-card">
                <div class="kpi-label">Systemabweichung</div>
                <div class="kpi-value kpi-value-sm kpi-value-colored"
                     style="--value-color: <?= $systemBias >= 0 ? 'var(--pv-green)' : 'var(--color-red)' ?>;">
                    <?= $systemBias !== null ? ($systemBias > 0 ? '+' : '') . number_format($systemBias, 1, ',', '.') : '–' ?>
                    <span class="kpi-unit">%</span>
                </div>
            </div>
        </div>

        <!-- Sektion 3: Leistungsverlauf heute (Prognose vs. Real als Liniendiagramm) -->
        <div class="chart-section">
            <div class="section-title">Leistungsverlauf – Heute (Prognose vs. Real)</div>

            <?php if (!empty($hourlyForecasts)): ?>
                <div class="card u-mb-lg" style="padding: 1rem 1.5rem;">
                    <div style="position: relative; height:280px; width:100%;">
                        <canvas id="todayComparisonChart"
                                data-labels="<?= htmlspecialchars(json_encode($hourlyLabels), ENT_QUOTES, 'UTF-8') ?>"
                                data-forecast="<?= htmlspecialchars(json_encode($forecastValues), ENT_QUOTES, 'UTF-8') ?>"
                                data-corrected-forecast="<?= htmlspecialchars(json_encode($correctedForecastValues), ENT_QUOTES, 'UTF-8') ?>"
                                data-actual="<?= htmlspecialchars(json_encode($actualValues), ENT_QUOTES, 'UTF-8') ?>">
                        </canvas>
                    </div>
                </div>
            <?php else: ?>
                <div class="no-data">
                    Noch keine stündlichen Prognosedaten für heute vorhanden.<br>
                    <small>Der Cronjob befüllt diese Ansicht automatisch.</small>
                </div>
            <?php endif; ?>
        </div>

        <!-- Sektion 4: Mehrtages-Prognose & Erfassung -->
        <div class="chart-section">
            <div class="section-title">Mehrtages-Prognose & Erfassung</div>

            <?php if (isset($successMessage)): ?>
                <div class="alert alert-success"><?= htmlspecialchars($successMessage, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if (isset($errorMessage)): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($errorMessage, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if (!empty($dailyForecasts)):
                $maxDayWh = max(array_column($dailyForecasts, 'watt_hours_day'));
                if ($maxDayWh < 1) $maxDayWh = 1;
                ?>
                <form action="" method="POST">
                    <input type="hidden" name="action" value="save_real_yield">
                    <input type="hidden" name="csrf_token"
                           value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="table-responsive">
                        <table class="forecast-table stack-table">
                            <thead>
                            <tr>
                                <th>Datum</th>
                                <th>Wetter</th>
                                <th class="text-right">Prognose</th>
                                <th class="text-right text-warning">Tatsächlich</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($dailyForecasts as $day):
                                $kwh = round($day['watt_hours_day'] / 1000, 2);
                                $isToday = ($day['forecast_date'] === date('Y-m-d'));
                                $barPct = round($day['watt_hours_day'] / $maxDayWh * 100);
                                $wx = getWeatherLabel($kwh);
                                $dateObj = DateTime::createFromFormat('Y-m-d', $day['forecast_date']);
                                $weekday = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)$dateObj->format('w')];

                                $realKwh = '';
                                if (isset($day['real_watt_hours_day'])) {
                                    $realKwh = number_format($day['real_watt_hours_day'] / 1000, 2, ',', '');
                                }
                                ?>
                                <tr class="<?= $isToday ? 'is-today-row' : '' ?>">
                                    <td data-label="Datum">
                                        <strong><?= $weekday ?>, <?= $dateObj->format('d.m.') ?></strong>
                                    </td>
                                    <td data-label="Wetter"><?= $wx['icon'] ?> <?= $wx['label'] ?></td>
                                    <td data-label="Prognose" class="yield-value text-right u-nowrap">
                                        <?php $correctedKwh = $kwh * $biasFactor; ?>
                                        <strong><?= number_format($correctedKwh, 2, ',', '.') ?> kWh</strong>
                                        <?php if ($systemBias !== null): ?>
                                            <span class="kpi-note kpi-note-muted">(<?= number_format($kwh, 2, ',', '.') ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Tatsächlich" class="text-right">
                                        <input type="text"
                                               class="yield-input"
                                               name="real_yield[<?= htmlspecialchars($day['forecast_date'], ENT_QUOTES, 'UTF-8') ?>]"
                                               value="<?= htmlspecialchars($realKwh, ENT_QUOTES, 'UTF-8') ?>"
                                               placeholder="-,--"
                                                <?= ($day['forecast_date'] > date('Y-m-d')) ? 'disabled' : '' ?>
                                        > <small class="input-unit">kWh</small>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-save">💾 Erträge speichern</button>
                    </div>
                </form>
            <?php else: ?>
                <div class="no-data">
                    Noch keine Prognosedaten in der Datenbank.<br>
                    <small>Bitte den Forecast-Cronjob einmalig manuell ausführen.</small>
                </div>
            <?php endif; ?>
        </div>

        <!-- Sektion 5: Historische Telemetrie-Daten & Grafische Auswertung -->
        <div class="chart-section u-mt-lg" id="telemetry-section">
            <div class="section-title">Historische Telemetrie-Daten & Verlauf</div>

            <!-- Zeit-Filterbuttons -->
            <div class="period-switcher">
                <a href="?tel_filter=tag&page=1#telemetry-section" class="btn <?= $telemetryFilter === 'tag' ? '' : 'btn-outline' ?>">Heute</a>
                <a href="?tel_filter=letzter_tag&page=1#telemetry-section" class="btn <?= $telemetryFilter === 'letzter_tag' ? '' : 'btn-outline' ?>">Letzter Tag</a>
                <a href="?tel_filter=woche&page=1#telemetry-section" class="btn <?= $telemetryFilter === 'woche' ? '' : 'btn-outline' ?>">Letzte
                    7 Tage</a>
                <a href="?tel_filter=monat&page=1#telemetry-section" class="btn <?= $telemetryFilter === 'monat' ? '' : 'btn-outline' ?>">Letzte
                    30 Tage</a>
            </div>

            <!-- Grafische Chart-Auswertung -->
            <?php if (!empty($chartRows)): ?>
                <div class="card u-mb-lg" style="padding: 1rem 1.5rem;">
                    <div style="position: relative; height:320px; width:100%;">
                        <canvas id="telemetryChart"
                                data-labels="<?= htmlspecialchars(json_encode($chartLabels), ENT_QUOTES, 'UTF-8') ?>"
                                data-pv="<?= htmlspecialchars(json_encode($chartPv), ENT_QUOTES, 'UTF-8') ?>"
                                data-house="<?= htmlspecialchars(json_encode($chartHouse), ENT_QUOTES, 'UTF-8') ?>"
                                data-grid-import="<?= htmlspecialchars(json_encode($chartGridImport), ENT_QUOTES, 'UTF-8') ?>"
                                data-grid-export="<?= htmlspecialchars(json_encode($chartGridExport), ENT_QUOTES, 'UTF-8') ?>"
                                data-bat-charge="<?= htmlspecialchars(json_encode($chartBatCharge), ENT_QUOTES, 'UTF-8') ?>"
                                data-bat-discharge="<?= htmlspecialchars(json_encode($chartBatDischarge), ENT_QUOTES, 'UTF-8') ?>"
                                data-soc="<?= htmlspecialchars(json_encode($chartSoc), ENT_QUOTES, 'UTF-8') ?>">
                        </canvas>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (!empty($telemetryRecords)): ?>
                <div class="table-responsive">
                    <table class="data-table stack-table">
                        <thead>
                        <tr>
                            <th>Zeitpunkt</th>
                            <th class="text-right">PV (W)</th>
                            <th class="text-right">Haus (W)</th>
                            <th class="text-right">Netz (W)</th>
                            <th class="text-right">SoC (%)</th>
                            <th class="text-right">Bat (W)</th>
                            <th class="text-right">Tagesertrag</th>
                        </tr>
                        </thead>
                        <tbody id="telemetry-table-body">
                        <?php foreach ($telemetryRecords as $row):
                            $soc = (int)($row['battery_soc_pct'] ?? 0);
                            $socColorClass = getBatteryColorClass($soc);
                            ?>
                            <tr>
                                <td data-label="Zeitpunkt"><?= htmlspecialchars($row['last_update'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td data-label="PV (W)"
                                    class="text-right"><?= number_format((float)$row['pv_power_w'], 0, ',', '.') ?> W
                                </td>
                                <td data-label="Haus (W)"
                                    class="text-right"><?= number_format((float)$row['house_load_w'], 0, ',', '.') ?> W
                                </td>
                                <td data-label="Netz (W)"
                                    class="text-right"><?= number_format((float)$row['grid_total_w'], 0, ',', '.') ?> W
                                </td>
                                <td data-label="SoC (%)"
                                    class="text-right <?= $socColorClass ?> amount-bold"><?= $soc ?> %
                                </td>
                                <td data-label="Bat (W)"
                                    class="text-right"><?= number_format((float)$row['battery_power_w'], 0, ',', '.') ?>
                                    W
                                </td>
                                <td data-label="Tagesertrag"
                                    class="text-right"><?= number_format((float)$row['yield_daily_kwh'], 2, ',', '.') ?>
                                    kWh
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Paginierung -->
                <div class="pagination">
                    <?php if ($page > 1): ?>
                        <a href="?tel_filter=<?= $telemetryFilter ?>&page=<?= $page - 1 ?>#telemetry-section"
                           class="btn btn-outline">&larr;
                            Zurück</a>
                    <?php else: ?>
                        <span class="btn btn-outline disabled">&larr; Zurück</span>
                    <?php endif; ?>

                    <span class="page-info">Seite <?= $page ?> von <?= $totalPages ?></span>

                    <?php if ($page < $totalPages): ?>
                        <a href="?tel_filter=<?= $telemetryFilter ?>&page=<?= $page + 1 ?>#telemetry-section"
                           class="btn btn-outline">Weiter
                            &rarr;</a>
                    <?php else: ?>
                        <span class="btn btn-outline disabled">Weiter &rarr;</span>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="no-data">
                    Keine historischen Telemetriedaten für den ausgewählten Zeitraum gefunden.
                </div>
            <?php endif; ?>
        </div>
        <?php endif; // End tab switch ?>
    </main>
</div>

<script src="../js/pv-dashboard.js?v=<?= APP_VERSION ?>" defer></script>
<?php include __DIR__ . '/../shared/footer_scripts.php'; ?>
</body>
</html>

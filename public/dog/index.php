<?php

declare(strict_types=1);

require_once __DIR__ . '/../../bootstrap.php';

use Kai\Tools\Dog\DogRepository;
use Kai\Tools\Dog\FeedingCalculatorService;
use Kai\Tools\Dog\FoodRepository;
use Kai\Tools\Dog\JournalRepository;
use Kai\Tools\Shared\Security\Auth;

// 1. Auth-Check — immer zuerst
Auth::requirePage('dog_read');

$canWrite = Auth::hasPermission('dog_write');
$canWriteJournal = $canWrite || Auth::hasPermission('dog_journal_write');

$dogRepo = new DogRepository();
$foodRepo = new FoodRepository();
$journalRepo = new JournalRepository();
$calculator = new FeedingCalculatorService();

$profile = $dogRepo->getPrimaryProfile();
$dogId = $profile !== null ? (int)$profile['id'] : null;

$foods = $foodRepo->getAllFoods();
$weights = $dogId !== null ? $dogRepo->getWeights($dogId, 100) : [];
$latestWeight = $weights[0] ?? null;
$healthEvents = $dogId !== null ? $dogRepo->getHealthEvents($dogId) : [];
$insurances = $dogId !== null ? $dogRepo->getInsurances($dogId) : [];
$journalEntries = $dogId !== null ? $journalRepo->getEntries($dogId, 100) : [];
$bankContracts = $dogRepo->getAvailableBankContracts();

$activeFood = null;
if ($profile !== null && !empty($profile['active_food_id'])) {
    foreach ($foods as $f) {
        if ((int)$f['id'] === (int)$profile['active_food_id']) {
            $activeFood = $f;
            break;
        }
    }
}

$ageInfo = $calculator->calculateAge($profile['birth_date'] ?? null);
$feedingPlan = $calculator->calculateFeedingPlan($profile, $latestWeight, $activeFood);

// Gesundheits-Zusammenfassung für die Schnellzugriff-Karte
$overdueCount = 0;
$dueSoonCount = 0;
$nextDueEvent = null;
foreach ($healthEvents as $ev) {
    if ($ev['status'] === 'overdue') {
        $overdueCount++;
    } elseif ($ev['status'] === 'due_soon') {
        $dueSoonCount++;
    }
    if ($nextDueEvent === null && !empty($ev['next_due_at'])) {
        $nextDueEvent = $ev;
    }
}

$healthTypeMeta = [
    'vaccination' => ['icon' => '💉', 'label' => 'Impfung'],
    'tick_flea' => ['icon' => '🪲', 'label' => 'Zecken-/Flohschutz'],
    'deworming' => ['icon' => '💊', 'label' => 'Wurmkur'],
    'medication' => ['icon' => '🩺', 'label' => 'Medikament'],
    'vet_visit' => ['icon' => '🏥', 'label' => 'Tierarztbesuch'],
    'other' => ['icon' => '📋', 'label' => 'Sonstiges'],
];

$insuranceTypeLabels = [
    'liability' => 'Tierhalterhaftpflicht',
    'health' => 'Tierkrankenversicherung',
    'surgery' => 'OP-Versicherung',
    'other' => 'Sonstige Versicherung',
];

$insuranceStatusLabels = [
    'active' => 'Aktiv',
    'cancelled' => 'Gekündigt',
    'ended' => 'Beendet',
];

$activeInsurances = [];
$archivedInsurances = [];
$hasActiveLiability = false;
$hasActiveHealth = false;
$monthlyInsuranceTotal = 0.0;

foreach ($insurances as $ins) {
    if (!empty($ins['is_active_policy'])) {
        $activeInsurances[] = $ins;
        if ($ins['insurance_type'] === 'liability') {
            $hasActiveLiability = true;
        }
        if ($ins['insurance_type'] === 'health' || $ins['insurance_type'] === 'surgery') {
            $hasActiveHealth = true;
        }
        if ($ins['effective_monthly_premium'] !== null) {
            $monthlyInsuranceTotal += (float)$ins['effective_monthly_premium'];
        }
    } else {
        $archivedInsurances[] = $ins;
    }
}

$foodTypeLabels = [
    'dry' => 'Trockenfutter',
    'wet' => 'Nassfutter',
    'barf' => 'BARF',
    'mixed' => 'Mischfütterung',
];

$lifeStageLabels = [
    'puppy' => 'Welpe (Puppy)',
    'junior' => 'Junghund (Junior)',
    'adult' => 'Erwachsen (Adult)',
    'senior' => 'Senior',
    'all' => 'Alle Phasen',
];

$genderLabels = [
    'male' => 'Rüde',
    'female' => 'Hündin',
    'unknown' => 'Unbekannt',
];

$journalMoodMeta = [
    'happy' => ['icon' => '🐾', 'label' => 'Schöner Moment'],
    'milestone' => ['icon' => '🎉', 'label' => 'Meilenstein'],
    'adventure' => ['icon' => '🌲', 'label' => 'Abenteuer'],
    'funny' => ['icon' => '😄', 'label' => 'Lustig'],
    'cuddle' => ['icon' => '🥰', 'label' => 'Kuschelzeit'],
    'training' => ['icon' => '🎓', 'label' => 'Training'],
];

// Daten für das Gewichts-Diagramm (chronologisch aufsteigend)
$chartWeights = array_reverse(array_slice($weights, 0, 30));
$chartPayload = array_map(static fn(array $w): array => [
    'date' => date('d.m.', strtotime((string)$w['measured_at'])),
    'fullDate' => date('d.m.Y', strtotime((string)$w['measured_at'])),
    'kg' => (float)$w['weight_kg'],
], $chartWeights);

function formatGermanDate(?string $isoDate): string
{
    if ($isoDate === null || trim($isoDate) === '') {
        return '—';
    }
    $ts = strtotime($isoDate);
    return $ts !== false ? date('d.m.Y', $ts) : $isoDate;
}

function formatRationRange(?float $min, ?float $max, string $unit): string
{
    if ($min === null && $max === null) {
        return 'alle';
    }
    $fmtMin = $min !== null ? rtrim(rtrim(number_format($min, 1, ',', '.'), '0'), ',') : null;
    $fmtMax = $max !== null ? rtrim(rtrim(number_format($max, 1, ',', '.'), '0'), ',') : null;
    if ($fmtMin !== null && $fmtMax !== null) {
        return $fmtMin . '–' . $fmtMax . ' ' . $unit;
    }
    if ($fmtMin !== null) {
        return 'ab ' . $fmtMin . ' ' . $unit;
    }
    return 'bis ' . $fmtMax . ' ' . $unit;
}

$dogName = $profile !== null ? (string)$profile['name'] : 'Mein Hund';
$hasTaxTagImage = $profile !== null && !empty($profile['tax_tag_image_path']);
$taxTagStatus = $calculator->calculateTaxTagStatus($profile);
$vetWebsiteUrl = '';
if ($profile !== null && !empty($profile['vet_website'])) {
    $rawUrl = trim((string)$profile['vet_website']);
    if (preg_match('#^https?://#i', $rawUrl) === 1 && filter_var($rawUrl, FILTER_VALIDATE_URL) !== false) {
        $vetWebsiteUrl = $rawUrl;
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= Auth::csrfToken() ?>">
    <title>🐾 <?= htmlspecialchars($dogName, ENT_QUOTES, 'UTF-8') ?> – Kai</title>
    <link rel="stylesheet" href="../css/style.css?v=<?= APP_VERSION ?>">
    <?php include __DIR__ . '/../shared/head-pwa.php'; ?>
</head>
<?php include __DIR__ . '/../shared/body-tag.php'; ?>
<div class="container">
    <header class="page-header">
        <div>
            <h1>🐾 <?= htmlspecialchars($dogName, ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="page-header-sub">
                <?php if ($profile !== null): ?>
                    <?= htmlspecialchars((string)($profile['breed'] ?: 'Rasse nicht angegeben'), ENT_QUOTES, 'UTF-8') ?>
                    &bull; <?= htmlspecialchars($ageInfo['label'], ENT_QUOTES, 'UTF-8') ?>
                    <?php if (!empty($ageInfo['human_label'])): ?>
                        &bull; <span title="UCSD-Labrador-Studie (Wang et al., 2020): 16 × ln(Jahre) + 31"><?= htmlspecialchars($ageInfo['human_label'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php endif; ?>
                    <?php if ($latestWeight !== null): ?>
                        &bull; <?= number_format((float)$latestWeight['weight_kg'], 2, ',', '.') ?> kg
                    <?php endif; ?>
                <?php else: ?>
                    Hunde-Verwaltung, Welpen-Gewicht &amp; KI-Futterplanung
                <?php endif; ?>
            </p>
        </div>
        <div class="page-header-actions">
            <?php if ($canWrite): ?>
                <button type="button" class="btn btn-primary btn-sm js-open-profile-modal">
                    <?= $profile !== null ? '⚙️ Profil bearbeiten' : '➕ Hund anlegen' ?>
                </button>
            <?php endif; ?>
            <a href="../index.php" class="btn btn-outline btn-sm">← Dashboard</a>
        </div>
    </header>

    <div id="dog-toast" class="dog-toast hidden" role="status" aria-live="polite"></div>

    <?php if ($profile === null): ?>
        <section class="card dog-empty-onboarding">
            <div class="dog-empty-icon">🐶</div>
            <h2>Noch kein Hundeprofil angelegt</h2>
            <p class="text-muted">
                Lege das Profil deines Hundes an, um digitale Steuermarke, Gewichtsverlauf,
                KI-gestützte Futterplanung, Impfungen und Versicherungen zentral zu verwalten.
            </p>
            <?php if ($canWrite): ?>
                <button type="button" class="btn btn-primary js-open-profile-modal">🐾 Jetzt Hundeprofil anlegen</button>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <!-- 1. TAGEBUCH-HIGHLIGHT GANZ OBEN -->
        <?php $latestJournalEntry = $journalEntries[0] ?? null; ?>
        <section class="card dog-journal-spotlight" aria-label="Letzter Tagebuch-Eintrag">
            <div class="dog-journal-spotlight-head">
                <div class="dog-quick-label">📖 Letzter Tagebuch-Moment</div>
                <div class="dog-inline-actions">
                    <button type="button" class="btn btn-sm btn-outline js-tab-btn js-scroll-to-tabs" data-tab="journal" data-read-interactive="1">
                        📖 Alle Einträge (<?= count($journalEntries) ?>)
                    </button>
                    <?php if ($canWriteJournal): ?>
                        <button type="button" class="btn btn-sm btn-primary js-open-journal-modal" data-read-interactive="1">
                            ➕ Neuer Eintrag
                        </button>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($latestJournalEntry === null): ?>
                <div class="dog-journal-spotlight-empty">
                    <span class="text-muted">Noch kein Moment festgehalten – halte das erste schöne Erlebnis gemeinsam fest!</span>
                </div>
            <?php else: ?>
                <?php
                $latestMood = $journalMoodMeta[$latestJournalEntry['mood']] ?? ['icon' => '🐾', 'label' => 'Schöner Moment'];
                $latestPhotos = $latestJournalEntry['photos'] ?? [];
                $latestGalleryUrls = array_map(
                    static fn(array $p): string => !empty($p['id'])
                        ? 'media.php?type=journal&photo_id=' . (int)$p['id']
                        : 'media.php?type=journal&id=' . (int)$latestJournalEntry['id'],
                    $latestPhotos
                );
                $latestEntryAge = !empty($profile['birth_date'])
                    ? $calculator->calculateAge((string)$profile['birth_date'], (string)$latestJournalEntry['entry_date'])
                    : null;
                ?>
                <div class="dog-journal-spotlight-body">
                    <?php if (!empty($latestGalleryUrls)): ?>
                        <button type="button"
                                class="dog-journal-spotlight-thumb-btn js-open-journal-photo"
                                data-photo-url="<?= htmlspecialchars($latestGalleryUrls[0], ENT_QUOTES, 'UTF-8') ?>"
                                data-photo-gallery="<?= htmlspecialchars(json_encode($latestGalleryUrls, JSON_UNESCAPED_UNICODE) ?: '[]', ENT_QUOTES, 'UTF-8') ?>"
                                data-photo-index="0"
                                data-photo-title="<?= htmlspecialchars((string)($latestJournalEntry['title'] ?: $latestMood['label']), ENT_QUOTES, 'UTF-8') ?>"
                                data-read-interactive="1"
                                aria-label="Foto vergrößern">
                            <img src="<?= htmlspecialchars($latestGalleryUrls[0], ENT_QUOTES, 'UTF-8') ?>"
                                 alt="<?= htmlspecialchars((string)($latestJournalEntry['title'] ?: 'Tagebuch-Foto'), ENT_QUOTES, 'UTF-8') ?>"
                                 class="dog-journal-spotlight-thumb">
                            <?php if (count($latestGalleryUrls) > 1): ?>
                                <span class="dog-photo-count-badge">+<?= count($latestGalleryUrls) - 1 ?></span>
                            <?php endif; ?>
                        </button>
                    <?php endif; ?>
                    <div class="dog-journal-spotlight-text">
                        <div class="dog-journal-spotlight-meta">
                            <span class="dog-status-pill dog-status--neutral dog-nowrap">
                                <?= $latestMood['icon'] ?> <?= htmlspecialchars($latestMood['label'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <span class="text-muted dog-small-meta dog-nowrap">
                                <?= htmlspecialchars(formatGermanDate((string)$latestJournalEntry['entry_date']), ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <?php if ($latestEntryAge !== null && $latestEntryAge['days'] !== null): ?>
                                <span class="text-muted dog-small-meta dog-nowrap">
                                    🎂 <?= htmlspecialchars($latestEntryAge['label'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($latestJournalEntry['author_name'])): ?>
                                <span class="text-muted dog-small-meta dog-nowrap">
                                    ✍️ <?= htmlspecialchars((string)$latestJournalEntry['author_name'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($latestJournalEntry['title'])): ?>
                            <h3 class="dog-journal-spotlight-title"><?= htmlspecialchars((string)$latestJournalEntry['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                        <?php endif; ?>
                        <p class="dog-journal-spotlight-content"><?= nl2br(htmlspecialchars((string)$latestJournalEntry['content'], ENT_QUOTES, 'UTF-8')) ?></p>
                    </div>
                </div>
            <?php endif; ?>
        </section>

        <!-- 1b. SCHNELLZUGRIFF / UNTERWEGS-KARTE -->
        <section class="dog-quick-grid" aria-label="Schnellzugriff Unterwegs-Karte">
            <!-- Digitale Steuermarke -->
            <div class="card dog-quick-card">
                <div class="dog-quick-label">🏷️ Digitale Steuermarke</div>
                <?php if ($taxTagStatus['mode'] === 'not_yet_required'): ?>
                    <div class="dog-quick-value">
                        <span class="dog-status-pill dog-status--neutral">Noch nicht notwendig</span>
                    </div>
                    <div class="dog-quick-meta">
                        Beantragen ab <strong><?= htmlspecialchars(formatGermanDate($taxTagStatus['apply_from_date']), ENT_QUOTES, 'UTF-8') ?></strong>
                        (Steuerpflicht ab 7. Monat: <?= htmlspecialchars(formatGermanDate($taxTagStatus['duty_date']), ENT_QUOTES, 'UTF-8') ?>)
                    </div>
                    <div class="dog-quick-actions">
                        <button type="button" class="btn btn-sm btn-outline js-open-tax-tag-modal" data-read-interactive="1">
                            📷 Foto / QR hochladen
                        </button>
                    </div>
                <?php elseif ($taxTagStatus['mode'] === 'apply_soon'): ?>
                    <div class="dog-quick-value">
                        <span class="dog-status-pill dog-status--due-soon">Jetzt beantragen</span>
                    </div>
                    <div class="dog-quick-meta">
                        Beantragen ab <?= htmlspecialchars(formatGermanDate($taxTagStatus['apply_from_date']), ENT_QUOTES, 'UTF-8') ?>
                        &bull; Steuerpflicht ab <strong><?= htmlspecialchars(formatGermanDate($taxTagStatus['duty_date']), ENT_QUOTES, 'UTF-8') ?></strong> (7. Monat)
                    </div>
                    <div class="dog-quick-actions">
                        <button type="button" class="btn btn-sm btn-outline js-open-tax-tag-modal" data-read-interactive="1">
                            📷 Foto / QR hochladen
                        </button>
                    </div>
                <?php else: ?>
                    <div class="dog-quick-value">
                        <?= htmlspecialchars((string)($profile['tax_tag_number'] ?: 'Nicht hinterlegt'), ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div class="dog-quick-meta">
                        <?= htmlspecialchars((string)($profile['tax_tag_municipality'] ?: 'Kommune offen'), ENT_QUOTES, 'UTF-8') ?>
                        <?php if (!empty($profile['tax_tag_issued_at'])): ?>
                            &bull; seit <?= htmlspecialchars(formatGermanDate((string)$profile['tax_tag_issued_at']), ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </div>
                    <div class="dog-quick-actions">
                        <button type="button" class="btn btn-sm <?= $hasTaxTagImage ? 'btn-primary' : 'btn-outline' ?> js-open-tax-tag-modal" data-read-interactive="1">
                            <?= $hasTaxTagImage ? '🪪 Nachweis anzeigen' : '📷 Foto / QR hochladen' ?>
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Mikrochip & Registrierung -->
            <div class="card dog-quick-card">
                <div class="dog-quick-label">📡 Chip &amp; Registrierung</div>
                <div class="dog-quick-value dog-mono">
                    <?= htmlspecialchars((string)($profile['microchip_number'] ?: 'Kein Chip hinterlegt'), ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div class="dog-quick-meta">
                    <?php if (!empty($profile['eu_pet_passport_number'])): ?>
                        EU-Pass: <strong class="dog-mono"><?= htmlspecialchars((string)$profile['eu_pet_passport_number'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                    <?php endif; ?>
                    <?php if (!empty($profile['tasso_number'])): ?>
                        TASSO: <strong><?= htmlspecialchars((string)$profile['tasso_number'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php endif; ?>
                    <?php if (!empty($profile['findefix_number'])): ?>
                        <?= !empty($profile['tasso_number']) ? ' · ' : '' ?>Findefix: <strong><?= htmlspecialchars((string)$profile['findefix_number'], ENT_QUOTES, 'UTF-8') ?></strong>
                    <?php endif; ?>
                    <?php if (empty($profile['eu_pet_passport_number']) && empty($profile['tasso_number']) && empty($profile['findefix_number'])): ?>
                        TASSO / Findefix noch nicht hinterlegt
                    <?php endif; ?>
                </div>
                <?php if (!empty($profile['microchip_number']) || !empty($profile['eu_pet_passport_number'])): ?>
                    <div class="dog-quick-actions">
                        <?php if (!empty($profile['microchip_number'])): ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline js-copy-text"
                                    data-copy="<?= htmlspecialchars((string)$profile['microchip_number'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-read-interactive="1">
                                📋 Chip kopieren
                            </button>
                        <?php endif; ?>
                        <?php if (!empty($profile['eu_pet_passport_number'])): ?>
                            <button type="button"
                                    class="btn btn-sm btn-outline js-copy-text"
                                    data-copy="<?= htmlspecialchars((string)$profile['eu_pet_passport_number'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-read-interactive="1">
                                📘 Pass kopieren
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Notfall- & Tierarzt-Kontakt -->
            <div class="card dog-quick-card">
                <div class="dog-quick-label">🏥 Tierarzt &amp; Notdienst</div>
                <div class="dog-quick-value">
                    <?= htmlspecialchars((string)($profile['vet_name'] ?: 'Tierarzt offen'), ENT_QUOTES, 'UTF-8') ?>
                </div>
                <div class="dog-quick-meta">
                    <?php if (!empty($profile['emergency_vet_name'])): ?>
                        Notdienst: <?= htmlspecialchars((string)$profile['emergency_vet_name'], ENT_QUOTES, 'UTF-8') ?>
                    <?php elseif (!empty($profile['vet_address'])): ?>
                        <?= htmlspecialchars((string)$profile['vet_address'], ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        Kontaktdaten im Profil pflegen
                    <?php endif; ?>
                </div>
                <div class="dog-quick-actions">
                    <?php if (!empty($profile['vet_phone']) || $vetWebsiteUrl !== ''): ?>
                        <div class="dog-quick-action-group">
                            <span class="dog-quick-action-label">Tierarzt:</span>
                            <?php if (!empty($profile['vet_phone'])): ?>
                                <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)$profile['vet_phone']), ENT_QUOTES, 'UTF-8') ?>"
                                   class="btn btn-sm btn-outline dog-icon-btn"
                                   title="Tierarzt anrufen"
                                   aria-label="Tierarzt anrufen">
                                    📞
                                </a>
                            <?php endif; ?>
                            <?php if ($vetWebsiteUrl !== ''): ?>
                                <a href="<?= htmlspecialchars($vetWebsiteUrl, ENT_QUOTES, 'UTF-8') ?>"
                                   target="_blank"
                                   rel="noopener noreferrer"
                                   class="btn btn-sm btn-outline dog-icon-btn"
                                   title="Tierarzt-Webseite öffnen"
                                   aria-label="Tierarzt-Webseite öffnen">
                                    🌐
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($profile['emergency_vet_phone'])): ?>
                        <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)$profile['emergency_vet_phone']), ENT_QUOTES, 'UTF-8') ?>"
                           class="btn btn-sm btn-danger-outline">
                            🚨 Notdienst
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Gesundheit & Prophylaxe Status -->
            <div class="card dog-quick-card">
                <div class="dog-quick-label">🩺 Prophylaxe &amp; Impfstatus</div>
                <div class="dog-quick-value">
                    <?php if ($overdueCount > 0): ?>
                        <span class="dog-status-pill dog-status--overdue"><?= $overdueCount ?> überfällig</span>
                    <?php elseif ($dueSoonCount > 0): ?>
                        <span class="dog-status-pill dog-status--due-soon"><?= $dueSoonCount ?> bald fällig</span>
                    <?php elseif (!empty($healthEvents)): ?>
                        <span class="dog-status-pill dog-status--active">Alles aktuell</span>
                    <?php else: ?>
                        <span class="text-muted">Keine Einträge</span>
                    <?php endif; ?>
                </div>
                <div class="dog-quick-meta">
                    <?php if ($nextDueEvent !== null): ?>
                        Nächster Termin: <?= htmlspecialchars((string)$nextDueEvent['title'], ENT_QUOTES, 'UTF-8') ?>
                        (<?= htmlspecialchars(formatGermanDate((string)$nextDueEvent['next_due_at']), ENT_QUOTES, 'UTF-8') ?>)
                    <?php else: ?>
                        Impfungen &amp; Zeckenschutz im Blick behalten
                    <?php endif; ?>
                </div>
                <div class="dog-quick-actions">
                    <button type="button" class="btn btn-sm btn-outline js-tab-btn js-scroll-to-tabs" data-tab="health" data-read-interactive="1">
                        🩺 Zum Impfpass
                    </button>
                </div>
            </div>
        </section>

        <!-- 2. PROMINENTER FÜTTERUNGS-RECHNER (WELPEN-FOKUS) -->
        <section class="card dog-feeding-hero" id="dog-feeding-card">
            <div class="dog-section-head">
                <div>
                    <h2>🥣 Aktuelle Fütterungsempfehlung</h2>
                    <p class="text-muted dog-subtext">
                        Konservative Berechnung nach aktuellem Gewicht &amp; Alter (bei Spannen stets unterer Richtwert).
                    </p>
                </div>
                <?php if ($canWrite): ?>
                    <div class="dog-inline-actions">
                        <button type="button" class="btn btn-primary btn-sm js-open-ai-food-modal">
                            📷 Futtertabelle per KI scannen
                        </button>
                        <button type="button" class="btn btn-outline btn-sm js-open-food-modal">
                            ➕ Futter manuell
                        </button>
                    </div>
                <?php endif; ?>
            </div>

            <div class="dog-feeding-layout">
                <div class="dog-feeding-result" id="feeding-result-box">
                    <?php if ($feedingPlan['has_recommendation']): ?>
                        <div class="dog-portion-main">
                            <span class="dog-portion-number" id="feeding-grams-per-meal"><?= (int)$feedingPlan['grams_per_meal'] ?> g</span>
                            <span class="dog-portion-unit">pro Mahlzeit</span>
                        </div>
                        <div class="dog-portion-sub" id="feeding-daily-summary">
                            <strong><?= (int)$feedingPlan['daily_grams'] ?> g / Tag</strong>
                            (bei <?= (int)$feedingPlan['meals_per_day'] ?>× täglich)
                            <?php if ($feedingPlan['daily_max_grams'] !== null): ?>
                                &bull; Tabellenspanne: <?= (int)$feedingPlan['daily_grams'] ?>–<?= (int)$feedingPlan['daily_max_grams'] ?> g
                            <?php endif; ?>
                        </div>
                        <div class="dog-portion-hint <?= $feedingPlan['match_quality'] === 'fallback' ? 'dog-hint--warn' : '' ?>" id="feeding-match-reason">
                            <?= htmlspecialchars((string)$feedingPlan['reason'], ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    <?php else: ?>
                        <div class="dog-portion-empty" id="feeding-empty-state">
                            <strong>Noch keine Fütterungsempfehlung berechenbar</strong>
                            <p class="text-muted" id="feeding-match-reason">
                                <?= htmlspecialchars((string)($feedingPlan['reason'] ?: 'Bitte wähle ein aktives Futter mit Rationstabelle und trage ein Gewicht ein.'), ENT_QUOTES, 'UTF-8') ?>
                            </p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="dog-feeding-controls">
                    <div class="form-group">
                        <label for="feeding-active-food">Aktives Futter</label>
                        <select id="feeding-active-food" class="form-control" <?= !$canWrite ? 'disabled' : '' ?>>
                            <option value="">— Futter wählen —</option>
                            <?php foreach ($foods as $food): ?>
                                <option value="<?= (int)$food['id'] ?>" <?= ((int)($profile['active_food_id'] ?? 0) === (int)$food['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(($food['manufacturer'] ? $food['manufacturer'] . ' – ' : '') . $food['name'], ENT_QUOTES, 'UTF-8') ?>
                                    (<?= count($food['rations']) ?> Stufen)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Mahlzeiten pro Tag</label>
                        <div class="dog-meals-selector" role="group" aria-label="Mahlzeiten pro Tag">
                            <?php foreach ([4, 3, 2, 1] as $m): ?>
                                <button type="button"
                                        class="btn btn-sm js-meals-btn <?= (int)($profile['meals_per_day'] ?? 4) === $m ? 'btn-primary' : 'btn-outline' ?>"
                                        data-meals="<?= $m ?>"
                                        <?= !$canWrite ? 'disabled' : '' ?>>
                                    <?= $m ?>×
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="dog-feeding-meta-pills">
                        <span class="dog-meta-pill">
                            ⚖️ Aktuell: <strong><?= $latestWeight !== null ? number_format((float)$latestWeight['weight_kg'], 2, ',', '.') . ' kg' : '—' ?></strong>
                        </span>
                        <span class="dog-meta-pill">
                            🎂 Alter: <strong><?= htmlspecialchars($ageInfo['label'], ENT_QUOTES, 'UTF-8') ?></strong>
                        </span>
                        <?php if (!empty($profile['expected_adult_weight_kg'])): ?>
                            <span class="dog-meta-pill">
                                🎯 Endgewicht: <strong><?= number_format((float)$profile['expected_adult_weight_kg'], 1, ',', '.') ?> kg</strong>
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </section>

        <!-- 3. TAB-NAVIGATION FÜR DIE DETAILBEREICHE -->
        <nav class="dog-tabs" aria-label="Hunde-Bereiche">
            <button type="button" class="dog-tab-btn is-active js-tab-btn" data-tab="weight-food" data-read-interactive="1">
                ⚖️ Gewicht &amp; Futter
            </button>
            <button type="button" class="dog-tab-btn js-tab-btn" data-tab="health" data-read-interactive="1">
                🩺 Gesundheit &amp; Impfpass
                <?php if ($overdueCount + $dueSoonCount > 0): ?>
                    <span class="dog-tab-badge"><?= $overdueCount + $dueSoonCount ?></span>
                <?php endif; ?>
            </button>
            <button type="button" class="dog-tab-btn js-tab-btn" data-tab="insurance-contacts" data-read-interactive="1">
                🛡️ Versicherungen &amp; Kontakte
            </button>
            <button type="button" class="dog-tab-btn js-tab-btn" data-tab="journal" data-read-interactive="1">
                📖 Tagebuch
                <?php if (!empty($journalEntries)): ?>
                    <span class="dog-tab-count"><?= count($journalEntries) ?></span>
                <?php endif; ?>
            </button>
        </nav>

        <!-- TAB 1: GEWICHT & FUTTER -->
        <div class="dog-tab-panel is-active" data-tab-panel="weight-food">
            <div class="dog-two-col">
                <!-- Gewichtstagebuch -->
                <section class="card">
                    <div class="dog-section-head">
                        <h2>📈 Gewichtstagebuch</h2>
                    </div>

                    <?php if ($canWrite): ?>
                        <form id="dog-weight-form" class="dog-inline-form">
                            <input type="date" name="measured_at" class="form-control" value="<?= date('Y-m-d') ?>" required>
                            <input type="text" name="weight_kg" inputmode="decimal" class="form-control" placeholder="Gewicht in kg (z. B. 6,4)" required>
                            <input type="text" name="note" class="form-control" placeholder="Notiz (optional)">
                            <button type="submit" class="btn btn-primary btn-sm">➕ Eintragen</button>
                        </form>
                    <?php endif; ?>

                    <?php if (count($chartPayload) >= 2): ?>
                        <div class="dog-chart-wrap"
                             id="dog-weight-chart-wrap"
                             data-weights="<?= htmlspecialchars(json_encode($chartPayload, JSON_UNESCAPED_UNICODE) ?: '[]', ENT_QUOTES, 'UTF-8') ?>">
                            <canvas id="dog-weight-chart" aria-label="Gewichtsverlauf"></canvas>
                        </div>
                    <?php endif; ?>

                    <?php if (empty($weights)): ?>
                        <p class="text-muted dog-empty-note">Noch keine Gewichtsmessungen eingetragen.</p>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="data-table dog-compact-table dog-stack-table">
                                <thead>
                                    <tr>
                                        <th>Datum</th>
                                        <th>Gewicht</th>
                                        <th>Differenz</th>
                                        <th>Notiz</th>
                                        <?php if ($canWrite): ?>
                                            <th></th>
                                        <?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($weights as $w): ?>
                                        <tr>
                                            <td data-label="Datum"><?= htmlspecialchars(formatGermanDate((string)$w['measured_at']), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td data-label="Gewicht"><strong><?= number_format((float)$w['weight_kg'], 2, ',', '.') ?> kg</strong></td>
                                            <td data-label="Differenz">
                                                <?php if ($w['diff_kg'] !== null): ?>
                                                    <?php
                                                    $diff = (float)$w['diff_kg'];
                                                    $diffClass = $diff > 0 ? 'dog-diff--up' : ($diff < 0 ? 'dog-diff--down' : 'text-muted');
                                                    $sign = $diff > 0 ? '+' : '';
                                                    ?>
                                                    <span class="<?= $diffClass ?>"><?= $sign . number_format($diff, 2, ',', '.') ?> kg</span>
                                                <?php else: ?>
                                                    <span class="text-muted">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="Notiz"><?= htmlspecialchars((string)($w['note'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <?php if ($canWrite): ?>
                                                <td data-label="Aktion">
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline js-delete-weight"
                                                            data-weight-id="<?= (int)$w['id'] ?>"
                                                            title="Eintrag löschen">🗑️</button>
                                                </td>
                                            <?php endif; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

                <!-- Futtersorten & Rationstabellen -->
                <section class="card">
                    <div class="dog-section-head">
                        <h2>🍖 Futtersorten &amp; Tabellen</h2>
                        <?php if ($canWrite): ?>
                            <button type="button" class="btn btn-outline btn-sm js-open-ai-food-modal">📷 KI-Scan</button>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($foods)): ?>
                        <p class="text-muted dog-empty-note">
                            Noch keine Futtersorten hinterlegt. Fotografiere einfach die Fütterungstabelle auf der Verpackung per KI-Scan oder lege ein Futter manuell an.
                        </p>
                    <?php else: ?>
                        <div class="dog-food-list">
                            <?php foreach ($foods as $food): ?>
                                <?php $isCurrent = (int)($profile['active_food_id'] ?? 0) === (int)$food['id']; ?>
                                <article class="dog-food-item <?= $isCurrent ? 'dog-food-item--active' : '' ?>">
                                    <div class="dog-food-item-head">
                                        <div>
                                            <h3>
                                                <?= htmlspecialchars((string)$food['name'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php if ($isCurrent): ?>
                                                    <span class="dog-status-pill dog-status--active">Aktiv</span>
                                                <?php endif; ?>
                                            </h3>
                                            <div class="text-muted dog-small-meta">
                                                <?= htmlspecialchars((string)($food['manufacturer'] ?: 'Hersteller offen'), ENT_QUOTES, 'UTF-8') ?>
                                                &bull; <?= htmlspecialchars($foodTypeLabels[$food['food_type']] ?? (string)$food['food_type'], ENT_QUOTES, 'UTF-8') ?>
                                                &bull; <?= htmlspecialchars($lifeStageLabels[$food['life_stage']] ?? (string)$food['life_stage'], ENT_QUOTES, 'UTF-8') ?>
                                                <?php if (!empty($food['package_weight_g'])): ?>
                                                    &bull; <?= number_format(((int)$food['package_weight_g']) / 1000, 1, ',', '.') ?> kg
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php if ($canWrite): ?>
                                            <div class="dog-inline-actions">
                                                <button type="button"
                                                        class="btn btn-sm btn-outline js-edit-food"
                                                        data-food="<?= htmlspecialchars(json_encode($food, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8') ?>">
                                                    ✏️
                                                </button>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline js-delete-food"
                                                        data-food-id="<?= (int)$food['id'] ?>"
                                                        title="Futter löschen">
                                                    🗑️
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                    </div>

                                    <?php if (!empty($food['rations'])): ?>
                                        <details class="dog-rations-details">
                                            <summary><?= count($food['rations']) ?> Rationsstufen anzeigen</summary>
                                            <div class="table-responsive">
                                                <table class="data-table dog-compact-table">
                                                    <thead>
                                                        <tr>
                                                            <th>Alter</th>
                                                            <th>Gewicht</th>
                                                            <th>Tagesmenge (Richtwert)</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($food['rations'] as $r): ?>
                                                            <tr>
                                                                <td data-label="Alter"><?= htmlspecialchars(formatRationRange($r['min_age_months'], $r['max_age_months'], 'Mon.'), ENT_QUOTES, 'UTF-8') ?></td>
                                                                <td data-label="Gewicht">
                                                                    <?= htmlspecialchars(formatRationRange($r['min_weight_kg'], $r['max_weight_kg'], 'kg'), ENT_QUOTES, 'UTF-8') ?>
                                                                    <?= $r['weight_basis'] === 'adult' ? ' (Endgew.)' : '' ?>
                                                                </td>
                                                                <td data-label="Tagesmenge">
                                                                    <strong><?= (int)$r['min_grams_per_day'] ?> g</strong>
                                                                    <?php if ($r['max_grams_per_day'] !== null): ?>
                                                                        <span class="text-muted">(bis <?= (int)$r['max_grams_per_day'] ?> g)</span>
                                                                    <?php endif; ?>
                                                                </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </details>
                                    <?php else: ?>
                                        <p class="text-muted dog-small-meta">Noch keine Rationsstufen hinterlegt.</p>
                                    <?php endif; ?>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>

        <!-- TAB 2: GESUNDHEIT, IMPFUNGEN & PROPHYLAXE -->
        <div class="dog-tab-panel" data-tab-panel="health">
            <section class="card">
                <div class="dog-section-head">
                    <div>
                        <h2>🩺 Impfpass, Zeckenschutz &amp; Prophylaxe</h2>
                        <p class="text-muted dog-subtext">Impfungen, Zecken-/Flohmittel und Wurmkuren mit automatischer Fälligkeitsberechnung.</p>
                    </div>
                    <?php if ($canWrite): ?>
                        <button type="button" class="btn btn-primary btn-sm js-open-health-modal">➕ Eintrag hinzufügen</button>
                    <?php endif; ?>
                </div>

                <?php if (!empty($profile['health_notes'])): ?>
                    <div class="dog-alert-box">
                        <strong>⚠️ Allergien, Unverträglichkeiten &amp; Hinweise:</strong>
                        <p><?= nl2br(htmlspecialchars((string)$profile['health_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
                    </div>
                <?php endif; ?>

                <?php if (empty($healthEvents)): ?>
                    <p class="text-muted dog-empty-note">Noch keine Impfungen oder Prophylaxe-Einträge dokumentiert.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Status</th>
                                    <th>Typ</th>
                                    <th>Bezeichnung / Präparat</th>
                                    <th>Datum</th>
                                    <th>Nächste Fälligkeit</th>
                                    <?php if ($canWrite): ?>
                                        <th>Aktionen</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($healthEvents as $ev): ?>
                                    <?php
                                    $meta = $healthTypeMeta[$ev['event_type']] ?? ['icon' => '📋', 'label' => 'Sonstiges'];
                                    $statusLabel = match ($ev['status']) {
                                        'overdue' => 'Überfällig',
                                        'due_soon' => 'Bald fällig',
                                        'active' => 'Aktiv',
                                        default => 'Dokumentiert',
                                    };
                                    $statusClass = match ($ev['status']) {
                                        'overdue' => 'dog-status--overdue',
                                        'due_soon' => 'dog-status--due-soon',
                                        'active' => 'dog-status--active',
                                        default => 'dog-status--neutral',
                                    };
                                    ?>
                                    <tr>
                                        <td data-label="Status">
                                            <span class="dog-status-pill <?= $statusClass ?>"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td data-label="Typ"><?= $meta['icon'] ?> <?= htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') ?></td>
                                        <td data-label="Bezeichnung">
                                            <strong><?= htmlspecialchars((string)$ev['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                                            <?php if (!empty($ev['product_name']) || !empty($ev['application_method']) || !empty($ev['batch_number'])): ?>
                                                <div class="text-muted dog-small-meta">
                                                    <?= htmlspecialchars(implode(' · ', array_filter([
                                                        $ev['product_name'] ?? null,
                                                        $ev['application_method'] ?? null,
                                                        !empty($ev['batch_number']) ? 'Ch.-Nr. ' . $ev['batch_number'] : null,
                                                    ])), ENT_QUOTES, 'UTF-8') ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($ev['notes'])): ?>
                                                <div class="text-muted dog-small-meta"><?= htmlspecialchars((string)$ev['notes'], ENT_QUOTES, 'UTF-8') ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Datum"><?= htmlspecialchars(formatGermanDate((string)$ev['administered_at']), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td data-label="Nächste Fälligkeit">
                                            <?php if (!empty($ev['next_due_at'])): ?>
                                                <strong><?= htmlspecialchars(formatGermanDate((string)$ev['next_due_at']), ENT_QUOTES, 'UTF-8') ?></strong>
                                                <?php if ($ev['days_until_due'] !== null): ?>
                                                    <div class="text-muted dog-small-meta">
                                                        <?php if ((int)$ev['days_until_due'] < 0): ?>
                                                            vor <?= abs((int)$ev['days_until_due']) ?> Tag(en)
                                                        <?php elseif ((int)$ev['days_until_due'] === 0): ?>
                                                            Heute fällig
                                                        <?php else: ?>
                                                            in <?= (int)$ev['days_until_due'] ?> Tag(en)
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                        <?php if ($canWrite): ?>
                                            <td data-label="Aktionen">
                                                <div class="dog-inline-actions">
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline js-edit-health"
                                                            data-event="<?= htmlspecialchars(json_encode($ev, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8') ?>">
                                                        ✏️
                                                    </button>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline js-delete-health"
                                                            data-event-id="<?= (int)$ev['id'] ?>">
                                                        🗑️
                                                    </button>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <!-- TAB 3: VERSICHERUNGEN, STAMMDATEN & KONTAKTE -->
        <div class="dog-tab-panel" data-tab-panel="insurance-contacts">
            <div class="dog-two-col">
                <!-- Versicherungen -->
                <section class="card">
                    <div class="dog-section-head">
                        <h2>🛡️ Versicherungen &amp; Policen</h2>
                        <?php if ($canWrite): ?>
                            <button type="button" class="btn btn-primary btn-sm js-open-insurance-modal">➕ Police hinzufügen</button>
                        <?php endif; ?>
                    </div>

                    <div class="dog-ins-summary">
                        <div class="dog-ins-check-row">
                            <span class="dog-status-pill <?= $hasActiveLiability ? 'dog-status--active' : 'dog-status--due-soon' ?>">
                                <?= $hasActiveLiability ? '✓ Tierhalterhaftpflicht' : '○ Tierhalterhaftpflicht fehlt' ?>
                            </span>
                            <span class="dog-status-pill <?= $hasActiveHealth ? 'dog-status--active' : 'dog-status--neutral' ?>">
                                <?= $hasActiveHealth ? '✓ Tierkrankenversicherung' : '○ Tierkrankenversicherung offen' ?>
                            </span>
                            <?php if ($monthlyInsuranceTotal > 0): ?>
                                <span class="dog-meta-pill">
                                    💶 Gesamt: <strong><?= number_format($monthlyInsuranceTotal, 2, ',', '.') ?> € / Mon.</strong>
                                </span>
                            <?php endif; ?>
                        </div>
                        <?php if ($canWrite && (!$hasActiveLiability || !$hasActiveHealth)): ?>
                            <div class="dog-inline-actions dog-ins-quick-add">
                                <?php if (!$hasActiveLiability): ?>
                                    <button type="button" class="btn btn-sm btn-outline js-open-insurance-modal" data-default-type="liability">
                                        ➕ Haftpflicht anlegen
                                    </button>
                                <?php endif; ?>
                                <?php if (!$hasActiveHealth): ?>
                                    <button type="button" class="btn btn-sm btn-outline js-open-insurance-modal" data-default-type="health">
                                        ➕ Krankenversicherung anlegen
                                    </button>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($insurances)): ?>
                        <p class="text-muted dog-empty-note">Noch keine Versicherungspolicen hinterlegt (z. B. Tierhalterhaftpflicht oder Tierkrankenversicherung).</p>
                    <?php else: ?>
                        <?php if (empty($activeInsurances)): ?>
                            <p class="text-muted dog-empty-note">Aktuell keine aktive Versicherungspolice hinterlegt.</p>
                        <?php else: ?>
                            <div class="dog-insurance-list">
                                <?php foreach ($activeInsurances as $ins): ?>
                                    <?php
                                    $periodStart = formatGermanDate($ins['effective_start_date']);
                                    $periodEnd = $ins['effective_end_date'] ? formatGermanDate($ins['effective_end_date']) : 'unbefristet';
                                    ?>
                                    <article class="dog-insurance-item">
                                        <div class="dog-food-item-head">
                                            <div>
                                                <div class="dog-inline-actions">
                                                    <span class="dog-status-pill dog-status--neutral">
                                                        <?= htmlspecialchars($insuranceTypeLabels[$ins['insurance_type']] ?? (string)$ins['insurance_type'], ENT_QUOTES, 'UTF-8') ?>
                                                    </span>
                                                    <span class="dog-status-pill dog-status--active">Aktiv</span>
                                                </div>
                                                <h3><?= htmlspecialchars((string)$ins['effective_provider'], ENT_QUOTES, 'UTF-8') ?></h3>
                                                <?php if (!empty($ins['tariff_name'])): ?>
                                                    <div class="text-muted dog-small-meta"><?= htmlspecialchars((string)$ins['tariff_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($canWrite): ?>
                                                <div class="dog-inline-actions">
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline js-edit-insurance"
                                                            data-insurance="<?= htmlspecialchars(json_encode($ins, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8') ?>">
                                                        ✏️
                                                    </button>
                                                    <button type="button"
                                                            class="btn btn-sm btn-outline js-delete-insurance"
                                                            data-insurance-id="<?= (int)$ins['id'] ?>">
                                                        🗑️
                                                    </button>
                                                </div>
                                            <?php endif; ?>
                                        </div>

                                        <dl class="dog-kv-list">
                                            <?php if (!empty($ins['policy_number'])): ?>
                                                <div><dt>Policen-Nr.</dt><dd class="dog-mono"><?= htmlspecialchars((string)$ins['policy_number'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <?php endif; ?>
                                            <?php if ($ins['effective_start_date'] !== null || $ins['effective_end_date'] !== null): ?>
                                                <div><dt>Laufzeit</dt><dd><?= htmlspecialchars($periodStart . ' – ' . $periodEnd, ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <?php endif; ?>
                                            <?php if ($ins['effective_monthly_premium'] !== null): ?>
                                                <div>
                                                    <dt>Monatsbeitrag</dt>
                                                    <dd>
                                                        <strong><?= number_format((float)$ins['effective_monthly_premium'], 2, ',', '.') ?> € / Mon.</strong>
                                                        <?php if (!empty($ins['premium_from_contract'])): ?>
                                                            <span class="dog-kv-sub">aus Bank-Vertrag</span>
                                                        <?php endif; ?>
                                                    </dd>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($ins['coverage_amount'])): ?>
                                                <div><dt>Deckungssumme</dt><dd><?= htmlspecialchars((string)$ins['coverage_amount'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <?php endif; ?>
                                            <?php if (!empty($ins['deductible'])): ?>
                                                <div><dt>Selbstbeteiligung</dt><dd><?= htmlspecialchars((string)$ins['deductible'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                                            <?php endif; ?>
                                            <?php if (!empty($ins['emergency_hotline'])): ?>
                                                <div>
                                                    <dt>Hotline</dt>
                                                    <dd>
                                                        <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)$ins['emergency_hotline']), ENT_QUOTES, 'UTF-8') ?>">
                                                            📞 <?= htmlspecialchars((string)$ins['emergency_hotline'], ENT_QUOTES, 'UTF-8') ?>
                                                        </a>
                                                    </dd>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($ins['contract_name'])): ?>
                                                <?php
                                                $freqMap = [
                                                    'monatlich' => 'monatlich',
                                                    'vierteljaehrlich' => 'vierteljährlich',
                                                    'halbjaehrlich' => 'halbjährlich',
                                                    'jaehrlich' => 'jährlich',
                                                    'einmalig' => 'einmalig',
                                                ];
                                                $freqLabel = $freqMap[(string)($ins['contract_frequency'] ?? '')] ?? (string)($ins['contract_frequency'] ?? '');
                                                ?>
                                                <div>
                                                    <dt class="dog-nowrap">Bank-Vertrag</dt>
                                                    <dd>
                                                        <?php if (Auth::hasPermission('finance_read') && !empty($ins['bank_contract_id'])): ?>
                                                            <?php
                                                            $contractUrl = '../bank/contracts.php'
                                                                . (($ins['contract_status'] ?? 'aktiv') !== 'aktiv' ? '?status=all' : '')
                                                                . '#contract-' . (int)$ins['bank_contract_id'];
                                                            ?>
                                                            <a href="<?= htmlspecialchars($contractUrl, ENT_QUOTES, 'UTF-8') ?>" class="dog-contract-link">
                                                                🏦 <?= htmlspecialchars((string)$ins['contract_name'], ENT_QUOTES, 'UTF-8') ?> ↗
                                                            </a>
                                                        <?php else: ?>
                                                            <span>🏦 <?= htmlspecialchars((string)$ins['contract_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                                        <?php endif; ?>
                                                        <span class="dog-kv-sub dog-nowrap">
                                                            <?= number_format((float)$ins['contract_amount'], 2, ',', '.') ?> € / <?= htmlspecialchars($freqLabel, ENT_QUOTES, 'UTF-8') ?>
                                                        </span>
                                                    </dd>
                                                </div>
                                            <?php endif; ?>
                                        </dl>
                                        <?php if (!empty($ins['notes'])): ?>
                                            <p class="text-muted dog-small-meta"><?= nl2br(htmlspecialchars((string)$ins['notes'], ENT_QUOTES, 'UTF-8')) ?></p>
                                        <?php endif; ?>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($archivedInsurances)): ?>
                            <details class="dog-rations-details dog-ins-history">
                                <summary>Frühere / beendete Versicherungen (<?= count($archivedInsurances) ?>)</summary>
                                <div class="dog-insurance-list">
                                    <?php foreach ($archivedInsurances as $ins): ?>
                                        <?php
                                        $periodStart = formatGermanDate($ins['effective_start_date']);
                                        $periodEnd = formatGermanDate($ins['effective_end_date']);
                                        $statusLabel = $insuranceStatusLabels[$ins['effective_status']] ?? 'Beendet';
                                        ?>
                                        <article class="dog-insurance-item dog-insurance-item--archived">
                                            <div class="dog-food-item-head">
                                                <div>
                                                    <div class="dog-inline-actions">
                                                        <span class="dog-status-pill dog-status--neutral">
                                                            <?= htmlspecialchars($insuranceTypeLabels[$ins['insurance_type']] ?? (string)$ins['insurance_type'], ENT_QUOTES, 'UTF-8') ?>
                                                        </span>
                                                        <span class="dog-status-pill dog-status--neutral"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                                    </div>
                                                    <h3><?= htmlspecialchars((string)$ins['effective_provider'], ENT_QUOTES, 'UTF-8') ?></h3>
                                                    <div class="text-muted dog-small-meta">
                                                        <?= htmlspecialchars($periodStart . ' – ' . $periodEnd, ENT_QUOTES, 'UTF-8') ?>
                                                        <?php if (!empty($ins['policy_number'])): ?>
                                                            &bull; Nr. <?= htmlspecialchars((string)$ins['policy_number'], ENT_QUOTES, 'UTF-8') ?>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                                <?php if ($canWrite): ?>
                                                    <div class="dog-inline-actions">
                                                        <button type="button"
                                                                class="btn btn-sm btn-outline js-edit-insurance"
                                                                data-insurance="<?= htmlspecialchars(json_encode($ins, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8') ?>">
                                                            ✏️
                                                        </button>
                                                        <button type="button"
                                                                class="btn btn-sm btn-outline js-delete-insurance"
                                                                data-insurance-id="<?= (int)$ins['id'] ?>">
                                                            🗑️
                                                        </button>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>

                <!-- Stammdaten & Kontakte -->
                <section class="card">
                    <div class="dog-section-head">
                        <h2>📋 Stammdaten &amp; Kontakte</h2>
                        <?php if ($canWrite): ?>
                            <button type="button" class="btn btn-outline btn-sm js-open-profile-modal">✏️ Bearbeiten</button>
                        <?php endif; ?>
                    </div>

                    <dl class="dog-kv-list">
                        <div><dt>Name</dt><dd><?= htmlspecialchars((string)$profile['name'], ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Rasse</dt><dd><?= htmlspecialchars((string)($profile['breed'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Geburtsdatum</dt><dd><?= htmlspecialchars(formatGermanDate($profile['birth_date'] ? (string)$profile['birth_date'] : null), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($ageInfo['label'], ENT_QUOTES, 'UTF-8') ?><?php if (!empty($ageInfo['human_label'])): ?> · <span title="UCSD-Labrador-Studie (Wang et al., 2020): 16 × ln(Jahre) + 31"><?= htmlspecialchars($ageInfo['human_label'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>)</dd></div>
                        <div><dt>Geschlecht</dt><dd><?= htmlspecialchars($genderLabels[$profile['gender']] ?? 'Unbekannt', ENT_QUOTES, 'UTF-8') ?><?= !empty($profile['neutered']) ? ' (kastriert)' : '' ?></dd></div>
                        <div><dt>Fellfarbe / Merkmale</dt><dd><?= htmlspecialchars((string)($profile['coat_color'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Mikrochip</dt><dd class="dog-mono"><?= htmlspecialchars((string)($profile['microchip_number'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>EU-Heimtierausweis</dt><dd class="dog-mono"><?= htmlspecialchars((string)($profile['eu_pet_passport_number'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>TASSO / Findefix</dt><dd><?= htmlspecialchars(trim(($profile['tasso_number'] ?: '') . ' / ' . ($profile['findefix_number'] ?: ''), ' /') ?: '—', ENT_QUOTES, 'UTF-8') ?></dd></div>
                        <div><dt>Haustierarzt</dt><dd><?= htmlspecialchars((string)($profile['vet_name'] ?: '—'), ENT_QUOTES, 'UTF-8') ?><?php if (!empty($profile['vet_phone'])): ?> <span class="dog-nowrap">(<a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)$profile['vet_phone']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$profile['vet_phone'], ENT_QUOTES, 'UTF-8') ?></a>)</span><?php endif; ?></dd></div>
                        <?php if ($vetWebsiteUrl !== ''): ?>
                            <div><dt>Tierarzt-Webseite</dt><dd><a href="<?= htmlspecialchars($vetWebsiteUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars(preg_replace('#^https?://#i', '', rtrim($vetWebsiteUrl, '/')), ENT_QUOTES, 'UTF-8') ?> ↗</a></dd></div>
                        <?php endif; ?>
                        <div><dt>Notdienst / Klinik</dt><dd><?= htmlspecialchars((string)($profile['emergency_vet_name'] ?: '—'), ENT_QUOTES, 'UTF-8') ?><?php if (!empty($profile['emergency_vet_phone'])): ?> <span class="dog-nowrap">(<a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)$profile['emergency_vet_phone']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$profile['emergency_vet_phone'], ENT_QUOTES, 'UTF-8') ?></a>)</span><?php endif; ?></dd></div>
                        <div><dt>Sitter / Notfall</dt><dd><?= htmlspecialchars((string)($profile['sitter_name'] ?: '—'), ENT_QUOTES, 'UTF-8') ?><?php if (!empty($profile['sitter_phone'])): ?> <span class="dog-nowrap">(<a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string)$profile['sitter_phone']), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string)$profile['sitter_phone'], ENT_QUOTES, 'UTF-8') ?></a>)</span><?php endif; ?></dd></div>
                    </dl>
                </section>
            </div>
        </div>

        <!-- TAB 4: TAGEBUCH (SCHÖNE MOMENTE & FOTOS) -->
        <div class="dog-tab-panel" data-tab-panel="journal">
            <section class="card">
                <div class="dog-section-head">
                    <div>
                        <h2>📖 Tagebuch</h2>
                        <p class="text-muted dog-subtext">Schöne Momente, erste Erlebnisse und Meilensteine gemeinsam festhalten.</p>
                    </div>
                    <?php if ($canWriteJournal): ?>
                        <button type="button" class="btn btn-primary btn-sm js-open-journal-modal" data-read-interactive="1">
                            ➕ Moment festhalten
                        </button>
                    <?php endif; ?>
                </div>

                <?php if (empty($journalEntries)): ?>
                    <p class="text-muted dog-empty-note">Noch keine Tagebuch-Einträge vorhanden. Halte den ersten schönen Moment fest!</p>
                <?php else: ?>
                    <div class="dog-journal-grid">
                        <?php foreach ($journalEntries as $entry): ?>
                            <?php
                            $moodInfo = $journalMoodMeta[$entry['mood']] ?? ['icon' => '🐾', 'label' => 'Schöner Moment'];
                            $photos = $entry['photos'] ?? [];
                            $galleryUrls = array_map(
                                static fn(array $p): string => !empty($p['id'])
                                    ? 'media.php?type=journal&photo_id=' . (int)$p['id']
                                    : 'media.php?type=journal&id=' . (int)$entry['id'],
                                $photos
                            );
                            $galleryJson = htmlspecialchars(json_encode($galleryUrls, JSON_UNESCAPED_UNICODE) ?: '[]', ENT_QUOTES, 'UTF-8');
                            $entryTitleSafe = htmlspecialchars((string)($entry['title'] ?: $moodInfo['label']), ENT_QUOTES, 'UTF-8');
                            $entryAge = !empty($profile['birth_date'])
                                ? $calculator->calculateAge((string)$profile['birth_date'], (string)$entry['entry_date'])
                                : null;
                            ?>
                            <article class="dog-journal-card">
                                <?php if (!empty($galleryUrls)): ?>
                                    <button type="button"
                                            class="dog-journal-photo-btn js-open-journal-photo"
                                            data-photo-url="<?= htmlspecialchars($galleryUrls[0], ENT_QUOTES, 'UTF-8') ?>"
                                            data-photo-gallery="<?= $galleryJson ?>"
                                            data-photo-index="0"
                                            data-photo-title="<?= $entryTitleSafe ?>"
                                            data-read-interactive="1"
                                            aria-label="Foto vergrößern">
                                        <img src="<?= htmlspecialchars($galleryUrls[0], ENT_QUOTES, 'UTF-8') ?>"
                                             alt="<?= htmlspecialchars((string)($entry['title'] ?: 'Tagebuch-Foto'), ENT_QUOTES, 'UTF-8') ?>"
                                             loading="lazy"
                                             class="dog-journal-photo">
                                        <?php if (count($galleryUrls) > 1): ?>
                                            <span class="dog-photo-count-badge">📷 <?= count($galleryUrls) ?></span>
                                        <?php endif; ?>
                                    </button>
                                    <?php if (count($galleryUrls) > 1): ?>
                                        <div class="dog-journal-thumbs-strip">
                                            <?php foreach ($galleryUrls as $idx => $gUrl): ?>
                                                <button type="button"
                                                        class="dog-journal-mini-thumb-btn js-open-journal-photo"
                                                        data-photo-url="<?= htmlspecialchars($gUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-photo-gallery="<?= $galleryJson ?>"
                                                        data-photo-index="<?= $idx ?>"
                                                        data-photo-title="<?= $entryTitleSafe ?>"
                                                        data-read-interactive="1"
                                                        aria-label="Foto <?= $idx + 1 ?> anzeigen">
                                                    <img src="<?= htmlspecialchars($gUrl, ENT_QUOTES, 'UTF-8') ?>"
                                                         alt="Foto <?= $idx + 1 ?>"
                                                         loading="lazy"
                                                         class="dog-journal-mini-thumb">
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <div class="dog-journal-body">
                                    <div class="dog-journal-meta-top">
                                        <span class="dog-status-pill dog-status--neutral dog-nowrap">
                                            <?= $moodInfo['icon'] ?> <?= htmlspecialchars($moodInfo['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <span class="text-muted dog-small-meta dog-nowrap">
                                            <?= htmlspecialchars(formatGermanDate((string)$entry['entry_date']), ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </div>
                                    <?php if ($entryAge !== null && $entryAge['days'] !== null): ?>
                                        <div class="dog-journal-age-line text-muted dog-small-meta">
                                            🎂 <?= htmlspecialchars($entryAge['label'], ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if (!empty($entry['title'])): ?>
                                        <h3 class="dog-journal-title"><?= htmlspecialchars((string)$entry['title'], ENT_QUOTES, 'UTF-8') ?></h3>
                                    <?php endif; ?>

                                    <p class="dog-journal-content"><?= nl2br(htmlspecialchars((string)$entry['content'], ENT_QUOTES, 'UTF-8')) ?></p>

                                    <div class="dog-journal-footer">
                                        <span class="text-muted dog-small-meta">
                                            <?php if (!empty($entry['author_name'])): ?>
                                                ✍️ <?= htmlspecialchars((string)$entry['author_name'], ENT_QUOTES, 'UTF-8') ?>
                                            <?php endif; ?>
                                        </span>
                                        <?php if ($canWriteJournal): ?>
                                            <div class="dog-inline-actions">
                                                <button type="button"
                                                        class="btn btn-sm btn-outline js-edit-journal"
                                                        data-entry="<?= htmlspecialchars(json_encode($entry, JSON_UNESCAPED_UNICODE) ?: '{}', ENT_QUOTES, 'UTF-8') ?>"
                                                        data-read-interactive="1">
                                                    ✏️
                                                </button>
                                                <button type="button"
                                                        class="btn btn-sm btn-outline js-delete-journal"
                                                        data-entry-id="<?= (int)$entry['id'] ?>"
                                                        data-read-interactive="1"
                                                        title="Eintrag inkl. Foto löschen">
                                                    🗑️
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    <?php endif; ?>

    <footer class="app-footer">
        <div>kai v<?= APP_VERSION ?></div>
    </footer>
</div>

<!-- ====================================================================== -->
<!-- MODAL 1: DIGITALE STEUERMARKE (VOLLBILD-NACHWEIS & UPLOAD)             -->
<!-- ====================================================================== -->
<div id="dog-tax-tag-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="tax-tag-modal-title">
    <div class="modal-card modal-card--sm">
        <div class="modal-header">
            <h3 id="tax-tag-modal-title">🏷️ Digitale Hundesteuermarke</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" aria-label="Schließen">&times;</button>
        </div>
        <div class="modal-body dog-modal-body">
            <?php if ($profile !== null): ?>
                <div class="dog-tax-tag-meta">
                    <div><strong>Marken-Nr.:</strong> <span class="dog-mono"><?= htmlspecialchars((string)($profile['tax_tag_number'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></span></div>
                    <div><strong>Kommune:</strong> <?= htmlspecialchars((string)($profile['tax_tag_municipality'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></div>
                </div>
            <?php endif; ?>

            <div class="dog-tax-tag-preview" id="tax-tag-preview-wrap">
                <?php if ($hasTaxTagImage): ?>
                    <img src="media.php?v=<?= time() ?>" alt="Digitale Hundesteuermarke" id="tax-tag-image-el" class="dog-tax-tag-img">
                <?php else: ?>
                    <p class="text-muted">Noch kein Foto oder QR-Code der Steuermarke hinterlegt.</p>
                <?php endif; ?>
            </div>

            <?php if ($canWrite && $profile !== null): ?>
                <div class="dog-tax-tag-upload-actions">
                    <label class="btn btn-primary btn-sm dog-file-label">
                        📷 Foto / QR-Code wählen
                        <input type="file" id="tax-tag-file-input" accept="image/jpeg,image/png,image/webp" class="dog-hidden-input">
                    </label>
                    <?php if ($hasTaxTagImage): ?>
                        <button type="button" class="btn btn-outline btn-sm js-delete-tax-tag">🗑️ Bild entfernen</button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODAL 2: HUNDEPROFIL BEARBEITEN / ANLEGEN                              -->
<!-- ====================================================================== -->
<div id="dog-profile-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="profile-modal-title">
    <div class="modal-card modal-card--lg">
        <div class="modal-header">
            <h3 id="profile-modal-title">🐾 Hundeprofil &amp; Stammdaten</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" aria-label="Schließen">&times;</button>
        </div>
        <form id="dog-profile-form" class="modal-body dog-modal-body dog-modal-scroll">
            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="prof-name">Name *</label>
                    <input type="text" id="prof-name" name="name" class="form-control" required value="<?= htmlspecialchars((string)($profile['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-breed">Rasse</label>
                    <input type="text" id="prof-breed" name="breed" class="form-control" value="<?= htmlspecialchars((string)($profile['breed'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-birth">Geburtsdatum</label>
                    <input type="date" id="prof-birth" name="birth_date" class="form-control" value="<?= htmlspecialchars((string)($profile['birth_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-gender">Geschlecht</label>
                    <select id="prof-gender" name="gender" class="form-control">
                        <option value="unknown" <?= ($profile['gender'] ?? 'unknown') === 'unknown' ? 'selected' : '' ?>>Unbekannt</option>
                        <option value="male" <?= ($profile['gender'] ?? '') === 'male' ? 'selected' : '' ?>>Rüde</option>
                        <option value="female" <?= ($profile['gender'] ?? '') === 'female' ? 'selected' : '' ?>>Hündin</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="prof-coat">Fellfarbe / Merkmale</label>
                    <input type="text" id="prof-coat" name="coat_color" class="form-control" value="<?= htmlspecialchars((string)($profile['coat_color'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-adult-weight">Erwartetes Endgewicht (kg, optional)</label>
                    <input type="text" id="prof-adult-weight" name="expected_adult_weight_kg" inputmode="decimal" class="form-control" placeholder="z. B. 25" value="<?= htmlspecialchars($profile && $profile['expected_adult_weight_kg'] !== null ? (string)$profile['expected_adult_weight_kg'] : '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group dog-checkbox-group">
                    <label>
                        <input type="checkbox" name="neutered" value="1" <?= !empty($profile['neutered']) ? 'checked' : '' ?>>
                        Kastriert / sterilisiert
                    </label>
                </div>
            </div>

            <h4 class="dog-form-section-title">Kennzeichnung &amp; Hundesteuer</h4>
            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="prof-chip">Mikrochip-Nummer</label>
                    <input type="text" id="prof-chip" name="microchip_number" class="form-control" value="<?= htmlspecialchars((string)($profile['microchip_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-eu-passport">EU-Heimtierausweis-Nr.</label>
                    <input type="text" id="prof-eu-passport" name="eu_pet_passport_number" class="form-control" placeholder="z. B. DE 01 123456789" value="<?= htmlspecialchars((string)($profile['eu_pet_passport_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-tasso">TASSO-Nummer</label>
                    <input type="text" id="prof-tasso" name="tasso_number" class="form-control" value="<?= htmlspecialchars((string)($profile['tasso_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-findefix">Findefix-Nummer</label>
                    <input type="text" id="prof-findefix" name="findefix_number" class="form-control" value="<?= htmlspecialchars((string)($profile['findefix_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-tax-no">Steuermarken-Nummer</label>
                    <input type="text" id="prof-tax-no" name="tax_tag_number" class="form-control" value="<?= htmlspecialchars((string)($profile['tax_tag_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-tax-muni">Kommune / Stadt</label>
                    <input type="text" id="prof-tax-muni" name="tax_tag_municipality" class="form-control" value="<?= htmlspecialchars((string)($profile['tax_tag_municipality'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-tax-date">Ausstellungsdatum Steuermarke</label>
                    <input type="date" id="prof-tax-date" name="tax_tag_issued_at" class="form-control" value="<?= htmlspecialchars((string)($profile['tax_tag_issued_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>

            <h4 class="dog-form-section-title">Tierarzt &amp; Notfallkontakte</h4>
            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="prof-vet-name">Haustierarzt</label>
                    <input type="text" id="prof-vet-name" name="vet_name" class="form-control" value="<?= htmlspecialchars((string)($profile['vet_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-vet-phone">Telefon Haustierarzt</label>
                    <input type="tel" id="prof-vet-phone" name="vet_phone" class="form-control" value="<?= htmlspecialchars((string)($profile['vet_phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-vet-addr">Adresse Haustierarzt</label>
                    <input type="text" id="prof-vet-addr" name="vet_address" class="form-control" value="<?= htmlspecialchars((string)($profile['vet_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-vet-website">Webseite Haustierarzt (Öffnungszeiten / Termine)</label>
                    <input type="url" id="prof-vet-website" name="vet_website" class="form-control" placeholder="https://tierarzt-holzhausen.de/" value="<?= htmlspecialchars((string)($profile['vet_website'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-evet-name">Tierklinik / Notdienst</label>
                    <input type="text" id="prof-evet-name" name="emergency_vet_name" class="form-control" value="<?= htmlspecialchars((string)($profile['emergency_vet_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-evet-phone">Telefon Notdienst</label>
                    <input type="tel" id="prof-evet-phone" name="emergency_vet_phone" class="form-control" value="<?= htmlspecialchars((string)($profile['emergency_vet_phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-sitter-name">Sitter / Notfallkontakt</label>
                    <input type="text" id="prof-sitter-name" name="sitter_name" class="form-control" value="<?= htmlspecialchars((string)($profile['sitter_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label for="prof-sitter-phone">Telefon Sitter</label>
                    <input type="tel" id="prof-sitter-phone" name="sitter_phone" class="form-control" value="<?= htmlspecialchars((string)($profile['sitter_phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>

            <div class="form-group">
                <label for="prof-health-notes">Allergien, Unverträglichkeiten &amp; laufende Medikamente</label>
                <textarea id="prof-health-notes" name="health_notes" rows="3" class="form-control"><?= htmlspecialchars((string)($profile['health_notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <div class="dog-modal-footer">
                <button type="button" class="btn btn-outline js-close-modal">Abbrechen</button>
                <button type="submit" class="btn btn-primary">💾 Speichern</button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODAL 3: FUTTER & KI-TABELLEN-SCANNER (MIT PRÜF-/KORREKTUR-VORSCHAU)   -->
<!-- ====================================================================== -->
<div id="dog-food-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="food-modal-title">
    <div class="modal-card modal-card--lg">
        <div class="modal-header">
            <h3 id="food-modal-title">🍖 Futter &amp; Fütterungstabelle</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" aria-label="Schließen">&times;</button>
        </div>
        <form id="dog-food-form" class="modal-body dog-modal-body dog-modal-scroll">
            <input type="hidden" name="id" id="food-id" value="">

            <div class="dog-ai-scan-box" id="dog-ai-scan-box">
                <div class="dog-ai-scan-head">
                    <div>
                        <strong>✨ KI-Tabellenextraktion (Verpackungsfoto)</strong>
                        <p class="text-muted dog-small-meta">
                            Fotografiere die Fütterungstabelle auf der Verpackung — Gemini liest alle Alters-, Gewichts- und Grammstufen automatisch aus.
                        </p>
                    </div>
                    <label class="btn btn-primary btn-sm dog-file-label">
                        📷 Foto wählen / aufnehmen
                        <input type="file" id="food-label-file-input" accept="image/jpeg,image/png,image/webp" capture="environment" class="dog-hidden-input">
                    </label>
                </div>
                <div id="food-ai-status" class="dog-ai-status hidden"></div>
            </div>

            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="food-manufacturer">Hersteller</label>
                    <input type="text" id="food-manufacturer" name="manufacturer" class="form-control" placeholder="z. B. Josera, Bosch, Wolfsblut">
                </div>
                <div class="form-group">
                    <label for="food-name">Produktname / Sorte *</label>
                    <input type="text" id="food-name" name="name" class="form-control" required placeholder="z. B. Kids Welpenfutter">
                </div>
                <div class="form-group">
                    <label for="food-type">Futterart</label>
                    <select id="food-type" name="food_type" class="form-control">
                        <option value="dry">Trockenfutter</option>
                        <option value="wet">Nassfutter</option>
                        <option value="barf">BARF</option>
                        <option value="mixed">Mischfütterung</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="food-stage">Lebensphase</label>
                    <select id="food-stage" name="life_stage" class="form-control">
                        <option value="puppy">Welpe (Puppy)</option>
                        <option value="junior">Junghund (Junior)</option>
                        <option value="adult">Erwachsen (Adult)</option>
                        <option value="senior">Senior</option>
                        <option value="all">Alle Phasen</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="food-pkg">Packungsgröße (g, optional)</label>
                    <input type="number" id="food-pkg" name="package_weight_g" min="50" max="100000" step="50" class="form-control" placeholder="z. B. 12000">
                </div>
                <div class="form-group">
                    <label for="food-weight-basis">Gewichtsbezug der Tabelle</label>
                    <select id="food-weight-basis" name="weight_basis" class="form-control">
                        <option value="current">Aktuelles Gewicht des Hundes</option>
                        <option value="adult">Erwartetes Endgewicht (ausgewachsen)</option>
                    </select>
                </div>
            </div>

            <div class="dog-rations-editor-head">
                <h4>Rationsstufen (Prüf- &amp; Korrektur-Tabelle)</h4>
                <button type="button" class="btn btn-outline btn-sm js-add-ration-row">➕ Zeile hinzufügen</button>
            </div>
            <p class="text-muted dog-small-meta">
                Bei einer Spanne (Min–Max g/Tag) verwendet der Rechner immer den <strong>unteren Richtwert (Min g/Tag)</strong>.
            </p>

            <div class="table-responsive">
                <table class="data-table dog-compact-table" id="food-rations-table">
                    <thead>
                        <tr>
                            <th>Alter von (Mon.)</th>
                            <th>Alter bis (Mon.)</th>
                            <th>Gewicht von (kg)</th>
                            <th>Gewicht bis (kg)</th>
                            <th>Min g/Tag *</th>
                            <th>Max g/Tag</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="food-rations-tbody"></tbody>
                </table>
            </div>

            <div class="form-group dog-checkbox-group">
                <label>
                    <input type="checkbox" id="food-set-active" name="set_as_active" value="1" checked>
                    Direkt als aktives Futter festlegen
                </label>
            </div>

            <div class="dog-modal-footer">
                <button type="button" class="btn btn-outline js-close-modal">Abbrechen</button>
                <button type="submit" class="btn btn-primary">💾 Futter &amp; Tabelle speichern</button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODAL 4: GESUNDHEIT / IMPFUNG / ZECKENSCHUTZ                           -->
<!-- ====================================================================== -->
<div id="dog-health-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="health-modal-title">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="health-modal-title">🩺 Gesundheit &amp; Prophylaxe</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" aria-label="Schließen">&times;</button>
        </div>
        <form id="dog-health-form" class="modal-body dog-modal-body dog-modal-scroll">
            <input type="hidden" name="id" id="health-id" value="">

            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="health-type">Typ</label>
                    <select id="health-type" name="event_type" class="form-control">
                        <option value="vaccination">💉 Impfung</option>
                        <option value="tick_flea">🪲 Zecken-/Flohschutz</option>
                        <option value="deworming">💊 Wurmkur</option>
                        <option value="medication">🩺 Medikament</option>
                        <option value="vet_visit">🏥 Tierarztbesuch</option>
                        <option value="other">📋 Sonstiges</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="health-title">Bezeichnung *</label>
                    <input type="text" id="health-title" name="title" class="form-control" required placeholder="z. B. Tollwut, SHPPi, Bravecto">
                </div>
                <div class="form-group">
                    <label for="health-product">Präparat / Impfstoff</label>
                    <input type="text" id="health-product" name="product_name" class="form-control" placeholder="z. B. Nobivac T, Simparica">
                </div>
                <div class="form-group">
                    <label for="health-method">Verabreichungsart</label>
                    <input type="text" id="health-method" name="application_method" class="form-control" placeholder="z. B. Tablette, Spot-on, Halsband">
                </div>
                <div class="form-group">
                    <label for="health-batch">Chargennummer (Impfpass)</label>
                    <input type="text" id="health-batch" name="batch_number" class="form-control">
                </div>
                <div class="form-group">
                    <label for="health-date">Datum der Gabe *</label>
                    <input type="date" id="health-date" name="administered_at" class="form-control" required value="<?= date('Y-m-d') ?>">
                </div>
                <div class="form-group">
                    <label for="health-interval">Wirkungsintervall (Tage)</label>
                    <input type="number" id="health-interval" name="interval_days" min="1" max="3650" class="form-control" placeholder="z. B. 28, 84, 365">
                    <div class="dog-preset-row">
                        <button type="button" class="btn btn-sm btn-outline js-interval-preset" data-days="28">4 Wo.</button>
                        <button type="button" class="btn btn-sm btn-outline js-interval-preset" data-days="84">12 Wo.</button>
                        <button type="button" class="btn btn-sm btn-outline js-interval-preset" data-days="180">6 Mon.</button>
                        <button type="button" class="btn btn-sm btn-outline js-interval-preset" data-days="365">1 Jahr</button>
                    </div>
                </div>
                <div class="form-group">
                    <label for="health-next-due">Nächste Fälligkeit (optional)</label>
                    <input type="date" id="health-next-due" name="next_due_at" class="form-control">
                </div>
            </div>

            <div class="form-group">
                <label for="health-notes">Notizen</label>
                <textarea id="health-notes" name="notes" rows="2" class="form-control"></textarea>
            </div>

            <div class="dog-modal-footer">
                <button type="button" class="btn btn-outline js-close-modal">Abbrechen</button>
                <button type="submit" class="btn btn-primary">💾 Speichern</button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODAL 5: VERSICHERUNGSPOLICE                                           -->
<!-- ====================================================================== -->
<div id="dog-insurance-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="insurance-modal-title">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="insurance-modal-title">🛡️ Versicherungspolice</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" aria-label="Schließen">&times;</button>
        </div>
        <form id="dog-insurance-form" class="modal-body dog-modal-body dog-modal-scroll">
            <input type="hidden" name="id" id="ins-id" value="">

            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="ins-type">Versicherungsart</label>
                    <select id="ins-type" name="insurance_type" class="form-control">
                        <option value="liability">Tierhalterhaftpflicht</option>
                        <option value="health">Tierkrankenversicherung</option>
                        <option value="surgery">OP-Versicherung</option>
                        <option value="other">Sonstige Versicherung</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="ins-status">Status</label>
                    <select id="ins-status" name="status" class="form-control">
                        <option value="active">Aktiv</option>
                        <option value="cancelled">Gekündigt</option>
                        <option value="ended">Beendet (Historie)</option>
                    </select>
                </div>
                <div class="form-group dog-col-span-2">
                    <label for="ins-bank-contract">Verknüpfung zu Bank-Vertrag (optional – verhindert doppelte Pflege)</label>
                    <select id="ins-bank-contract" name="bank_contract_id" class="form-control">
                        <option value="">— Keine Verknüpfung —</option>
                        <?php foreach ($bankContracts as $bc): ?>
                            <option value="<?= (int)$bc['id'] ?>"
                                    data-provider="<?= htmlspecialchars((string)($bc['auftraggeber'] ?: $bc['name']), ENT_QUOTES, 'UTF-8') ?>"
                                    data-amount="<?= htmlspecialchars((string)$bc['betrag'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-frequency="<?= htmlspecialchars((string)$bc['frequenz'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-start="<?= htmlspecialchars((string)($bc['start_datum'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    data-end="<?= htmlspecialchars((string)($bc['end_datum'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    data-status="<?= htmlspecialchars((string)$bc['status'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars((string)$bc['name'], ENT_QUOTES, 'UTF-8') ?>
                                (<?= number_format((float)$bc['betrag'], 2, ',', '.') ?> € / <?= htmlspecialchars((string)$bc['frequenz'], ENT_QUOTES, 'UTF-8') ?><?= $bc['status'] !== 'aktiv' ? ' · ' . htmlspecialchars((string)$bc['status'], ENT_QUOTES, 'UTF-8') : '' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="ins-contract-preview" class="dog-contract-preview hidden"></div>
                </div>
                <div class="form-group">
                    <label for="ins-provider">Versicherungsgesellschaft</label>
                    <input type="text" id="ins-provider" name="provider" class="form-control" placeholder="z. B. Barmenia, Agila, HanseMerkur">
                </div>
                <div class="form-group">
                    <label for="ins-tariff">Tarifname</label>
                    <input type="text" id="ins-tariff" name="tariff_name" class="form-control">
                </div>
                <div class="form-group">
                    <label for="ins-policy">Policen- / Versicherungsschein-Nr.</label>
                    <input type="text" id="ins-policy" name="policy_number" class="form-control">
                </div>
                <div class="form-group">
                    <label for="ins-monthly-premium">Monatlicher Beitrag (€, falls ohne Vertrag)</label>
                    <input type="text" id="ins-monthly-premium" name="monthly_premium" inputmode="decimal" class="form-control" placeholder="z. B. 14,90">
                </div>
                <div class="form-group">
                    <label for="ins-start-date">Laufzeit Beginn</label>
                    <input type="date" id="ins-start-date" name="start_date" class="form-control">
                </div>
                <div class="form-group">
                    <label for="ins-end-date">Laufzeit Ende (optional)</label>
                    <input type="date" id="ins-end-date" name="end_date" class="form-control">
                </div>
                <div class="form-group">
                    <label for="ins-coverage">Deckungssumme</label>
                    <input type="text" id="ins-coverage" name="coverage_amount" class="form-control" placeholder="z. B. 10 Mio. €">
                </div>
                <div class="form-group">
                    <label for="ins-deductible">Selbstbeteiligung</label>
                    <input type="text" id="ins-deductible" name="deductible" class="form-control" placeholder="z. B. 150 € / 20 %">
                </div>
                <div class="form-group dog-col-span-2">
                    <label for="ins-hotline">Notfall-Hotline</label>
                    <input type="tel" id="ins-hotline" name="emergency_hotline" class="form-control">
                </div>
            </div>

            <div class="form-group">
                <label for="ins-notes">Notizen</label>
                <textarea id="ins-notes" name="notes" rows="2" class="form-control"></textarea>
            </div>

            <div class="dog-modal-footer">
                <button type="button" class="btn btn-outline js-close-modal">Abbrechen</button>
                <button type="submit" class="btn btn-primary">💾 Speichern</button>
            </div>
        </form>
    </div>
</div>

<div id="dog-journal-modal" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="journal-modal-title">
    <div class="modal-card">
        <div class="modal-header">
            <h3 id="journal-modal-title">📖 Moment im Tagebuch festhalten</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" data-read-interactive="1" aria-label="Schließen">&times;</button>
        </div>
        <form id="dog-journal-form" class="modal-body dog-modal-body dog-modal-scroll">
            <input type="hidden" name="id" id="journal-id" value="">
            <input type="hidden" name="remove_photo" id="journal-remove-photo" value="0">

            <div class="dog-form-grid">
                <div class="form-group">
                    <label for="journal-date">Datum *</label>
                    <input type="date" id="journal-date" name="entry_date" class="form-control" required value="<?= date('Y-m-d') ?>" data-read-interactive="1">
                </div>
                <div class="form-group">
                    <label for="journal-mood">Kategorie / Stimmung</label>
                    <select id="journal-mood" name="mood" class="form-control" data-read-interactive="1">
                        <option value="happy">🐾 Schöner Moment</option>
                        <option value="milestone">🎉 Meilenstein</option>
                        <option value="adventure">🌲 Abenteuer</option>
                        <option value="funny">😄 Lustig</option>
                        <option value="cuddle">🥰 Kuschelzeit</option>
                        <option value="training">🎓 Training</option>
                    </select>
                </div>
                <div class="form-group dog-col-span-2">
                    <label for="journal-title">Überschrift (optional)</label>
                    <input type="text" id="journal-title" name="title" class="form-control" maxlength="160" placeholder="z. B. Erster Spaziergang im Wald" data-read-interactive="1">
                </div>
            </div>

            <div class="form-group">
                <div class="dog-journal-label-row">
                    <label for="journal-content">Was ist passiert? *</label>
                    <button type="button" id="journal-ai-polish-btn" class="btn btn-sm btn-outline js-polish-journal-text" data-read-interactive="1">
                        ✨ KI-Textvorschlag
                    </button>
                </div>
                <textarea id="journal-content" name="content" rows="4" class="form-control" required maxlength="4000" placeholder="Stichpunkte oder Text eingeben (z. B. Erstes Kennenlernen beim Züchter)…" data-read-interactive="1"></textarea>
                <div id="journal-ai-status" class="dog-ai-status hidden"></div>
                <div id="journal-ai-suggestion-box" class="dog-journal-ai-box hidden">
                    <div class="dog-journal-ai-head">✨ KI-Formulierungsvorschlag</div>
                    <div id="journal-ai-title-wrap" class="dog-journal-ai-title hidden">
                        <strong>Überschrift:</strong> <span id="journal-ai-title-text"></span>
                    </div>
                    <p id="journal-ai-content-text" class="dog-journal-ai-content"></p>
                    <div class="dog-inline-actions">
                        <button type="button" class="btn btn-sm btn-primary js-apply-journal-ai" data-read-interactive="1">
                            ✅ Vorschlag übernehmen
                        </button>
                        <button type="button" class="btn btn-sm btn-outline js-dismiss-journal-ai" data-read-interactive="1">
                            ✕ Original behalten
                        </button>
                    </div>
                </div>
            </div>

            <div class="form-group">
                <label>Fotos (max. 5 – werden platzsparend skaliert)</label>
                <div class="dog-journal-upload-row">
                    <label class="btn btn-outline btn-sm dog-file-label">
                        📷 Fotos wählen / aufnehmen
                        <input type="file" id="journal-photo-input" accept="image/jpeg,image/png,image/webp" multiple class="dog-hidden-input" data-read-interactive="1">
                    </label>
                    <span id="journal-photo-counter" class="text-muted dog-small-meta">0 / 5 Fotos</span>
                </div>
                <div id="journal-photo-preview-grid" class="dog-journal-preview-grid hidden"></div>
            </div>

            <div class="dog-modal-footer">
                <button type="button" class="btn btn-outline js-close-modal" data-read-interactive="1">Abbrechen</button>
                <button type="submit" class="btn btn-primary" data-read-interactive="1">💾 Speichern</button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- MODAL 7: TAGEBUCH-FOTO VOLLBILD                                        -->
<!-- ====================================================================== -->
<div id="dog-journal-lightbox" class="modal-overlay hidden" role="dialog" aria-modal="true" aria-labelledby="journal-lightbox-title">
    <div class="modal-card modal-card--lg">
        <div class="modal-header">
            <h3 id="journal-lightbox-title">📷 Foto</h3>
            <button type="button" class="btn btn-sm btn-outline modal-close js-close-modal" data-read-interactive="1" aria-label="Schließen">&times;</button>
        </div>
        <div class="modal-body dog-modal-body dog-tax-tag-preview">
            <img id="journal-lightbox-img" src="" alt="Tagebuch-Foto" class="dog-journal-lightbox-img">
            <div id="journal-lightbox-nav" class="dog-lightbox-nav hidden">
                <button type="button" class="btn btn-sm btn-outline js-lightbox-prev" data-read-interactive="1">◀ Vorheriges</button>
                <span id="journal-lightbox-counter" class="text-muted dog-small-meta"></span>
                <button type="button" class="btn btn-sm btn-outline js-lightbox-next" data-read-interactive="1">Nächstes ▶</button>
            </div>
        </div>
    </div>
</div>

<script src="../js/http.js?v=<?= APP_VERSION ?>" defer></script>
<script src="../js/chart.min.js?v=<?= APP_VERSION ?>" defer></script>
<script src="../js/dog.js?v=<?= APP_VERSION ?>" defer></script>
</body>
</html>

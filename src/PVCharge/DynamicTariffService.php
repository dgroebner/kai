<?php

namespace Kai\Tools\PVCharge;

use DateTimeImmutable;
use DateTimeZone;
use Kai\Tools\Shared\Db\Database;
use Kai\Tools\System\SystemSettingsService;
use PDO;

/**
 * Berechnet Preisverläufe, Tarifvergleiche (Festtarif vs. Dynamisch 1:1 vs. Dynamisch optimiert)
 * und realistische Lastverschiebungs-Simulationen (E-Auto + Geschirrspüler-Heuristik).
 */
class DynamicTariffService
{
    private const string TIMEZONE = 'Europe/Berlin';
    private const float DISHWASHER_MAX_SLOT_KWH = 0.55; // ~2,2 kW Heizleistung -> max. 0,55 kWh pro 15-Min-Slot

    private PDO $pdo;
    private SpotPriceRepository $spotPriceRepo;
    private SpotPriceService $spotPriceService;
    private SystemSettingsService $settingsService;

    public function __construct(
        ?PDO $pdo = null,
        ?SpotPriceRepository $spotPriceRepo = null,
        ?SpotPriceService $spotPriceService = null,
        ?SystemSettingsService $settingsService = null
    ) {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
        $this->spotPriceRepo = $spotPriceRepo ?? new SpotPriceRepository($this->pdo);
        $this->spotPriceService = $spotPriceService ?? new SpotPriceService($this->spotPriceRepo);
        $this->settingsService = $settingsService ?? new SystemSettingsService();
    }

    /**
     * Erstellt die komplette Auswertung für den gewählten Zeitraum (`day`, `week`, `month`, `year`).
     *
     * @return array<string, mixed>
     */
    public function analyzePeriod(string $period, ?string $refDate = null, bool $autoFetchMissing = true): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $period = in_array($period, ['day', 'week', 'month', 'year'], true) ? $period : 'day';

        $ref = $this->parseRefDate($refDate, $tz);
        [$startDt, $endDt, $prevDate, $nextDate, $periodLabel] = $this->resolvePeriodBounds($period, $ref);

        $startDateStr = $startDt->format('Y-m-d');
        $endInclusiveDateStr = $endDt->modify('-1 second')->format('Y-m-d');

        if ($autoFetchMissing) {
            try {
                $this->spotPriceService->ensurePricesForRange($startDateStr, $endInclusiveDateStr);
            } catch (\Throwable) {
                // Bei Netzwerkproblemen mit vorhandenen Cache-Daten weiterarbeiten
            }
        }

        $fixedPriceKwh = $this->settingsService->getGridImportPrice();
        $fixedFeeNetKwh = $this->settingsService->getDynamicTariffFixedFeeNet();
        $vatPct = $this->settingsService->getDynamicTariffVatPct();
        $wallboxKw = $this->settingsService->getDynamicTariffWallboxKw();
        $evWindowHours = $this->settingsService->getDynamicTariffEvWindowHours();
        $dishwasherKwh = $this->settingsService->getDynamicTariffDishwasherKwh();
        $dishwasherMinAdvCt = $this->settingsService->getDynamicTariffDishwasherMinAdvantageCt();

        $startStr = $startDt->format('Y-m-d H:i:s');
        $endStr = $endDt->format('Y-m-d H:i:s');

        // 1. Spotpreise laden und auf 15-Minuten-Raster abbilden
        $spotRows = $this->spotPriceRepo->getPricesForRange($startStr, $endStr);
        [$spotMap15, $spotMap60] = $this->buildSpotMaps($spotRows);

        // 2. Telemetrie-Netzbezug in 15-Minuten-Slots aggregieren
        $telemetrySlots = $this->loadTelemetry15MinSlots($startStr, $endStr);

        // 3. Vollständige 15-Minuten-Timeline aufbauen
        $slots = [];
        $cur = $startDt;
        while ($cur < $endDt) {
            $key = $cur->format('Y-m-d H:i:00');
            $hourKey = $cur->format('Y-m-d H:00:00');
            $spotEurMwh = $spotMap15[$key] ?? $spotMap60[$hourKey] ?? null;
            $dynamicPriceKwh = $spotEurMwh !== null
                ? $this->toHouseholdGrossKwh($spotEurMwh, $fixedFeeNetKwh, $vatPct)
                : null;

            $tel = $telemetrySlots[$key] ?? null;
            $gridImportKwh = $tel !== null ? (float)$tel['grid_import_kwh'] : 0.0;
            $maxHouseLoadW = $tel !== null ? (float)$tel['max_house_load_w'] : 0.0;

            $slots[$key] = [
                'slot_start' => $key,
                'date' => $cur->format('Y-m-d'),
                'time' => $cur->format('H:i'),
                'spot_eur_mwh' => $spotEurMwh,
                'dynamic_price_kwh' => $dynamicPriceKwh,
                'grid_import_kwh' => $gridImportKwh,
                'remaining_kwh' => $gridImportKwh,
                'opt_kwh' => $gridImportKwh,
                'ev_allocated_kwh' => 0.0,
                'max_house_load_w' => $maxHouseLoadW,
            ];
            $cur = $cur->modify('+15 minutes');
        }

        // 4. Hebel 1: E-Auto-Ladevorgänge (HOME) aus vehicle_charges optimieren
        $evCharges = $this->loadHomeEvCharges($startStr, $endStr);
        $evStats = $this->simulateEvShifting($slots, $evCharges, $startDt, $endDt, $wallboxKw, $evWindowHours);

        // 5. Hebel 2: Geschirrspüler-Heuristik (10:00–12:00 Uhr) optimieren
        $dwStats = $this->simulateDishwasherShifting($slots, $dishwasherKwh, $dishwasherMinAdvCt);

        // 6. Gesamtkosten & Kennzahlen berechnen
        $totalGridKwh = 0.0;
        $pricedGridKwh = 0.0;
        $costFixedEur = 0.0;
        $costDyn1to1Eur = 0.0;
        $costDynOptEur = 0.0;

        $dynPrices = [];
        $slotsBelowFixed = 0;
        $pricedSlotsCount = 0;

        foreach ($slots as $slot) {
            $kwh = $slot['grid_import_kwh'];
            $optKwh = $slot['opt_kwh'];
            $dynPrice = $slot['dynamic_price_kwh'];

            $totalGridKwh += $kwh;
            $costFixedEur += $kwh * $fixedPriceKwh;

            if ($dynPrice !== null) {
                $pricedGridKwh += $kwh;
                $costDyn1to1Eur += $kwh * $dynPrice;
                $costDynOptEur += $optKwh * $dynPrice;

                $dynPrices[] = $dynPrice;
                $pricedSlotsCount++;
                if ($dynPrice < $fixedPriceKwh) {
                    $slotsBelowFixed++;
                }
            } else {
                // Fallback für unbepreiste Lücken: Festtarif ansetzen, damit Gesamtsummen konsistent bleiben
                $costDyn1to1Eur += $kwh * $fixedPriceKwh;
                $costDynOptEur += $optKwh * $fixedPriceKwh;
            }
        }

        $priceStats = [
            'avg_ct' => !empty($dynPrices) ? (array_sum($dynPrices) / count($dynPrices)) * 100.0 : null,
            'min_ct' => !empty($dynPrices) ? min($dynPrices) * 100.0 : null,
            'max_ct' => !empty($dynPrices) ? max($dynPrices) * 100.0 : null,
            'fixed_ct' => $fixedPriceKwh * 100.0,
            'priced_slots' => $pricedSlotsCount,
            'total_slots' => count($slots),
            'below_fixed_pct' => $pricedSlotsCount > 0 ? ($slotsBelowFixed / $pricedSlotsCount) * 100.0 : 0.0,
        ];

        $chartSeries = $this->buildPriceChartSeries($slots, $period, $fixedPriceKwh);

        $diff1to1VsFixedEur = $costDyn1to1Eur - $costFixedEur;
        $diffOptVsFixedEur = $costDynOptEur - $costFixedEur;
        $diffOptVs1to1Eur = $costDynOptEur - $costDyn1to1Eur;

        return [
            'period' => $period,
            'ref_date' => $ref->format('Y-m-d'),
            'prev_date' => $prevDate,
            'next_date' => $nextDate,
            'period_label' => $periodLabel,
            'start_date' => $startDateStr,
            'end_date' => $endInclusiveDateStr,
            'settings' => [
                'fixed_price_kwh' => $fixedPriceKwh,
                'fixed_fee_net_kwh' => $fixedFeeNetKwh,
                'vat_pct' => $vatPct,
                'wallbox_kw' => $wallboxKw,
                'ev_window_h' => $evWindowHours,
                'dishwasher_kwh' => $dishwasherKwh,
                'dishwasher_min_advantage_ct' => $dishwasherMinAdvCt,
            ],
            'price_stats' => $priceStats,
            'energy' => [
                'total_grid_kwh' => $totalGridKwh,
                'priced_grid_kwh' => $pricedGridKwh,
                'coverage_pct' => $totalGridKwh > 0 ? ($pricedGridKwh / $totalGridKwh) * 100.0 : ($pricedSlotsCount > 0 ? 100.0 : 0.0),
            ],
            'costs' => [
                'fixed_eur' => $costFixedEur,
                'dynamic_1to1_eur' => $costDyn1to1Eur,
                'dynamic_opt_eur' => $costDynOptEur,
                'diff_1to1_vs_fixed_eur' => $diff1to1VsFixedEur,
                'diff_1to1_vs_fixed_pct' => $costFixedEur > 0 ? ($diff1to1VsFixedEur / $costFixedEur) * 100.0 : 0.0,
                'diff_opt_vs_fixed_eur' => $diffOptVsFixedEur,
                'diff_opt_vs_fixed_pct' => $costFixedEur > 0 ? ($diffOptVsFixedEur / $costFixedEur) * 100.0 : 0.0,
                'diff_opt_vs_1to1_eur' => $diffOptVs1to1Eur,
                'diff_opt_vs_1to1_pct' => $costDyn1to1Eur > 0 ? ($diffOptVs1to1Eur / $costDyn1to1Eur) * 100.0 : 0.0,
            ],
            'optimization' => [
                'ev' => $evStats,
                'dishwasher' => $dwStats,
                'total_savings_eur' => $evStats['savings_eur'] + $dwStats['savings_eur'],
                'total_shifted_kwh' => $evStats['shifted_kwh'] + $dwStats['shifted_kwh'],
            ],
            'chart' => $chartSeries,
            'cache_stats' => $this->spotPriceRepo->getCacheStats(),
        ];
    }

    public function toHouseholdGrossKwh(float $spotEurMwh, float $fixedFeeNetKwh, float $vatPct): float
    {
        return (($spotEurMwh / 1000.0) + $fixedFeeNetKwh) * (1.0 + ($vatPct / 100.0));
    }

    private function parseRefDate(?string $refDate, DateTimeZone $tz): DateTimeImmutable
    {
        if (is_string($refDate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $refDate)) {
            try {
                return new DateTimeImmutable($refDate . ' 00:00:00', $tz);
            } catch (\Throwable) {
                // Fallback auf heute
            }
        }
        return new DateTimeImmutable('today', $tz);
    }

    /**
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable, 2: string, 3: string, 4: string}
     */
    private function resolvePeriodBounds(string $period, DateTimeImmutable $ref): array
    {
        $months = ['', 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

        return match ($period) {
            'week' => (function () use ($ref): array {
                $monday = $ref->modify('monday this week');
                $nextMonday = $monday->modify('+7 days');
                $label = 'KW ' . $monday->format('W / o') . ' (' . $monday->format('d.m.') . ' – ' . $nextMonday->modify('-1 day')->format('d.m.Y') . ')';
                return [$monday, $nextMonday, $monday->modify('-7 days')->format('Y-m-d'), $nextMonday->format('Y-m-d'), $label];
            })(),
            'month' => (function () use ($ref, $months): array {
                $first = $ref->modify('first day of this month');
                $nextMonth = $first->modify('+1 month');
                $label = $months[(int)$first->format('n')] . ' ' . $first->format('Y');
                return [$first, $nextMonth, $first->modify('-1 month')->format('Y-m-d'), $nextMonth->format('Y-m-d'), $label];
            })(),
            'year' => (function () use ($ref): array {
                $jan1 = new DateTimeImmutable($ref->format('Y') . '-01-01 00:00:00', $ref->getTimezone());
                $nextJan1 = $jan1->modify('+1 year');
                $label = 'Jahr ' . $jan1->format('Y');
                return [$jan1, $nextJan1, $jan1->modify('-1 year')->format('Y-m-d'), $nextJan1->format('Y-m-d'), $label];
            })(),
            default => (function () use ($ref): array {
                $nextDay = $ref->modify('+1 day');
                $label = $ref->format('d.m.Y');
                return [$ref, $nextDay, $ref->modify('-1 day')->format('Y-m-d'), $nextDay->format('Y-m-d'), $label];
            })(),
        };
    }

    /**
     * @param array<int, array{slot_start: string, price_eur_mwh: float, resolution_min: int}> $rows
     * @return array{0: array<string, float>, 1: array<string, float>}
     */
    private function buildSpotMaps(array $rows): array
    {
        $map15 = [];
        $map60 = [];
        foreach ($rows as $row) {
            $start = $row['slot_start'];
            $price = (float)$row['price_eur_mwh'];
            if ((int)$row['resolution_min'] <= 15) {
                $map15[$start] = $price;
            } else {
                $map60[$start] = $price;
            }
        }
        return [$map15, $map60];
    }

    /**
     * @return array<string, array{grid_import_kwh: float, max_house_load_w: float}>
     */
    private function loadTelemetry15MinSlots(string $startStr, string $endStr): array
    {
        $stmt = $this->pdo->prepare("
            SELECT
                CONCAT(
                    DATE_FORMAT(last_update, '%Y-%m-%d %H:'),
                    LPAD(FLOOR(MINUTE(last_update) / 15) * 15, 2, '0'),
                    ':00'
                ) AS slot_start,
                SUM(CASE WHEN grid_total_w > 0 AND grid_total_w <= 50000 THEN grid_total_w ELSE 0 END) / 12000.0 AS grid_import_kwh,
                MAX(CASE WHEN house_load_w <= 50000 THEN house_load_w ELSE 0 END) AS max_house_load_w
            FROM pv_telemetry
            WHERE last_update >= :start AND last_update < :end
            GROUP BY slot_start
            ORDER BY slot_start ASC
        ");
        $stmt->execute([
            ':start' => $startStr,
            ':end' => $endStr,
        ]);

        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['slot_start']] = [
                'grid_import_kwh' => (float)$row['grid_import_kwh'],
                'max_house_load_w' => (float)$row['max_house_load_w'],
            ];
        }
        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadHomeEvCharges(string $startStr, string $endStr): array
    {
        $stmt = $this->pdo->prepare("
            SELECT id, start_time, end_time, charged_net_kwh, home_meter_kwh, home_pv_kwh, home_grid_kwh
            FROM vehicle_charges
            WHERE location_type = 'HOME'
              AND end_time > :start
              AND start_time < :end
            ORDER BY start_time ASC
        ");
        $stmt->execute([
            ':start' => $startStr,
            ':end' => $endStr,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Hebel 1: Verlagerung von Heim-Ladevorgängen des E-Autos in günstigere Preis-Slots
     * innerhalb des Verschiebefensters, begrenzt durch die Wallbox-Leistung.
     *
     * @param array<string, array<string, mixed>> $slots
     * @param array<int, array<string, mixed>> $evCharges
     * @return array{charges_count: int, shifted_charges: int, shifted_kwh: float, savings_eur: float}
     */
    private function simulateEvShifting(
        array &$slots,
        array $evCharges,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        float $wallboxKw,
        int $evWindowHours
    ): array {
        $maxSlotKwh = $wallboxKw * 0.25;
        $tz = $periodStart->getTimezone();

        $chargesCount = 0;
        $shiftedCharges = 0;
        $totalShiftedKwh = 0.0;
        $totalSavingsEur = 0.0;

        foreach ($evCharges as $charge) {
            $cStart = new DateTimeImmutable((string)$charge['start_time'], $tz);
            $cEnd = new DateTimeImmutable((string)$charge['end_time'], $tz);
            if ($cEnd <= $cStart) {
                continue;
            }

            $evGridKwh = $charge['home_grid_kwh'] !== null
                ? (float)$charge['home_grid_kwh']
                : max(0.0, (float)($charge['home_meter_kwh'] ?? $charge['charged_net_kwh']) - (float)($charge['home_pv_kwh'] ?? 0.0));

            if ($evGridKwh <= 0.05) {
                continue;
            }

            // Bei Randüberlappung anteilig auf den Zeitraum skalieren
            $fullDuration = max(1, $cEnd->getTimestamp() - $cStart->getTimestamp());
            $effStart = $cStart < $periodStart ? $periodStart : $cStart;
            $effEnd = $cEnd > $periodEnd ? $periodEnd : $cEnd;
            $overlapDuration = max(0, $effEnd->getTimestamp() - $effStart->getTimestamp());
            if ($overlapDuration === 0) {
                continue;
            }
            $targetEvKwh = $evGridKwh * ($overlapDuration / $fullDuration);

            // Aktive Slots des Ladevorgangs ermitteln
            $activeKeys = [];
            $activeRemainingSum = 0.0;
            foreach ($slots as $key => $slot) {
                if ($slot['dynamic_price_kwh'] === null || $slot['remaining_kwh'] <= 0.0) {
                    continue;
                }
                $slotDt = new DateTimeImmutable($key, $tz);
                $slotEndDt = $slotDt->modify('+15 minutes');
                if ($slotEndDt > $effStart && $slotDt < $effEnd) {
                    $activeKeys[] = $key;
                    $activeRemainingSum += $slot['remaining_kwh'];
                }
            }

            if (empty($activeKeys) || $activeRemainingSum <= 0.05) {
                continue;
            }

            $chargesCount++;
            $extractKwh = min($targetEvKwh, $activeRemainingSum);

            // Historischen EV-Netzbezug proportional aus den aktiven Slots entnehmen
            $extractedBySlot = [];
            $originalCostEur = 0.0;
            foreach ($activeKeys as $key) {
                $share = ($slots[$key]['remaining_kwh'] / $activeRemainingSum) * $extractKwh;
                $share = min($share, $slots[$key]['remaining_kwh']);
                $extractedBySlot[$key] = $share;
                $originalCostEur += $share * (float)$slots[$key]['dynamic_price_kwh'];
            }

            // Verschiebefenster: ab effektivem Ladestart bis max(Ladeende, Start + evWindowHours), im Zeitraum
            $windowEnd = $effStart->modify("+{$evWindowHours} hours");
            if ($effEnd > $windowEnd) {
                $windowEnd = $effEnd;
            }
            if ($windowEnd > $periodEnd) {
                $windowEnd = $periodEnd;
            }

            $candidateKeys = [];
            foreach ($slots as $key => $slot) {
                if ($slot['dynamic_price_kwh'] === null) {
                    continue;
                }
                $slotDt = new DateTimeImmutable($key, $tz);
                if ($slotDt >= $effStart && $slotDt < $windowEnd) {
                    $candidateKeys[] = $key;
                }
            }

            // Nach Preis aufsteigend sortieren
            usort($candidateKeys, static function (string $a, string $b) use ($slots): int {
                return $slots[$a]['dynamic_price_kwh'] <=> $slots[$b]['dynamic_price_kwh'];
            });

            $toAllocate = $extractKwh;
            $allocatedBySlot = [];
            $newCostEur = 0.0;

            foreach ($candidateKeys as $key) {
                if ($toAllocate <= 0.0001) {
                    break;
                }
                $freeCap = max(0.0, $maxSlotKwh - $slots[$key]['ev_allocated_kwh']);
                if ($freeCap <= 0.0) {
                    continue;
                }
                $put = min($toAllocate, $freeCap);
                $allocatedBySlot[$key] = $put;
                $newCostEur += $put * (float)$slots[$key]['dynamic_price_kwh'];
                $toAllocate -= $put;
            }

            // Nur übernehmen, wenn komplette Energie untergebracht wurde und echte Ersparnis entsteht
            $savings = $originalCostEur - $newCostEur;
            if ($toAllocate <= 0.01 && $savings > 0.005) {
                foreach ($extractedBySlot as $key => $rem) {
                    $slots[$key]['remaining_kwh'] = max(0.0, $slots[$key]['remaining_kwh'] - $rem);
                    $slots[$key]['opt_kwh'] = max(0.0, $slots[$key]['opt_kwh'] - $rem);
                }
                foreach ($allocatedBySlot as $key => $add) {
                    $slots[$key]['ev_allocated_kwh'] += $add;
                    $slots[$key]['opt_kwh'] += $add;
                }
                $shiftedCharges++;
                $totalShiftedKwh += $extractKwh;
                $totalSavingsEur += $savings;
            }
        }

        return [
            'charges_count' => $chargesCount,
            'shifted_charges' => $shiftedCharges,
            'shifted_kwh' => $totalShiftedKwh,
            'savings_eur' => $totalSavingsEur,
        ];
    }

    /**
     * Hebel 2: Geschirrspüler-Heuristik (10:00–12:00 Uhr).
     * Verbleibende Netzbezugsmuster im Zeitfenster 10–12 Uhr werden in das günstigste
     * zusammenhängende 1-Stunden-Fenster (10:00–22:00 Uhr) desselben Tages verschoben,
     * sofern ein echter Preisvorteil entsteht.
     *
     * @param array<string, array<string, mixed>> $slots
     * @return array{detected_days: int, shifted_days: int, shifted_kwh: float, savings_eur: float}
     */
    private function simulateDishwasherShifting(
        array &$slots,
        float $dishwasherKwh,
        float $minAdvantageCt
    ): array {
        $byDay = [];
        foreach ($slots as $key => $slot) {
            $byDay[$slot['date']][] = $key;
        }

        $detectedDays = 0;
        $shiftedDays = 0;
        $totalShiftedKwh = 0.0;
        $totalSavingsEur = 0.0;
        $minAdvantageEur = $minAdvantageCt / 100.0;

        foreach ($byDay as $dayKeys) {
            $morningKeys = [];
            $morningRemainingKwh = 0.0;
            $morningMaxLoadW = 0.0;

            $targetKeys = [];
            foreach ($dayKeys as $key) {
                $time = $slots[$key]['time'];
                if ($slots[$key]['dynamic_price_kwh'] === null) {
                    continue;
                }
                if ($time >= '10:00' && $time < '12:00') {
                    $morningKeys[] = $key;
                    $morningRemainingKwh += $slots[$key]['remaining_kwh'];
                    $morningMaxLoadW = max($morningMaxLoadW, $slots[$key]['max_house_load_w']);
                }
                if ($time >= '10:00' && $time < '22:00') {
                    $targetKeys[] = $key;
                }
            }

            // Typisches Geschirrspüler-Muster: mindestens 0,5 kWh Netzbezug in 10–12 Uhr & Lastspitze >= 1000 W
            $minGridTrigger = min(0.5, $dishwasherKwh * 0.5);
            if ($morningRemainingKwh < $minGridTrigger || $morningMaxLoadW < 1000.0 || count($targetKeys) < 4) {
                continue;
            }

            $detectedDays++;
            $shiftKwh = min($dishwasherKwh, $morningRemainingKwh);

            $sourceCostEur = 0.0;
            $extractedBySlot = [];
            foreach ($morningKeys as $key) {
                if ($slots[$key]['remaining_kwh'] <= 0.0) {
                    continue;
                }
                $share = ($slots[$key]['remaining_kwh'] / $morningRemainingKwh) * $shiftKwh;
                $share = min($share, $slots[$key]['remaining_kwh']);
                $extractedBySlot[$key] = $share;
                $sourceCostEur += $share * (float)$slots[$key]['dynamic_price_kwh'];
            }

            // Günstigstes zusammenhängendes 1-Stunden-Fenster (4 Slots à 15 Min) in 10:00–22:00 suchen
            $bestAvgPrice = null;
            $bestWindowKeys = [];
            $targetCount = count($targetKeys);
            for ($i = 0; $i <= $targetCount - 4; $i++) {
                $window = array_slice($targetKeys, $i, 4);
                $sumPrice = 0.0;
                foreach ($window as $wk) {
                    $sumPrice += (float)$slots[$wk]['dynamic_price_kwh'];
                }
                $avgPrice = $sumPrice / 4.0;
                if ($bestAvgPrice === null || $avgPrice < $bestAvgPrice) {
                    $bestAvgPrice = $avgPrice;
                    $bestWindowKeys = $window;
                }
            }

            if ($bestAvgPrice === null || empty($bestWindowKeys)) {
                continue;
            }

            $targetCostEur = $shiftKwh * $bestAvgPrice;
            $savings = $sourceCostEur - $targetCostEur;

            if ($savings >= $minAdvantageEur) {
                foreach ($extractedBySlot as $key => $rem) {
                    $slots[$key]['remaining_kwh'] = max(0.0, $slots[$key]['remaining_kwh'] - $rem);
                    $slots[$key]['opt_kwh'] = max(0.0, $slots[$key]['opt_kwh'] - $rem);
                }
                $perTargetSlot = min(self::DISHWASHER_MAX_SLOT_KWH, $shiftKwh / 4.0);
                $remainingToAdd = $shiftKwh;
                foreach ($bestWindowKeys as $wk) {
                    $add = min($remainingToAdd, $perTargetSlot);
                    $slots[$wk]['opt_kwh'] += $add;
                    $remainingToAdd -= $add;
                }
                if ($remainingToAdd > 0.0001) {
                    $slots[$bestWindowKeys[0]]['opt_kwh'] += $remainingToAdd;
                }

                $shiftedDays++;
                $totalShiftedKwh += $shiftKwh;
                $totalSavingsEur += $savings;
            }
        }

        return [
            'detected_days' => $detectedDays,
            'shifted_days' => $shiftedDays,
            'shifted_kwh' => $totalShiftedKwh,
            'savings_eur' => $totalSavingsEur,
        ];
    }

    /**
     * Erzeugt die Chart-Datenreihen für den Preisverlauf (in ct/kWh) und den Netzbezug (in kWh).
     *
     * @param array<string, array<string, mixed>> $slots
     * @return array{labels: string[], dynamic_ct: array<int, ?float>, fixed_ct: float[], grid_import_kwh: float[]}
     */
    private function buildPriceChartSeries(array $slots, string $period, float $fixedPriceKwh): array
    {
        $fixedCt = round($fixedPriceKwh * 100.0, 2);
        $labels = [];
        $dynamicCt = [];
        $fixedSeries = [];
        $gridImportSeries = [];

        if ($period === 'day') {
            foreach ($slots as $slot) {
                $labels[] = $slot['time'];
                $dynamicCt[] = $slot['dynamic_price_kwh'] !== null ? round((float)$slot['dynamic_price_kwh'] * 100.0, 2) : null;
                $fixedSeries[] = $fixedCt;
                $gridImportSeries[] = round((float)$slot['grid_import_kwh'], 3);
            }
            return [
                'labels' => $labels,
                'dynamic_ct' => $dynamicCt,
                'fixed_ct' => $fixedSeries,
                'grid_import_kwh' => $gridImportSeries,
            ];
        }

        if ($period === 'week') {
            $weekdays = ['1' => 'Mo', '2' => 'Di', '3' => 'Mi', '4' => 'Do', '5' => 'Fr', '6' => 'Sa', '7' => 'So'];
            $hourly = [];
            foreach ($slots as $slot) {
                $hourKey = substr($slot['slot_start'], 0, 13) . ':00:00';
                if (!isset($hourly[$hourKey])) {
                    $dt = new DateTimeImmutable($hourKey);
                    $hourly[$hourKey] = [
                        'label' => ($weekdays[$dt->format('N')] ?? '') . ' ' . $dt->format('H:00'),
                        'sum' => 0.0,
                        'cnt' => 0,
                        'grid_kwh' => 0.0,
                    ];
                }
                if ($slot['dynamic_price_kwh'] !== null) {
                    $hourly[$hourKey]['sum'] += (float)$slot['dynamic_price_kwh'] * 100.0;
                    $hourly[$hourKey]['cnt']++;
                }
                $hourly[$hourKey]['grid_kwh'] += (float)$slot['grid_import_kwh'];
            }
            foreach ($hourly as $item) {
                $labels[] = $item['label'];
                $dynamicCt[] = $item['cnt'] > 0 ? round($item['sum'] / $item['cnt'], 2) : null;
                $fixedSeries[] = $fixedCt;
                $gridImportSeries[] = round($item['grid_kwh'], 3);
            }
            return [
                'labels' => $labels,
                'dynamic_ct' => $dynamicCt,
                'fixed_ct' => $fixedSeries,
                'grid_import_kwh' => $gridImportSeries,
            ];
        }

        if ($period === 'month') {
            $daily = [];
            foreach ($slots as $slot) {
                $d = $slot['date'];
                if (!isset($daily[$d])) {
                    $daily[$d] = ['label' => date('d.m.', strtotime($d)), 'sum' => 0.0, 'cnt' => 0, 'grid_kwh' => 0.0];
                }
                if ($slot['dynamic_price_kwh'] !== null) {
                    $daily[$d]['sum'] += (float)$slot['dynamic_price_kwh'] * 100.0;
                    $daily[$d]['cnt']++;
                }
                $daily[$d]['grid_kwh'] += (float)$slot['grid_import_kwh'];
            }
            foreach ($daily as $item) {
                $labels[] = $item['label'];
                $dynamicCt[] = $item['cnt'] > 0 ? round($item['sum'] / $item['cnt'], 2) : null;
                $fixedSeries[] = $fixedCt;
                $gridImportSeries[] = round($item['grid_kwh'], 2);
            }
            return [
                'labels' => $labels,
                'dynamic_ct' => $dynamicCt,
                'fixed_ct' => $fixedSeries,
                'grid_import_kwh' => $gridImportSeries,
            ];
        }

        // 'year': Wochenmittelwerte (KW 01..52/53)
        $weekly = [];
        foreach ($slots as $slot) {
            $ts = strtotime($slot['date']);
            $wkKey = date('o-W', $ts);
            if (!isset($weekly[$wkKey])) {
                $weekly[$wkKey] = ['label' => 'KW ' . date('W', $ts), 'sum' => 0.0, 'cnt' => 0, 'grid_kwh' => 0.0];
            }
            if ($slot['dynamic_price_kwh'] !== null) {
                $weekly[$wkKey]['sum'] += (float)$slot['dynamic_price_kwh'] * 100.0;
                $weekly[$wkKey]['cnt']++;
            }
            $weekly[$wkKey]['grid_kwh'] += (float)$slot['grid_import_kwh'];
        }
        foreach ($weekly as $item) {
            $labels[] = $item['label'];
            $dynamicCt[] = $item['cnt'] > 0 ? round($item['sum'] / $item['cnt'], 2) : null;
            $fixedSeries[] = $fixedCt;
            $gridImportSeries[] = round($item['grid_kwh'], 2);
        }

        return [
            'labels' => $labels,
            'dynamic_ct' => $dynamicCt,
            'fixed_ct' => $fixedSeries,
            'grid_import_kwh' => $gridImportSeries,
        ];
    }
}

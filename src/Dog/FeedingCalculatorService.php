<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use DateTimeImmutable;
use Throwable;

/**
 * Berechnet Alter, empfohlene Tagesfuttermenge (strikt unterer Richtwert bei Spannen)
 * und Portionsgröße pro Mahlzeit anhand des aktuellen Gewichts, Alters und Fütterungsintervalls.
 */
class FeedingCalculatorService
{
    /**
     * Berechnet das Alter in Tagen, Wochen und Monaten anhand des Geburtsdatums
     * bezogen auf ein optionales Stichtagsdatum (Standard: heute) sowie das
     * Menschenalter nach der UCSD-Labrador-Studie (Wang et al., 2020: 16 * ln(Jahre) + 31).
     *
     * @return array{days: int|null, weeks: int|null, months: float|null, label: string, human_years: float|null, human_label: string|null}
     */
    public function calculateAge(?string $birthDate, ?string $referenceDate = null): array
    {
        if ($birthDate === null || trim($birthDate) === '') {
            return [
                'days' => null,
                'weeks' => null,
                'months' => null,
                'label' => 'Geburtsdatum nicht hinterlegt',
                'human_years' => null,
                'human_label' => null,
            ];
        }

        try {
            $dob = new DateTimeImmutable($birthDate);
            $ref = ($referenceDate !== null && trim($referenceDate) !== '')
                ? new DateTimeImmutable($referenceDate)
                : new DateTimeImmutable('today');
            if ($dob > $ref) {
                return [
                    'days' => 0,
                    'weeks' => 0,
                    'months' => 0.0,
                    'label' => 'Vor Geburt',
                    'human_years' => null,
                    'human_label' => null,
                ];
            }

            $days = (int)$dob->diff($ref)->days;
            $weeks = (int)floor($days / 7);
            $months = round($days / 30.4375, 1);

            if ($weeks < 20) {
                $remDays = $days % 7;
                $label = $weeks . ' Wochen' . ($remDays > 0 ? ' ' . $remDays . ' T.' : '')
                    . ' (' . number_format($months, 1, ',', '.') . ' Mon.)';
            } elseif ($months < 24) {
                $fullMonths = (int)floor($months);
                $label = $fullMonths . ' Monate (' . $weeks . ' Wo.)';
            } else {
                $years = (int)floor($months / 12);
                $remMonths = (int)round($months - ($years * 12));
                $label = $years . ' J.' . ($remMonths > 0 ? ' ' . $remMonths . ' Mon.' : '');
            }

            // UCSD-Labrador-Formel (Wang et al., 2020):
            // Ab 1 Jahr exakt: 16 * ln(Alter in Jahren) + 31 (= 31,0 bei 1 Jahr).
            // Unter 1 Jahr wird die Kurve stetig auf denselben Punkt angenähert: 31 * (Alter in Jahren)^1,5
            // (ergibt z. B. bei 2 Mon. ~2,1 J., bei 4 Mon. ~6,0 J., bei 6 Mon. ~11 J. und geht bei 1 Jahr nahtlos in 31 J. über).
            $ageYears = $days / 365.25;
            $humanYears = null;
            $humanLabel = null;
            if ($days > 0) {
                $rawHuman = ($ageYears >= 1.0)
                    ? ((16.0 * log($ageYears)) + 31.0)
                    : (31.0 * ($ageYears ** 1.5));
                $humanYears = round(max(0.0, $rawHuman), 1);
                if ($humanYears >= 10.0) {
                    $humanLabel = 'ca. ' . (int)round($humanYears) . ' Menschenjahre';
                } elseif ($humanYears > 0.0) {
                    $humanLabel = 'ca. ' . number_format($humanYears, 1, ',', '.') . ' Menschenjahre';
                } else {
                    $humanLabel = '< 0,1 Menschenjahre';
                }
            }

            return [
                'days' => $days,
                'weeks' => $weeks,
                'months' => $months,
                'label' => $label,
                'human_years' => $humanYears,
                'human_label' => $humanLabel,
            ];
        } catch (Throwable) {
            return [
                'days' => null,
                'weeks' => null,
                'months' => null,
                'label' => 'Ungültiges Geburtsdatum',
                'human_years' => null,
                'human_label' => null,
            ];
        }
    }

    /**
     * Ermittelt den Status der Hundesteuermarke für die Schnellzugriff-Karte.
     * In Leipzig besteht Steuerpflicht erst ab dem 7. Lebensmonat (Vollendung des 6. Monats);
     * die Beantragung wird ab 14 Tage vor Erreichen dieses Datums empfohlen.
     *
     * @param array<string, mixed>|null $profile
     * @return array{mode: string, apply_from_date: string|null, duty_date: string|null}
     */
    public function calculateTaxTagStatus(?array $profile): array
    {
        if ($profile === null) {
            return ['mode' => 'standard', 'apply_from_date' => null, 'duty_date' => null];
        }

        // Sobald Nummer oder Nachweisbild hinterlegt sind, immer reguläre Ansicht zeigen
        $hasTagData = trim((string)($profile['tax_tag_number'] ?? '')) !== ''
            || trim((string)($profile['tax_tag_image_path'] ?? '')) !== '';
        $birthDate = trim((string)($profile['birth_date'] ?? ''));

        if ($hasTagData || $birthDate === '') {
            return ['mode' => 'standard', 'apply_from_date' => null, 'duty_date' => null];
        }

        try {
            $dob = new DateTimeImmutable($birthDate);
            $today = new DateTimeImmutable('today');
            $dutyDate = $dob->modify('+6 months');
            $applyFromDate = $dutyDate->modify('-14 days');

            if ($today >= $dutyDate) {
                return [
                    'mode' => 'standard',
                    'apply_from_date' => $applyFromDate->format('Y-m-d'),
                    'duty_date' => $dutyDate->format('Y-m-d'),
                ];
            }

            return [
                'mode' => $today >= $applyFromDate ? 'apply_soon' : 'not_yet_required',
                'apply_from_date' => $applyFromDate->format('Y-m-d'),
                'duty_date' => $dutyDate->format('Y-m-d'),
            ];
        } catch (Throwable) {
            return ['mode' => 'standard', 'apply_from_date' => null, 'duty_date' => null];
        }
    }

    /**
     * Ermittelt die aktuelle Fütterungsempfehlung.
     * Verwendet bei Spannen (min_grams_per_day bis max_grams_per_day) konsequent den unteren Richtwert.
     *
     * @param array<string, mixed>|null $profile
     * @param array<string, mixed>|null $latestWeight
     * @param array<string, mixed>|null $activeFood
     * @return array<string, mixed>
     */
    public function calculateFeedingPlan(?array $profile, ?array $latestWeight, ?array $activeFood): array
    {
        $mealsPerDay = max(1, min(6, (int)($profile['meals_per_day'] ?? 4)));
        $age = $this->calculateAge($profile['birth_date'] ?? null);
        $currentWeightKg = $latestWeight !== null ? (float)$latestWeight['weight_kg'] : null;
        $expectedAdultWeightKg = isset($profile['expected_adult_weight_kg']) && $profile['expected_adult_weight_kg'] !== null
            ? (float)$profile['expected_adult_weight_kg']
            : null;

        $baseResult = [
            'has_recommendation' => false,
            'match_quality' => 'none', // exact | fallback | none
            'reason' => null,
            'food_name' => $activeFood['name'] ?? null,
            'food_manufacturer' => $activeFood['manufacturer'] ?? null,
            'meals_per_day' => $mealsPerDay,
            'current_weight_kg' => $currentWeightKg,
            'expected_adult_weight_kg' => $expectedAdultWeightKg,
            'age_months' => $age['months'],
            'age_weeks' => $age['weeks'],
            'age_label' => $age['label'],
            'daily_grams' => null,
            'daily_max_grams' => null,
            'grams_per_meal' => null,
            'matched_ration' => null,
        ];

        if ($activeFood === null) {
            $baseResult['reason'] = 'Kein aktives Futter ausgewählt.';

            return $baseResult;
        }

        $rations = $activeFood['rations'] ?? [];
        if (empty($rations)) {
            $baseResult['reason'] = 'Für dieses Futter sind noch keine Rationsstufen hinterlegt.';

            return $baseResult;
        }

        $ageMonths = $age['months'];
        $bestExact = null;
        $bestExactSpecificity = -1.0;

        $bestFallback = null;
        $bestFallbackDistance = PHP_FLOAT_MAX;

        foreach ($rations as $ration) {
            $weightBasis = ($ration['weight_basis'] ?? 'current') === 'adult' ? 'adult' : 'current';
            $targetWeight = ($weightBasis === 'adult' && $expectedAdultWeightKg !== null)
                ? $expectedAdultWeightKg
                : $currentWeightKg;

            $ageDist = $this->rangeDistance(
                $ageMonths,
                $ration['min_age_months'],
                $ration['max_age_months']
            );
            $weightDist = $this->rangeDistance(
                $targetWeight,
                $ration['min_weight_kg'],
                $ration['max_weight_kg']
            );

            // Exakter Treffer: sowohl Alter als auch Gewicht liegen innerhalb der Grenzen (oder Grenze ist offen/null)
            if ($ageDist === 0.0 && $weightDist === 0.0) {
                $specificity = $this->calculateSpecificity($ration);
                if ($bestExact === null || $specificity > $bestExactSpecificity) {
                    $bestExact = $ration;
                    $bestExactSpecificity = $specificity;
                }
            } else {
                // Gewichteter Abstand für Fallback-Suche (falls Gewicht/Alter knapp am Tabellenrand liegt)
                $combinedDist = ($weightDist * 2.0) + $ageDist;
                if ($combinedDist < $bestFallbackDistance) {
                    $bestFallbackDistance = $combinedDist;
                    $bestFallback = $ration;
                }
            }
        }

        $matched = $bestExact ?? $bestFallback;
        if ($matched === null) {
            $baseResult['reason'] = 'Keine passende Tabellenzeile gefunden.';

            return $baseResult;
        }

        // Konservative Berechnung: Immer strikt den unteren Richtwert (min_grams_per_day) verwenden!
        $dailyGrams = (int)$matched['min_grams_per_day'];
        $dailyMaxGrams = $matched['max_grams_per_day'] !== null ? (int)$matched['max_grams_per_day'] : null;
        $gramsPerMeal = (int)round($dailyGrams / $mealsPerDay);

        $baseResult['has_recommendation'] = true;
        $baseResult['match_quality'] = $bestExact !== null ? 'exact' : 'fallback';
        $baseResult['reason'] = $bestExact !== null
            ? 'Exakter Treffer aus der hinterlegten Fütterungstabelle (unterer Richtwert).'
            : 'Nächstgelegene Tabellenstufe verwendet (aktueller Wert liegt am Rand der Tabelle).';
        $baseResult['daily_grams'] = $dailyGrams;
        $baseResult['daily_max_grams'] = $dailyMaxGrams;
        $baseResult['grams_per_meal'] = $gramsPerMeal;
        $baseResult['matched_ration'] = $matched;

        return $baseResult;
    }

    /**
     * Berechnet den Abstand eines Werts zu einem Intervall [min, max].
     * Gibt 0.0 zurück, wenn der Wert im Intervall liegt oder keine Grenze definiert ist.
     */
    private function rangeDistance(?float $value, ?float $min, ?float $max): float
    {
        if ($min === null && $max === null) {
            return 0.0;
        }
        if ($value === null) {
            // Wert fehlt, aber Grenze existiert -> leichter Malus gegenüber offenen Zeilen
            return 1.0;
        }
        if ($min !== null && $value < $min) {
            return $min - $value;
        }
        if ($max !== null && $value > $max) {
            return $value - $max;
        }

        return 0.0;
    }

    /**
     * Bevorzugt spezifischere Zeilen (engeres Intervall / gesetzte Alters- und Gewichtsgrenzen).
     *
     * @param array<string, mixed> $ration
     */
    private function calculateSpecificity(array $ration): float
    {
        $score = 0.0;
        if ($ration['min_age_months'] !== null || $ration['max_age_months'] !== null) {
            $score += 10.0;
            if ($ration['min_age_months'] !== null && $ration['max_age_months'] !== null) {
                $span = max(0.1, (float)$ration['max_age_months'] - (float)$ration['min_age_months']);
                $score += 1.0 / $span;
            }
        }
        if ($ration['min_weight_kg'] !== null || $ration['max_weight_kg'] !== null) {
            $score += 10.0;
            if ($ration['min_weight_kg'] !== null && $ration['max_weight_kg'] !== null) {
                $span = max(0.1, (float)$ration['max_weight_kg'] - (float)$ration['min_weight_kg']);
                $score += 1.0 / $span;
            }
        }

        return $score;
    }
}

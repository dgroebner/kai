<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Exception;
use Kai\Tools\Shared\AI\GeminiClient;
use Kai\Tools\Shared\Log\Logger;

/**
 * Analysiert Fotos von Hundefutter-Fütterungstabellen über GeminiClient
 * und überführt sie in flache, strukturierte Rationsstufen zur Vorschau/Korrektur.
 */
class FoodLabelParserService
{
    private GeminiClient $gemini;
    private Logger $logger;

    public function __construct(?GeminiClient $gemini = null, ?Logger $logger = null)
    {
        $this->gemini = $gemini ?? new GeminiClient();
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Extrahiert Futter-Stammdaten und alle Rationsstufen aus einem Verpackungsfoto.
     *
     * @return array<string, mixed>
     * @throws Exception
     */
    public function parseLabelImage(string $mimeType, string $base64Data): array
    {
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (!in_array($mimeType, $allowedMimes, true)) {
            throw new Exception('Nicht unterstütztes Bildformat.');
        }

        $prompt = <<<'PROMPT'
Analysiere dieses Foto einer Hundefutter-Verpackung / Fütterungstabelle sehr genau.

AUFGABE:
1. Erkenne (falls auf dem Foto sichtbar) den Hersteller (`manufacturer`), den Produktnamen (`food_name`), die Futterart (`food_type`: dry, wet, barf oder mixed), die Lebensphase (`life_stage`: puppy, junior, adult, senior oder all) und die Packungsgröße in Gramm (`package_weight_g`, z. B. 12000 für 12 kg).
2. Prüfe, worauf sich die Gewichtsspalte/-zeile der Fütterungstabelle bezieht:
   - `weight_basis = "adult"`, wenn die Tabelle das **erwartete Endgewicht des erwachsenen Hundes** (z. B. "Endgewicht", "Gewicht ausgewachsen", "Adult weight") in Kombination mit dem Alter des Welpen angibt.
   - `weight_basis = "current"`, wenn die Tabelle das **aktuelle Körpergewicht** des Hundes angibt.
3. Extrahiere ALLE Stufen der Fütterungstabelle als flache Liste `rations`:
   - Wenn es sich um eine **2D-Matrix** handelt (z. B. Zeilen = Alter in Monaten, Spalten = Endgewicht in kg — auch wenn die Tabelle wie bei Bosch in zwei Blöcke untereinander z. B. 25–40 kg und 50–80 kg aufgeteilt ist), löse JEDE einzelne Zelle mit einer Grammangabe sauber in eine eigene, eindeutige Zeile in `rations` auf!
   - **Altersbereich (`min_age_months`, `max_age_months`)**:
     - Rechne Wochen in Monate um (z. B. 8 Wochen = 2.0, 6 Wochen = 1.5, 12 Wochen = 3.0).
     - Wenn die Tabelle Altersstufen nennt, fülle **IMMER** sowohl `min_age_months` als auch `max_age_months`!
     - Bei einzelnen Monatsangaben als Obergrenze der jeweiligen Phase gilt die vorherige Stufe als `min_age_months` (bzw. `0` bei der ersten Stufe):
       - Beispiel: `2 Monate` → `min_age_months: 0, max_age_months: 2`
       - `3 Monate` → `min_age_months: 2, max_age_months: 3`
       - `4 Monate` → `min_age_months: 3, max_age_months: 4`
       - `5–6 Monate` → `min_age_months: 5, max_age_months: 6`
       - `6–9 Monate` → `min_age_months: 6, max_age_months: 9`
       - `9–12 Monate` → `min_age_months: 9, max_age_months: 12`
     - Nur bei offenen Angaben wie "ab 12 Monate" setze `max_age_months: null`. Nur wenn in der Tabelle gar kein Alter steht (reines Adult-Futter), setze beide auf `null`.
   - **Gewichtsbereich (`min_weight_kg`, `max_weight_kg`)**:
     - Übernimm die EXAKTEN Gewichtswerte aus der Tabelle! Erfinde KEINE Zwischenwerte oder Mittelpunkte (wie 22.5 oder 27.5)!
     - Wenn die Tabelle eine Spanne nennt (z. B. "10–15 kg"): `min_weight_kg: 10, max_weight_kg: 15`.
     - Wenn die Tabelle einen **Einzelwert** nennt (z. B. `25 kg`, `30 kg`, `35 kg`): setze **`min_weight_kg: 25, max_weight_kg: 25`** (bzw. `30` und `30`, `35` und `35`).
   - **Tagesmenge (`min_grams_per_day`, `max_grams_per_day`)**:
     - Bei einer Spanne (z. B. "120 - 150 g" oder "120–150g"): `min_grams_per_day = 120`, `max_grams_per_day = 150`.
     - Bei einem **Einzelwert** (z. B. "230 g"): `min_grams_per_day = 230` und **`max_grams_per_day = null`** (NIEMALS denselben Wert in `max_grams_per_day` duplizieren!).
     - Ignoriere Zellen ohne Mengenangabe (z. B. "-", "Adult-Futter").
4. Gib ausschließlich valides JSON gemäß dem Schema zurück.
PROMPT;

        $responseSchema = [
            'type' => 'OBJECT',
            'properties' => [
                'manufacturer' => ['type' => 'STRING', 'nullable' => true],
                'food_name' => ['type' => 'STRING', 'nullable' => true],
                'food_type' => [
                    'type' => 'STRING',
                    'enum' => ['dry', 'wet', 'barf', 'mixed'],
                ],
                'life_stage' => [
                    'type' => 'STRING',
                    'enum' => ['puppy', 'junior', 'adult', 'senior', 'all'],
                ],
                'package_weight_g' => ['type' => 'INTEGER', 'nullable' => true],
                'weight_basis' => [
                    'type' => 'STRING',
                    'enum' => ['current', 'adult'],
                ],
                'notes' => ['type' => 'STRING', 'nullable' => true],
                'rations' => [
                    'type' => 'ARRAY',
                    'items' => [
                        'type' => 'OBJECT',
                        'properties' => [
                            'min_age_months' => ['type' => 'NUMBER', 'nullable' => true],
                            'max_age_months' => ['type' => 'NUMBER', 'nullable' => true],
                            'min_weight_kg' => ['type' => 'NUMBER', 'nullable' => true],
                            'max_weight_kg' => ['type' => 'NUMBER', 'nullable' => true],
                            'min_grams_per_day' => ['type' => 'INTEGER'],
                            'max_grams_per_day' => ['type' => 'INTEGER', 'nullable' => true],
                        ],
                        'required' => [
                            'min_age_months',
                            'max_age_months',
                            'min_weight_kg',
                            'max_weight_kg',
                            'min_grams_per_day',
                        ],
                    ],
                ],
            ],
            'required' => ['food_type', 'life_stage', 'weight_basis', 'rations'],
        ];

        $result = $this->gemini->generate(
            prompt: $prompt,
            mimeType: $mimeType,
            base64Data: $base64Data,
            jsonMode: true,
            responseSchema: $responseSchema,
            systemInstruction: 'Du bist ein präziser Daten-Extraktor für Hundefutter-Verpackungstabellen. Liefere exakte Zahlenwerte ohne Halluzinationen.',
            temperature: 0.1,
            timeout: 90
        );

        if (!is_array($result)) {
            $this->logger->error('FoodLabelParserService: Keine gültige Antwort von Gemini erhalten.', [
                'http_code' => $this->gemini->getLastHttpCode(),
            ]);
            throw new Exception('Die Fütterungstabelle konnte nicht ausgewertet werden. Bitte versuche ein schärferes Foto.');
        }

        return $this->sanitizeParsedResult($result);
    }

    /**
     * Bereinigt und validiert die KI-Antwort (externe Eingabe).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function sanitizeParsedResult(array $raw): array
    {
        $allowedFoodTypes = ['dry', 'wet', 'barf', 'mixed'];
        $allowedStages = ['puppy', 'junior', 'adult', 'senior', 'all'];

        $weightBasis = ($raw['weight_basis'] ?? 'current') === 'adult' ? 'adult' : 'current';
        $rawRations = is_array($raw['rations'] ?? null) ? $raw['rations'] : [];
        $rations = [];

        foreach ($rawRations as $item) {
            if (!is_array($item)) {
                continue;
            }
            $minGrams = filter_var($item['min_grams_per_day'] ?? null, FILTER_VALIDATE_INT);
            if ($minGrams === false || $minGrams <= 0 || $minGrams > 5000) {
                continue;
            }
            $maxGramsRaw = filter_var($item['max_grams_per_day'] ?? null, FILTER_VALIDATE_INT);
            $maxGrams = ($maxGramsRaw !== false && $maxGramsRaw > $minGrams && $maxGramsRaw <= 5000)
                ? (int)$maxGramsRaw
                : null;

            $rations[] = [
                'min_age_months' => $this->sanitizeNumber($item['min_age_months'] ?? null, 0.0, 240.0),
                'max_age_months' => $this->sanitizeNumber($item['max_age_months'] ?? null, 0.0, 240.0),
                'min_weight_kg' => $this->sanitizeNumber($item['min_weight_kg'] ?? null, 0.0, 150.0),
                'max_weight_kg' => $this->sanitizeNumber($item['max_weight_kg'] ?? null, 0.0, 150.0),
                'weight_basis' => $weightBasis,
                'min_grams_per_day' => (int)$minGrams,
                'max_grams_per_day' => $maxGrams,
            ];
        }

        $pkgWeight = filter_var($raw['package_weight_g'] ?? null, FILTER_VALIDATE_INT);

        return [
            'manufacturer' => trim(mb_substr((string)($raw['manufacturer'] ?? ''), 0, 120)),
            'name' => trim(mb_substr((string)($raw['food_name'] ?? ''), 0, 160)),
            'food_type' => in_array($raw['food_type'] ?? '', $allowedFoodTypes, true) ? (string)$raw['food_type'] : 'dry',
            'life_stage' => in_array($raw['life_stage'] ?? '', $allowedStages, true) ? (string)$raw['life_stage'] : 'puppy',
            'package_weight_g' => ($pkgWeight !== false && $pkgWeight > 0 && $pkgWeight <= 100000) ? (int)$pkgWeight : null,
            'weight_basis' => $weightBasis,
            'notes' => trim(mb_substr((string)($raw['notes'] ?? ''), 0, 1000)),
            'rations' => $rations,
        ];
    }

    private function sanitizeNumber(mixed $val, float $min, float $max): ?float
    {
        if ($val === null || $val === '') {
            return null;
        }
        $floatVal = filter_var($val, FILTER_VALIDATE_FLOAT);
        if ($floatVal === false || $floatVal < $min || $floatVal > $max) {
            return null;
        }

        return round((float)$floatVal, 2);
    }
}

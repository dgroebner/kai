<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use DateTimeImmutable;
use Kai\Tools\Shared\Db\Database;
use PDO;
use Throwable;

/**
 * Repository für Hunde-Stammdaten, Gewichtshistorie, Gesundheitsereignisse
 * und Versicherungspolicen (inkl. optionaler Verknüpfung zu bank_contracts).
 */
class DogRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * Liefert das primäre Hundeprofil (oder null, falls noch keines angelegt wurde).
     *
     * @return array<string, mixed>|null
     */
    public function getPrimaryProfile(): ?array
    {
        $stmt = $this->pdo->query('SELECT * FROM dog_profiles ORDER BY id ASC LIMIT 1');
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        return is_array($row) ? $row : null;
    }

    /**
     * Liefert ein Hundeprofil anhand seiner ID.
     *
     * @return array<string, mixed>|null
     */
    public function getProfileById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM dog_profiles WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Legt ein Hundeprofil an oder aktualisiert ein bestehendes Profil.
     *
     * @param array<string, mixed> $data
     */
    public function saveProfile(array $data, ?int $id = null): int
    {
        $params = [
            ':name' => trim((string)($data['name'] ?? '')),
            ':breed' => $this->nullableString($data['breed'] ?? null, 150),
            ':birth_date' => $this->nullableDate($data['birth_date'] ?? null),
            ':gender' => in_array($data['gender'] ?? 'unknown', ['male', 'female', 'unknown'], true)
                ? (string)$data['gender']
                : 'unknown',
            ':neutered' => !empty($data['neutered']) ? 1 : 0,
            ':coat_color' => $this->nullableString($data['coat_color'] ?? null, 120),
            ':microchip_number' => $this->nullableString($data['microchip_number'] ?? null, 64),
            ':eu_pet_passport_number' => $this->nullableString($data['eu_pet_passport_number'] ?? null, 64),
            ':tasso_number' => $this->nullableString($data['tasso_number'] ?? null, 64),
            ':findefix_number' => $this->nullableString($data['findefix_number'] ?? null, 64),
            ':tax_tag_number' => $this->nullableString($data['tax_tag_number'] ?? null, 64),
            ':tax_tag_municipality' => $this->nullableString($data['tax_tag_municipality'] ?? null, 120),
            ':tax_tag_issued_at' => $this->nullableDate($data['tax_tag_issued_at'] ?? null),
            ':vet_name' => $this->nullableString($data['vet_name'] ?? null, 150),
            ':vet_phone' => $this->nullableString($data['vet_phone'] ?? null, 64),
            ':vet_address' => $this->nullableString($data['vet_address'] ?? null, 255),
            ':vet_website' => $this->nullableUrl($data['vet_website'] ?? null, 255),
            ':emergency_vet_name' => $this->nullableString($data['emergency_vet_name'] ?? null, 150),
            ':emergency_vet_phone' => $this->nullableString($data['emergency_vet_phone'] ?? null, 64),
            ':sitter_name' => $this->nullableString($data['sitter_name'] ?? null, 150),
            ':sitter_phone' => $this->nullableString($data['sitter_phone'] ?? null, 64),
            ':health_notes' => $this->nullableString($data['health_notes'] ?? null, 4000),
            ':expected_adult_weight_kg' => $this->nullableFloat($data['expected_adult_weight_kg'] ?? null, 0.5, 120.0),
            ':meals_per_day' => max(1, min(6, (int)($data['meals_per_day'] ?? 4))),
            ':active_food_id' => $this->nullablePositiveInt($data['active_food_id'] ?? null),
        ];

        if ($id !== null && $id > 0) {
            $params[':id'] = $id;
            $sql = 'UPDATE dog_profiles SET
                name = :name,
                breed = :breed,
                birth_date = :birth_date,
                gender = :gender,
                neutered = :neutered,
                coat_color = :coat_color,
                microchip_number = :microchip_number,
                eu_pet_passport_number = :eu_pet_passport_number,
                tasso_number = :tasso_number,
                findefix_number = :findefix_number,
                tax_tag_number = :tax_tag_number,
                tax_tag_municipality = :tax_tag_municipality,
                tax_tag_issued_at = :tax_tag_issued_at,
                vet_name = :vet_name,
                vet_phone = :vet_phone,
                vet_address = :vet_address,
                vet_website = :vet_website,
                emergency_vet_name = :emergency_vet_name,
                emergency_vet_phone = :emergency_vet_phone,
                sitter_name = :sitter_name,
                sitter_phone = :sitter_phone,
                health_notes = :health_notes,
                expected_adult_weight_kg = :expected_adult_weight_kg,
                meals_per_day = :meals_per_day,
                active_food_id = :active_food_id
                WHERE id = :id';
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            return $id;
        }

        $sql = 'INSERT INTO dog_profiles (
            name, breed, birth_date, gender, neutered, coat_color,
            microchip_number, eu_pet_passport_number, tasso_number, findefix_number,
            tax_tag_number, tax_tag_municipality, tax_tag_issued_at,
            vet_name, vet_phone, vet_address, vet_website,
            emergency_vet_name, emergency_vet_phone,
            sitter_name, sitter_phone, health_notes,
            expected_adult_weight_kg, meals_per_day, active_food_id
        ) VALUES (
            :name, :breed, :birth_date, :gender, :neutered, :coat_color,
            :microchip_number, :eu_pet_passport_number, :tasso_number, :findefix_number,
            :tax_tag_number, :tax_tag_municipality, :tax_tag_issued_at,
            :vet_name, :vet_phone, :vet_address, :vet_website,
            :emergency_vet_name, :emergency_vet_phone,
            :sitter_name, :sitter_phone, :health_notes,
            :expected_adult_weight_kg, :meals_per_day, :active_food_id
        )';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Aktualisiert Fütterungsintervall, aktives Futter und optionales Endgewicht.
     */
    public function updateFeedingSettings(
        int $dogId,
        int $mealsPerDay,
        ?int $activeFoodId,
        ?float $expectedAdultWeightKg = null
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE dog_profiles
             SET meals_per_day = :meals_per_day,
                 active_food_id = :active_food_id,
                 expected_adult_weight_kg = :expected_adult_weight_kg
             WHERE id = :id'
        );
        $stmt->execute([
            ':meals_per_day' => max(1, min(6, $mealsPerDay)),
            ':active_food_id' => ($activeFoodId !== null && $activeFoodId > 0) ? $activeFoodId : null,
            ':expected_adult_weight_kg' => $expectedAdultWeightKg !== null ? round($expectedAdultWeightKg, 2) : null,
            ':id' => $dogId,
        ]);
    }

    /**
     * Speichert oder entfernt den Dateinamen des geschützten Steuermarken-Bildes.
     */
    public function updateTaxTagImagePath(int $dogId, ?string $filename): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE dog_profiles SET tax_tag_image_path = :path WHERE id = :id'
        );
        $stmt->execute([
            ':path' => $filename !== null && $filename !== '' ? basename($filename) : null,
            ':id' => $dogId,
        ]);
    }

    // -------------------------------------------------------------------------
    // Gewichtstagebuch
    // -------------------------------------------------------------------------

    /**
     * Liefert die Gewichtshistorie (neueste zuerst) inkl. Differenz zur vorherigen Messung.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getWeights(int $dogId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, dog_id, measured_at, weight_kg, note, created_at
             FROM dog_weights
             WHERE dog_id = :dog_id
             ORDER BY measured_at DESC, id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([':dog_id' => $dogId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $count = count($rows);
        for ($i = 0; $i < $count; $i++) {
            $rows[$i]['weight_kg'] = (float)$rows[$i]['weight_kg'];
            if ($i + 1 < $count) {
                $prevWeight = (float)$rows[$i + 1]['weight_kg'];
                $rows[$i]['diff_kg'] = round($rows[$i]['weight_kg'] - $prevWeight, 2);
            } else {
                $rows[$i]['diff_kg'] = null;
            }
        }

        return $rows;
    }

    /**
     * Liefert den aktuellsten Gewichtseintrag eines Hundes.
     *
     * @return array<string, mixed>|null
     */
    public function getLatestWeight(int $dogId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, dog_id, measured_at, weight_kg, note, created_at
             FROM dog_weights
             WHERE dog_id = :dog_id
             ORDER BY measured_at DESC, id DESC
             LIMIT 1'
        );
        $stmt->execute([':dog_id' => $dogId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }
        $row['weight_kg'] = (float)$row['weight_kg'];

        return $row;
    }

    /**
     * Fügt einen neuen Gewichtseintrag hinzu.
     */
    public function addWeight(int $dogId, string $measuredAt, float $weightKg, ?string $note = null): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO dog_weights (dog_id, measured_at, weight_kg, note)
             VALUES (:dog_id, :measured_at, :weight_kg, :note)'
        );
        $stmt->execute([
            ':dog_id' => $dogId,
            ':measured_at' => $measuredAt,
            ':weight_kg' => round($weightKg, 2),
            ':note' => $this->nullableString($note, 255),
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Löscht einen Gewichtseintrag.
     */
    public function deleteWeight(int $weightId, int $dogId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM dog_weights WHERE id = :id AND dog_id = :dog_id');
        $stmt->execute([':id' => $weightId, ':dog_id' => $dogId]);

        return $stmt->rowCount() > 0;
    }

    // -------------------------------------------------------------------------
    // Gesundheit, Impfungen & Prophylaxe
    // -------------------------------------------------------------------------

    /**
     * Liefert alle Gesundheitsereignisse eines Hundes mit berechnetem Fälligkeitsstatus.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getHealthEvents(int $dogId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT *
             FROM dog_health_events
             WHERE dog_id = :dog_id
             ORDER BY
                CASE WHEN next_due_at IS NULL THEN 1 ELSE 0 END ASC,
                next_due_at ASC,
                administered_at DESC,
                id DESC'
        );
        $stmt->execute([':dog_id' => $dogId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $today = new DateTimeImmutable('today');
        foreach ($rows as &$row) {
            $row['status'] = 'completed';
            $row['days_until_due'] = null;

            if (!empty($row['next_due_at'])) {
                try {
                    $dueDate = new DateTimeImmutable((string)$row['next_due_at']);
                    $diffDays = (int)$today->diff($dueDate)->format('%r%a');
                    $row['days_until_due'] = $diffDays;

                    if ($diffDays < 0) {
                        $row['status'] = 'overdue';
                    } elseif ($diffDays <= 14) {
                        $row['status'] = 'due_soon';
                    } else {
                        $row['status'] = 'active';
                    }
                } catch (Throwable) {
                    $row['status'] = 'completed';
                }
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * Speichert oder aktualisiert ein Gesundheitsereignis.
     * Berechnet next_due_at automatisch aus administered_at + interval_days,
     * sofern kein explizites Fälligkeitsdatum angegeben wurde.
     *
     * @param array<string, mixed> $data
     */
    public function saveHealthEvent(int $dogId, array $data, ?int $eventId = null): int
    {
        $allowedTypes = ['vaccination', 'tick_flea', 'deworming', 'medication', 'vet_visit', 'other'];
        $eventType = in_array($data['event_type'] ?? '', $allowedTypes, true)
            ? (string)$data['event_type']
            : 'vaccination';

        $administeredAt = $this->nullableDate($data['administered_at'] ?? null) ?? date('Y-m-d');
        $intervalDays = $this->nullablePositiveInt($data['interval_days'] ?? null);
        $nextDueAt = $this->nullableDate($data['next_due_at'] ?? null);

        if ($nextDueAt === null && $intervalDays !== null && $intervalDays > 0) {
            try {
                $nextDueAt = (new DateTimeImmutable($administeredAt))
                    ->modify('+' . $intervalDays . ' days')
                    ->format('Y-m-d');
            } catch (Throwable) {
                $nextDueAt = null;
            }
        }

        $params = [
            ':dog_id' => $dogId,
            ':event_type' => $eventType,
            ':title' => trim((string)($data['title'] ?? '')),
            ':product_name' => $this->nullableString($data['product_name'] ?? null, 160),
            ':batch_number' => $this->nullableString($data['batch_number'] ?? null, 80),
            ':application_method' => $this->nullableString($data['application_method'] ?? null, 80),
            ':administered_at' => $administeredAt,
            ':interval_days' => $intervalDays,
            ':next_due_at' => $nextDueAt,
            ':notes' => $this->nullableString($data['notes'] ?? null, 2000),
        ];

        if ($eventId !== null && $eventId > 0) {
            $params[':id'] = $eventId;
            $stmt = $this->pdo->prepare(
                'UPDATE dog_health_events SET
                    event_type = :event_type,
                    title = :title,
                    product_name = :product_name,
                    batch_number = :batch_number,
                    application_method = :application_method,
                    administered_at = :administered_at,
                    interval_days = :interval_days,
                    next_due_at = :next_due_at,
                    notes = :notes
                 WHERE id = :id AND dog_id = :dog_id'
            );
            $stmt->execute($params);

            return $eventId;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO dog_health_events (
                dog_id, event_type, title, product_name, batch_number,
                application_method, administered_at, interval_days, next_due_at, notes
            ) VALUES (
                :dog_id, :event_type, :title, :product_name, :batch_number,
                :application_method, :administered_at, :interval_days, :next_due_at, :notes
            )'
        );
        $stmt->execute($params);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Löscht ein Gesundheitsereignis.
     */
    public function deleteHealthEvent(int $eventId, int $dogId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM dog_health_events WHERE id = :id AND dog_id = :dog_id');
        $stmt->execute([':id' => $eventId, ':dog_id' => $dogId]);

        return $stmt->rowCount() > 0;
    }

    // -------------------------------------------------------------------------
    // Versicherungen & optionale Bank-Vertragsverknüpfung
    // -------------------------------------------------------------------------

    /**
     * Liefert alle Versicherungspolicen eines Hundes inkl. optionaler Vertragsinfos aus bank_contracts.
     * Verknüpfte Bank-Verträge liefern automatisch Anbieter, Laufzeit, Monatsbeitrag und Status,
     * sodass Daten nicht doppelt gepflegt werden müssen.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getInsurances(int $dogId): array
    {
        $sql = 'SELECT di.*,
                       bc.name AS contract_name,
                       bc.auftraggeber AS contract_provider,
                       bc.betrag AS contract_amount,
                       bc.frequenz AS contract_frequency,
                       bc.status AS contract_status,
                       bc.start_datum AS contract_start_date,
                       bc.end_datum AS contract_end_date
                FROM dog_insurances di
                LEFT JOIN bank_contracts bc ON bc.id = di.bank_contract_id
                WHERE di.dog_id = :dog_id
                ORDER BY di.insurance_type ASC, di.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':dog_id' => $dogId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $today = date('Y-m-d');
        foreach ($rows as &$row) {
            $hasContract = !empty($row['bank_contract_id']) && !empty($row['contract_name']);

            $provider = trim((string)($row['provider'] ?? ''));
            if ($provider === '' && $hasContract) {
                $provider = trim((string)($row['contract_provider'] ?: $row['contract_name']));
            }

            $startDate = !empty($row['contract_start_date'])
                ? (string)$row['contract_start_date']
                : (!empty($row['start_date']) ? (string)$row['start_date'] : null);

            $endDate = !empty($row['contract_end_date'])
                ? (string)$row['contract_end_date']
                : (!empty($row['end_date']) ? (string)$row['end_date'] : null);

            $monthlyPremium = $row['monthly_premium'] !== null ? (float)$row['monthly_premium'] : null;
            $premiumFromContract = false;
            if ($hasContract && $row['contract_amount'] !== null) {
                $monthlyPremium = $this->normalizeMonthlyAmount(
                    (float)$row['contract_amount'],
                    (string)($row['contract_frequency'] ?? 'monatlich')
                );
                $premiumFromContract = true;
            }

            $effectiveStatus = (string)($row['status'] ?? 'active');
            if ($hasContract) {
                $contractStatus = (string)($row['contract_status'] ?? '');
                if ($contractStatus === 'gekuendigt') {
                    $effectiveStatus = 'cancelled';
                } elseif ($contractStatus === 'beendet') {
                    $effectiveStatus = 'ended';
                }
            }
            if ($effectiveStatus === 'active' && $endDate !== null && $endDate < $today) {
                $effectiveStatus = 'ended';
            }

            $row['has_contract'] = $hasContract;
            $row['effective_provider'] = $provider !== '' ? $provider : 'Unbekannter Versicherer';
            $row['effective_start_date'] = $startDate;
            $row['effective_end_date'] = $endDate;
            $row['effective_monthly_premium'] = $monthlyPremium;
            $row['premium_from_contract'] = $premiumFromContract;
            $row['effective_status'] = $effectiveStatus;
            $row['is_active_policy'] = $effectiveStatus === 'active';
        }
        unset($row);

        // Aktive Policen zuerst, innerhalb dessen nach Startdatum absteigend
        usort($rows, static function (array $a, array $b): int {
            if ($a['is_active_policy'] !== $b['is_active_policy']) {
                return $a['is_active_policy'] ? -1 : 1;
            }
            return strcmp((string)($b['effective_start_date'] ?? ''), (string)($a['effective_start_date'] ?? ''));
        });

        return $rows;
    }

    /**
     * Liefert Ausgaben-Verträge aus bank_contracts für die optionale Verknüpfung (inkl. Historie).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAvailableBankContracts(): array
    {
        try {
            $stmt = $this->pdo->query(
                "SELECT id, name, auftraggeber, betrag, frequenz, status, start_datum, end_datum
                 FROM bank_contracts
                 WHERE direction = 'expense'
                 ORDER BY FIELD(status, 'aktiv', 'pausiert', 'gekuendigt', 'beendet'), name ASC"
            );

            return $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Speichert oder aktualisiert eine Versicherungspolice.
     *
     * @param array<string, mixed> $data
     */
    public function saveInsurance(int $dogId, array $data, ?int $insuranceId = null): int
    {
        $allowedTypes = ['liability', 'health', 'surgery', 'other'];
        $insuranceType = in_array($data['insurance_type'] ?? '', $allowedTypes, true)
            ? (string)$data['insurance_type']
            : 'liability';

        $allowedStatuses = ['active', 'cancelled', 'ended'];
        $status = in_array($data['status'] ?? '', $allowedStatuses, true)
            ? (string)$data['status']
            : 'active';

        $params = [
            ':dog_id' => $dogId,
            ':insurance_type' => $insuranceType,
            ':status' => $status,
            ':provider' => $this->nullableString($data['provider'] ?? null, 150),
            ':tariff_name' => $this->nullableString($data['tariff_name'] ?? null, 150),
            ':policy_number' => $this->nullableString($data['policy_number'] ?? null, 100),
            ':start_date' => $this->nullableDate($data['start_date'] ?? null),
            ':end_date' => $this->nullableDate($data['end_date'] ?? null),
            ':monthly_premium' => $this->nullableFloat($data['monthly_premium'] ?? null, 0.0, 5000.0),
            ':deductible' => $this->nullableString($data['deductible'] ?? null, 80),
            ':coverage_amount' => $this->nullableString($data['coverage_amount'] ?? null, 100),
            ':emergency_hotline' => $this->nullableString($data['emergency_hotline'] ?? null, 64),
            ':bank_contract_id' => $this->nullablePositiveInt($data['bank_contract_id'] ?? null),
            ':notes' => $this->nullableString($data['notes'] ?? null, 2000),
        ];

        if ($insuranceId !== null && $insuranceId > 0) {
            $params[':id'] = $insuranceId;
            $stmt = $this->pdo->prepare(
                'UPDATE dog_insurances SET
                    insurance_type = :insurance_type,
                    status = :status,
                    provider = :provider,
                    tariff_name = :tariff_name,
                    policy_number = :policy_number,
                    start_date = :start_date,
                    end_date = :end_date,
                    monthly_premium = :monthly_premium,
                    deductible = :deductible,
                    coverage_amount = :coverage_amount,
                    emergency_hotline = :emergency_hotline,
                    bank_contract_id = :bank_contract_id,
                    notes = :notes
                 WHERE id = :id AND dog_id = :dog_id'
            );
            $stmt->execute($params);

            return $insuranceId;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO dog_insurances (
                dog_id, insurance_type, status, provider, tariff_name, policy_number,
                start_date, end_date, monthly_premium, deductible, coverage_amount,
                emergency_hotline, bank_contract_id, notes
            ) VALUES (
                :dog_id, :insurance_type, :status, :provider, :tariff_name, :policy_number,
                :start_date, :end_date, :monthly_premium, :deductible, :coverage_amount,
                :emergency_hotline, :bank_contract_id, :notes
            )'
        );
        $stmt->execute($params);

        return (int)$this->pdo->lastInsertId();
    }

    private function normalizeMonthlyAmount(float $amount, string $frequency): ?float
    {
        return match ($frequency) {
            'monatlich' => round($amount, 2),
            'vierteljaehrlich' => round($amount / 3, 2),
            'halbjaehrlich' => round($amount / 6, 2),
            'jaehrlich' => round($amount / 12, 2),
            default => null,
        };
    }

    /**
     * Löscht eine Versicherungspolice.
     */
    public function deleteInsurance(int $insuranceId, int $dogId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM dog_insurances WHERE id = :id AND dog_id = :dog_id');
        $stmt->execute([':id' => $insuranceId, ':dog_id' => $dogId]);

        return $stmt->rowCount() > 0;
    }

    // -------------------------------------------------------------------------
    // Hilfsmethoden zur Validierung
    // -------------------------------------------------------------------------

    private function nullableString(mixed $value, int $maxLength): ?string
    {
        $str = trim((string)($value ?? ''));
        if ($str === '') {
            return null;
        }

        return mb_substr($str, 0, $maxLength);
    }

    private function nullableUrl(mixed $value, int $maxLength): ?string
    {
        $str = trim((string)($value ?? ''));
        if ($str === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $str)) {
            $str = 'https://' . $str;
        }
        if (filter_var($str, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $scheme = strtolower((string)parse_url($str, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return mb_substr($str, 0, $maxLength);
    }

    private function nullableDate(mixed $value): ?string
    {
        $str = trim((string)($value ?? ''));
        if ($str === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $str) !== 1) {
            return null;
        }

        return $str;
    }

    private function nullablePositiveInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $intVal = filter_var($value, FILTER_VALIDATE_INT);

        return ($intVal !== false && $intVal > 0) ? (int)$intVal : null;
    }

    private function nullableFloat(mixed $value, float $min, float $max): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $normalized = str_replace(',', '.', trim((string)$value));
        $floatVal = filter_var($normalized, FILTER_VALIDATE_FLOAT);
        if ($floatVal === false || $floatVal < $min || $floatVal > $max) {
            return null;
        }

        return round((float)$floatVal, 2);
    }
}

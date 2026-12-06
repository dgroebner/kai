<?php

namespace Kai\Tools\PVCharge;

use Kai\Tools\Shared\Db\Database;
use PDO;

/**
 * Datenbankzugriff für gecachte EPEX-Spot-Börsenstrompreise (`pv_spot_prices`).
 */
class SpotPriceRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * Speichert oder aktualisiert eine Liste von Spot-Preis-Slots.
     *
     * @param array<int, array{slot_start: string, slot_end: string, price_eur_mwh: float, resolution_min: int, source: string}> $slots
     */
    public function upsertSlots(array $slots): int
    {
        if (empty($slots)) {
            return 0;
        }

        $sql = "
            INSERT INTO pv_spot_prices (slot_start, slot_end, price_eur_mwh, resolution_min, source)
            VALUES (:slot_start, :slot_end, :price_eur_mwh, :resolution_min, :source)
            ON DUPLICATE KEY UPDATE
                slot_end = VALUES(slot_end),
                price_eur_mwh = VALUES(price_eur_mwh),
                resolution_min = VALUES(resolution_min),
                source = VALUES(source)
        ";

        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare($sql);
            $count = 0;
            foreach ($slots as $slot) {
                $stmt->execute([
                    ':slot_start' => $slot['slot_start'],
                    ':slot_end' => $slot['slot_end'],
                    ':price_eur_mwh' => round((float)$slot['price_eur_mwh'], 4),
                    ':resolution_min' => (int)$slot['resolution_min'],
                    ':source' => substr((string)$slot['source'], 0, 32),
                ]);
                $count++;
            }
            $this->pdo->commit();
            return $count;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Lädt alle gecachten Preis-Slots im angegebenen Zeitraum (inklusive Start, exklusive Ende).
     *
     * @return array<int, array{slot_start: string, slot_end: string, price_eur_mwh: float, resolution_min: int, source: string}>
     */
    public function getPricesForRange(string $startDateTime, string $endDateTime): array
    {
        $stmt = $this->pdo->prepare("
            SELECT slot_start, slot_end, price_eur_mwh, resolution_min, source
            FROM pv_spot_prices
            WHERE slot_start >= :start AND slot_start < :end
            ORDER BY slot_start ASC
        ");
        $stmt->execute([
            ':start' => $startDateTime,
            ':end' => $endDateTime,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Zählt die gecachten Slots im angegebenen Zeitraum.
     */
    public function countSlotsInRange(string $startDateTime, string $endDateTime): int
    {
        $stmt = $this->pdo->prepare("
            SELECT COUNT(*)
            FROM pv_spot_prices
            WHERE slot_start >= :start AND slot_start < :end
        ");
        $stmt->execute([
            ':start' => $startDateTime,
            ':end' => $endDateTime,
        ]);

        return (int)$stmt->fetchColumn();
    }

    /**
     * Liefert die Anzahl der gecachten Tage und Min/Max-Datum für Statusanzeigen.
     *
     * @return array{total_slots: int, min_slot: ?string, max_slot: ?string}
     */
    public function getCacheStats(): array
    {
        $stmt = $this->pdo->query("
            SELECT
                COUNT(*) AS total_slots,
                MIN(slot_start) AS min_slot,
                MAX(slot_start) AS max_slot
            FROM pv_spot_prices
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'total_slots' => (int)($row['total_slots'] ?? 0),
            'min_slot' => $row['min_slot'] ?? null,
            'max_slot' => $row['max_slot'] ?? null,
        ];
    }

    /**
     * Ermittelt das älteste Datum in `pv_telemetry`, für das historische Preise sinnvoll sind.
     */
    public function getOldestTelemetryDate(): ?string
    {
        $stmt = $this->pdo->query("SELECT MIN(DATE(last_update)) FROM pv_telemetry WHERE last_update IS NOT NULL");
        $val = $stmt->fetchColumn();
        return is_string($val) && $val !== '' ? $val : null;
    }

    /**
     * Gibt alle Kalendertage im Zeitraum [startDate, endDate] zurück, für die noch keine
     * vollständigen Preis-Slots (mind. 20 Slots/Tag) vorliegen.
     *
     * @return string[] Liste fehlender Tage (YYYY-MM-DD)
     */
    public function getIncompleteDates(string $startDate, string $endDate): array
    {
        $stmt = $this->pdo->prepare("
            SELECT DATE(slot_start) AS d, COUNT(*) AS cnt
            FROM pv_spot_prices
            WHERE slot_start >= :start AND slot_start < :end
            GROUP BY DATE(slot_start)
        ");
        $stmt->execute([
            ':start' => $startDate . ' 00:00:00',
            ':end' => date('Y-m-d', strtotime($endDate . ' +1 day')) . ' 00:00:00',
        ]);

        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $counts[$row['d']] = (int)$row['cnt'];
        }

        $missing = [];
        $cur = new \DateTimeImmutable($startDate);
        $end = new \DateTimeImmutable($endDate);
        while ($cur <= $end) {
            $d = $cur->format('Y-m-d');
            if (($counts[$d] ?? 0) < 20) {
                $missing[] = $d;
            }
            $cur = $cur->modify('+1 day');
        }

        return $missing;
    }
}

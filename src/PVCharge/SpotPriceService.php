<?php

namespace Kai\Tools\PVCharge;

use DateTimeImmutable;
use DateTimeZone;
use Kai\Tools\Shared\Log\Logger;

/**
 * Ruft EPEX-Spot Day-Ahead Strompreise (DE-LU) von Energy-Charts (primär)
 * bzw. aWATTar (Fallback) ab und speichert sie in `pv_spot_prices`.
 */
class SpotPriceService
{
    private const string ENERGY_CHARTS_URL = 'https://api.energy-charts.info/price';
    private const string AWATTAR_URL = 'https://api.awattar.de/v1/marketdata';
    private const string TIMEZONE = 'Europe/Berlin';

    private SpotPriceRepository $repository;
    private Logger $logger;

    public function __construct(
        ?SpotPriceRepository $repository = null,
        ?Logger $logger = null
    ) {
        $this->repository = $repository ?? new SpotPriceRepository();
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Synchronisiert die Preise für gestern, heute und morgen (Day-Ahead).
     *
     * @return array{synced_slots: int, source: string}
     */
    public function syncUpcomingAndToday(): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $yesterday = (new DateTimeImmutable('yesterday', $tz))->format('Y-m-d');
        $tomorrow = (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');

        return $this->syncDateRange($yesterday, $tomorrow);
    }

    /**
     * Füllt fehlende historische Börsenstrompreise bis zum ältesten Telemetrie-Datum
     * (maximal `$maxDays` Tage zurück) in 30-Tage-Blöcken auf.
     *
     * @return array{synced_slots: int, missing_days_before: int, chunks_fetched: int}
     */
    public function backfillHistory(int $maxDays = 365): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $today = (new DateTimeImmutable('today', $tz))->format('Y-m-d');
        $tomorrow = (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');
        $earliestAllowed = (new DateTimeImmutable("-{$maxDays} days", $tz))->format('Y-m-d');

        $oldestTelemetry = $this->repository->getOldestTelemetryDate();
        $startDate = $oldestTelemetry !== null && $oldestTelemetry > $earliestAllowed
            ? $oldestTelemetry
            : $earliestAllowed;

        $missingDays = $this->repository->getIncompleteDates($startDate, $tomorrow);
        if (empty($missingDays)) {
            return [
                'synced_slots' => 0,
                'missing_days_before' => 0,
                'chunks_fetched' => 0,
            ];
        }

        // Zusammenhängende Blöcke von maximal 30 Tagen bilden
        $chunks = $this->groupDatesIntoChunks($missingDays, 30);
        $totalSlots = 0;
        $chunksFetched = 0;

        foreach ($chunks as [$chunkStart, $chunkEnd]) {
            // Für morgen nur bis morgen anfragen; zukünftige Tage darüber hinaus vermeiden
            $effectiveEnd = $chunkEnd > $tomorrow ? $tomorrow : $chunkEnd;
            if ($chunkStart > $effectiveEnd) {
                continue;
            }
            $res = $this->syncDateRange($chunkStart, $effectiveEnd);
            $totalSlots += $res['synced_slots'];
            $chunksFetched++;

            if ($chunkStart >= $today && $res['synced_slots'] === 0) {
                // Day-Ahead für morgen noch nicht veröffentlicht (< 13:00 Uhr) — kein Fehler
                continue;
            }
        }

        return [
            'synced_slots' => $totalSlots,
            'missing_days_before' => count($missingDays),
            'chunks_fetched' => $chunksFetched,
        ];
    }

    /**
     * Synchronisiert einen konkreten Datumsbereich [startDate, endDate] (inklusive).
     *
     * @return array{synced_slots: int, source: string}
     */
    public function syncDateRange(string $startDate, string $endDate): array
    {
        $slots = $this->fetchFromEnergyCharts($startDate, $endDate);
        $source = 'energy-charts';

        if (empty($slots)) {
            $slots = $this->fetchFromAwattar($startDate, $endDate);
            $source = 'awattar';
        }

        if (empty($slots)) {
            return ['synced_slots' => 0, 'source' => 'none'];
        }

        $saved = $this->repository->upsertSlots($slots);
        return ['synced_slots' => $saved, 'source' => $source];
    }

    /**
     * Stellt sicher, dass für den angegebenen Zeitraum Preisdaten vorliegen (lädt fehlende Tage bei Bedarf nach).
     */
    public function ensurePricesForRange(string $startDate, string $endDate): void
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $tomorrow = (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');
        $cappedEnd = $endDate > $tomorrow ? $tomorrow : $endDate;
        if ($startDate > $cappedEnd) {
            return;
        }

        $missing = $this->repository->getIncompleteDates($startDate, $cappedEnd);
        if (empty($missing)) {
            return;
        }

        foreach ($this->groupDatesIntoChunks($missing, 31) as [$chunkStart, $chunkEnd]) {
            $this->syncDateRange($chunkStart, $chunkEnd);
        }
    }

    /**
     * @return array<int, array{slot_start: string, slot_end: string, price_eur_mwh: float, resolution_min: int, source: string}>
     */
    private function fetchFromEnergyCharts(string $startDate, string $endDate): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $startTs = (new DateTimeImmutable($startDate . ' 00:00:00', $tz))->getTimestamp();
        $endTs = (new DateTimeImmutable($endDate . ' 23:59:59', $tz))->getTimestamp();

        $url = self::ENERGY_CHARTS_URL . '?' . http_build_query([
            'bzn' => 'DE-LU',
            'start' => $startTs,
            'end' => $endTs,
        ]);

        $data = $this->httpGetJson($url);
        if (!is_array($data) || empty($data['unix_seconds']) || empty($data['price']) || !is_array($data['unix_seconds']) || !is_array($data['price'])) {
            return [];
        }

        $timestamps = $data['unix_seconds'];
        $prices = $data['price'];
        $count = min(count($timestamps), count($prices));
        if ($count === 0) {
            return [];
        }

        $defaultStepSec = 3600;
        if ($count >= 2) {
            $diff = (int)$timestamps[1] - (int)$timestamps[0];
            if ($diff === 900 || $diff === 3600) {
                $defaultStepSec = $diff;
            }
        }

        $slots = [];
        for ($i = 0; $i < $count; $i++) {
            $price = $prices[$i];
            if ($price === null || !is_numeric($price)) {
                continue;
            }
            $ts = (int)$timestamps[$i];
            $stepSec = $defaultStepSec;
            if ($i + 1 < $count) {
                $nextDiff = (int)$timestamps[$i + 1] - $ts;
                if ($nextDiff === 900 || $nextDiff === 3600) {
                    $stepSec = $nextDiff;
                }
            }

            $startDt = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
            $endDt = (new DateTimeImmutable('@' . ($ts + $stepSec)))->setTimezone($tz);

            $slots[] = [
                'slot_start' => $startDt->format('Y-m-d H:i:s'),
                'slot_end' => $endDt->format('Y-m-d H:i:s'),
                'price_eur_mwh' => (float)$price,
                'resolution_min' => (int)($stepSec / 60),
                'source' => 'energy-charts',
            ];
        }

        return $slots;
    }

    /**
     * @return array<int, array{slot_start: string, slot_end: string, price_eur_mwh: float, resolution_min: int, source: string}>
     */
    private function fetchFromAwattar(string $startDate, string $endDate): array
    {
        $tz = new DateTimeZone(self::TIMEZONE);
        $startMs = (new DateTimeImmutable($startDate . ' 00:00:00', $tz))->getTimestamp() * 1000;
        $endMs = ((new DateTimeImmutable($endDate . ' 23:59:59', $tz))->getTimestamp() + 1) * 1000;

        $url = self::AWATTAR_URL . '?' . http_build_query([
            'start' => $startMs,
            'end' => $endMs,
        ]);

        $data = $this->httpGetJson($url);
        if (!is_array($data) || empty($data['data']) || !is_array($data['data'])) {
            return [];
        }

        $slots = [];
        foreach ($data['data'] as $entry) {
            if (!isset($entry['start_timestamp'], $entry['end_timestamp'], $entry['marketprice'])) {
                continue;
            }
            $startSec = (int)floor(((int)$entry['start_timestamp']) / 1000);
            $endSec = (int)floor(((int)$entry['end_timestamp']) / 1000);
            $resMin = max(15, (int)round(($endSec - $startSec) / 60));

            $startDt = (new DateTimeImmutable('@' . $startSec))->setTimezone($tz);
            $endDt = (new DateTimeImmutable('@' . $endSec))->setTimezone($tz);

            $slots[] = [
                'slot_start' => $startDt->format('Y-m-d H:i:s'),
                'slot_end' => $endDt->format('Y-m-d H:i:s'),
                'price_eur_mwh' => (float)$entry['marketprice'],
                'resolution_min' => $resMin,
                'source' => 'awattar',
            ];
        }

        return $slots;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function httpGetJson(string $url): ?array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }

        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Accept: application/json',
            'User-Agent: KaiPVChargeManagement/1.0',
        ]);

        if (($_ENV['GEMINI_DISABLE_SSL'] ?? 'false') === 'true') {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        }

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $this->logger->warn('SpotPriceService: cURL-Fehler beim Abruf der Börsenpreise.', [
                'url' => $url,
                'error' => curl_error($ch),
            ]);
            curl_close($ch);
            return null;
        }
        curl_close($ch);

        if ($httpCode !== 200 || !is_string($response) || $response === '') {
            $this->logger->warn('SpotPriceService: API-Antwort nicht erfolgreich.', [
                'url' => $url,
                'http_code' => $httpCode,
            ]);
            return null;
        }

        $decoded = json_decode($response, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Gruppiert sortierte YYYY-MM-DD-Daten in zusammenhängende [start, end]-Blöcke von max. `$maxChunkDays`.
     *
     * @param string[] $dates
     * @return array<int, array{0: string, 1: string}>
     */
    private function groupDatesIntoChunks(array $dates, int $maxChunkDays): array
    {
        if (empty($dates)) {
            return [];
        }

        sort($dates);
        $chunks = [];
        $chunkStart = $dates[0];
        $chunkEnd = $dates[0];

        foreach ($dates as $d) {
            $daysDiff = (int)(new DateTimeImmutable($chunkStart))->diff(new DateTimeImmutable($d))->days;
            $gapFromPrev = (int)(new DateTimeImmutable($chunkEnd))->diff(new DateTimeImmutable($d))->days;

            if ($gapFromPrev <= 2 && $daysDiff < $maxChunkDays) {
                $chunkEnd = $d;
            } else {
                $chunks[] = [$chunkStart, $chunkEnd];
                $chunkStart = $d;
                $chunkEnd = $d;
            }
        }
        $chunks[] = [$chunkStart, $chunkEnd];

        return $chunks;
    }
}

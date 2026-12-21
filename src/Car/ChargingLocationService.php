<?php

namespace Kai\Tools\Car;

use Kai\Tools\Shared\Log\Logger;
use Throwable;

/**
 * Ermittelt Ladestationen, Betreiber und Karten-Links (OSM, Google Maps)
 * anhand von GPS-Koordinaten über OpenChargeMap (primär, falls API-Key gesetzt),
 * OpenStreetMap (Overpass API / OSM 0.6 map.json Fallback) und Reverse Geocoding.
 */
class ChargingLocationService
{
    private const OVERPASS_ENDPOINTS = [
        'https://overpass-api.de/api/interpreter',
        'https://maps.mail.ru/osm/tools/overpass/api/interpreter',
    ];

    private Logger $logger;
    private ?string $orsApiKey;
    private ?string $ocmApiKey;

    public function __construct(?Logger $logger = null, ?string $orsApiKey = null, ?string $ocmApiKey = null)
    {
        $this->logger = $logger ?? new Logger(14);
        $this->orsApiKey = $orsApiKey ?? ($_ENV['ORS_API_KEY'] ?? null);
        $this->ocmApiKey = $ocmApiKey ?? ($_ENV['OPENCHARGEMAP_API_KEY'] ?? null);
    }

    /**
     * Ermittelt Name und Betreiber einer Ladestation an den gegebenen Koordinaten.
     *
     * @return array{station_name: string|null, station_operator: string|null, raw_operator: string|null, osm_url: string, gmaps_url: string}|null
     */
    public function resolveStation(float $lat, float $lon, ?string $chargeMode = null): ?array
    {
        // 1. OpenChargeMap (primär, sofern OPENCHARGEMAP_API_KEY konfiguriert ist)
        // Falls eine Quelle nur ohne echten Betreiber trifft, merken wir sie als Fallback
        // und prüfen die weiteren Quellen, um möglichst einen konkreten Betreiber zu finden.
        $fallbackStation = null;
        $station = $this->queryOpenChargeMap($lat, $lon, $chargeMode);
        if ($station !== null && empty($station['operator'])) {
            $fallbackStation = $station;
            $station = null;
        }

        // 2. Fallback: Bundesnetzagentur-Ladesäulenregister via InfraNode (offizielle DE-Daten, ohne API-Key)
        if ($station === null) {
            $station = $this->queryBnetzaViaInfraNode($lat, $lon, $chargeMode);
            if ($station !== null && empty($station['operator'])) {
                $fallbackStation ??= $station;
                $station = null;
            }
        }

        // 3. Fallback: Overpass API, danach direkter Fallback auf OSM 0.6 API (map.json)
        if ($station === null) {
            $station = $this->queryOverpass($lat, $lon, $chargeMode);
            if ($station !== null && empty($station['operator'])) {
                $fallbackStation ??= $station;
                $station = null;
            }
        }
        if ($station === null) {
            $station = $this->queryOsmMapApi($lat, $lon, $chargeMode);
        }

        if ($station === null) {
            $station = $fallbackStation;
        }

        if ($station !== null) {
            $stationName = $station['name'] ?? null;
            $rawOperator = $station['operator'] ?? null;
            $normalizedOperator = $this->normalizeOperator($rawOperator);

            // Falls kein konkreter Stationsname vorhanden ist, Betreiber oder "Ladestation" nutzen
            if (empty($stationName)) {
                $stationName = $normalizedOperator ? "Ladestation ({$normalizedOperator})" : 'Öffentliche Ladestation';
            }

            return [
                'station_name' => $stationName,
                'station_operator' => $normalizedOperator ?: $rawOperator,
                'raw_operator' => $rawOperator,
                'osm_url' => $this->getOsmUrl($lat, $lon),
                'gmaps_url' => $this->getGoogleMapsUrl($lat, $lon, $stationName),
            ];
        }

        // 2. Fallback: Reverse Geocoding via ORS / Nominatim für Adresse / Ort
        $address = $this->reverseGeocode($lat, $lon);
        if ($address !== null) {
            return [
                'station_name' => $address,
                'station_operator' => null,
                'raw_operator' => null,
                'osm_url' => $this->getOsmUrl($lat, $lon),
                'gmaps_url' => $this->getGoogleMapsUrl($lat, $lon, $address),
            ];
        }

        return [
            'station_name' => null,
            'station_operator' => null,
            'raw_operator' => null,
            'osm_url' => $this->getOsmUrl($lat, $lon),
            'gmaps_url' => $this->getGoogleMapsUrl($lat, $lon),
        ];
    }

    /**
     * Löst GPS-Koordinaten in eine lesbare Adresse auf (unterwegs).
     * Nutzt Caching, um wiederholte Requests bei unverändertem Standort zu vermeiden.
     */
    public function reverseGeocode(float $lat, float $lon): ?string
    {
        $cacheKey = sprintf('rev_geo_%.4f_%.4f', $lat, $lon);
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION[$cacheKey])) {
            return $_SESSION[$cacheKey];
        }

        $cacheFile = sys_get_temp_dir() . '/' . $cacheKey . '.txt';
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 86400) {
            $cached = @file_get_contents($cacheFile);
            if (!empty($cached)) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION[$cacheKey] = $cached;
                }
                return $cached;
            }
        }

        // 1. Zuerst ORS versuchen (falls konfiguriert)
        $address = $this->reverseGeocodeOrs($lat, $lon);

        // 2. Fallback auf OpenStreetMap Nominatim
        if (empty($address)) {
            $address = $this->reverseGeocodeNominatim($lat, $lon);
        }

        if (!empty($address)) {
            @file_put_contents($cacheFile, $address);
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION[$cacheKey] = $address;
            }
            return $address;
        }

        return null;
    }

    /**
     * Fallback: Reverse Geocoding über OpenStreetMap Nominatim.
     */
    private function reverseGeocodeNominatim(float $lat, float $lon): ?string
    {
        $url = 'https://nominatim.openstreetmap.org/reverse?' . http_build_query([
            'format' => 'jsonv2',
            'lat' => $lat,
            'lon' => $lon,
            'zoom' => 18,
            'addressdetails' => 1,
        ]);

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: Kai-CarDashboard/1.0 (https://kai.agent-smith.de; contact: kai@agent-smith.de)',
                    'Accept: application/json',
                ],
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && is_string($response)) {
                $data = json_decode($response, true);
                if (!empty($data['display_name'])) {
                    $addr = $data['address'] ?? [];
                    $road = $addr['road'] ?? $addr['pedestrian'] ?? $addr['street'] ?? '';
                    $houseNumber = $addr['house_number'] ?? '';
                    $city = $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? $addr['suburb'] ?? '';
                    
                    $streetPart = trim($road . ' ' . $houseNumber);
                    if ($streetPart !== '' && $city !== '') {
                        return $streetPart . ', ' . $city;
                    }
                    return (string)$data['display_name'];
                }
            }
        } catch (Throwable $e) {
            $this->logger->warn("ChargingLocationService: Nominatim reverse Fehler ({$e->getMessage()})");
        }

        return null;
    }

    /**
     * Fragt die OpenChargeMap API (v3) nach Ladestationen im Umkreis von 300 m ab.
     */
    private function queryOpenChargeMap(float $lat, float $lon, ?string $chargeMode = null): ?array
    {
        $apiKey = trim((string)($this->ocmApiKey ?? ''));
        if ($apiKey === '') {
            $this->logger->info('ChargingLocationService: OpenChargeMap übersprungen (OPENCHARGEMAP_API_KEY nicht gesetzt).');
            return null;
        }

        $url = 'https://api.openchargemap.io/v3/poi/?' . http_build_query([
            'latitude' => $lat,
            'longitude' => $lon,
            'distance' => 0.3,
            'distanceunit' => 'KM',
            'maxresults' => 10,
            'compact' => 'false',
            'verbose' => 'false',
        ]);

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'X-API-Key: ' . $apiKey,
                    'User-Agent: Kai-ChargingLocation/1.0 (https://kai.agent-smith.de; contact: kai@agent-smith.de)',
                    'Accept: application/json',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false || $httpCode !== 200 || !is_string($response)) {
                $this->logger->warn('ChargingLocationService: OpenChargeMap-Abfrage fehlgeschlagen.', [
                    'http_code' => $httpCode,
                    'error' => $curlError ?: null,
                ]);
                return null;
            }

            $pois = json_decode($response, true);
            if (!is_array($pois) || empty($pois)) {
                $this->logger->info('ChargingLocationService: OpenChargeMap lieferte keinen Treffer im Umkreis.', [
                    'lat' => $lat,
                    'lon' => $lon,
                    'distance_km' => 0.3,
                ]);
                return null;
            }

            $candidates = [];
            foreach ($pois as $poi) {
                if (!is_array($poi)) {
                    continue;
                }

                $isDc = false;
                foreach (($poi['Connections'] ?? []) as $conn) {
                    if (!is_array($conn)) {
                        continue;
                    }
                    $currentTypeId = (int)($conn['CurrentTypeID'] ?? ($conn['CurrentType']['ID'] ?? 0));
                    $connTypeId = (int)($conn['ConnectionTypeID'] ?? ($conn['ConnectionType']['ID'] ?? 0));
                    $currentTitle = strtoupper((string)($conn['CurrentType']['Title'] ?? ''));

                    if ($currentTypeId === 30 || in_array($connTypeId, [2, 32, 33], true) || str_contains($currentTitle, 'DC')) {
                        $isDc = true;
                        break;
                    }
                }

                $addr = $poi['AddressInfo'] ?? [];
                $dist = isset($addr['Distance']) && is_numeric($addr['Distance'])
                    ? (float)$addr['Distance']
                    : INF;

                $candidates[] = [
                    'poi' => $poi,
                    'is_dc' => $isDc,
                    'dist' => $dist,
                ];
            }

            if (empty($candidates)) {
                return null;
            }

            usort($candidates, static function (array $a, array $b) use ($chargeMode): int {
                if ($chargeMode === 'DC' && $a['is_dc'] !== $b['is_dc']) {
                    return $a['is_dc'] ? -1 : 1;
                }
                return $a['dist'] <=> $b['dist'];
            });

            $best = $candidates[0]['poi'];
            $rawOperator = trim((string)($best['OperatorInfo']['Title'] ?? ''));
            if ($this->isPlaceholderOperator($rawOperator)) {
                $rawOperator = null;
            }
            $name = trim((string)($best['AddressInfo']['Title'] ?? '')) ?: null;

            return [
                'name' => $name,
                'operator' => $rawOperator,
                'tags' => [],
            ];
        } catch (Throwable $e) {
            $this->logger->warn("ChargingLocationService: OpenChargeMap Fehler ({$e->getMessage()})");
        }

        return null;
    }

    /**
     * Fallback: Fragt das Bundesnetzagentur-Ladesäulenregister über die kostenlose InfraNode-API ab.
     * Nutzt lokales Datei-Caching (Städteliste 7 Tage, Ladestationen pro Stadt 24 Stunden).
     */
    private function queryBnetzaViaInfraNode(float $lat, float $lon, ?string $chargeMode = null): ?array
    {
        $slug = $this->findNearestInfraNodeCity($lat, $lon);
        if ($slug === null) {
            return null;
        }

        $stations = $this->getInfraNodeCityStations($slug);
        if (empty($stations)) {
            return null;
        }

        $cosLat = max(0.1, cos(deg2rad($lat)));
        $maxDistMeters = 250.0;
        $candidates = [];

        foreach ($stations as $st) {
            if (!is_array($st) || !isset($st['lat'], $st['lon'])) {
                continue;
            }
            $sLat = (float)$st['lat'];
            $sLon = (float)$st['lon'];
            $dx = ($sLon - $lon) * 111320 * $cosLat;
            $dy = ($sLat - $lat) * 111320;
            $distM = sqrt($dx * $dx + $dy * $dy);

            if ($distM > $maxDistMeters) {
                continue;
            }

            $isDc = (($st['charging_type'] ?? '') === 'Schnellladeeinrichtung');
            if (!$isDc) {
                foreach (($st['connectors'] ?? []) as $conn) {
                    $type = strtoupper((string)($conn['type'] ?? ''));
                    if (str_contains($type, 'DC') || str_contains($type, 'CCS') || str_contains($type, 'CHADEMO')) {
                        $isDc = true;
                        break;
                    }
                }
            }

            $candidates[] = [
                'station' => $st,
                'is_dc' => $isDc,
                'dist' => $distM,
            ];
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, static function (array $a, array $b) use ($chargeMode): int {
            if ($chargeMode === 'DC' && $a['is_dc'] !== $b['is_dc']) {
                return $a['is_dc'] ? -1 : 1;
            }
            return $a['dist'] <=> $b['dist'];
        });

        $best = $candidates[0]['station'];
        $operator = trim((string)($best['operator'] ?? '')) ?: null;

        if ($operator !== null) {
            $this->logger->info('ChargingLocationService: Ladestation über BNetzA/InfraNode gefunden.', [
                'city' => $slug,
                'operator' => $operator,
                'distance_m' => round($candidates[0]['dist'], 1),
            ]);
        }

        return [
            'name' => null,
            'operator' => $operator,
            'tags' => [],
        ];
    }

    /**
     * Ermittelt den nächsten unterstützten InfraNode-Stadt-Slug im Umkreis von 20 km.
     */
    private function findNearestInfraNodeCity(float $lat, float $lon): ?string
    {
        $cities = $this->getInfraNodeCities();
        if (empty($cities)) {
            return null;
        }

        $cosLat = max(0.1, cos(deg2rad($lat)));
        $bestSlug = null;
        $bestDist = 20000.0; // max 20 km zum Stadtzentrum

        foreach ($cities as $city) {
            if (!is_array($city) || empty($city['slug']) || !isset($city['geo']['lat'], $city['geo']['lon'])) {
                continue;
            }
            $dx = ((float)$city['geo']['lon'] - $lon) * 111320 * $cosLat;
            $dy = ((float)$city['geo']['lat'] - $lat) * 111320;
            $dist = sqrt($dx * $dx + $dy * $dy);
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $bestSlug = (string)$city['slug'];
            }
        }

        return $bestSlug;
    }

    /**
     * Lädt die InfraNode-Städteliste (7 Tage Datei-Cache).
     */
    private function getInfraNodeCities(): array
    {
        $cacheFile = sys_get_temp_dir() . '/kai_infranode_cities.json';
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 604800) {
            $cached = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }

        $data = $this->fetchJson('https://infranode.dev/api/v1/cities', 4, 8, 'InfraNode-Cities');
        $cities = is_array($data) ? ($data['data'] ?? []) : [];
        if (!empty($cities)) {
            @file_put_contents($cacheFile, json_encode($cities));
            return $cities;
        }

        return [];
    }

    /**
     * Lädt die BNetzA-Ladestationen einer Stadt von InfraNode (24 h Datei-Cache).
     */
    private function getInfraNodeCityStations(string $slug): array
    {
        if (!preg_match('/^[a-z0-9-]+$/', $slug)) {
            return [];
        }

        $cacheFile = sys_get_temp_dir() . "/kai_infranode_charging_{$slug}.json";
        if (file_exists($cacheFile) && (time() - filemtime($cacheFile)) < 86400) {
            $cached = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        }

        $data = $this->fetchJson("https://infranode.dev/api/v1/cities/{$slug}/charging", 4, 10, "InfraNode-Charging ({$slug})");
        $stations = is_array($data) ? ($data['data']['payload']['stations'] ?? []) : [];
        if (!empty($stations)) {
            @file_put_contents($cacheFile, json_encode($stations));
            return $stations;
        }

        return [];
    }

    /**
     * Führt einen einfachen GET-JSON-Request mit Timeout und Warning-Logging aus.
     */
    private function fetchJson(string $url, int $connectTimeout, int $timeout, string $label): ?array
    {
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: Kai-ChargingLocation/1.0 (https://kai.agent-smith.de; contact: kai@agent-smith.de)',
                    'Accept: application/json',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false || $httpCode !== 200 || !is_string($response)) {
                $this->logger->warn("ChargingLocationService: {$label} fehlgeschlagen.", [
                    'http_code' => $httpCode,
                    'error' => $curlError ?: null,
                ]);
                return null;
            }

            $decoded = json_decode($response, true);
            return is_array($decoded) ? $decoded : null;
        } catch (Throwable $e) {
            $this->logger->warn("ChargingLocationService: {$label} Fehler ({$e->getMessage()})");
        }

        return null;
    }

    /**
     * Ruft die Overpass API (inkl. Ausweich-Mirrors) ab, um Ladesäulen im Umkreis von 250m zu finden.
     */
    private function queryOverpass(float $lat, float $lon, ?string $chargeMode = null): ?array
    {
        $ql = sprintf(
            '[out:json][timeout:8];(node["amenity"="charging_station"](around:250,%.6f,%.6f);way["amenity"="charging_station"](around:250,%.6f,%.6f););out tags center 5;',
            $lat,
            $lon,
            $lat,
            $lon
        );

        foreach (self::OVERPASS_ENDPOINTS as $overpassUrl) {
            try {
                $ch = curl_init($overpassUrl);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => 'data=' . urlencode($ql),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT => 6,
                    CURLOPT_HTTPHEADER => [
                        'User-Agent: Kai-ChargingLocation/1.0 (https://kai.agent-smith.de; contact: kai@agent-smith.de)',
                        'Accept: application/json',
                    ],
                ]);

                $response = curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                curl_close($ch);

                if ($response === false || $httpCode !== 200 || !is_string($response)) {
                    $this->logger->warn('ChargingLocationService: Overpass-Abfrage fehlgeschlagen.', [
                        'endpoint' => $overpassUrl,
                        'http_code' => $httpCode,
                        'error' => $curlError ?: null,
                    ]);
                    continue;
                }

                $data = json_decode($response, true);
                if (!is_array($data)) {
                    $this->logger->warn('ChargingLocationService: Ungültige JSON-Antwort von Overpass.', [
                        'endpoint' => $overpassUrl,
                        'snippet' => substr(trim(preg_replace('/\s+/', ' ', strip_tags($response)) ?? ''), 0, 180),
                    ]);
                    continue;
                }

                $elements = $data['elements'] ?? [];

                if (!empty($elements)) {
                    $selected = $this->selectBestStationElement($elements, $lat, $lon, $chargeMode);
                    if ($selected !== null) {
                        return $selected;
                    }
                }

                if (!empty($data['remark'])) {
                    $this->logger->warn('ChargingLocationService: Overpass-Hinweis ohne Treffer, versuche nächsten Mirror.', [
                        'endpoint' => $overpassUrl,
                        'remark' => (string)$data['remark'],
                    ]);
                    continue;
                }

                // Reguläre leere Antwort: im Umkreis ist tatsächlich keine Ladestation eingetragen
                return null;
            } catch (Throwable $e) {
                $this->logger->warn("ChargingLocationService: Overpass Fehler ({$e->getMessage()})", [
                    'endpoint' => $overpassUrl,
                ]);
            }
        }

        return null;
    }

    /**
     * Fallback: Fragt die offizielle OSM 0.6 map.json API in einer kleinen Bounding-Box (±150 m) ab.
     */
    private function queryOsmMapApi(float $lat, float $lon, ?string $chargeMode = null): ?array
    {
        $dLat = 150 / 111320;
        $cosLat = max(0.1, cos(deg2rad($lat)));
        $dLon = 150 / (111320 * $cosLat);

        $bbox = sprintf('%.6f,%.6f,%.6f,%.6f', $lon - $dLon, $lat - $dLat, $lon + $dLon, $lat + $dLat);
        $url = 'https://api.openstreetmap.org/api/0.6/map.json?bbox=' . $bbox;

        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: Kai-ChargingLocation/1.0 (https://kai.agent-smith.de; contact: kai@agent-smith.de)',
                    'Accept: application/json',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response === false || $httpCode !== 200 || !is_string($response)) {
                $this->logger->warn('ChargingLocationService: OSM-0.6-Fallback fehlgeschlagen.', [
                    'http_code' => $httpCode,
                    'error' => $curlError ?: null,
                ]);
                return null;
            }

            $data = json_decode($response, true);
            $elements = is_array($data) ? ($data['elements'] ?? []) : [];

            // Node-Koordinaten für die Zentroid-Berechnung von way-Elementen sammeln
            $nodeCoords = [];
            foreach ($elements as $el) {
                if (is_array($el) && ($el['type'] ?? null) === 'node' && isset($el['id'], $el['lat'], $el['lon'])) {
                    $nodeCoords[(int)$el['id']] = [(float)$el['lat'], (float)$el['lon']];
                }
            }

            $stations = [];
            foreach ($elements as $el) {
                if (!is_array($el) || (($el['tags']['amenity'] ?? null) !== 'charging_station')) {
                    continue;
                }
                if (!isset($el['lat'], $el['lon']) && !isset($el['center']['lat'], $el['center']['lon']) && !empty($el['nodes']) && is_array($el['nodes'])) {
                    $sumLat = 0.0;
                    $sumLon = 0.0;
                    $cnt = 0;
                    foreach ($el['nodes'] as $nodeId) {
                        $nid = (int)$nodeId;
                        if (isset($nodeCoords[$nid])) {
                            $sumLat += $nodeCoords[$nid][0];
                            $sumLon += $nodeCoords[$nid][1];
                            $cnt++;
                        }
                    }
                    if ($cnt > 0) {
                        $el['center'] = ['lat' => $sumLat / $cnt, 'lon' => $sumLon / $cnt];
                    }
                }
                $stations[] = $el;
            }

            if (empty($stations)) {
                return null;
            }

            return $this->selectBestStationElement($stations, $lat, $lon, $chargeMode);
        } catch (Throwable $e) {
            $this->logger->warn("ChargingLocationService: OSM-0.6-Fallback Fehler ({$e->getMessage()})");
        }

        return null;
    }

    /**
     * Wählt die passendste Ladestation aus OSM-Elementen (DC-Präferenz, danach geringste Distanz).
     */
    private function selectBestStationElement(array $elements, float $lat, float $lon, ?string $chargeMode = null): ?array
    {
        $candidates = [];

        foreach ($elements as $el) {
            $tags = $el['tags'] ?? [];
            if (empty($tags)) {
                continue;
            }

            $isDc = isset($tags['socket:type2_combo'])
                || isset($tags['socket:type2_combo:output'])
                || isset($tags['socket:chademo'])
                || (isset($tags['capacity']) && (int)$tags['capacity'] >= 4);

            $elLat = $el['lat'] ?? ($el['center']['lat'] ?? null);
            $elLon = $el['lon'] ?? ($el['center']['lon'] ?? null);
            $distSq = ($elLat !== null && $elLon !== null)
                ? (($elLat - $lat) ** 2) + ((($elLon - $lon) * max(0.1, cos(deg2rad($lat)))) ** 2)
                : INF;

            $candidates[] = [
                'el' => $el,
                'is_dc' => $isDc,
                'dist_sq' => $distSq,
            ];
        }

        if (empty($candidates)) {
            return null;
        }

        usort($candidates, static function (array $a, array $b) use ($chargeMode): int {
            if ($chargeMode === 'DC' && $a['is_dc'] !== $b['is_dc']) {
                return $a['is_dc'] ? -1 : 1;
            }
            return $a['dist_sq'] <=> $b['dist_sq'];
        });

        $tags = $candidates[0]['el']['tags'] ?? [];
        $operator = $tags['operator'] ?? $tags['brand'] ?? $tags['network'] ?? null;
        $name = $tags['name'] ?? null;

        return [
            'name' => $name,
            'operator' => $operator,
            'tags' => $tags,
        ];
    }

    /**
     * Fallback: Reverse Geocoding über OpenRouteService.
     */
    private function reverseGeocodeOrs(float $lat, float $lon): ?string
    {
        if (empty($this->orsApiKey)) {
            return null;
        }

        try {
            $url = 'https://api.openrouteservice.org/geocode/reverse?' . http_build_query([
                'api_key' => $this->orsApiKey,
                'point.lat' => $lat,
                'point.lon' => $lon,
                'size' => 1,
            ]);

            $authHeader = str_starts_with($this->orsApiKey, 'Bearer ')
                ? $this->orsApiKey
                : (str_starts_with($this->orsApiKey, 'ey') ? 'Bearer ' . $this->orsApiKey : $this->orsApiKey);

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $authHeader,
                    'User-Agent: Kai-ChargingLocation/1.0 (https://kai.agent-smith.de)',
                    'Accept: application/json',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && is_string($response)) {
                $data = json_decode($response, true);
                $label = $data['features'][0]['properties']['label'] ?? null;
                if ($label) {
                    return (string)$label;
                }
            }
        } catch (Throwable $e) {
            $this->logger->warn("ChargingLocationService: ORS reverse Fehler ({$e->getMessage()})");
        }

        return null;
    }

    /**
     * Erkennt generische Platzhalter-Betreiber (z. B. aus OpenChargeMap).
     */
    private function isPlaceholderOperator(?string $raw): bool
    {
        $trimmed = trim((string)($raw ?? ''));
        if ($trimmed === '') {
            return true;
        }
        $lower = trim(mb_strtolower($trimmed), "() \t\n\r");
        return $lower === ''
            || $lower === 'unknown'
            || $lower === 'unknown operator'
            || str_contains($lower, 'unknown operator')
            || str_contains($lower, 'business owner at location')
            || $lower === 'private'
            || $lower === 'n/a'
            || $lower === 'none';
    }

    /**
     * Normalisiert Betreibernamen auf kanonische Markennamen für Ladekarten & Abrechnungen.
     */
    public function normalizeOperator(?string $raw): ?string
    {
        if (empty($raw)) {
            return null;
        }

        $lower = mb_strtolower($raw);

        if (str_contains($lower, 'vattenfall') || str_contains($lower, 'incharge')) {
            return 'Vattenfall InCharge';
        }
        if (str_contains($lower, 'leipzig') || str_contains($lower, 'l-charge') || str_contains($lower, 'leipziger stadtwerke')) {
            return 'Stadtwerke Leipzig';
        }
        if (str_contains($lower, 'ionity')) {
            return 'Ionity';
        }
        if (str_contains($lower, 'ewe')) {
            return 'EWE Go';
        }
        if (str_contains($lower, 'enbw')) {
            return 'EnBW mobility+';
        }
        if (str_contains($lower, 'aral')) {
            return 'Aral pulse';
        }
        if (str_contains($lower, 'tesla')) {
            return 'Tesla Supercharger';
        }
        if (str_contains($lower, 'allego')) {
            return 'Allego';
        }
        if (str_contains($lower, 'fastned')) {
            return 'Fastned';
        }
        if (str_contains($lower, 'shell')) {
            return 'Shell Recharge';
        }
        if (str_contains($lower, 'total')) {
            return 'TotalEnergies';
        }
        if (str_contains($lower, 'e.on') || str_contains($lower, 'eon')) {
            return 'E.ON Drive';
        }
        if (str_contains($lower, 'maingau')) {
            return 'Maingau';
        }
        if (str_contains($lower, 'ladenetz')) {
            return 'Ladenetz.de';
        }

        return trim($raw);
    }

    /**
     * Erzeugt einen OpenStreetMap-Link mit Marker und Zoom.
     */
    public function getOsmUrl(float $lat, float $lon, int $zoom = 18): string
    {
        return sprintf(
            'https://www.openstreetmap.org/?mlat=%.6f&mlon=%.6f#map=%d/%.6f/%.6f',
            $lat,
            $lon,
            $zoom,
            $lat,
            $lon
        );
    }

    /**
     * Erzeugt einen Google Maps Link.
     */
    public function getGoogleMapsUrl(float $lat, float $lon, ?string $label = null): string
    {
        if (!empty($label)) {
            return 'https://www.google.com/maps/search/?api=1&query=' . urlencode("{$label}, {$lat}, {$lon}");
        }
        return sprintf('https://www.google.com/maps/search/?api=1&query=%.6f,%.6f', $lat, $lon);
    }
}

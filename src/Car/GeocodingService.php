<?php

namespace Kai\Tools\Car;

use Kai\Tools\Shared\Log\Logger;
use Kai\Tools\System\SystemSettingsService;
use Throwable;

/**
 * Geocodierungs-Service zur Auflösung von Adressangaben oder Freitext-Orten in Koordinaten.
 */
class GeocodingService
{
    private SystemSettingsService $settingsService;
    private ?string $orsApiKey;
    private Logger $logger;

    public function __construct(
        ?SystemSettingsService $settingsService = null,
        ?string $orsApiKey = null,
        ?Logger $logger = null
    ) {
        $this->settingsService = $settingsService ?? new SystemSettingsService();
        $this->orsApiKey = $orsApiKey ?? ($_ENV['ORS_API_KEY'] ?? null);
        $this->logger = $logger ?? new Logger(14);
    }

    /**
     * Löst eine Adresse oder einen Ortsnamen in Breiten- und Längengrad auf.
     *
     * @return array{lat: float, lon: float, display_name: string}|null
     */
    public function geocode(string $address): ?array
    {
        $trimmed = trim($address);
        if ($trimmed === '') {
            return null;
        }

        // 1. Spezieller Match auf Heimatadresse
        $lower = strtolower($trimmed);
        if (in_array($lower, ['heim', 'heimat', 'zuhause', 'home', 'daheim'], true)) {
            return [
                'lat' => $this->settingsService->getHomeLatitude(),
                'lon' => $this->settingsService->getHomeLongitude(),
                'display_name' => 'Zuhause',
            ];
        }

        $candidates = $this->buildAddressCandidates($trimmed);
        $fallbackCentroid = null;

        // 2. OpenRouteService Geocoding (sofern API-Key vorliegt) - Schnell, zuverlässig, ohne IP-Blockade
        if (!empty($this->orsApiKey)) {
            // Erst strukturierte Suche versuchen (z. B. PLZ 04720 + Ort Döbeln + Straße)
            $structuredResult = $this->geocodeViaOrsStructured($trimmed, $fallbackCentroid);
            if ($structuredResult !== null) {
                return $structuredResult;
            }

            // Falls die Adresse Abkürzungen enthielt (z.B. "Str. d. Einheit"), auch expandiert strukturiert suchen
            $expanded = $this->expandGermanAbbreviations($trimmed);
            if ($expanded !== $trimmed) {
                $structuredResult = $this->geocodeViaOrsStructured($expanded, $fallbackCentroid);
                if ($structuredResult !== null) {
                    return $structuredResult;
                }
            }

            // Dann Freitextsuche für die Kandidaten
            foreach ($candidates as $candidate) {
                $orsResult = $this->geocodeViaOrs($candidate, $trimmed, $fallbackCentroid);
                if ($orsResult !== null) {
                    return $orsResult;
                }
            }
        }

        // 3. OpenStreetMap Nominatim als Fallback (wenn ORS keinen Treffer liefert)
        // Bei HTTP 429 (Rate-Limit) sofort abbrechen; maximal 3 Anfragen mit kurzer Pause
        $nomCount = 0;
        foreach ($candidates as $candidate) {
            if ($nomCount > 0) {
                usleep(400000); // 400ms Höflichkeits-Abstand für OSM
            }
            $nominatimResult = $this->geocodeViaNominatim($candidate);
            $nomCount++;
            if ($nominatimResult === 'RATE_LIMITED') {
                break;
            }
            if (is_array($nominatimResult)) {
                return $nominatimResult;
            }
            if ($nomCount >= 3) {
                break;
            }
        }

        // 4. Falls kein exakter Punkt/POI/Adresse gefunden wurde, aber ein Ortschafts-Fallback vorliegt:
        if ($fallbackCentroid !== null) {
            $this->logger->info("GeocodingService: Verwende Ortschafts-Fallback für '{$trimmed}': {$fallbackCentroid['lat']}, {$fallbackCentroid['lon']}");
            return $fallbackCentroid;
        }

        return null;
    }

    /**
     * Erweitert typische deutsche Straßen- und Ortsabkürzungen für bessere Trefferraten bei Geocodern.
     */
    private function expandGermanAbbreviations(string $str): string
    {
        $str = preg_replace('/\bStr\. d\.\s*/ui', 'Straße der ', $str);
        $str = preg_replace('/\bStr\.\s*/ui', 'Straße ', $str);
        $str = preg_replace('/\bWeg d\.\s*/ui', 'Weg der ', $str);
        $str = preg_replace('/\bPl\.\s*/ui', 'Platz ', $str);
        $str = preg_replace('/\bBgm\.\s*/ui', 'Bürgermeister-', $str);
        return $str;
    }

    /**
     * Erzeugt sinnvolle Suchvarianten für Geocoder.
     * Wenn z. B. "Karls Erlebnis-Dorf - Döbeln, Erdbeerstraße 1, 04720 Döbeln, Deutschland" übergeben wird,
     * werden u. a. "Karls Erlebnis-Dorf Döbeln", "Karls Erlebnis-Dorf, 04720 Döbeln",
     * "Erdbeerstraße 1, 04720 Döbeln, Deutschland" etc. erzeugt.
     *
     * @return string[]
     */
    private function buildAddressCandidates(string $address): array
    {
        $candidates = [$address];
        $expanded = $this->expandGermanAbbreviations($address);
        if ($expanded !== $address) {
            $candidates[] = $expanded;
        }

        // Falls die Adresse durch Kommas getrennt ist (z. B. "POI Name, Straße Hausnummer, PLZ Ort, Land")
        if (str_contains($address, ',')) {
            $parts = array_map('trim', explode(',', $address));

            // POI-Name (erster Teil) & Ort/PLZ
            $poiName = $parts[0];
            $poiClean = str_contains($poiName, ' - ') ? trim(explode(' - ', $poiName)[0]) : $poiName;

            $cityPart = null;
            foreach ($parts as $p) {
                if (preg_match('/\b\d{5}\b/', $p)) {
                    $cityPart = $p;
                    break;
                }
            }
            if ($cityPart === null && count($parts) >= 2) {
                $cityPart = $parts[count($parts) - 2];
            }

            if ($cityPart !== null) {
                $cityName = trim(preg_replace('/\b\d{5}\b/', '', $cityPart));
                $combos = [
                    $poiClean . ' ' . $cityName,
                    $poiClean . ', ' . $cityPart,
                    $this->expandGermanAbbreviations($poiClean) . ', ' . $cityPart,
                    $poiClean . ', ' . $cityName,
                    $poiName . ', ' . $cityPart,
                ];

                // Falls der Ort einen Slash oder Bindestrich enthält (z. B. "Gelenau/Erzgebirge" oder "Lärz-Krümmel")
                if (preg_match('#[/\\-]#', $cityName)) {
                    $citySubParts = preg_split('#[/\\-]#', $cityName);
                    foreach ($citySubParts as $csp) {
                        $csp = trim((string)$csp);
                        if (mb_strlen($csp) >= 3) {
                            $combos[] = $poiClean . ', ' . $csp;
                            $combos[] = $this->expandGermanAbbreviations($poiClean) . ', ' . $csp;
                        }
                    }
                }

                foreach ($combos as $combo) {
                    $combo = trim($combo, " ,");
                    if ($combo !== '' && !in_array($combo, $candidates, true)) {
                        $candidates[] = $combo;
                    }
                }
            }

            // Wenn der erste Teil ein Name ist und mindestens 2 weitere Teile folgen (Straße, Ort)
            if (count($parts) >= 3) {
                $withoutPoi = implode(', ', array_slice($parts, 1));
                if (!in_array($withoutPoi, $candidates, true)) {
                    $candidates[] = $withoutPoi;
                }
            }
        }

        // Falls Bindestrich-Trenner wie "Karls Erlebnis-Dorf - Döbeln" vorkommt
        if (str_contains($address, ' - ')) {
            $afterDash = trim((string)substr($address, strpos($address, ' - ') + 3));
            if ($afterDash !== '' && !in_array($afterDash, $candidates, true)) {
                $candidates[] = $afterDash;
            }
        }

        return $candidates;
    }

    private function geocodeViaOrs(string $address, ?string $originalQuery = null, ?array &$fallbackCentroid = null): ?array
    {
        $checkQuery = $originalQuery ?? $address;
        try {
            $homeLat = $this->settingsService->getHomeLatitude();
            $homeLon = $this->settingsService->getHomeLongitude();

            $queryParams = [
                'api_key' => $this->orsApiKey,
                'text' => $address,
                'size' => 1,
                'boundary.country' => 'DE',
            ];

            if ($homeLat != 0.0 && $homeLon != 0.0) {
                $queryParams['focus.point.lat'] = $homeLat;
                $queryParams['focus.point.lon'] = $homeLon;
            }

            $url = 'https://api.openrouteservice.org/geocode/search?' . http_build_query($queryParams);

            $authHeader = str_starts_with($this->orsApiKey, 'Bearer ')
                ? $this->orsApiKey
                : (str_starts_with($this->orsApiKey, 'ey') ? 'Bearer ' . $this->orsApiKey : $this->orsApiKey);

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_HTTPHEADER => [
                    'Authorization: ' . $authHeader,
                    'User-Agent: Kai-TripPlanner/1.0 (https://kai.agent-smith.de)',
                    'Accept: application/json',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && is_string($response)) {
                $data = json_decode($response, true);
                $feature = $data['features'][0] ?? null;
                if ($feature && isset($feature['geometry']['coordinates'])) {
                    $props = $feature['properties'] ?? [];
                    if (!$this->isGeocodeMatchPlausible($checkQuery, $props, $feature['geometry']['coordinates'])) {
                        $this->logger->info("GeocodingService: ORS free-text Treffer ist geografisch unplausibel für '{$checkQuery}', suche weiter.");
                    } elseif (preg_match('/\d/', $address) && ($props['match_type'] ?? '') === 'fallback' && in_array($props['layer'] ?? '', ['locality', 'county', 'region', 'country'], true)) {
                        $this->logger->info("GeocodingService: ORS free-text lieferte nur Fallback-Zentroid für '{$address}', merke als Fallback vor.");
                        if ($fallbackCentroid === null) {
                            $coords = $feature['geometry']['coordinates'];
                            $fallbackCentroid = [
                                'lat' => (float)$coords[1],
                                'lon' => (float)$coords[0],
                                'display_name' => (string)($props['label'] ?? $address),
                            ];
                        }
                    } else {
                        $coords = $feature['geometry']['coordinates']; // [lon, lat]
                        return [
                            'lat' => (float)$coords[1],
                            'lon' => (float)$coords[0],
                            'display_name' => (string)($props['label'] ?? $address),
                        ];
                    }
                }
            } else {
                $this->logger->warn("GeocodingService: ORS HTTP {$httpCode} für '{$address}'");
            }
        } catch (Throwable $e) {
            $this->logger->warn("GeocodingService: ORS-Fehler für '{$address}': " . $e->getMessage());
        }

        return null;
    }

    /**
     * Führt eine strukturierte Geokodierung durch, wenn PLZ, Ort und Straße in der Adresse erkennbar sind.
     * Dies verhindert Fehl-Matches wie Verwechslungen mit namensgleichen Straßen in anderen Bundesländern.
     *
     * @return array{lat: float, lon: float, display_name: string}|null
     */
    private function geocodeViaOrsStructured(string $address, ?array &$fallbackCentroid = null): ?array
    {
        // PLZ (5 Ziffern) und anschließenden Ort finden
        if (!preg_match('/\b(\d{5})\s+([^,]+)/u', $address, $m)) {
            return null;
        }

        $postalcode = $m[1];
        $rawLocality = trim($m[2]);

        // Straße ermitteln: Wenn Kommas vorhanden sind, typischerweise der Teil vor oder bei der PLZ
        $street = '';
        if (str_contains($address, ',')) {
            $parts = array_map('trim', explode(',', $address));
            foreach ($parts as $part) {
                // Wenn dieser Teil eine Hausnummer oder Straßenname enthält, aber nicht die PLZ
                if (!str_contains($part, $postalcode) && preg_match('/\b\d+[a-zA-Z]?\b/', $part)) {
                    $street = $this->expandGermanAbbreviations($part);
                    break;
                }
            }
        }

        // Ortsvarianten erzeugen: z.B. "Gelenau/Erzgebirge" -> ["Gelenau/Erzgebirge", "Gelenau", "Erzgebirge"]
        $localityVariants = [$rawLocality];
        if (preg_match('#[/\\-]#', $rawLocality)) {
            $subLocs = preg_split('#[/\\-]#', $rawLocality);
            foreach ($subLocs as $sl) {
                $sl = trim((string)$sl);
                if (mb_strlen($sl) >= 3 && !in_array($sl, $localityVariants, true)) {
                    $localityVariants[] = $sl;
                }
            }
        }

        $authHeader = str_starts_with($this->orsApiKey, 'Bearer ')
            ? $this->orsApiKey
            : (str_starts_with($this->orsApiKey, 'ey') ? 'Bearer ' . $this->orsApiKey : $this->orsApiKey);

        foreach ($localityVariants as $loc) {
            try {
                $queryParams = [
                    'api_key' => $this->orsApiKey,
                    'postalcode' => $postalcode,
                    'locality' => $loc,
                    'country' => 'DE',
                    'boundary.country' => 'DE',
                    'size' => 1,
                ];
                if ($street !== '') {
                    $queryParams['address'] = $street;
                }

                $url = 'https://api.openrouteservice.org/geocode/search/structured?' . http_build_query($queryParams);

                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 6,
                    CURLOPT_HTTPHEADER => [
                        'Authorization: ' . $authHeader,
                        'User-Agent: Kai-TripPlanner/1.0 (https://kai.agent-smith.de)',
                        'Accept: application/json',
                    ],
                ]);

                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($httpCode === 200 && is_string($response)) {
                    $data = json_decode($response, true);
                    $feature = $data['features'][0] ?? null;
                    if ($feature && isset($feature['geometry']['coordinates'])) {
                        $props = $feature['properties'] ?? [];
                        // Wenn eine Straße gesucht wurde, ORS aber nur einen Fallback auf Ortschaft/Gemeinde liefert:
                        if ($street !== '' && ($props['match_type'] ?? '') === 'fallback' && in_array($props['layer'] ?? '', ['locality', 'county', 'region', 'country'], true)) {
                            $this->logger->info("GeocodingService: ORS structured lieferte nur Fallback-Zentroid für '{$address}', merke als Fallback vor.");
                            if ($fallbackCentroid === null) {
                                $coords = $feature['geometry']['coordinates'];
                                $fallbackCentroid = [
                                    'lat' => (float)$coords[1],
                                    'lon' => (float)$coords[0],
                                    'display_name' => (string)($props['label'] ?? $address),
                                ];
                            }
                        } elseif (!$this->isGeocodeMatchPlausible($address, $props, $feature['geometry']['coordinates'])) {
                            $this->logger->info("GeocodingService: ORS structured Treffer ist geografisch unplausibel für '{$address}', suche weiter.");
                        } else {
                            $coords = $feature['geometry']['coordinates']; // [lon, lat]
                            return [
                                'lat' => (float)$coords[1],
                                'lon' => (float)$coords[0],
                                'display_name' => (string)($props['label'] ?? $address),
                            ];
                        }
                    }
                }
            } catch (Throwable $e) {
                $this->logger->warn("GeocodingService: ORS structured Fehler: " . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * @return array{lat: float, lon: float, display_name: string}|string|null Array bei Erfolg, 'RATE_LIMITED' bei 429, sonst null
     */
    private function geocodeViaNominatim(string $address): array|string|null
    {
        try {
            $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
                'q' => $address,
                'format' => 'json',
                'limit' => 1,
                'countrycodes' => 'de',
                'addressdetails' => 0,
                'email' => 'kai@agent-smith.de',
            ]);

            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: Kai-TripPlanner/1.0 (https://kai.agent-smith.de; contact: kai@agent-smith.de)',
                    'Accept: application/json',
                    'Accept-Language: de,en;q=0.8',
                ],
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($httpCode === 200 && is_string($response)) {
                $data = json_decode($response, true);
                if (is_array($data) && !empty($data[0])) {
                    $item = $data[0];
                    return [
                        'lat' => (float)$item['lat'],
                        'lon' => (float)$item['lon'],
                        'display_name' => (string)($item['display_name'] ?? $address),
                    ];
                }
            } elseif ($httpCode === 429) {
                $this->logger->warn("GeocodingService: Nominatim Rate-Limit (HTTP 429) für '{$address}' erreicht. Breche weitere Nominatim-Anfragen ab.");
                return 'RATE_LIMITED';
            } else {
                $this->logger->warn("GeocodingService: Nominatim HTTP {$httpCode} für '{$address}'");
            }
        } catch (Throwable $e) {
            $this->logger->warn("GeocodingService: Nominatim-Fehler für '{$address}': " . $e->getMessage());
        }

        return null;
    }

    /**
     * Prüft, ob ein Geocoding-Treffer plausibel zur Suchanfrage passt.
     * Verhindert grobe Verwechslungen (z. B. falsches Land, andere PLZ oder falscher Ort).
     */
    private function isGeocodeMatchPlausible(string $query, array $properties, ?array $coordinates = null): bool
    {
        $queryLower = mb_strtolower($query);
        $expectsGermany = str_contains($queryLower, 'deutschland')
            || str_contains($queryLower, 'germany')
            || (bool)preg_match('/\b\d{5}\b/', $query);

        // 0. Länder-Prüfung: Verhindert Auslandstreffer (z. B. Elfenbeinküste bei "Bingeweg")
        if ($expectsGermany) {
            $countryA = strtoupper(trim((string)($properties['country_a'] ?? '')));
            $country = mb_strtolower(trim((string)($properties['country'] ?? '')));
            if ($countryA !== '' && $countryA !== 'DEU') {
                return false;
            }
            if ($country !== '' && !in_array($country, ['germany', 'deutschland'], true)) {
                return false;
            }

            // Zusätzlicher Sicherheitsnetz-Check auf Koordinaten (Deutschland liegt grob in lat 47–55.2, lon 5.5–15.5)
            if (is_array($coordinates) && count($coordinates) >= 2) {
                $lon = (float)$coordinates[0];
                $lat = (float)$coordinates[1];
                if ($lat < 47.0 || $lat > 55.2 || $lon < 5.5 || $lon > 15.5) {
                    return false;
                }
            }
        }

        // 1. PLZ-Prüfung: Wenn in der Suchanfrage eine 5-stellige deutsche PLZ vorkommt
        if (preg_match('/\b(\d{5})\b/', $query, $mPostal)) {
            $expectedPostal = $mPostal[1];
            $resultPostal = $properties['postalcode'] ?? null;
            if (!empty($resultPostal) && $resultPostal !== $expectedPostal) {
                return false;
            }
        }

        // 2. Orts-Prüfung: Wenn ein Ortsname nach einer PLZ angegeben wurde (z. B. "04720 Döbeln" oder "09423 Gelenau/Erzgebirge")
        if (preg_match('/\b\d{5}\s+([^,]+)/u', $query, $mLoc)) {
            $expectedCity = mb_strtolower(trim($mLoc[1]));
            $label = mb_strtolower($properties['label'] ?? '');
            $locality = mb_strtolower($properties['locality'] ?? '');
            $county = mb_strtolower($properties['county'] ?? '');
            $localadmin = mb_strtolower($properties['localadmin'] ?? '');

            // Stadtteile oder Bindestriche/Slashes aufsplitten (z.B. "gelenau/erzgebirge" -> ["gelenau", "erzgebirge"])
            $cityTokens = preg_split('#[/\\-\\s]+#u', $expectedCity);
            $matchedToken = false;
            foreach ($cityTokens as $tok) {
                $tok = trim((string)$tok);
                if (mb_strlen($tok) >= 3) {
                    if (str_contains($label, $tok) || str_contains($locality, $tok) || str_contains($county, $tok) || str_contains($localadmin, $tok)) {
                        $matchedToken = true;
                        break;
                    }
                }
            }
            if (!$matchedToken && !empty($cityTokens)) {
                return false;
            }
        }

        return true;
    }
}

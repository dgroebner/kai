<?php

namespace Kai\Tools\System;

use Kai\Tools\Shared\AI\GeminiClient;
use Kai\Tools\Shared\Log\Logger;
use Throwable;

class DailyWisdomService
{
    /**
     * Statischer Notfall-Puffer hochkarätiger Weisheiten, falls KI oder DB nicht erreichbar sind.
     */
    public const FALLBACK_WISDOMS = [
        'Konfuzius sagt: Heute ist ein guter Tag für einen guten Tag.',
        'Konfuzius sagt: Erst Kaffee, dann Weltrettung.',
        'Konfuzius sagt: Kleine Schritte bringen dich auch ans Ziel.',
        'Konfuzius sagt: Wer später aufräumt, hat länger was vom Chaos.',
        'Konfuzius sagt: Du schaffst mehr, als du gerade denkst.',
        'Konfuzius sagt: Schlaf ist schön, aber der Wecker kennt keine Gnade.',
        'Konfuzius sagt: Ein Lächeln am Morgen macht den Tag gleich leichter.',
        'Konfuzius sagt: Wahre Freunde teilen alles – außer den letzten Keks.',
        'Konfuzius sagt: Trau dich – aus Fehlern werden die besten Geschichten.',
        'Konfuzius sagt: Plan B hat zum Glück noch 25 andere Buchstaben.',
        'Konfuzius sagt: Mach heute etwas, worauf du abends stolz bist.',
        'Konfuzius sagt: Montags sollte man eigentlich noch im Schlafanzug bleiben.',
    ];

    private DailyWisdomRepository $repository;
    private GeminiClient $geminiClient;
    private Logger $logger;

    public function __construct(
        ?DailyWisdomRepository $repository = null,
        ?GeminiClient $geminiClient = null,
        ?Logger $logger = null
    ) {
        $this->repository = $repository ?? new DailyWisdomRepository();
        $this->geminiClient = $geminiClient ?? new GeminiClient();
        $this->logger = $logger ?? new Logger(14);
    }

    /**
     * Liefert die Weisheit für heute:
     * 1. Liegt bereits in der DB vor -> direkt zurückgeben.
     * 2. Fehlt noch -> On-the-Fly per KI generieren & persistieren (Lazy Evaluation).
     * 3. Schlägt die Generierung fehl -> Statischer Fallback ohne Blockieren der UI.
     */
    public function getWisdomForToday(bool $allowGenerateOnDemand = true): string
    {
        $today = date('Y-m-d');

        try {
            $existing = $this->repository->getByDate($today);
            if ($existing !== null && !empty($existing['content'])) {
                return (string)$existing['content'];
            }

            if ($allowGenerateOnDemand) {
                // Kurzer Timeout (8s) für synchrones Rendering im Browser
                $generated = $this->generateAndSaveWisdom($today, false, 8);
                if ($generated !== null && $generated !== '') {
                    return $generated;
                }
            }
        } catch (Throwable $e) {
            $this->logger->warn('DailyWisdomService: Fehler bei getWisdomForToday, nutze Notfall-Puffer.', [
                'error' => $e->getMessage()
            ]);
        }

        return $this->getFallbackWisdom($today);
    }

    /**
     * Prüft, ob für heute bereits eine Weisheit existiert, und generiert sie bei Bedarf (für Cronjobs).
     */
    public function ensureTodayWisdom(): ?string
    {
        $today = date('Y-m-d');
        $existing = $this->repository->getByDate($today);
        if ($existing !== null && !empty($existing['content'])) {
            return null;
        }

        return $this->generateAndSaveWisdom($today, false, 30);
    }

    /**
     * Erzeugt eine neue Weisheit via Gemini API unter Berücksichtigung der letzten N Tage
     * und persistiert sie in der Datenbank.
     */
    public function generateAndSaveWisdom(?string $date = null, bool $force = false, int $timeout = 30): ?string
    {
        $targetDate = $date ?? date('Y-m-d');

        if (!$force) {
            $existing = $this->repository->getByDate($targetDate);
            if ($existing !== null && !empty($existing['content'])) {
                return (string)$existing['content'];
            }
        }

        try {
            // Historie der letzten 30-60 Sprüche auslesen, um Redundanzen zu unterbinden
            $recentWisdoms = $this->repository->getRecentWisdomTexts(60);

            $systemInstruction = <<<SYS
Du bist ein gewitzter, moderner "Konfuzius" für die ganze Familie (Eltern und Kinder).
Deine Aufgabe ist es, für den heutigen Tag eine KURZE, knackige "Konfuzius sagt"-Weisheit zu verfassen.

KÜRZE & VOLLSTÄNDIGKEIT (OBERSTES GEBOT):
- Genau EIN vollständiger, grammatikalisch korrekter und prägnanter Satz nach "Konfuzius sagt:" (ideal: 6 bis 14 Wörter, höchstens ca. 100 Zeichen, mit Punkt oder Ausrufezeichen am Ende).
- Keine zwei Sätze, keine langen Nebensätze, keine abgebrochenen Satzfragmente. Muss auf einen kleinen Glückskeks-Zettel passen und sofort sitzen!

STIL-MIX & ABWECHSLUNG:
- Es gibt zwei Grundstimmungen: MOTIVIEREND (positiv, mutmachend, locker) und LUSTIG & FRECH (pointiert, schlagfertig, familiengerecht, ohne Vulgäres).
- Nutze für jeden Spruch genau die im Prompt vorgegebene Stimmung, das vorgegebene Thema und eine abwechslungsreiche Satzstruktur.

VERBOTENE KLISCHEES & SATZANFÄNGE:
- Beginne NIEMALS mit „Wer heute…“, „Wer morgens…“ oder „Wer früh…“!
- Vermeide das Thema „Aufstehen“ oder „aus dem Bett kommen“ komplett!
- Variiere die Satzanfänge (z. B. Imperativ, direkte „Du“-Ansprache, freche Beobachtung, Vergleich, Wortspiel) – keine immer gleichen „Wer …, der …“-Konstruktionen.

STRIKTE REGELN:
1. Format: Deine Antwort MUSS zwingend und ausnahmslos mit "Konfuzius sagt:" beginnen, gefolgt von genau EINEM vollständigen, kurzen Satz (6–14 Wörter, beendet mit Punkt oder Ausrufezeichen).
2. Strikte Vermeidung von Wiederholungen: Du darfst KEINESFALLS Themen, Metaphern, Redewendungen oder Pointen verwenden, die den unten aufgeführten vergangenen Sprüchen ähneln.
3. Ausgabeformat: Gib AUSSCHLIESSLICH den fertigen Text ohne zusätzliche Anführungszeichen, ohne Markdown-Fences, ohne Einleitungen und ohne Erklärungen aus.
SYS;

            $pastListText = '';
            if (!empty($recentWisdoms)) {
                $pastListText = "Bisherige Weisheiten der letzten Wochen (unbedingt thematische Überschneidungen und ähnliche Pointen vermeiden!):\n";
                foreach ($recentWisdoms as $idx => $past) {
                    $cleanPast = trim(str_replace(["\r", "\n"], ' ', $past));
                    $pastListText .= "- " . $cleanPast . "\n";
                }
            } else {
                $pastListText = "Es sind noch keine vergangenen Sprüche im Archiv vorhanden.\n";
            }

            $styles = [
                'MOTIVIEREND (positiv, mutmachend, locker – kein Kitsch)',
                'LUSTIG & FRECH (augenzwinkernd, schlagfertig, familiengerecht)',
            ];
            $topics = [
                'Kaffee, Kakao oder der erste Energiekick',
                'Schule, Lernen, Hausaufgaben oder Büroalltag',
                'Snacks, Kühlschrank und das letzte Stück Kuchen',
                'Handy-Akku, WLAN und verlegte Ladekabel',
                'Mut haben, Neues ausprobieren und über Fehler lachen',
                'Chaos im Zimmer, Aufräumen und kreative Unordnung',
                'Freunde, Zusammenhalt und kleine Gesten',
                'Geduld, Gelassenheit und tief durchatmen',
                'Musik, gute Laune und kleine Glücksmomente',
                'Ziele erreichen in kleinen, machbaren Schritten',
                'Wetter, graue Wolken und trotzdem Spaß haben',
                'Bewegung, Sport oder gemütlich auf der Couch',
                'Hund, Labrador, Gassi gehen und wedelnde Ruten',
            ];
            $structures = [
                'Direkte Aufforderung / Imperativ (z. B. mit „Mach…“, „Nimm…“, „Gönn…“, „Vergiss…“)',
                'Freche oder kluge Alltags-Beobachtung (ohne „Wer…“ am Anfang)',
                'Kurzer, bildhafter Vergleich',
                'Überraschende Pointe mit Gedankenstrich',
                'Direkte Ansprache in der „Du“-Form',
            ];

            $chosenStyle = $styles[random_int(0, count($styles) - 1)];
            $chosenTopic = $topics[random_int(0, count($topics) - 1)];
            $chosenStructure = $structures[random_int(0, count($structures) - 1)];

            $userPrompt = <<<PROMPT
{$pastListText}
Vorgaben für den heutigen Spruch ({$targetDate}):
- Stimmung: {$chosenStyle}
- Thema: {$chosenTopic}
- Satzform: {$chosenStructure}

Formuliere nun genau EINE neue, kurze und treffende Weisheit passend zu diesen Vorgaben.
Wichtig: Genau EIN vollständiger Satz mit Satzzeichen am Ende (ca. 6–14 Wörter nach "Konfuzius sagt:"). Nicht mit „Wer heute…“ oder „Wer morgens…“ beginnen und nichts übers Aufstehen schreiben. Die Antwort MUSS mit "Konfuzius sagt:" beginnen.
PROMPT;

            $response = $this->geminiClient->generate(
                prompt: $userPrompt,
                systemInstruction: $systemInstruction,
                temperature: 0.95,
                timeout: $timeout
            );

            $rawText = trim($response['text'] ?? '');
            if ($rawText === '') {
                $this->logger->warn('DailyWisdomService: Gemini lieferte eine leere Antwort.');
                return null;
            }

            $cleanedWisdom = $this->normalizeWisdomText($rawText);
            if ($cleanedWisdom === null) {
                $this->logger->warn('DailyWisdomService: Bereinigter Weisheitstext ungültig.', ['raw' => $rawText]);
                return null;
            }

            $saved = $this->repository->save($targetDate, $cleanedWisdom);
            if (!$saved) {
                $this->logger->error('DailyWisdomService: Konnte Weisheit nicht in DB speichern.', [
                    'date' => $targetDate,
                    'wisdom' => $cleanedWisdom
                ]);
                return null;
            }

            $this->logger->info('DailyWisdomService: Neue Weisheit erfolgreich generiert und gespeichert.', [
                'date' => $targetDate,
                'wisdom' => $cleanedWisdom
            ]);

            return $cleanedWisdom;
        } catch (Throwable $e) {
            $this->logger->error('DailyWisdomService: Fehler bei der KI-Generierung.', [
                'error' => $e->getMessage(),
                'date' => $targetDate
            ]);
            return null;
        }
    }

    /**
     * Normalisiert den Antworttext der KI:
     * - Entfernt umschließende Anführungszeichen und Markdown
     * - Stellt das Pflicht-Präfix "Konfuzius sagt: " sicher
     * - Prüft minimale Plausibilität
     */
    public function normalizeWisdomText(string $raw): ?string
    {
        $text = trim($raw);

        // Markdown-Code-Blöcke oder Sternchen entfernen
        $text = preg_replace('/^```[a-z]*\s*/i', '', $text);
        $text = preg_replace('/\s*```$/', '', $text);
        $text = str_replace(['**', '__'], '', $text);

        // Anführungszeichen am Anfang/Ende entfernen
        $text = trim($text, " \t\n\r\0\x0B\"'„“»«");

        // Präfix standardisieren
        if (preg_match('/^konfuzius\s+sagt\s*:?\s*/iu', $text, $matches)) {
            $body = ltrim(substr($text, strlen($matches[0])));
            $body = trim($body, " \t\n\r\0\x0B\"'„“»«");
        } else {
            $body = $text;
        }

        // Mehrfache Leerzeichen bereinigen
        $body = preg_replace('/\s+/', ' ', $body);

        // Plausibilitätsprüfung: Vollständiger Satz mit mindestens 4 Wörtern und Satzzeichen am Ende
        $words = preg_split('/\s+/u', $body, -1, PREG_SPLIT_NO_EMPTY);
        if (
            $body === ''
            || mb_strlen($body) < 20
            || count($words) < 4
            || !preg_match('/[.!?…]$/u', $body)
        ) {
            return null;
        }

        $text = 'Konfuzius sagt: ' . $body;
        if (mb_strlen($text) > 500) {
            return null;
        }

        return $text;
    }

    /**
     * Deterministische Auswahl eines Spruchs aus dem Notfall-Puffer basierend auf dem Datum.
     */
    public function getFallbackWisdom(?string $date = null): string
    {
        $targetDate = $date ?? date('Y-m-d');
        $timestamp = strtotime($targetDate);
        if ($timestamp === false) {
            $timestamp = time();
        }

        $dayOfYear = (int)date('z', $timestamp);
        $count = count(self::FALLBACK_WISDOMS);

        return self::FALLBACK_WISDOMS[$dayOfYear % $count];
    }
}

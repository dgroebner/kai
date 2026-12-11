<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Exception;
use Kai\Tools\Shared\AI\GeminiClient;
use Kai\Tools\Shared\Log\Logger;

/**
 * KI-Schreibhilfe für das Hunde-Tagebuch:
 * Korrigiert Rechtschreibung/Grammatik und formuliert Stichpunkte
 * in 1–2 kurze, natürlich klingende Sätze um – ohne etwas hinzuzudichten.
 */
class JournalAiService
{
    private GeminiClient $gemini;
    private Logger $logger;

    public function __construct(?GeminiClient $gemini = null, ?Logger $logger = null)
    {
        $this->gemini = $gemini ?? new GeminiClient();
        $this->logger = $logger ?? new Logger();
    }

    /**
     * Erstellt einen rechtschreibkorrigierten, natürlich formulierten Textvorschlag
     * sowie bei Bedarf einen kurzen Überschriften-Vorschlag.
     *
     * @param array<string, mixed>|null $profile
     * @return array{title: string, content: string}
     * @throws Exception
     */
    public function polishEntry(
        string $rawContent,
        ?string $rawTitle,
        string $entryDate,
        string $mood,
        ?array $profile
    ): array {
        $dogName = trim((string)($profile['name'] ?? 'unser Hund'));
        if ($dogName === '') {
            $dogName = 'unser Hund';
        }

        $genderHint = match ($profile['gender'] ?? 'unknown') {
            'female' => 'weiblich (Hündin, z. B. "unsere ' . $dogName . '")',
            'male' => 'männlich (Rüde, z. B. "unser ' . $dogName . '")',
            default => 'Geschlecht unbekannt',
        };

        $today = date('Y-m-d');
        $dateContext = ($entryDate === $today)
            ? 'Das Eintragsdatum ist HEUTE (' . date('d.m.Y') . '). Formulierungen mit "Heute ..." passen gut, wenn es sinnvoll ist.'
            : 'Das Eintragsdatum ist am ' . date('d.m.Y', strtotime($entryDate) ?: time()) . ' (nicht heute – verwende daher NICHT das Wort "Heute").';

        $moodLabels = [
            'happy' => 'Schöner Moment',
            'milestone' => 'Meilenstein',
            'adventure' => 'Abenteuer',
            'funny' => 'Lustig',
            'cuddle' => 'Kuschelzeit',
            'training' => 'Training',
        ];
        $moodLabel = $moodLabels[$mood] ?? 'Schöner Moment';
        $titleInput = trim((string)($rawTitle ?? ''));

        $prompt = <<<PROMPT
Verbessere den folgenden Entwurf für ein Familien-Hundetagebuch sprachlich und orthografisch.

KONTEXT:
- Hundename: {$dogName} ({$genderHint})
- {$dateContext}
- Kategorie: {$moodLabel}
- Bisherige Überschrift: "{$titleInput}"
- Rohentwurf des Nutzers (kann Stichpunkte oder Tipp-/Rechtschreibfehler enthalten):
"""
{$rawContent}
"""

STRENGE REGELN:
1. Korrigiere alle Rechtschreib-, Tipp- und Grammatikfehler.
2. Forme Stichpunkte in 1 bis maximal 2 kurze, klare, warmherzige Sätze (Familien-Perspektive "wir", falls passend).
3. WICHTIG: Bleibe strikt beim Kerninhalt des Rohentwurfs! Erfinde KEINE zusätzlichen Handlungen, Orte, Gefühle oder Details, die nicht im Entwurf stehen. Nicht ausschweifend schreiben!
4. Gib in `title` eine kurze, passende Überschrift (3–6 Wörter) zurück. Falls schon eine sinnvolle Überschrift angegeben wurde, korrigiere nur deren Rechtschreibung.
5. Gib ausschließlich valides JSON gemäß dem Schema zurück.
PROMPT;

        $responseSchema = [
            'type' => 'OBJECT',
            'properties' => [
                'title' => ['type' => 'STRING'],
                'content' => ['type' => 'STRING'],
            ],
            'required' => ['title', 'content'],
        ];

        $result = $this->gemini->generate(
            prompt: $prompt,
            jsonMode: true,
            responseSchema: $responseSchema,
            systemInstruction: 'Du bist ein einfühlsamer, präziser Lektor für ein deutsches Familien-Hundetagebuch. Halte Texte kurz, fehlerfrei und nah am Original.',
            temperature: 0.2,
            timeout: 30
        );

        if (!is_array($result) || empty($result['content'])) {
            $this->logger->error('JournalAiService: Keine gültige Antwort von Gemini erhalten.', [
                'http_code' => $this->gemini->getLastHttpCode(),
            ]);
            throw new Exception('KI-Vorschlag konnte gerade nicht erstellt werden. Bitte versuche es erneut.');
        }

        return [
            'title' => trim(mb_substr((string)($result['title'] ?? ''), 0, 160)),
            'content' => trim(mb_substr((string)$result['content'], 0, 4000)),
        ];
    }
}

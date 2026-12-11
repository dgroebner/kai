<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Kai\Tools\Shared\Db\Database;
use PDO;

/**
 * Repository für das Hunde-Tagebuch (schöne Momente, Meilensteine & Fotos).
 */
class JournalRepository
{
    private const ALLOWED_MOODS = ['happy', 'milestone', 'adventure', 'funny', 'cuddle', 'training'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * Liefert die Tagebuch-Einträge eines Hundes (neueste zuerst).
     *
     * @return array<int, array<string, mixed>>
     */
    public function getEntries(int $dogId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT *
             FROM dog_journal_entries
             WHERE dog_id = :dog_id
             ORDER BY entry_date DESC, id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([':dog_id' => $dogId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Liefert einen einzelnen Tagebuch-Eintrag.
     *
     * @return array<string, mixed>|null
     */
    public function getEntryById(int $entryId, int $dogId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM dog_journal_entries WHERE id = :id AND dog_id = :dog_id LIMIT 1'
        );
        $stmt->execute([':id' => $entryId, ':dog_id' => $dogId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Erstellt oder aktualisiert einen Tagebuch-Eintrag.
     *
     * @param array<string, mixed> $data
     */
    public function saveEntry(
        int $dogId,
        array $data,
        ?string $photoPath,
        ?string $authorEmail,
        ?string $authorName,
        ?int $entryId = null
    ): int {
        $entryDate = trim((string)($data['entry_date'] ?? date('Y-m-d')));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate) !== 1) {
            $entryDate = date('Y-m-d');
        }

        $title = trim((string)($data['title'] ?? ''));
        $titleVal = $title !== '' ? mb_substr($title, 0, 160) : null;

        $content = trim((string)($data['content'] ?? ''));
        $mood = in_array($data['mood'] ?? '', self::ALLOWED_MOODS, true)
            ? (string)$data['mood']
            : 'happy';

        if ($entryId !== null && $entryId > 0) {
            $stmt = $this->pdo->prepare(
                'UPDATE dog_journal_entries SET
                    entry_date = :entry_date,
                    title = :title,
                    content = :content,
                    mood = :mood,
                    photo_path = :photo_path
                 WHERE id = :id AND dog_id = :dog_id'
            );
            $stmt->execute([
                ':entry_date' => $entryDate,
                ':title' => $titleVal,
                ':content' => mb_substr($content, 0, 4000),
                ':mood' => $mood,
                ':photo_path' => $photoPath !== null && $photoPath !== '' ? basename($photoPath) : null,
                ':id' => $entryId,
                ':dog_id' => $dogId,
            ]);

            return $entryId;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO dog_journal_entries (
                dog_id, entry_date, title, content, mood, photo_path, author_email, author_name
            ) VALUES (
                :dog_id, :entry_date, :title, :content, :mood, :photo_path, :author_email, :author_name
            )'
        );
        $stmt->execute([
            ':dog_id' => $dogId,
            ':entry_date' => $entryDate,
            ':title' => $titleVal,
            ':content' => mb_substr($content, 0, 4000),
            ':mood' => $mood,
            ':photo_path' => $photoPath !== null && $photoPath !== '' ? basename($photoPath) : null,
            ':author_email' => $authorEmail !== null && $authorEmail !== '' ? mb_substr($authorEmail, 0, 180) : null,
            ':author_name' => $authorName !== null && $authorName !== '' ? mb_substr($authorName, 0, 120) : null,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Löscht einen Tagebuch-Eintrag aus der Datenbank.
     */
    public function deleteEntry(int $entryId, int $dogId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM dog_journal_entries WHERE id = :id AND dog_id = :dog_id');
        $stmt->execute([':id' => $entryId, ':dog_id' => $dogId]);

        return $stmt->rowCount() > 0;
    }
}

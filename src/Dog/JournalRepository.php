<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Kai\Tools\Shared\Db\Database;
use PDO;

/**
 * Repository für das Hunde-Tagebuch (schöne Momente, Meilensteine & bis zu 5 Fotos pro Eintrag).
 */
class JournalRepository
{
    public const MAX_PHOTOS_PER_ENTRY = 5;
    private const ALLOWED_MOODS = ['happy', 'milestone', 'adventure', 'funny', 'cuddle', 'training'];

    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * Liefert die Tagebuch-Einträge eines Hundes (neueste zuerst) inkl. zugehöriger Fotos.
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
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($entries)) {
            return [];
        }

        $entryIds = array_map(static fn(array $e): int => (int)$e['id'], $entries);
        $photosByEntry = $this->getPhotosForEntries($entryIds);

        foreach ($entries as &$entry) {
            $eid = (int)$entry['id'];
            $photos = $photosByEntry[$eid] ?? [];
            if (empty($photos) && !empty($entry['photo_path'])) {
                $photos = [[
                    'id' => 0,
                    'entry_id' => $eid,
                    'photo_path' => (string)$entry['photo_path'],
                    'sort_order' => 0,
                ]];
            }
            $entry['photos'] = $photos;
        }
        unset($entry);

        return $entries;
    }

    /**
     * Liefert einen einzelnen Tagebuch-Eintrag inkl. Fotos.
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

        if (!is_array($row)) {
            return null;
        }

        $photosByEntry = $this->getPhotosForEntries([$entryId]);
        $photos = $photosByEntry[$entryId] ?? [];
        if (empty($photos) && !empty($row['photo_path'])) {
            $photos = [[
                'id' => 0,
                'entry_id' => $entryId,
                'photo_path' => (string)$row['photo_path'],
                'sort_order' => 0,
            ]];
        }
        $row['photos'] = $photos;

        return $row;
    }

    /**
     * Liefert ein einzelnes Foto anhand seiner ID (mit Prüfung auf Zugehörigkeit zum Hund).
     *
     * @return array<string, mixed>|null
     */
    public function getPhotoById(int $photoId, int $dogId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*
             FROM dog_journal_photos p
             INNER JOIN dog_journal_entries e ON e.id = p.entry_id
             WHERE p.id = :photo_id AND e.dog_id = :dog_id
             LIMIT 1'
        );
        $stmt->execute([':photo_id' => $photoId, ':dog_id' => $dogId]);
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
        ?string $leadPhotoPath,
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
                ':photo_path' => $leadPhotoPath !== null && $leadPhotoPath !== '' ? basename($leadPhotoPath) : null,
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
            ':photo_path' => $leadPhotoPath !== null && $leadPhotoPath !== '' ? basename($leadPhotoPath) : null,
            ':author_email' => $authorEmail !== null && $authorEmail !== '' ? mb_substr($authorEmail, 0, 180) : null,
            ':author_name' => $authorName !== null && $authorName !== '' ? mb_substr($authorName, 0, 120) : null,
        ]);

        return (int)$this->pdo->lastInsertId();
    }

    /**
     * Ersetzt die Fotoliste eines Tagebuch-Eintrags in dog_journal_photos (max. 5).
     *
     * @param string[] $photoPaths
     */
    public function syncEntryPhotos(int $entryId, array $photoPaths): void
    {
        $del = $this->pdo->prepare('DELETE FROM dog_journal_photos WHERE entry_id = :entry_id');
        $del->execute([':entry_id' => $entryId]);

        $ins = $this->pdo->prepare(
            'INSERT INTO dog_journal_photos (entry_id, photo_path, sort_order)
             VALUES (:entry_id, :photo_path, :sort_order)'
        );

        $order = 0;
        foreach (array_slice($photoPaths, 0, self::MAX_PHOTOS_PER_ENTRY) as $path) {
            $clean = basename(trim($path));
            if ($clean === '') {
                continue;
            }
            $ins->execute([
                ':entry_id' => $entryId,
                ':photo_path' => $clean,
                ':sort_order' => $order++,
            ]);
        }

        $lead = !empty($photoPaths) ? basename(trim((string)$photoPaths[0])) : null;
        $upd = $this->pdo->prepare('UPDATE dog_journal_entries SET photo_path = :photo_path WHERE id = :id');
        $upd->execute([
            ':photo_path' => $lead !== '' ? $lead : null,
            ':id' => $entryId,
        ]);
    }

    /**
     * Löscht einen Tagebuch-Eintrag aus der Datenbank (dog_journal_photos per FK CASCADE).
     */
    public function deleteEntry(int $entryId, int $dogId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM dog_journal_entries WHERE id = :id AND dog_id = :dog_id');
        $stmt->execute([':id' => $entryId, ':dog_id' => $dogId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param int[] $entryIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function getPhotosForEntries(array $entryIds): array
    {
        $cleanIds = array_values(array_filter(array_map('intval', $entryIds), static fn(int $id): bool => $id > 0));
        if (empty($cleanIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT id, entry_id, photo_path, sort_order
             FROM dog_journal_photos
             WHERE entry_id IN ({$placeholders})
             ORDER BY sort_order ASC, id ASC"
        );
        $stmt->execute($cleanIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $eid = (int)$row['entry_id'];
            $grouped[$eid][] = [
                'id' => (int)$row['id'],
                'entry_id' => $eid,
                'photo_path' => (string)$row['photo_path'],
                'sort_order' => (int)$row['sort_order'],
            ];
        }

        return $grouped;
    }
}

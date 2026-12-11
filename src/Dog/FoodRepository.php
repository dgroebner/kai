<?php

declare(strict_types=1);

namespace Kai\Tools\Dog;

use Kai\Tools\Shared\Db\Database;
use PDO;
use Throwable;

/**
 * Repository für Futtersorten und die dazugehörigen strukturierten Fütterungstabellen.
 */
class FoodRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Database::getInstance()->getConnection();
    }

    /**
     * Liefert alle Futtersorten inkl. ihrer hinterlegten Rationszeilen.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAllFoods(): array
    {
        $stmt = $this->pdo->query(
            'SELECT * FROM dog_foods ORDER BY is_active DESC, name ASC, id ASC'
        );
        $foods = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        if (empty($foods)) {
            return [];
        }

        $rationStmt = $this->pdo->query(
            'SELECT * FROM dog_food_rations
             ORDER BY food_id ASC, sort_order ASC, min_age_months ASC, min_weight_kg ASC, id ASC'
        );
        $allRations = $rationStmt ? $rationStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $byFood = [];
        foreach ($allRations as $ration) {
            $fid = (int)$ration['food_id'];
            $byFood[$fid][] = $this->castRationRow($ration);
        }

        foreach ($foods as &$food) {
            $fid = (int)$food['id'];
            $food['id'] = $fid;
            $food['is_active'] = (int)$food['is_active'];
            $food['package_weight_g'] = $food['package_weight_g'] !== null ? (int)$food['package_weight_g'] : null;
            $food['rations'] = $byFood[$fid] ?? [];
        }
        unset($food);

        return $foods;
    }

    /**
     * Liefert eine einzelne Futtersorte inkl. Rationszeilen.
     *
     * @return array<string, mixed>|null
     */
    public function getFoodById(int $foodId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM dog_foods WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $foodId]);
        $food = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($food)) {
            return null;
        }

        $food['id'] = (int)$food['id'];
        $food['is_active'] = (int)$food['is_active'];
        $food['package_weight_g'] = $food['package_weight_g'] !== null ? (int)$food['package_weight_g'] : null;
        $food['rations'] = $this->getRationsForFood($foodId);

        return $food;
    }

    /**
     * Liefert alle Rationszeilen für ein Futter.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRationsForFood(int $foodId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM dog_food_rations
             WHERE food_id = :food_id
             ORDER BY sort_order ASC, min_age_months ASC, min_weight_kg ASC, id ASC'
        );
        $stmt->execute([':food_id' => $foodId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map([$this, 'castRationRow'], $rows);
    }

    /**
     * Speichert oder aktualisiert eine Futtersorte inkl. ihrer kompletten Rationstabelle
     * innerhalb einer Transaktion.
     *
     * @param array<string, mixed> $foodData
     * @param array<int, array<string, mixed>> $rations
     */
    public function saveFoodWithRations(array $foodData, array $rations, ?int $foodId = null): int
    {
        $allowedFoodTypes = ['dry', 'wet', 'barf', 'mixed'];
        $allowedStages = ['puppy', 'junior', 'adult', 'senior', 'all'];

        $manufacturer = trim((string)($foodData['manufacturer'] ?? ''));
        $name = trim((string)($foodData['name'] ?? ''));
        $foodType = in_array($foodData['food_type'] ?? '', $allowedFoodTypes, true)
            ? (string)$foodData['food_type']
            : 'dry';
        $lifeStage = in_array($foodData['life_stage'] ?? '', $allowedStages, true)
            ? (string)$foodData['life_stage']
            : 'puppy';
        $packageWeight = filter_var($foodData['package_weight_g'] ?? null, FILTER_VALIDATE_INT);
        $packageWeightG = ($packageWeight !== false && $packageWeight > 0) ? (int)$packageWeight : null;
        $isActive = isset($foodData['is_active']) ? ((int)!empty($foodData['is_active'])) : 1;
        $notes = trim((string)($foodData['notes'] ?? ''));

        $this->pdo->beginTransaction();
        try {
            if ($foodId !== null && $foodId > 0) {
                $stmt = $this->pdo->prepare(
                    'UPDATE dog_foods SET
                        manufacturer = :manufacturer,
                        name = :name,
                        food_type = :food_type,
                        life_stage = :life_stage,
                        package_weight_g = :package_weight_g,
                        is_active = :is_active,
                        notes = :notes
                     WHERE id = :id'
                );
                $stmt->execute([
                    ':manufacturer' => $manufacturer !== '' ? mb_substr($manufacturer, 0, 120) : null,
                    ':name' => mb_substr($name, 0, 160),
                    ':food_type' => $foodType,
                    ':life_stage' => $lifeStage,
                    ':package_weight_g' => $packageWeightG,
                    ':is_active' => $isActive,
                    ':notes' => $notes !== '' ? mb_substr($notes, 0, 2000) : null,
                    ':id' => $foodId,
                ]);
                $savedId = $foodId;
            } else {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO dog_foods (
                        manufacturer, name, food_type, life_stage, package_weight_g, is_active, notes
                    ) VALUES (
                        :manufacturer, :name, :food_type, :life_stage, :package_weight_g, :is_active, :notes
                    )'
                );
                $stmt->execute([
                    ':manufacturer' => $manufacturer !== '' ? mb_substr($manufacturer, 0, 120) : null,
                    ':name' => mb_substr($name, 0, 160),
                    ':food_type' => $foodType,
                    ':life_stage' => $lifeStage,
                    ':package_weight_g' => $packageWeightG,
                    ':is_active' => $isActive,
                    ':notes' => $notes !== '' ? mb_substr($notes, 0, 2000) : null,
                ]);
                $savedId = (int)$this->pdo->lastInsertId();
            }

            $delStmt = $this->pdo->prepare('DELETE FROM dog_food_rations WHERE food_id = :food_id');
            $delStmt->execute([':food_id' => $savedId]);

            $insStmt = $this->pdo->prepare(
                'INSERT INTO dog_food_rations (
                    food_id, min_age_months, max_age_months, min_weight_kg, max_weight_kg,
                    weight_basis, min_grams_per_day, max_grams_per_day, sort_order
                ) VALUES (
                    :food_id, :min_age_months, :max_age_months, :min_weight_kg, :max_weight_kg,
                    :weight_basis, :min_grams_per_day, :max_grams_per_day, :sort_order
                )'
            );

            $sortOrder = 0;
            foreach ($rations as $row) {
                $minGrams = filter_var($row['min_grams_per_day'] ?? null, FILTER_VALIDATE_INT);
                if ($minGrams === false || $minGrams <= 0) {
                    continue;
                }
                $maxGramsRaw = filter_var($row['max_grams_per_day'] ?? null, FILTER_VALIDATE_INT);
                $maxGrams = ($maxGramsRaw !== false && $maxGramsRaw >= $minGrams) ? (int)$maxGramsRaw : null;

                $weightBasis = ($row['weight_basis'] ?? 'current') === 'adult' ? 'adult' : 'current';

                $insStmt->execute([
                    ':food_id' => $savedId,
                    ':min_age_months' => $this->nullableDecimal($row['min_age_months'] ?? null),
                    ':max_age_months' => $this->nullableDecimal($row['max_age_months'] ?? null),
                    ':min_weight_kg' => $this->nullableDecimal($row['min_weight_kg'] ?? null),
                    ':max_weight_kg' => $this->nullableDecimal($row['max_weight_kg'] ?? null),
                    ':weight_basis' => $weightBasis,
                    ':min_grams_per_day' => (int)$minGrams,
                    ':max_grams_per_day' => $maxGrams,
                    ':sort_order' => $sortOrder++,
                ]);
            }

            $this->pdo->commit();

            return $savedId;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Löscht eine Futtersorte (inkl. Kaskade auf dog_food_rations).
     */
    public function deleteFood(int $foodId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM dog_foods WHERE id = :id');
        $stmt->execute([':id' => $foodId]);

        return $stmt->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function castRationRow(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'food_id' => (int)$row['food_id'],
            'min_age_months' => $row['min_age_months'] !== null ? (float)$row['min_age_months'] : null,
            'max_age_months' => $row['max_age_months'] !== null ? (float)$row['max_age_months'] : null,
            'min_weight_kg' => $row['min_weight_kg'] !== null ? (float)$row['min_weight_kg'] : null,
            'max_weight_kg' => $row['max_weight_kg'] !== null ? (float)$row['max_weight_kg'] : null,
            'weight_basis' => ($row['weight_basis'] ?? 'current') === 'adult' ? 'adult' : 'current',
            'min_grams_per_day' => (int)$row['min_grams_per_day'],
            'max_grams_per_day' => $row['max_grams_per_day'] !== null ? (int)$row['max_grams_per_day'] : null,
            'sort_order' => (int)$row['sort_order'],
        ];
    }

    private function nullableDecimal(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $normalized = str_replace(',', '.', trim((string)$value));
        $floatVal = filter_var($normalized, FILTER_VALIDATE_FLOAT);
        if ($floatVal === false || $floatVal < 0) {
            return null;
        }

        return round((float)$floatVal, 2);
    }
}

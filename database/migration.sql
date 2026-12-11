-- ==========================================================================
-- Migration: Bis zu 5 Fotos pro Tagebuch-Eintrag (dog_journal_photos)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `dog_journal_photos` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `entry_id` INT UNSIGNED NOT NULL,
    `photo_path` VARCHAR(255) NOT NULL,
    `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_djp_entry` (`entry_id`, `sort_order`, `id`),
    CONSTRAINT `fk_djp_entry` FOREIGN KEY (`entry_id`) REFERENCES `dog_journal_entries`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bestehende Einzel-Fotos idempotent in dog_journal_photos übernehmen
INSERT INTO `dog_journal_photos` (`entry_id`, `photo_path`, `sort_order`)
SELECT `id`, `photo_path`, 0
FROM `dog_journal_entries` e
WHERE `photo_path` IS NOT NULL
  AND `photo_path` <> ''
  AND NOT EXISTS (
      SELECT 1 FROM `dog_journal_photos` p
      WHERE p.`entry_id` = e.`id` AND p.`photo_path` = e.`photo_path`
  );

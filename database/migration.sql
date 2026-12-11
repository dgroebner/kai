-- ==========================================================================
-- Migration: Hunde-Tagebuch (dog_journal_entries) & separates Schreibrecht
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `dog_journal_entries` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dog_id` INT UNSIGNED NOT NULL,
    `entry_date` DATE NOT NULL,
    `title` VARCHAR(160) NULL,
    `content` TEXT NOT NULL,
    `mood` ENUM('happy', 'milestone', 'adventure', 'funny', 'cuddle', 'training') NOT NULL DEFAULT 'happy',
    `photo_path` VARCHAR(255) NULL,
    `author_email` VARCHAR(180) NULL,
    `author_name` VARCHAR(120) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_dje_dog_date` (`dog_id`, `entry_date`, `id`),
    CONSTRAINT `fk_dje_dog` FOREIGN KEY (`dog_id`) REFERENCES `dog_profiles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `group_permissions` (`group_id`, `permission`)
SELECT `id`, 'dog_journal_write' FROM `groups` WHERE `name` = 'Admin';

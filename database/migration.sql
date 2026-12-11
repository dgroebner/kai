-- ==========================================================================
-- Migration: Domain "Dog" (Hunde-Verwaltung, Welpen-Gewicht & KI-Futterplanung)
-- Ausgangsstand: Stand vor Implementierung des Moduls `dog`
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `dog_foods` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `manufacturer` VARCHAR(120) NULL,
    `name` VARCHAR(160) NOT NULL,
    `food_type` ENUM('dry', 'wet', 'barf', 'mixed') NOT NULL DEFAULT 'dry',
    `life_stage` ENUM('puppy', 'junior', 'adult', 'senior', 'all') NOT NULL DEFAULT 'puppy',
    `package_weight_g` INT UNSIGNED NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_dog_foods_active` (`is_active`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dog_food_rations` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `food_id` INT UNSIGNED NOT NULL,
    `min_age_months` DECIMAL(5,2) NULL,
    `max_age_months` DECIMAL(5,2) NULL,
    `min_weight_kg` DECIMAL(6,2) NULL,
    `max_weight_kg` DECIMAL(6,2) NULL,
    `weight_basis` ENUM('current', 'adult') NOT NULL DEFAULT 'current',
    `min_grams_per_day` INT UNSIGNED NOT NULL,
    `max_grams_per_day` INT UNSIGNED NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_dfr_food` (`food_id`, `sort_order`),
    CONSTRAINT `fk_dfr_food` FOREIGN KEY (`food_id`) REFERENCES `dog_foods`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dog_profiles` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(120) NOT NULL,
    `breed` VARCHAR(150) NULL,
    `birth_date` DATE NULL,
    `gender` ENUM('male', 'female', 'unknown') NOT NULL DEFAULT 'unknown',
    `neutered` TINYINT(1) NOT NULL DEFAULT 0,
    `coat_color` VARCHAR(120) NULL,
    `microchip_number` VARCHAR(64) NULL,
    `tasso_number` VARCHAR(64) NULL,
    `findefix_number` VARCHAR(64) NULL,
    `tax_tag_number` VARCHAR(64) NULL,
    `tax_tag_municipality` VARCHAR(120) NULL,
    `tax_tag_issued_at` DATE NULL,
    `tax_tag_image_path` VARCHAR(255) NULL,
    `vet_name` VARCHAR(150) NULL,
    `vet_phone` VARCHAR(64) NULL,
    `vet_address` VARCHAR(255) NULL,
    `emergency_vet_name` VARCHAR(150) NULL,
    `emergency_vet_phone` VARCHAR(64) NULL,
    `sitter_name` VARCHAR(150) NULL,
    `sitter_phone` VARCHAR(64) NULL,
    `health_notes` TEXT NULL,
    `expected_adult_weight_kg` DECIMAL(5,2) NULL,
    `meals_per_day` TINYINT UNSIGNED NOT NULL DEFAULT 4,
    `active_food_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_dog_profiles_food` (`active_food_id`),
    CONSTRAINT `fk_dog_profiles_food` FOREIGN KEY (`active_food_id`) REFERENCES `dog_foods`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dog_weights` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dog_id` INT UNSIGNED NOT NULL,
    `measured_at` DATE NOT NULL,
    `weight_kg` DECIMAL(5,2) NOT NULL,
    `note` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_dw_dog_date` (`dog_id`, `measured_at`, `id`),
    CONSTRAINT `fk_dw_dog` FOREIGN KEY (`dog_id`) REFERENCES `dog_profiles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dog_health_events` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dog_id` INT UNSIGNED NOT NULL,
    `event_type` ENUM('vaccination', 'tick_flea', 'deworming', 'medication', 'vet_visit', 'other') NOT NULL DEFAULT 'vaccination',
    `title` VARCHAR(160) NOT NULL,
    `product_name` VARCHAR(160) NULL,
    `batch_number` VARCHAR(80) NULL,
    `application_method` VARCHAR(80) NULL,
    `administered_at` DATE NOT NULL,
    `interval_days` INT UNSIGNED NULL,
    `next_due_at` DATE NULL,
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_dhe_dog_type` (`dog_id`, `event_type`, `next_due_at`),
    INDEX `idx_dhe_due` (`dog_id`, `next_due_at`),
    CONSTRAINT `fk_dhe_dog` FOREIGN KEY (`dog_id`) REFERENCES `dog_profiles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dog_insurances` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dog_id` INT UNSIGNED NOT NULL,
    `insurance_type` ENUM('liability', 'health', 'surgery', 'other') NOT NULL DEFAULT 'liability',
    `provider` VARCHAR(150) NOT NULL,
    `tariff_name` VARCHAR(150) NULL,
    `policy_number` VARCHAR(100) NULL,
    `deductible` VARCHAR(80) NULL,
    `coverage_amount` VARCHAR(100) NULL,
    `emergency_hotline` VARCHAR(64) NULL,
    `bank_contract_id` INT UNSIGNED NULL,
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_di_dog` (`dog_id`, `insurance_type`),
    INDEX `idx_di_contract` (`bank_contract_id`),
    CONSTRAINT `fk_di_dog` FOREIGN KEY (`dog_id`) REFERENCES `dog_profiles`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_di_contract` FOREIGN KEY (`bank_contract_id`) REFERENCES `bank_contracts`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Berechtigungen für die Admin-Gruppe (idempotent)
INSERT IGNORE INTO `group_permissions` (`group_id`, `permission`)
SELECT `id`, 'dog_read' FROM `groups` WHERE `name` = 'Admin';

INSERT IGNORE INTO `group_permissions` (`group_id`, `permission`)
SELECT `id`, 'dog_write' FROM `groups` WHERE `name` = 'Admin';

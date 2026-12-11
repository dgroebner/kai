-- ==========================================================================
-- Migration: Erweiterte Versicherungsfelder & Historie (dog_insurances)
-- ==========================================================================

ALTER TABLE `dog_insurances`
    MODIFY COLUMN `provider` VARCHAR(150) NULL,
    ADD COLUMN `status` ENUM('active', 'cancelled', 'ended') NOT NULL DEFAULT 'active' AFTER `insurance_type`,
    ADD COLUMN `start_date` DATE NULL AFTER `policy_number`,
    ADD COLUMN `end_date` DATE NULL AFTER `start_date`,
    ADD COLUMN `monthly_premium` DECIMAL(8,2) NULL AFTER `end_date`;

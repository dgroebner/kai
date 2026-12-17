-- ==========================================================================
-- Migration: EU-Heimtierausweis-Nummer im Hundeprofil (dog_profiles)
-- ==========================================================================

ALTER TABLE `dog_profiles`
    ADD COLUMN `eu_pet_passport_number` VARCHAR(64) NULL AFTER `microchip_number`;

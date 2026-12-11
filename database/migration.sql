-- ==========================================================================
-- Migration: Tierarzt-Webseite im Hundeprofil (dog_profiles.vet_website)
-- ==========================================================================

ALTER TABLE `dog_profiles`
    ADD COLUMN `vet_website` VARCHAR(255) NULL AFTER `vet_address`;

UPDATE `dog_profiles`
SET `vet_website` = 'https://tierarzt-holzhausen.de/'
WHERE `vet_website` IS NULL;

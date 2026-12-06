-- Migration: Dynamischer Stromtarif (Börsenstrompreise & Tarif-Parameter)
-- Basiert auf dem Stand von database/schema.sql

CREATE TABLE IF NOT EXISTS `pv_spot_prices` (
    `slot_start` DATETIME NOT NULL PRIMARY KEY,
    `slot_end` DATETIME NOT NULL,
    `price_eur_mwh` DECIMAL(10, 4) NOT NULL,
    `resolution_min` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    `source` VARCHAR(32) NOT NULL DEFAULT 'energy-charts',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_pv_spot_prices_end` (`slot_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `label`) VALUES
('dynamic_tariff_fixed_fee_net_kwh', '0.1500', 'Dynamischer Tarif: Fixblock Netzentgelte/Abgaben/Aufschlag netto (€/kWh)'),
('dynamic_tariff_vat_pct', '19', 'Dynamischer Tarif: Mehrwertsteuer (%)'),
('dynamic_tariff_wallbox_kw', '11.0', 'Dynamischer Tarif: Max. Wallbox-Ladeleistung (kW)'),
('dynamic_tariff_ev_window_h', '14', 'Dynamischer Tarif: E-Auto Verschiebefenster (Stunden)'),
('dynamic_tariff_dishwasher_kwh', '1.2', 'Dynamischer Tarif: Geschirrspüler Energiebedarf je Spülgang (kWh)'),
('dynamic_tariff_dishwasher_min_advantage_ct', '2.0', 'Dynamischer Tarif: Mindest-Preisvorteil Geschirrspüler (ct/Spülgang)');

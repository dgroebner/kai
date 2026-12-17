-- Schema for PV charging management
CREATE TABLE IF NOT EXISTS `pv_forecast_hourly` (
    `forecast_time` DATETIME PRIMARY KEY,
    `watts` INT NOT NULL,
    `watt_hours` INT NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS `pv_forecast_daily` (
    `forecast_date` DATE PRIMARY KEY,
    `watt_hours_day` INT NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `real_watt_hours_day` INT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pv_telemetry (
                              id INT AUTO_INCREMENT PRIMARY KEY,
                              last_update DATETIME,
                              system_flag INT,
                              comm_status INT,
                              battery_status INT,
                              pv_power_w INT,
                              yield_daily_kwh DECIMAL(6,2),
                              yield_total_kwh DECIMAL(10,2),
                              battery_soc_pct INT,
                              battery_soh_pct INT,
                              battery_power_w INT,
                              battery_voltage_v DECIMAL(5,1),
                              battery_current_a DECIMAL(5,1),
                              battery_temp_c DECIMAL(4,1),
                              battery_max_charge_a DECIMAL(5,1),
                              battery_max_discharge_a DECIMAL(5,1),
                              battery_energy_in_kwh DECIMAL(8,2),
                              battery_energy_out_kwh DECIMAL(8,2),
                              grid_p1_w DECIMAL(8,2),
                              grid_p2_w DECIMAL(8,2),
                              grid_p3_w DECIMAL(8,2),
                              grid_total_w DECIMAL(8,2),
                              house_load_w DECIMAL(8,2),
                              INDEX idx_pv_telemetry_last_update (last_update)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pv_live LIKE pv_telemetry;
ALTER TABLE pv_live MODIFY id INT NOT NULL;

CREATE TABLE IF NOT EXISTS `pv_spot_prices` (
    `slot_start` DATETIME NOT NULL PRIMARY KEY,
    `slot_end` DATETIME NOT NULL,
    `price_eur_mwh` DECIMAL(10, 4) NOT NULL,
    `resolution_min` SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    `source` VARCHAR(32) NOT NULL DEFAULT 'energy-charts',
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_pv_spot_prices_end` (`slot_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Schema for VW ID.Buzz Car Telemetry

CREATE TABLE IF NOT EXISTS `vehicle_state` (
    `vin` VARCHAR(17) PRIMARY KEY,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `car_captured_at` DATETIME NOT NULL,
    `soc_percent` INT NOT NULL,
    `target_soc` INT NOT NULL,
    `charge_power_kw` DECIMAL(5, 2) NOT NULL,
    `charging_state` VARCHAR(50) NOT NULL,
    `plug_connected` TINYINT(1) NOT NULL,
    `is_locked` TINYINT(1) NOT NULL,
    `mileage_km` INT NOT NULL,
    `range_km` INT NOT NULL,
    `outdoor_temp_c` DECIMAL(4, 1) NOT NULL,
    `latitude` DECIMAL(10, 7) DEFAULT NULL,
    `longitude` DECIMAL(10, 7) DEFAULT NULL,
    `estimated_finish_at` datetime DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vehicle_telemetry_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `vin` VARCHAR(17) NOT NULL,
    `timestamp` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `car_captured_at` DATETIME NOT NULL,
    `soc_percent` INT NOT NULL,
    `charge_power_kw` DECIMAL(5, 2) NOT NULL,
    `range_km` INT NOT NULL,
    `mileage_km` INT NOT NULL,
    `outdoor_temp_c` DECIMAL(4, 1) NOT NULL,
    `latitude` DECIMAL(10, 7) DEFAULT NULL,
    `longitude` DECIMAL(10, 7) DEFAULT NULL,
    `raw_payload` LONGTEXT NOT NULL,
    INDEX `idx_vin_timestamp` (`vin`, `timestamp`),
    UNIQUE KEY `uq_vin_car_captured_at` (`vin`, `car_captured_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: BANKING & FINANZEN
-- ==========================================================================

-- 1. Stammdaten für Konten (Giro, Tagesgeld, Kreditkarte, etc.)
CREATE TABLE IF NOT EXISTS bank_accounts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_name VARCHAR(100) NOT NULL,
    bank_name VARCHAR(100) NOT NULL,
    account_type ENUM('checking', 'savings', 'credit_card', 'other') NOT NULL DEFAULT 'checking',
    iban VARCHAR(34) NULL,
    currency VARCHAR(3) NOT NULL DEFAULT 'EUR',
    current_balance DECIMAL(12, 2) DEFAULT NULL,
    api_credentials TEXT DEFAULT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
	updated_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Girokonto Transaktionen (CSV-Imports, E-Mail-Import & API)
CREATE TABLE IF NOT EXISTS bank_giro_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED DEFAULT NULL,
--    tx_hash VARCHAR(64) NOT NULL,
    transaction_id VARCHAR(100) NOT NULL,
    booking_date DATE NOT NULL,
    valuta_date DATE NOT NULL,
    type VARCHAR(100) NULL,
    remitter VARCHAR(100) NULL,
    debitor  VARCHAR(100) NULL,
    creditor VARCHAR(100) NULL,
    end_to_end_reference VARCHAR(50) NULL,
    dc_creditor_id VARCHAR(50) NULL,
    dc_mandate_id VARCHAR(50) NULL,
    remittance_info TEXT NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    matched_rule_id INT NULL,
    contract_id INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_account_transaction (account_id, transaction_id),
    FOREIGN KEY (account_id) REFERENCES bank_accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (matched_rule_id) REFERENCES bank_tag_rules(id) ON DELETE SET NULL,
    FOREIGN KEY (contract_id) REFERENCES bank_contracts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Kreditkarten-Kategorien (bestehend für Visa-Abrechnungen)
CREATE TABLE IF NOT EXISTS bank_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Kopfdaten der Kreditkarten-Monatsabrechnung (Visa PDF)
CREATE TABLE IF NOT EXISTS bank_cc_statements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    account_id INT UNSIGNED NOT NULL,
    statement_date DATE NOT NULL,
    due_date DATE NULL,
    total_amount DECIMAL(10, 2) NOT NULL,
    pdf_filename VARCHAR(255) NULL,
    reference_iban_suffix VARCHAR(8) NULL,
    bank_transaction_id INT NULL, 
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (account_id) REFERENCES bank_accounts(id) ON DELETE CASCADE,
    FOREIGN KEY (bank_transaction_id) REFERENCES bank_giro_transactions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Einzelpositionen der Kreditkartenabrechnung
CREATE TABLE IF NOT EXISTS bank_cc_transactions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    statement_id INT UNSIGNED NOT NULL,
    booking_date DATE NOT NULL,
    valuta_date DATE NULL,
    card_number_suffix VARCHAR(8) NULL,
    merchant_name VARCHAR(255) NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    category_id INT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (statement_id) REFERENCES bank_cc_statements(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Universelle Tags & Zuordnungen (Girokonto)
CREATE TABLE IF NOT EXISTS bank_tags (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) NOT NULL UNIQUE,
    color VARCHAR(7) DEFAULT '#3b82f6',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_transaction_tags (
    transaction_id INT NOT NULL,
    tag_id INT NOT NULL,
    PRIMARY KEY (transaction_id, tag_id),
    FOREIGN KEY (transaction_id) REFERENCES bank_giro_transactions(id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES bank_tags(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Regel-Gedächtnis für Girokonto Vorkategorisierung
CREATE TABLE IF NOT EXISTS bank_tag_rules (
    id INT AUTO_INCREMENT PRIMARY KEY,
    payee_pattern VARCHAR(100) NULL,
    text_pattern VARCHAR(100) NULL,
    tag_ids JSON NOT NULL,
    priority INT DEFAULT 10,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Verträge, Abos, Abgaben und Kredite
CREATE TABLE IF NOT EXISTS bank_contracts (
                                              id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                                              name VARCHAR(255) NOT NULL,
    direction ENUM('expense', 'income') NOT NULL DEFAULT 'expense',
    type ENUM('vertrag', 'abo', 'abgabe', 'kredit', 'arbeitsvertrag', 'kindergeld', 'unterhalt') NOT NULL DEFAULT 'vertrag',
    status ENUM('aktiv', 'pausiert', 'gekuendigt', 'beendet') NOT NULL DEFAULT 'aktiv',

    -- Identifikation aus Buchungen
    auftraggeber VARCHAR(255) NULL,
    mandatsnummer VARCHAR(100) NULL,
    iban VARCHAR(34) NULL,

    -- Finanzielle Details & Rhythmus
    betrag DECIMAL(10, 2) NOT NULL,
    frequenz ENUM('monatlich', 'vierteljaehrlich', 'halbjaehrlich', 'jaehrlich', 'einmalig') NOT NULL DEFAULT 'monatlich',
    faelligkeitstag TINYINT UNSIGNED NULL,
    variabel TINYINT(1) NOT NULL DEFAULT 0,

    -- Zeitfenster & Prognose
    start_datum DATE NULL,
    end_datum DATE NULL,

    -- Verknüpfung zu bestehenden Kategorien
    category_id INT NULL,

    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    FOREIGN KEY (category_id) REFERENCES bank_categories(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Regeln zur automatischen/manuellen Zuordnung von Buchungen zu Verträgen
CREATE TABLE IF NOT EXISTS bank_contract_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contract_id INT UNSIGNED NOT NULL,
    mandate_pattern VARCHAR(100) NULL DEFAULT NULL,
    creditor_id_pattern VARCHAR(100) NULL DEFAULT NULL,
    payee_pattern VARCHAR(255) NULL DEFAULT NULL,
    text_pattern VARCHAR(255) NULL DEFAULT NULL,
    pattern_type ENUM('regex', 'exact_match', 'substring') NULL DEFAULT 'substring',
    pattern_value VARCHAR(255) NULL DEFAULT NULL,
    priority INT NOT NULL DEFAULT 10,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    FOREIGN KEY (contract_id) REFERENCES bank_contracts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Persistierte Standardisierte KI-Finanzreports
CREATE TABLE IF NOT EXISTS bank_financial_reports (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    period_type ENUM('month', 'year') NOT NULL,
    period_target VARCHAR(10) NOT NULL,
    period_reference VARCHAR(20) NOT NULL,
    aggregated_data LONGTEXT NOT NULL,
    ai_analysis LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_period (period_type, period_target)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE IF NOT EXISTS `activity_log` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `event_type` VARCHAR(50) NOT NULL,
  `message` VARCHAR(255) NOT NULL,
  `link_url` VARCHAR(255) DEFAULT NULL,
  `entity_id` INT DEFAULT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_event_type` (`event_type`),
  INDEX `idx_is_read` (`is_read`),
  INDEX `idx_created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kb_receipts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `bank_giro_transaction_id` INT NULL DEFAULT NULL,
  `bank_cc_transaction_id` INT UNSIGNED NULL DEFAULT NULL,
  `contract_id` INT UNSIGNED NULL DEFAULT NULL,
  `shopping_session_id` INT NULL DEFAULT NULL,
  `file_hash` varchar(64) DEFAULT NULL,
  `store` varchar(255) NOT NULL,
  `purchase_date` date NOT NULL,
  `total` decimal(10,2) NOT NULL,
  `invoice_number` varchar(100) DEFAULT NULL,
  `due_date` date DEFAULT NULL,
  `billing_period` varchar(100) DEFAULT NULL,
  `document_type` varchar(50) NOT NULL DEFAULT 'receipt',
  `meta_data` json DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_file_hash` (`file_hash`),
  FOREIGN KEY (`bank_giro_transaction_id`) REFERENCES `bank_giro_transactions`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`bank_cc_transaction_id`) REFERENCES `bank_cc_transactions`(`id`) ON DELETE SET NULL,
  FOREIGN KEY (`contract_id`) REFERENCES `bank_contracts`(`id`) ON DELETE SET NULL,
  INDEX `idx_shopping_session_id` (`shopping_session_id`),
  INDEX `idx_contract_id` (`contract_id`),
  INDEX `idx_document_type` (`document_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `postbox_sync_log` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `file_hash` VARCHAR(64) NOT NULL,
  `source_channel` VARCHAR(30) NOT NULL DEFAULT 'IMAP',
  `original_filename` VARCHAR(255) NULL,
  `dispatched_filename` VARCHAR(255) NOT NULL,
  `postbox_tag` VARCHAR(100) NOT NULL,
  `dispatched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` ENUM('SUCCESS', 'FAILED') NOT NULL DEFAULT 'SUCCESS',
  `error_message` TEXT NULL,
  INDEX `idx_postbox_file_hash` (`file_hash`),
  INDEX `idx_postbox_tag` (`postbox_tag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `kb_items` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `receipt_id` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `quantity` decimal(10,3) NOT NULL DEFAULT 1.000,
  `unit_price` decimal(10,2) NOT NULL,
  `total_price` decimal(10,2) NOT NULL,
  `category` varchar(100) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `receipt_id` (`receipt_id`),
  KEY `idx_category` (`category`),
  CONSTRAINT `kb_items_ibfk_1` FOREIGN KEY (`receipt_id`) REFERENCES `kb_receipts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS `kb_off_products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_key` varchar(255) NOT NULL,
  `search_term` varchar(255) NOT NULL,
  `status` enum('pending','completed','not_found','failed') NOT NULL DEFAULT 'pending',
  `code` varchar(64) DEFAULT NULL,
  `product_name` varchar(255) DEFAULT NULL,
  `brands` varchar(255) DEFAULT NULL,
  `quantity` varchar(100) DEFAULT NULL,
  `nutriscore_grade` varchar(10) DEFAULT NULL,
  `image_url` text DEFAULT NULL,
  `confidence` DECIMAL(3,2) NULL DEFAULT NULL COMMENT 'Aehnlichkeits-Score (0.00-1.00)',
  `categories` text DEFAULT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `last_queried_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT current_timestamp(),
  `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_product_key` (`product_key`),
  INDEX `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key` VARCHAR(100) PRIMARY KEY,
    `setting_value` TEXT NOT NULL,
	`label` VARCHAR(100) NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `label`) VALUES
('home_address', 'Zuhause', 'Heimatadresse (Text)'),
('home_latitude', '51.2956492', 'Breitengrad Zuhause (GPS)'),
('home_longitude', '12.4541829', 'Längengrad Zuhause (GPS)'),
('home_geofence_radius_m', '200', 'Heim-Geofence Radius (Meter)'),
('grid_import_price_kwh', '0.2689', 'Netzbezugspreis Strom (€/kWh)'),
('grid_export_price_kwh', '0.06', 'Einspeisevergütung Strom (€/kWh)'),
('trip_calendar_allowed_senders', '', 'Erlaubte Kalender-Absender für Reisen (kommagetrennt)'),
('trip_calendar_auto_accept', '1', 'Termineinladungen für Reisen automatisch bestätigen (1/0)'),
('dynamic_tariff_fixed_fee_net_kwh', '0.1500', 'Dynamischer Tarif: Fixblock Netzentgelte/Abgaben/Aufschlag netto (€/kWh)'),
('dynamic_tariff_vat_pct', '19', 'Dynamischer Tarif: Mehrwertsteuer (%)'),
('dynamic_tariff_wallbox_kw', '11.0', 'Dynamischer Tarif: Max. Wallbox-Ladeleistung (kW)'),
('dynamic_tariff_ev_window_h', '14', 'Dynamischer Tarif: E-Auto Verschiebefenster (Stunden)'),
('dynamic_tariff_dishwasher_kwh', '1.2', 'Dynamischer Tarif: Geschirrspüler Energiebedarf je Spülgang (kWh)'),
('dynamic_tariff_dishwasher_min_advantage_ct', '2.0', 'Dynamischer Tarif: Mindest-Preisvorteil Geschirrspüler (ct/Spülgang)');


-- ==========================================================================
-- DOMAIN: USER PROFILES & NOTIFICATIONS (Benutzer & Benachrichtigungen)
-- ==========================================================================


CREATE TABLE IF NOT EXISTS `user_profiles` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_email` VARCHAR(255) NOT NULL UNIQUE,
    `notification_preferences` JSON DEFAULT NULL,
    `briefing_preferences` JSON DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_user_email` (`user_email`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `push_subscriptions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_email` VARCHAR(255) NOT NULL,
    `endpoint`   VARCHAR(2048) NOT NULL,
    `p256dh`     VARCHAR(512) NOT NULL,
    `auth`       VARCHAR(256) NOT NULL,
    `user_agent` VARCHAR(512) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_push_user_email` (`user_email`),
    UNIQUE KEY `uq_push_endpoint` (`endpoint`(500))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: EINKAUFSLISTE (Intelligente Einkaufsliste mit 2-Märkte-Splitting)
-- ==========================================================================

-- 1. Markt- und Gang-Sortierung
CREATE TABLE IF NOT EXISTS `market_categories` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `market` VARCHAR(50) NOT NULL,
    `category_name` VARCHAR(100) NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_market_cat` (`market`, `category_name`),
    INDEX `idx_market_sort` (`market`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Initial-Gänge (Einheitlich für Rewe & Globus) eintragen, sofern die Tabelle leer ist
INSERT IGNORE INTO `market_categories` (`market`, `category_name`, `sort_order`) VALUES
('Rewe', 'Brot & Backwaren', 10),
('Rewe', 'Obst & Gemüse', 20),
('Rewe', 'Frischetheke (Fleisch & Wurst, Käse)', 30),
('Rewe', 'Molkereiprodukte & Eier', 40),
('Rewe', 'Gewürze, Öle & Fertiggerichte', 50),
('Rewe', 'Müsli, Brotaufstriche & Kaffee/Tee', 60),
('Rewe', 'Nudeln & Reis', 65),
('Rewe', 'Konserven', 70),
('Rewe', 'Süßwaren & Knabberartikel', 80),
('Rewe', 'Drogerie', 90),
('Rewe', 'Haushalt', 100),
('Rewe', 'Getränke', 110),
('Rewe', 'Spirituosen', 115),
('Rewe', 'Tiefkühlkost', 120),
('Rewe', 'Sonstiges', 130),
('Globus', 'Brot & Backwaren', 10),
('Globus', 'Obst & Gemüse', 20),
('Globus', 'Frischetheke (Fleisch & Wurst, Käse)', 30),
('Globus', 'Molkereiprodukte & Eier', 40),
('Globus', 'Gewürze, Öle & Fertiggerichte', 50),
('Globus', 'Müsli, Brotaufstriche & Kaffee/Tee', 60),
('Globus', 'Nudeln & Reis', 65),
('Globus', 'Konserven', 70),
('Globus', 'Süßwaren & Knabberartikel', 80),
('Globus', 'Drogerie', 90),
('Globus', 'Haushalt', 100),
('Globus', 'Getränke', 110),
('Globus', 'Spirituosen', 115),
('Globus', 'Tiefkühlkost', 120),
('Globus', 'Sonstiges', 130);

-- 2. Artikelstamm & Markt-Zuordnung (Lernendes System)
CREATE TABLE IF NOT EXISTS `product_master` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(255) NOT NULL,
    `custom_label` VARCHAR(255) NULL DEFAULT NULL,
    `preferred_market` VARCHAR(50) NOT NULL DEFAULT 'Rewe',
    `default_category` VARCHAR(100) NULL,
    `default_unit` VARCHAR(50) DEFAULT 'Stück',
    `avg_interval_days` DECIMAL(5, 1) NULL,
    `last_purchased_at` DATE NULL,
    `holiday_factor` DECIMAL(3, 2) NOT NULL DEFAULT 1.00,
    `is_ignored` TINYINT(1) NOT NULL DEFAULT 0,
    `offer_search_term` VARCHAR(150) NULL DEFAULT NULL,
    `offers_checked_at` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_product_name` (`name`),
    INDEX `idx_preferred_market` (`preferred_market`),
    INDEX `idx_last_purchased` (`last_purchased_at`),
    INDEX `idx_is_ignored` (`is_ignored`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Aktive Einkaufsliste
CREATE TABLE IF NOT EXISTS `shopping_list_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_id` INT NULL,
    `name` VARCHAR(255) NOT NULL,
    `quantity` DECIMAL(8, 2) NOT NULL DEFAULT 1.00,
    `unit` VARCHAR(50) NULL DEFAULT 'Stück',
    `market` VARCHAR(50) NOT NULL DEFAULT 'Rewe',
    `category` VARCHAR(100) NULL,
    `note` VARCHAR(255) NULL,
    `is_spontaneous` TINYINT(1) NOT NULL DEFAULT 0,
    `source` ENUM('manual', 'suggestion', 'recipe', 'spontaneous') NOT NULL DEFAULT 'manual',
    `is_checked` TINYINT(1) NOT NULL DEFAULT 0,
    `checked_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`product_id`) REFERENCES `product_master`(`id`) ON DELETE SET NULL,
    INDEX `idx_market_checked` (`market`, `is_checked`),
    INDEX `idx_checked` (`is_checked`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Aktive Einkaufs-Sessions
CREATE TABLE IF NOT EXISTS `shopping_sessions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `session_type` ENUM('wocheneinkauf', 'spontaneinkauf') NOT NULL DEFAULT 'wocheneinkauf',
    `status` ENUM('active', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `completed_at` DATETIME NULL,
    `notes` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_status` (`status`),
    INDEX `idx_started_at` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Historisierte Artikel abgeschlossener Einkäufe (Session Items)
CREATE TABLE IF NOT EXISTS `shopping_session_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `session_id` INT NOT NULL,
    `product_id` INT NULL,
    `name` VARCHAR(255) NOT NULL,
    `quantity` DECIMAL(8, 2) NOT NULL DEFAULT 1.00,
    `unit` VARCHAR(50) NULL DEFAULT 'Stück',
    `market` VARCHAR(50) NOT NULL DEFAULT 'Rewe',
    `category` VARCHAR(100) NULL,
    `is_spontaneous` TINYINT(1) NOT NULL DEFAULT 0,
    `checked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`session_id`) REFERENCES `shopping_sessions`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`product_id`) REFERENCES `product_master`(`id`) ON DELETE SET NULL,
    INDEX `idx_session_id` (`session_id`),
    INDEX `idx_product_id` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. eBon-Produktzuordnung (Mapping: Rohname aus Kassenbon → Master-Artikel)
CREATE TABLE IF NOT EXISTS `ebon_product_mappings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ebon_name` VARCHAR(255) NOT NULL COMMENT 'Rohname aus dem Kassenbon (kb_items.name)',
    `product_master_id` INT NULL DEFAULT NULL COMMENT 'Zugewiesener Master-Artikel (NULL = ignoriert)',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_ebon_name` (`ebon_name`),
    FOREIGN KEY (`product_master_id`) REFERENCES `product_master`(`id`) ON DELETE CASCADE,
    INDEX `idx_product_master_id` (`product_master_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Gecachte Supermarkt-Angebote (Marktguru API) für Master-Artikel
CREATE TABLE IF NOT EXISTS `shopping_product_offers` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `product_master_id` INT NOT NULL,
    `external_offer_id` VARCHAR(64) NOT NULL COMMENT 'Eindeutige Angebots-ID von Marktguru',
    `leaflet_flight_id` VARCHAR(64) NULL COMMENT 'Prospekt-Ausgabe-ID zur Filial-Verifikation',
    `market` ENUM('Rewe', 'Globus') NOT NULL DEFAULT 'Rewe' COMMENT 'Normalisierter Markt',
    `brand_name` VARCHAR(150) NULL COMMENT 'Marke aus brand.name (z.B. Meggle)',
    `product_title` VARCHAR(255) NOT NULL COMMENT 'Produktname aus product.name',
    `description` VARCHAR(500) NULL COMMENT 'Mengen/Sorten-Details aus description',
    `unit_size` VARCHAR(60) NULL COMMENT 'Extrahierte Packungsgröße (z.B. 250 g)',
    `price` DECIMAL(8, 2) NOT NULL COMMENT 'Aktueller Angebotspreis',
    `old_price` DECIMAL(8, 2) NULL COMMENT 'Streichpreis / UVP falls vorhanden',
    `reference_price` VARCHAR(100) NULL COMMENT 'Grundpreis (z.B. 1 kg = 7,16 €)',
    `normalized_ref_price` DECIMAL(8, 2) NULL COMMENT 'Numerischer Grundpreis zum Vergleich',
    `is_preferred_brand` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Marke aus eBon-Historie bekannt',
    `valid_from` DATE NULL,
    `valid_to` DATE NOT NULL,
    `is_dismissed` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = Vom Nutzer als unpassend markiert',
    `fetched_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_product_offer_market` (`product_master_id`, `external_offer_id`, `market`),
    FOREIGN KEY (`product_master_id`) REFERENCES `product_master`(`id`) ON DELETE CASCADE,
    INDEX `idx_valid_to` (`valid_to`),
    INDEX `idx_product_valid` (`product_master_id`, `is_dismissed`, `valid_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Sächsische Schulferien (zur automatischen Anpassung von Bedarfs- und Mengenvorschlägen)
CREATE TABLE IF NOT EXISTS `school_holidays` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `state_code` VARCHAR(10) NOT NULL DEFAULT 'SN',
    `year` INT NOT NULL,
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_holiday_period` (`state_code`, `name`, `start_date`),
    INDEX `idx_holiday_dates` (`state_code`, `start_date`, `end_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: WEATHER (Wettermodul)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `weather_cache` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `data_type` VARCHAR(50) NOT NULL,
    `payload` JSON NOT NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_data_type` (`data_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weather_sensor_live` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `temperature_c` DECIMAL(4,1) NULL,
    `soil_moisture_pct` INT NULL,
    `wind_kmh` DECIMAL(4,1) NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- ==========================================================================
-- WEATHER MODEL TABLES (ICON / ECMWF)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `weather_state` (
    `id` INT PRIMARY KEY DEFAULT 1,
    `temperature` DECIMAL(4,1),
    `weather_code` INT,
    `wind_speed` DECIMAL(4,1),
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weather_forecast_daily` (
    `forecast_date` DATE PRIMARY KEY,
    `temperature_max` DECIMAL(4,1),
    `temperature_min` DECIMAL(4,1),
    `weather_code` INT,
    `precipitation_sum` DECIMAL(5,2),
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weather_forecast_hourly` (
    `forecast_time` DATETIME PRIMARY KEY,
    `temperature` DECIMAL(4,1),
    `precipitation_probability` INT,
    `precipitation` DECIMAL(5,2),
    `weather_code` INT,
    `wind_speed` DECIMAL(4,1),
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
DROP TABLE IF EXISTS `weather_cache`;
DROP TABLE IF EXISTS weather_state;
DROP TABLE IF EXISTS weather_forecast_daily;
DROP TABLE IF EXISTS weather_forecast_hourly;
CREATE TABLE IF NOT EXISTS `weather_state` (
    `id` INT PRIMARY KEY DEFAULT 1,
    `temperature_2m` DECIMAL(10,2),
    `relative_humidity_2m` DECIMAL(10,2),
    `is_day` INT,
    `apparent_temperature` DECIMAL(10,2),
    `precipitation` DECIMAL(10,2),
    `showers` DECIMAL(10,2),
    `rain` DECIMAL(10,2),
    `snowfall` DECIMAL(10,2),
    `weather_code` INT,
    `cloud_cover` DECIMAL(10,2),
    `surface_pressure` DECIMAL(10,2),
    `wind_gusts_10m` DECIMAL(10,2),
    `wind_direction_10m` DECIMAL(10,2),
    `wind_speed_10m` DECIMAL(10,2),
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weather_forecast_daily` (
    `forecast_date` DATE PRIMARY KEY,
    `weather_code` INT,
    `temperature_2m_max` DECIMAL(10,2),
    `temperature_2m_min` DECIMAL(10,2),
    `apparent_temperature_max` DECIMAL(10,2),
    `apparent_temperature_min` DECIMAL(10,2),
    `uv_index_max` DECIMAL(10,2),
    `sunrise` DATETIME,
    `sunset` DATETIME,
    `daylight_duration` DECIMAL(10,2),
    `sunshine_duration` DECIMAL(10,2),
    `moonrise` DATETIME,
    `moonset` DATETIME,
    `moon_phase` DECIMAL(10,2),
    `rain_sum` DECIMAL(10,2),
    `showers_sum` DECIMAL(10,2),
    `snowfall_sum` DECIMAL(10,2),
    `precipitation_sum` DECIMAL(10,2),
    `precipitation_hours` DECIMAL(10,2),
    `precipitation_probability_max` INT,
    `wind_speed_10m_max` DECIMAL(10,2),
    `wind_gusts_10m_max` DECIMAL(10,2),
    `wind_direction_10m_dominant` DECIMAL(10,2),
    `shortwave_radiation_sum` DECIMAL(10,2),
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weather_forecast_hourly` (
    `forecast_time` DATETIME PRIMARY KEY,
    `temperature_2m` DECIMAL(10,2),
    `relative_humidity_2m` DECIMAL(10,2),
    `dew_point_2m` DECIMAL(10,2),
    `apparent_temperature` DECIMAL(10,2),
    `precipitation_probability` INT,
    `precipitation` DECIMAL(10,2),
    `rain` DECIMAL(10,2),
    `showers` DECIMAL(10,2),
    `snowfall` DECIMAL(10,2),
    `snow_depth` DECIMAL(10,2),
    `weather_code` INT,
    `cloud_cover` DECIMAL(10,2),
    `surface_pressure` DECIMAL(10,2),
    `visibility` DECIMAL(10,2),
    `evapotranspiration` DECIMAL(10,2),
    `wind_speed_10m` DECIMAL(10,2),
    `wind_direction_10m` DECIMAL(10,2),
    `wind_gusts_10m` DECIMAL(10,2),
    `soil_temperature_0cm` DECIMAL(10,2),
    `soil_moisture_0_to_1cm` DECIMAL(10,2),
    `uv_index` DECIMAL(10,2),
    `sunshine_duration` DECIMAL(10,2),
    `total_column_integrated_water_vapour` DECIMAL(10,2),
    `cape` DECIMAL(10,2),
    `lifted_index` DECIMAL(10,2),
    `convective_inhibition` DECIMAL(10,2),
    `freezing_level_height` DECIMAL(10,2),
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- ==========================================================================
-- DOMAIN: SYSTEM (Roles & Permissions)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `users` (
    `email` VARCHAR(255) PRIMARY KEY,
    `name` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `groups` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `group_permissions` (
    `group_id` INT NOT NULL,
    `permission` VARCHAR(100) NOT NULL,
    PRIMARY KEY (`group_id`, `permission`),
    FOREIGN KEY (`group_id`) REFERENCES `groups`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_groups` (
    `user_email` VARCHAR(255) NOT NULL,
    `group_id` INT NOT NULL,
    PRIMARY KEY (`user_email`, `group_id`),
    FOREIGN KEY (`user_email`) REFERENCES `users`(`email`) ON DELETE CASCADE,
    FOREIGN KEY (`group_id`) REFERENCES `groups`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: SCHOOL (Vertretungsplan & Schüler-Verwaltung)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `school_students` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `class_name` VARCHAR(20) NOT NULL,
    `beste_schule_id` VARCHAR(50) NULL,
    `excluded_subjects` VARCHAR(255) NULL,
    `user_email` VARCHAR(255) NULL,
    `display_color` VARCHAR(20) NOT NULL DEFAULT '#2563eb',
    `sort_order` INT NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_user_email` (`user_email`),
    INDEX `idx_class_name` (`class_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_plans` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `plan_date` DATE NOT NULL UNIQUE,
    `plan_timestamp` VARCHAR(100) NULL,
    `school_week` VARCHAR(20) NULL,
    `raw_hash` VARCHAR(64) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_plan_date` (`plan_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_plan_items` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `plan_date` DATE NOT NULL,
    `class_name` VARCHAR(20) NOT NULL,
    `lesson_number` INT NOT NULL,
    `start_time` VARCHAR(10) NOT NULL,
    `end_time` VARCHAR(10) NOT NULL,
    `subject` VARCHAR(50) NOT NULL,
    `subject_original` VARCHAR(50) NULL,
    `teacher` VARCHAR(50) NULL,
    `teacher_original` VARCHAR(50) NULL,
    `room` VARCHAR(50) NULL,
    `room_original` VARCHAR(50) NULL,
    `course_group` VARCHAR(50) NULL,
    `info` TEXT NULL,
    `is_cancelled` TINYINT(1) NOT NULL DEFAULT 0,
    `is_substitution` TINYINT(1) NOT NULL DEFAULT 0,
    `is_room_change` TINYINT(1) NOT NULL DEFAULT 0,
    `is_moved` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`plan_date`) REFERENCES `school_plans`(`plan_date`) ON DELETE CASCADE,
    INDEX `idx_plan_date_class` (`plan_date`, `class_name`),
    INDEX `idx_lesson_number` (`lesson_number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_global_notes` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `plan_date` DATE NOT NULL,
    `note_text` TEXT NOT NULL,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`plan_date`) REFERENCES `school_plans`(`plan_date`) ON DELETE CASCADE,
    INDEX `idx_note_plan_date` (`plan_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==========================================================================
-- Domain: Beste Schule (Noten, Fehlzeiten, Journal)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `school_beste_grades` (
    `id` INT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `collection_name` VARCHAR(255) NOT NULL,
    `grade_value` VARCHAR(50) NOT NULL,
    `given_at` DATE NOT NULL,
    `read_status` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`student_id`) REFERENCES `school_students`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_beste_absences` (
    `id` INT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `from_time` DATETIME NOT NULL,
    `to_time` DATETIME NOT NULL,
    `absence_type` VARCHAR(100) NOT NULL,
    `is_unexcused` TINYINT(1) NOT NULL DEFAULT 0,
    `note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`student_id`) REFERENCES `school_students`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `school_beste_journal` (
    `id` INT PRIMARY KEY,
    `student_id` INT NOT NULL,
    `lesson_date` DATE NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `missing_homework` TINYINT(1) NOT NULL DEFAULT 0,
    `missing_equipment` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`student_id`) REFERENCES `school_students`(`id`) ON DELETE CASCADE,
    INDEX `idx_journal_lesson_date` (`lesson_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `school_beste_notes` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `student_id` INT NOT NULL,
    `lesson_date` DATE NOT NULL,
    `subject` VARCHAR(255) NOT NULL,
    `type_name` VARCHAR(255) NOT NULL,
    `description` TEXT NOT NULL,
    `api_note_id` BIGINT UNSIGNED NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `idx_student_note` (`student_id`, `api_note_id`),
    FOREIGN KEY (`student_id`) REFERENCES `school_students`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vehicle_charges` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tronity_charge_id` VARCHAR(100) NOT NULL UNIQUE,
    `start_time` DATETIME NOT NULL,
    `end_time` DATETIME NOT NULL,
    `duration_min` INT NOT NULL,
    `soc_start_pct` INT NOT NULL,
    `soc_end_pct` INT NOT NULL,
    `delta_soc_pct` INT NOT NULL,
    `charged_net_kwh` DECIMAL(6,2) NOT NULL,
    `avg_charge_power_kw` DECIMAL(5,2) NOT NULL,
    `charge_mode` VARCHAR(10) NULL,
    `lat` DECIMAL(10, 7) NULL,
    `lon` DECIMAL(10, 7) NULL,
    `location_type` ENUM('HOME', 'PUBLIC', 'UNKNOWN') NOT NULL DEFAULT 'UNKNOWN',
    `tariff_category` VARCHAR(50) NULL,
    `station_name` VARCHAR(255) NULL,
    `station_operator` VARCHAR(100) NULL,
    `home_meter_kwh` DECIMAL(6,2) NULL,
    `home_pv_kwh` DECIMAL(6,2) NULL,
    `home_grid_kwh` DECIMAL(6,2) NULL,
    `loss_kwh` DECIMAL(6,2) NULL,
    `loss_pct` DECIMAL(5,1) NULL,
    `cost_eur` DECIMAL(6,2) NULL,
    `receipt_id` INT NULL,
    `receipt_item_id` INT NULL,
    `trip_id` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_start_time` (`start_time`),
    INDEX `idx_receipt_id` (`receipt_id`),
    INDEX `idx_receipt_item_id` (`receipt_item_id`),
    INDEX `idx_trip_id` (`trip_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `car_charging_tariffs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `operator_match` VARCHAR(255) NULL,
    `price_ac_eur_kwh` DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
    `price_dc_eur_kwh` DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
    `blocking_fee_after_min` INT NULL,
    `blocking_fee_per_min` DECIMAL(6,4) NULL,
    `monthly_fee_eur` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `is_default` TINYINT(1) NOT NULL DEFAULT 0,
    `notes` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Schema for Trip & Charging Planning (Car Domain)
CREATE TABLE IF NOT EXISTS `car_trips` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `parent_trip_id` INT UNSIGNED NULL,
    `calendar_uid` VARCHAR(255) NULL,
    `title` VARCHAR(255) NOT NULL,
    `start_address` VARCHAR(255) NOT NULL,
    `start_lat` DECIMAL(10, 7) NOT NULL,
    `start_lon` DECIMAL(10, 7) NOT NULL,
    `destination_address` VARCHAR(255) NOT NULL,
    `destination_lat` DECIMAL(10, 7) NOT NULL,
    `destination_lon` DECIMAL(10, 7) NOT NULL,
    `departure_time` DATETIME NOT NULL,
    `return_time` DATETIME NULL,
    `is_round_trip` TINYINT(1) NOT NULL DEFAULT 0,
    `target_arrival_soc` INT NOT NULL DEFAULT 10,
    `planned_departure_soc` INT NOT NULL DEFAULT 100,
    `total_distance_km` DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
    `estimated_consumption_kwh` DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
    `en_route_charge_kwh` DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
    `actual_en_route_charge_kwh` DECIMAL(8, 2) NULL,
    `actual_distance_km` DECIMAL(8, 2) NULL,
    `actual_consumption_kwh` DECIMAL(8, 2) NULL,
    `actual_arrival_soc` INT NULL,
    `telemetry_matched_at` DATETIME NULL,
    `routing_provider` VARCHAR(50) NOT NULL DEFAULT 'ORS_HEURISTIC',
    `abrp_deep_link` TEXT NULL,
    `status` ENUM('entwurf', 'geplant', 'aktiv', 'abgeschlossen', 'storniert') NOT NULL DEFAULT 'geplant',
    `home_charge_cost` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `en_route_charge_cost` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `additional_cost` DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`parent_trip_id`) REFERENCES `car_trips`(`id`) ON DELETE CASCADE,
    INDEX `idx_calendar_uid` (`calendar_uid`),
    INDEX `idx_departure_time` (`departure_time`),
    INDEX `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `car_trip_charging_steps` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `trip_id` INT UNSIGNED NOT NULL,
    `step_type` ENUM('pv_precharge', 'evening_grid', 'en_route_fast') NOT NULL,
    `scheduled_date` DATE NOT NULL,
    `target_soc` INT NOT NULL,
    `planned_kwh` DECIMAL(6, 2) NOT NULL,
    `status` ENUM('geplant', 'erledigt', 'uebersprungen') NOT NULL DEFAULT 'geplant',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`trip_id`) REFERENCES `car_trips`(`id`) ON DELETE CASCADE,
    INDEX `idx_scheduled_date` (`scheduled_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `car_trip_transactions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `trip_id` INT UNSIGNED NOT NULL,
    `transaction_type` ENUM('giro', 'creditcard') NOT NULL,
    `transaction_id` INT NOT NULL,
    `cost_category` ENUM('charge', 'toll', 'parking', 'other') NOT NULL DEFAULT 'charge',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`trip_id`) REFERENCES `car_trips`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `uq_trip_tx` (`transaction_type`, `transaction_id`),
    INDEX `idx_trip_cost_cat` (`trip_id`, `cost_category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE OR REPLACE VIEW `bank_trip_transactions` AS SELECT * FROM `car_trip_transactions`;

CREATE TABLE IF NOT EXISTS `car_trip_ignored_charges` (
    `trip_id` INT UNSIGNED NOT NULL,
    `charge_id` INT NOT NULL,
    PRIMARY KEY (`trip_id`, `charge_id`),
    INDEX `idx_charge_id` (`charge_id`),
    FOREIGN KEY (`trip_id`) REFERENCES `car_trips`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==========================================================================
-- DOMAIN: GAMIFICATION (Familien-Quests & Aufgaben-Ökosystem)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `gamification_profiles` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_email` VARCHAR(255) NOT NULL UNIQUE,
    `display_name` VARCHAR(100) NOT NULL,
    `role` ENUM('parent', 'child') NOT NULL DEFAULT 'child',
    `avatar_icon` VARCHAR(50) NOT NULL DEFAULT '⭐',
    `color` VARCHAR(20) NOT NULL DEFAULT '#3b82f6',
    `xp` INT UNSIGNED NOT NULL DEFAULT 0,
    `coins` INT UNSIGNED NOT NULL DEFAULT 0,
    `streak_days` INT UNSIGNED NOT NULL DEFAULT 0,
    `streak_shields` INT UNSIGNED NOT NULL DEFAULT 0,
    `streak_freeze_until` DATE NULL,
    `streak_freeze_reason` VARCHAR(100) NULL,
    `last_completed_date` DATE NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_email`) REFERENCES `users`(`email`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_task_templates` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `category` VARCHAR(50) NOT NULL DEFAULT 'haushalt',
    `base_xp` INT UNSIGNED NOT NULL DEFAULT 50,
    `base_coins` INT UNSIGNED NOT NULL DEFAULT 20,
    `recurrence` ENUM('none', 'daily', 'weekly', 'interval') NOT NULL DEFAULT 'none',
    `recurrence_days` VARCHAR(50) NULL,
    `due_time` TIME NULL,
    `assigned_profile_id` INT NULL,
    `can_escalate` TINYINT(1) NOT NULL DEFAULT 1,
    `paused_from` DATE NULL,
    `paused_until` DATE NULL,
    `pause_reason` VARCHAR(150) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`assigned_profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_tasks` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `template_id` INT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `category` VARCHAR(50) NOT NULL DEFAULT 'haushalt',
    `assigned_profile_id` INT NULL,
    `origin_profile_id` INT NULL,
    `status` ENUM('planned', 'in_progress', 'submitted', 'in_review', 'completed', 'escalated', 'rejected', 'cancelled') NOT NULL DEFAULT 'planned',
    `is_bounty` TINYINT(1) NOT NULL DEFAULT 0,
    `can_escalate` TINYINT(1) NOT NULL DEFAULT 1,
    `bounty_bonus_coins` INT UNSIGNED NOT NULL DEFAULT 0,
    `bounty_bonus_xp` INT UNSIGNED NOT NULL DEFAULT 0,
    `claimed_by_profile_id` INT NULL,
    `claimed_at` DATETIME NULL,
    `due_date` DATE NULL,
    `due_time` TIME NULL,
    `base_xp` INT UNSIGNED NOT NULL DEFAULT 50,
    `base_coins` INT UNSIGNED NOT NULL DEFAULT 20,
    `planning_bonus_coins` INT UNSIGNED NOT NULL DEFAULT 0,
    `initiative_bonus_coins` INT UNSIGNED NOT NULL DEFAULT 0,
    `final_xp` INT UNSIGNED NOT NULL DEFAULT 0,
    `final_coins` INT UNSIGNED NOT NULL DEFAULT 0,
    `submission_notes` TEXT NULL,
    `rejection_reason` TEXT NULL,
    `parent_feedback` TEXT NULL,
    `submitted_at` DATETIME NULL,
    `reviewed_at` DATETIME NULL,
    `completed_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`template_id`) REFERENCES `gamification_task_templates`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`assigned_profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`origin_profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`claimed_by_profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE SET NULL,
    INDEX `idx_gamif_status_date` (`status`, `due_date`),
    INDEX `idx_gamif_bounty` (`is_bounty`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_task_helpers` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `task_id` INT NOT NULL,
    `helper_profile_id` INT NOT NULL,
    `bonus_xp` INT UNSIGNED NOT NULL DEFAULT 25,
    `bonus_coins` INT UNSIGNED NOT NULL DEFAULT 10,
    `status` ENUM('pending', 'confirmed', 'rejected') NOT NULL DEFAULT 'pending',
    `note` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`task_id`) REFERENCES `gamification_tasks`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`helper_profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_achievements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `key_name` VARCHAR(100) NOT NULL UNIQUE,
    `title` VARCHAR(150) NOT NULL,
    `description` TEXT NOT NULL,
    `icon` VARCHAR(50) NOT NULL DEFAULT '🏆',
    `metric_type` ENUM('rescue_count', 'task_count', 'category_count', 'streak_days', 'initiative_count', 'xp_total') NOT NULL,
    `metric_target` INT UNSIGNED NOT NULL,
    `metric_parameter` VARCHAR(100) NULL,
    `reward_xp` INT UNSIGNED NOT NULL DEFAULT 100,
    `reward_coins` INT UNSIGNED NOT NULL DEFAULT 50,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_profile_achievements` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `profile_id` INT NOT NULL,
    `achievement_id` INT NOT NULL,
    `unlocked_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_gamif_profile_achievement` (`profile_id`, `achievement_id`),
    FOREIGN KEY (`profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`achievement_id`) REFERENCES `gamification_achievements`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_rewards` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(150) NOT NULL,
    `description` TEXT NULL,
    `coin_cost` INT UNSIGNED NOT NULL,
    `icon` VARCHAR(50) NOT NULL DEFAULT '🎁',
    `type` ENUM('voucher', 'privilege', 'allowance', 'event', 'item') NOT NULL DEFAULT 'privilege',
    `min_age` INT UNSIGNED NULL,
    `cooldown_days` INT UNSIGNED NOT NULL DEFAULT 0,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_redemptions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `reward_id` INT NOT NULL,
    `profile_id` INT NOT NULL,
    `coin_cost` INT UNSIGNED NOT NULL,
    `status` ENUM('requested', 'approved', 'rejected', 'fulfilled') NOT NULL DEFAULT 'requested',
    `request_note` TEXT NULL,
    `parent_note` TEXT NULL,
    `reviewed_by_email` VARCHAR(255) NULL,
    `reviewed_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`reward_id`) REFERENCES `gamification_rewards`(`id`) ON DELETE CASCADE,
    FOREIGN KEY (`profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `gamification_transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `profile_id` INT NOT NULL,
    `amount_xp` INT NOT NULL DEFAULT 0,
    `amount_coins` INT NOT NULL DEFAULT 0,
    `reason` VARCHAR(255) NOT NULL,
    `reference_type` VARCHAR(50) NULL,
    `reference_id` INT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`profile_id`) REFERENCES `gamification_profiles`(`id`) ON DELETE CASCADE,
    INDEX `idx_gamif_tx_profile` (`profile_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Initial-Stammdaten für Erfolge / Abzeichen
INSERT IGNORE INTO `gamification_achievements` (`key_name`, `title`, `description`, `icon`, `metric_type`, `metric_target`, `metric_parameter`, `reward_xp`, `reward_coins`) VALUES
('rescue_hero', 'Die Feuerwehr', 'Rette mindestens 1 überfällige Aufgabe eines Geschwisterkinds', '🚒', 'rescue_count', 1, NULL, 100, 50),
('rescue_master', 'Retter in der Not', 'Rette 5 überfällige Aufgaben vom Schwarzen Brett', '🦸', 'rescue_count', 5, NULL, 250, 150),
('streak_3', 'Am Ball bleiben', 'Erledige an 3 Tagen in Folge Aufgaben ohne Versäumnis', '🔥', 'streak_days', 3, NULL, 150, 50),
('streak_7', 'Wochen-Champion', 'Erledige an 7 Tagen in Folge Aufgaben ohne Versäumnis', '⚡', 'streak_days', 7, NULL, 300, 100),
('initiative_starter', 'Macher-Geist', 'Reiche deine erste Spontan-Hilfe selbstständig ein', '💡', 'initiative_count', 1, NULL, 100, 50),
('task_10', 'Fleißiges Bienchen', 'Erledige insgesamt 10 Aufgaben erfolgreich', '🐝', 'task_count', 10, NULL, 200, 100);

-- Initial-Stammdaten für Belohnungen
INSERT IGNORE INTO `gamification_rewards` (`title`, `description`, `coin_cost`, `icon`, `type`, `cooldown_days`) VALUES
('30 Min. extra Bildschirmzeit', 'Einlösbar nach Absprache für Tablet, Konsole oder PC', 100, '📱', 'privilege', 1),
('Ausflugsziel aussuchen', 'Gemeinsamer Familienausflug an einen Ort deiner Wahl', 300, '🎢', 'event', 14),
('5 € Taschengeld-Zuschuss', 'Direkte Auszahlung auf dein Taschengeld', 250, '💶', 'allowance', 14);

-- ==========================================================================
-- DOMAIN: CALENDAR (Geburtstage & Jahrestage)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `calendar_events` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(150) NOT NULL,
    `event_type` ENUM('birthday', 'anniversary', 'memorial', 'other') NOT NULL DEFAULT 'birthday',
    `event_day` TINYINT UNSIGNED NOT NULL,
    `event_month` TINYINT UNSIGNED NOT NULL,
    `event_year` SMALLINT UNSIGNED NULL,
    `category` VARCHAR(50) NOT NULL DEFAULT 'Familie',
    `notify_days_advance` VARCHAR(100) NOT NULL DEFAULT '0,1,3',
    `notes` TEXT NULL,
    `created_by` VARCHAR(255) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_calendar_month_day` (`event_month`, `event_day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calendar_event_notifications` (
    `event_id` INT NOT NULL,
    `user_email` VARCHAR(255) NOT NULL,
    PRIMARY KEY (`event_id`, `user_email`),
    INDEX `idx_cal_notif_email` (`user_email`),
    FOREIGN KEY (`event_id`) REFERENCES `calendar_events`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calendar_notification_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `event_id` INT NOT NULL,
    `user_email` VARCHAR(255) NOT NULL,
    `target_year` SMALLINT UNSIGNED NOT NULL,
    `days_advance` INT NOT NULL,
    `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_notif_log` (`event_id`, `user_email`, `target_year`, `days_advance`),
    INDEX `idx_cal_log_user` (`user_email`),
    FOREIGN KEY (`event_id`) REFERENCES `calendar_events`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: SYSTEM (Tägliche Weisheit / Daily Wisdom)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `daily_wisdoms` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `wisdom_date` DATE NOT NULL UNIQUE,
    `content` TEXT NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: WEATHER (Astronomie & Himmelsereignisse)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `weather_astronomy_state` (
    `id` INT NOT NULL DEFAULT 1,
    `kp_current` DECIMAL(3,1) NULL DEFAULT 0.0,
    `kp_max_next_24h` DECIMAL(3,1) NULL DEFAULT 0.0,
    `kp_forecast_json` JSON NULL,
    `aurora_chance` VARCHAR(32) NOT NULL DEFAULT 'none',
    `visible_planets_json` JSON NULL,
    `active_meteor_showers_json` JSON NULL,
    `moon_phase_name` VARCHAR(64) NULL,
    `moon_illumination` DECIMAL(4,3) NULL,
    `summary_text` TEXT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `weather_astronomy_events` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `event_key` VARCHAR(100) NOT NULL UNIQUE,
    `event_type` VARCHAR(50) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `description` TEXT NULL,
    `event_date` DATE NOT NULL,
    `peak_time` DATETIME NULL,
    `end_date` DATE NULL,
    `magnitude` DECIMAL(4,2) NULL,
    `visibility_rating` VARCHAR(32) NOT NULL DEFAULT 'good',
    `details_json` JSON NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_astro_date` (`event_date`),
    INDEX `idx_astro_type` (`event_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: TRANSIT (ÖPNV & Pendler-Monitor)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `transit_profiles` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_email` VARCHAR(191) NULL,
    `student_id` INT UNSIGNED NULL,
    `profile_name` VARCHAR(100) NOT NULL,
    `origin_station_name` VARCHAR(100) NOT NULL,
    `origin_station_id` VARCHAR(50) NOT NULL,
    `destination_station_name` VARCHAR(100) NOT NULL,
    `destination_station_id` VARCHAR(50) NOT NULL,
    `via_station_name` VARCHAR(100) NULL,
    `via_station_id` VARCHAR(50) NULL,
    `preferred_lines` VARCHAR(100) NULL,
    `transport_modes` VARCHAR(50) NULL DEFAULT 'all',
    `active_days` VARCHAR(50) NOT NULL DEFAULT '[1,2,3,4,5]',
    `morning_window_start` TIME NOT NULL DEFAULT '06:30:00',
    `morning_window_end` TIME NOT NULL DEFAULT '09:00:00',
    `evening_window_start` TIME NOT NULL DEFAULT '15:00:00',
    `evening_window_end` TIME NOT NULL DEFAULT '19:00:00',
    `only_school_days` TINYINT(1) NOT NULL DEFAULT 0,
    `min_transfer_minutes` INT UNSIGNED NOT NULL DEFAULT 4,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `sort_order` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_transit_user` (`user_email`),
    INDEX `idx_transit_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `transit_cache` (
    `cache_key` VARCHAR(191) PRIMARY KEY,
    `payload` LONGTEXT NOT NULL,
    `expires_at` DATETIME NOT NULL,
    INDEX `idx_transit_cache_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==========================================================================
-- DOMAIN: GAMES HUB / QUARXL (games.agent-smith.de / public_games)
-- ==========================================================================

CREATE TABLE IF NOT EXISTS `games_hub_rooms` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `room_code` VARCHAR(8) NOT NULL,
    `game_type` VARCHAR(32) NOT NULL DEFAULT 'qwixx',
    `game_mode` VARCHAR(32) NOT NULL DEFAULT 'digital_dice',
    `status` ENUM('lobby', 'active', 'finished') NOT NULL DEFAULT 'lobby',
    `host_token_hash` CHAR(64) NOT NULL,
    `state_json` LONGTEXT NULL,
    `state_version` INT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_room_code` (`room_code`),
    INDEX `idx_room_status_updated` (`status`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `games_hub_players` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `room_id` INT UNSIGNED NOT NULL,
    `player_token_hash` CHAR(64) NOT NULL,
    `player_name` VARCHAR(40) NOT NULL,
    `seat_order` INT NOT NULL DEFAULT 0,
    `is_host` TINYINT(1) NOT NULL DEFAULT 0,
    `is_connected` TINYINT(1) NOT NULL DEFAULT 1,
    `sheet_json` LONGTEXT NULL,
    `total_score` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_room_player_token` (`room_id`, `player_token_hash`),
    INDEX `idx_player_room_order` (`room_id`, `seat_order`),
    CONSTRAINT `fk_gh_players_room` FOREIGN KEY (`room_id`) REFERENCES `games_hub_rooms`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `games_hub_rate_limits` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `action_key` VARCHAR(64) NOT NULL,
    `ip_hash` CHAR(64) NOT NULL,
    `failed_attempts` INT UNSIGNED NOT NULL DEFAULT 1,
    `locked_until` DATETIME NULL DEFAULT NULL,
    `first_attempt_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_attempt_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_rate_action_ip` (`action_key`, `ip_hash`),
    INDEX `idx_rate_locked` (`locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `games_hub_reactions` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `room_id` INT UNSIGNED NOT NULL,
    `player_id` INT UNSIGNED NOT NULL,
    `player_name` VARCHAR(40) NOT NULL,
    `emoji` VARCHAR(32) NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_gh_reactions_room_id` (`room_id`, `id`),
    INDEX `idx_gh_reactions_player_time` (`room_id`, `player_id`, `created_at`),
    CONSTRAINT `fk_gh_reactions_room` FOREIGN KEY (`room_id`) REFERENCES `games_hub_rooms`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ==========================================================================
-- DOMAIN: RECIPES (Kochrezept-Assistent & Küchenbegleiter)
-- ==========================================================================

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`, `label`) VALUES
('stove_type', 'Ceranfeld', 'Herd-Typ (z. B. Ceranfeld, Induktion, Gas)'),
('stove_levels', '12', 'Anzahl Herdstufen (Skala z. B. 9 oder 12)'),
('oven_default_mode', 'Umluft', 'Bevorzugte Backofen-Beheizungsart'),
('recipe_prefer_shallots', '1', 'Rezepte: Schalotten statt Zwiebeln bevorzugen (1/0)'),
('recipe_default_adults', '2', 'Rezepte: Standard-Anzahl Erwachsene'),
('recipe_default_kids', '2', 'Rezepte: Standard-Anzahl Kinder / Jugendliche'),
('recipe_kid_portion_pct', '80', 'Rezepte: Portionsgröße pro Kind in % (z. B. 80)'),
('recipe_household_preferences', '', 'Rezepte: Freitext-Haushaltspräferenzen & No-Gos für KI');

CREATE TABLE IF NOT EXISTS `recipes` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `title` VARCHAR(191) NOT NULL,
    `description` TEXT NULL,
    `category` VARCHAR(80) NOT NULL DEFAULT 'Hauptgericht',
    `source_type` ENUM('url', 'photo', 'pdf', 'manual', 'text') NOT NULL DEFAULT 'manual',
    `source_url` VARCHAR(500) NULL,
    `prep_time_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `cook_time_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `total_time_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `default_adults` INT UNSIGNED NOT NULL DEFAULT 2,
    `default_kids` INT UNSIGNED NOT NULL DEFAULT 2,
    `default_servings` DECIMAL(5,2) NOT NULL DEFAULT 3.60,
    `calories_per_serving` INT UNSIGNED NULL,
    `protein_per_serving` DECIMAL(6,1) NULL,
    `carbs_per_serving` DECIMAL(6,1) NULL,
    `fat_per_serving` DECIMAL(6,1) NULL,
    `equipment_list` TEXT NULL,
    `is_favorite` TINYINT(1) NOT NULL DEFAULT 0,
    `created_by` VARCHAR(191) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_recipes_title` (`title`),
    INDEX `idx_recipes_category` (`category`),
    INDEX `idx_recipes_fav` (`is_favorite`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `recipe_variants` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `recipe_id` INT UNSIGNED NOT NULL,
    `variant_name` VARCHAR(120) NOT NULL DEFAULT 'Standard (Familien-Variante)',
    `is_default` TINYINT(1) NOT NULL DEFAULT 1,
    `notes` TEXT NULL,
    `calories_per_serving` INT UNSIGNED NULL,
    `protein_per_serving` DECIMAL(6,1) NULL,
    `carbs_per_serving` DECIMAL(6,1) NULL,
    `fat_per_serving` DECIMAL(6,1) NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_rv_recipe` (`recipe_id`),
    CONSTRAINT `fk_rv_recipe` FOREIGN KEY (`recipe_id`) REFERENCES `recipes`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `recipe_ingredients` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `variant_id` INT UNSIGNED NOT NULL,
    `ingredient_name` VARCHAR(150) NOT NULL,
    `quantity` DECIMAL(8,2) NOT NULL DEFAULT 1.00,
    `unit` VARCHAR(50) NOT NULL DEFAULT 'Stück',
    `package_size` DECIMAL(8,2) NULL,
    `package_unit` VARCHAR(50) NULL,
    `leftover_tip` VARCHAR(255) NULL,
    `market` VARCHAR(50) NOT NULL DEFAULT 'Rewe',
    `shopping_category` VARCHAR(100) NOT NULL DEFAULT 'Sonstiges',
    `is_pantry_staple` TINYINT(1) NOT NULL DEFAULT 0,
    `prep_note` VARCHAR(150) NULL,
    `component_name` VARCHAR(100) NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    INDEX `idx_ri_variant` (`variant_id`),
    INDEX `idx_ri_name` (`ingredient_name`),
    CONSTRAINT `fk_ri_variant` FOREIGN KEY (`variant_id`) REFERENCES `recipe_variants`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `recipe_components` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `variant_id` INT UNSIGNED NOT NULL,
    `component_name` VARCHAR(100) NOT NULL,
    `pot_or_appliance` VARCHAR(100) NULL,
    `preheat_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `active_cook_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `passive_cook_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `rest_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    INDEX `idx_rc_variant` (`variant_id`),
    CONSTRAINT `fk_rc_variant` FOREIGN KEY (`variant_id`) REFERENCES `recipe_variants`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `recipe_steps` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `component_id` INT UNSIGNED NOT NULL,
    `step_number` INT UNSIGNED NOT NULL,
    `phase` ENUM('mise_en_place_pre', 'preheat', 'cooking', 'mise_en_place_parallel', 'resting', 'serving') NOT NULL DEFAULT 'cooking',
    `title` VARCHAR(150) NULL,
    `instruction` TEXT NOT NULL,
    `ingredients_inline` TEXT NULL,
    `stove_level` VARCHAR(30) NULL,
    `oven_setting` VARCHAR(80) NULL,
    `duration_minutes` INT UNSIGNED NOT NULL DEFAULT 0,
    `is_passive_wait` TINYINT(1) NOT NULL DEFAULT 0,
    `parallel_hint` VARCHAR(255) NULL,
    `start_offset_before_finish_min` INT UNSIGNED NULL,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    INDEX `idx_rs_component` (`component_id`),
    CONSTRAINT `fk_rs_component` FOREIGN KEY (`component_id`) REFERENCES `recipe_components`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ==========================================================================
-- DOMAIN: DOG (Hunde-Verwaltung, Welpen-Gewicht & KI-Futterplanung)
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
    `eu_pet_passport_number` VARCHAR(64) NULL,
    `tasso_number` VARCHAR(64) NULL,
    `findefix_number` VARCHAR(64) NULL,
    `tax_tag_number` VARCHAR(64) NULL,
    `tax_tag_municipality` VARCHAR(120) NULL,
    `tax_tag_issued_at` DATE NULL,
    `tax_tag_image_path` VARCHAR(255) NULL,
    `vet_name` VARCHAR(150) NULL,
    `vet_phone` VARCHAR(64) NULL,
    `vet_address` VARCHAR(255) NULL,
    `vet_website` VARCHAR(255) NULL,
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
    `status` ENUM('active', 'cancelled', 'ended') NOT NULL DEFAULT 'active',
    `provider` VARCHAR(150) NULL,
    `tariff_name` VARCHAR(150) NULL,
    `policy_number` VARCHAR(100) NULL,
    `start_date` DATE NULL,
    `end_date` DATE NULL,
    `monthly_premium` DECIMAL(8,2) NULL,
    `deductible` VARCHAR(80) NULL,
    `coverage_amount` VARCHAR(100) NULL,
    `emergency_hotline` VARCHAR(64) NULL,
    `bank_contract_id` INT UNSIGNED NULL,
    `notes` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_di_dog` (`dog_id`, `insurance_type`, `status`),
    INDEX `idx_di_contract` (`bank_contract_id`),
    CONSTRAINT `fk_di_dog` FOREIGN KEY (`dog_id`) REFERENCES `dog_profiles`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_di_contract` FOREIGN KEY (`bank_contract_id`) REFERENCES `bank_contracts`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `dog_journal_photos` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `entry_id` INT UNSIGNED NOT NULL,
    `photo_path` VARCHAR(255) NOT NULL,
    `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_djp_entry` (`entry_id`, `sort_order`, `id`),
    CONSTRAINT `fk_djp_entry` FOREIGN KEY (`entry_id`) REFERENCES `dog_journal_entries`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

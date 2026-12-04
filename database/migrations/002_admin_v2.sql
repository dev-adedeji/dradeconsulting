-- =============================================================================
-- Drade Consulting - Admin v2 migration (002_admin_v2.sql)
-- -----------------------------------------------------------------------------
-- Purpose : Additive schema for the Admin v2 backend: staff accounts (merge of
--           admin_users), booking activity audit log, notifications, per-venue
--           rates, new settings keys for booking rules + payments, and two
--           additive columns on `venues` for the Spaces editor.
-- Style   : Forward-only. Idempotent. No DROP/ALTER of existing tables except
--           the additive `venues` columns. Safe to run repeatedly.
-- Engine  : InnoDB  |  Charset: utf8mb4 / utf8mb4_unicode_ci
-- Host    : cPanel shared hosting (MySQL 8 / MariaDB).
-- Order   : MUST run AFTER `database/schema.sql` and
--           `database/migrations/001_admin_lockout.sql`.
-- Run     : mysql -u <user> -p <db> < database/migrations/002_admin_v2.sql
-- Rollback: none (forward-only). New tables are additive and unread until the
--           app deploys; restore from backup to back out.
-- -----------------------------------------------------------------------------
-- Security note: booking_activity FK is ON DELETE RESTRICT so audit history
-- survives booking deletion. Existing installs: run
--   ALTER TABLE booking_activity DROP FOREIGN KEY fk_activity_booking;
--   ALTER TABLE booking_activity ADD CONSTRAINT fk_activity_booking
--     FOREIGN KEY (booking_id) REFERENCES bookings(id)
--     ON UPDATE CASCADE ON DELETE RESTRICT;
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1.1 staff_users - canonical staff/admin accounts (merge path for admin_users).
--     The app reads only staff_users after Admin v2 lands; admin_users stays
--     physically for rollback. Existing admins are copied as role 'admin'.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `staff_users` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`         VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `name`          VARCHAR(120) NOT NULL DEFAULT '',
  `role`          ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  `active`        TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_staff_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Copy any existing admins into staff_users as role='admin'. INSERT IGNORE
-- (against the unique email) makes re-runs idempotent.
INSERT IGNORE INTO `staff_users` (`email`, `password_hash`, `name`, `role`, `active`, `created_at`, `last_login_at`)
SELECT LOWER(TRIM(`email`)), `password_hash`, '', 'admin', 1, `created_at`, `last_login_at`
FROM `admin_users`;

-- -----------------------------------------------------------------------------
-- 1.2 booking_activity - audit log of booking state changes.
--     staff_id is intentionally NOT a foreign key (NULL = system/webhook event).
--     FK is ON DELETE RESTRICT so the audit trail survives any booking deletion.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `booking_activity` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `booking_id` INT UNSIGNED NOT NULL,
  `staff_id`   INT UNSIGNED NULL DEFAULT NULL,
  `action`     VARCHAR(40) NOT NULL,
  `detail`     TEXT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_activity_booking` (`booking_id`, `created_at`),
  CONSTRAINT `fk_activity_booking` FOREIGN KEY (`booking_id`)
    REFERENCES `bookings` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 1.3 notifications - in-app notification bell feed.
--     booking_id is intentionally NOT a foreign key.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `notifications` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type`       VARCHAR(40) NOT NULL,
  `title`      VARCHAR(160) NOT NULL,
  `body`       TEXT NULL DEFAULT NULL,
  `booking_id` INT UNSIGNED NULL DEFAULT NULL,
  `is_read`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_unread` (`is_read`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 1.4 rates - dedicated per-venue rate rows. venues.price_kobo/price_unit stay
--     as the venue default.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rates` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `venue_id`   INT UNSIGNED NOT NULL,
  `label`      VARCHAR(120) NOT NULL,
  `price_kobo` INT UNSIGNED NOT NULL DEFAULT 0,
  `unit`       ENUM('hour','day','flat') NOT NULL DEFAULT 'flat',
  `active`     TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rates_venue` (`venue_id`, `active`),
  CONSTRAINT `fk_rates_venue` FOREIGN KEY (`venue_id`)
    REFERENCES `venues` (`id`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 1.5 New settings keys (booking rules + payments). Uses the existing
--     key/value store; INSERT IGNORE keeps any operator-edited values on re-run.
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
  ('booking_rules_min_notice_hours', '24'),
  ('booking_rules_max_advance_days', '180'),
  ('booking_rules_min_hours',        '1'),
  ('booking_rules_require_deposit',  '0'),
  ('booking_rules_deposit_pct',      '50'),
  ('booking_rules_text',             ''),
  ('payments_gateway',               'paystack'),
  ('payments_test_mode',             '1'),
  ('payments_link_expiry_hours',     '24'),
  ('payments_currency',              'NGN'),
  ('payments_display_decimals',      '0');

-- -----------------------------------------------------------------------------
-- 1.6 venues addendum (Spaces editor): additive columns description + image_url.
--     MySQL 8 does NOT reliably support `ADD COLUMN IF NOT EXISTS`, so both are
--     guarded via information_schema + a prepared statement for idempotency.
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venues' AND COLUMN_NAME='description');
SET @s := IF(@c=0, 'ALTER TABLE `venues` ADD COLUMN `description` TEXT NULL DEFAULT NULL', 'SELECT "description already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venues' AND COLUMN_NAME='image_url');
SET @s := IF(@c=0, 'ALTER TABLE `venues` ADD COLUMN `image_url` VARCHAR(255) NULL DEFAULT NULL', 'SELECT "image_url already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

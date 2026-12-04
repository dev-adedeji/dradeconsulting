-- =============================================================================
-- Drade Consulting - Availability + Admin Audit migration (003_availability_audit.sql)
-- -----------------------------------------------------------------------------
-- Purpose : Payment-driven availability (Problem A) + global admin audit log
--           (Problem B). Adds a bounded "hold" window to confirmed-but-unpaid
--           bookings and a system-wide security/ops trail table.
-- Style   : Forward-only. Idempotent. Additive only; safe to run repeatedly.
--           No DROP; no destructive change to existing data.
-- Engine  : InnoDB  |  Charset: utf8mb4 / utf8mb4_unicode_ci
-- Host    : cPanel shared hosting (MySQL 8 / MariaDB).
-- Order   : MUST run AFTER `database/schema.sql`, 001_admin_lockout.sql and
--           002_admin_v2.sql.
-- Run     : mysql -u <user> -p <db> < database/migrations/003_availability_audit.sql
-- Rollback: none (forward-only). Restore from backup to back out.
-- Ref     : docs/AVAILABILITY-AUDIT-SPEC.md Section 3.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. bookings.hold_expires_at - bounded rescue window for a confirmed-but-unpaid
--    booking. NULL = legacy confirmed rows; the app treats NULL as still held
--    (SPEC 1.3 / R5). MySQL 8 has NO `ADD COLUMN IF NOT EXISTS`, so the column is
--    guarded via information_schema + a prepared statement (002 venues addendum
--    pattern) for idempotency.
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='hold_expires_at');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `hold_expires_at` DATETIME NULL DEFAULT NULL AFTER `price_set_at`', 'SELECT "hold_expires_at already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- -----------------------------------------------------------------------------
-- 2. idx_bookings_venue_date_status_time - covers the availability/overlap
--    predicate (venue + date + status + inclusive time range). Guarded via
--    information_schema.STATISTICS for idempotency.
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND INDEX_NAME='idx_bookings_venue_date_status_time');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD INDEX `idx_bookings_venue_date_status_time` (`venue_id`, `booking_date`, `status`, `start_time`, `end_time`)', 'SELECT "idx_bookings_venue_date_status_time already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- -----------------------------------------------------------------------------
-- 3. New setting payments_hold_expiry_hours (int, default '24'). Distinct from
--    payments_link_expiry_hours. INSERT IGNORE keeps any operator-edited value
--    on re-run.
-- -----------------------------------------------------------------------------
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('payments_hold_expiry_hours', '24');

-- -----------------------------------------------------------------------------
-- 4. admin_audit - system-wide security/ops trail (SPEC 2.2). Distinct from
--    booking_activity (a booking's own timeline). staff_id intentionally NOT a
--    foreign key (NULL = system/webhook event); staff_email_snapshot captured at
--    write time so it survives renames/deletion; ip VARCHAR(45) fits IPv6.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_audit` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `staff_id`             INT UNSIGNED NULL DEFAULT NULL,
  `staff_email_snapshot` VARCHAR(150) NOT NULL DEFAULT '',
  `action`               VARCHAR(60) NOT NULL,
  `entity`               VARCHAR(40) NULL DEFAULT NULL,
  `entity_id`            INT UNSIGNED NULL DEFAULT NULL,
  `detail`               TEXT NULL DEFAULT NULL,
  `ip`                   VARCHAR(45) NULL DEFAULT NULL,
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_staff` (`staff_id`,`created_at`),
  KEY `idx_audit_action` (`action`,`created_at`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- 5. Backfill - grant existing confirmed rows with no hold a fresh 24h window
--    (SPEC 3 / R6). Idempotent: rows already carrying a hold are untouched, so a
--    re-run never extends an existing window.
-- -----------------------------------------------------------------------------
UPDATE `bookings` SET `hold_expires_at` = DATE_ADD(NOW(), INTERVAL 24 HOUR) WHERE `status`='confirmed' AND `hold_expires_at` IS NULL;
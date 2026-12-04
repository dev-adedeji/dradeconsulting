-- =============================================================================
-- Drade Consulting - Payment token anti-enumeration migration (004_payment_token.sql)
-- -----------------------------------------------------------------------------
-- Purpose : Add an unguessable per-booking payment_token so the public payment
--           and confirmation pages (pay.php, booking-thank-you.php) cannot be
--           enumerated by the short, predictable booking reference alone.
-- Style   : Forward-only. Idempotent. Additive only; safe to run repeatedly.
--           No DROP; no destructive change to existing data.
-- Engine  : InnoDB  |  Charset: utf8mb4 / utf8mb4_unicode_ci
-- Host    : cPanel shared hosting (MySQL 8 / MariaDB).
-- Order   : MUST run AFTER `database/schema.sql` and migrations 001-003.
-- Run     : mysql -u <user> -p <db> < database/migrations/004_payment_token.sql
-- Rollback: none (forward-only). Restore from backup to back out.
-- =============================================================================

SET NAMES utf8mb4;

SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='payment_token');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `payment_token` VARCHAR(64) NULL DEFAULT NULL AFTER `gateway_ref`', 'SELECT "payment_token already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND INDEX_NAME='idx_bookings_payment_token');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD INDEX `idx_bookings_payment_token` (`payment_token`)', 'SELECT "idx_bookings_payment_token already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

UPDATE `bookings` SET `payment_token` = SHA2(CONCAT(`reference`, UUID()), 256) WHERE `payment_token` IS NULL;

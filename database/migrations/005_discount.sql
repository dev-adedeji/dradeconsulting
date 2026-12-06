-- =============================================================================
-- Drade Consulting - Discount payment-link flow migration (005_discount.sql)
-- -----------------------------------------------------------------------------
-- Purpose : Support a discount applied on the payment-link flow. Adds the
--           kobo amount of any discount and a short human-readable reason to a
--           booking, alongside the existing amount_kobo charge.
-- Style   : Forward-only. Idempotent. Additive only; safe to run repeatedly.
--           No DROP; no destructive change to existing data.
-- Engine  : InnoDB  |  Charset: utf8mb4 / utf8mb4_unicode_ci
-- Host    : cPanel shared hosting (MySQL 8 / MariaDB).
-- Order   : MUST run AFTER `database/schema.sql`, 001_admin_lockout.sql,
--           002_admin_v2.sql, 003_availability_audit.sql and
--           004_payment_token.sql.
-- Run     : mysql -u <user> -p <db> < database/migrations/005_discount.sql
-- Rollback: none (forward-only). Restore from backup to back out.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 0. Preflight guard - confirm the tables 005 depends on exist. Pure SQL cannot
--    RAISE/abort cleanly in a piped script, so this prints an unmistakable banner
--    instead of failing silently. If it prints PREFLIGHT FAILED, STOP and run
--    001-004 first; the ALTERs below would otherwise error out.
-- -----------------------------------------------------------------------------
SELECT CASE
         WHEN EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings')
          AND EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='staff_users')
         THEN 'PREFLIGHT OK'
         ELSE 'PREFLIGHT FAILED - run 001-004 first'
       END AS preflight;

-- -----------------------------------------------------------------------------
-- 1. bookings.discount_kobo - discount applied on the payment link, in kobo.
--    0 = no discount. Guards via information_schema + prepared statement
--    (002/003 pattern) since MySQL 8 has NO `ADD COLUMN IF NOT EXISTS`.
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='discount_kobo');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `discount_kobo` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `amount_kobo`', 'SELECT "discount_kobo already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- -----------------------------------------------------------------------------
-- 2. bookings.discount_reason - short human-readable reason for the discount.
--    NULL = none recorded. Guarded the same way for idempotency.
-- -----------------------------------------------------------------------------
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='discount_reason');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `discount_reason` VARCHAR(160) NULL DEFAULT NULL AFTER `discount_kobo`', 'SELECT "discount_reason already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
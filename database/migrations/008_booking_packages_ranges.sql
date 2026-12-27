-- =============================================================================
-- Drade Consulting - Booking packages + date ranges (008_booking_packages_ranges.sql)
-- -----------------------------------------------------------------------------
-- Purpose : Turn the existing per-seat workstation package rows (created by
--           migration 007) into bookable packages, and let a booking span an
--           inclusive range of days with an immutable package snapshot.
--           Nothing changes for legacy single-day bookings.
--
--           A. `rates` gains machine identity + booking semantics:
--                package_key, duration_days, billing_basis, bookable.
--                A UNIQUE (venue_id, package_key) index (NULLs allowed, many).
--                Only the four 007 workstation package rows are tagged; their
--                price_kobo/label/unit are NOT modified. No conference/outdoor
--                package rows are invented.
--           B. `bookings` gains an optional inclusive end date (`booking_end_date`,
--                NULL = legacy single day), a rate reference (FK, RESTRICT), and
--                a frozen package snapshot. `amount_kobo` stays the final total
--                the customer is charged; `package_price_kobo` is the catalogue
--                price recorded at booking time and is never recomputed.
--           C. Money is NOT touched: no UPDATE of any existing amount_kobo,
--                price_kobo or booking row.
--
-- Style   : Forward-only. Idempotent. Additive only; safe to run repeatedly.
--           Every ALTER/ADD INDEX/ADD CONSTRAINT is guarded via
--           information_schema + a prepared statement because MySQL 8 and
--           MariaDB 10.x have no reliable `IF NOT EXISTS` on all of these.
--           No DROP. No CHECK constraints (portability; the application
--           enforces range ordering and snapshot consistency).
-- Engine  : InnoDB  |  Charset: utf8mb4 / utf8mb4_unicode_ci
-- Host    : cPanel shared hosting (MySQL 8 / MariaDB 10.x).
-- Order   : MUST run AFTER `database/schema.sql`, 001_admin_lockout.sql,
--           002_admin_v2.sql, 003_availability_audit.sql, 004_payment_token.sql,
--           005_discount.sql, 006_checkout_session.sql and
--           007_pricing_packages.sql (007 creates `rates` on fresh installs and
--           seeds the package rows this migration tags).
-- Run     : mysql -u <user> -p <db> < database/migrations/008_booking_packages_ranges.sql
-- Rollback: none (forward-only). Restore from backup to back out.
--
-- Semantics documented here for the application:
--   * booking_date .. booking_end_date is an INCLUSIVE range:
--       booking_end_date = booking_date      -> 1 day
--       booking_end_date = booking_date + 6  -> 7 days (weekly package)
--     booking_end_date IS NULL            -> legacy single day (booking_date only)
--   * billing_basis 'per_seat' -> price is charged for EACH seat; the package
--     total (package_price_kobo) is multiplied by the seat count (guests).
--   * billing_basis 'flat'     -> price is charged ONCE for the whole venue
--     regardless of seats.
--   * rates.billing_basis NULL -> not a bookable package (ad-hoc/day rate).
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 0. Preflight guard - confirm the tables 008 depends on exist. Pure SQL cannot
--    abort a piped script cleanly, so this prints an unmistakable banner. If it
--    prints PREFLIGHT FAILED, STOP and run 001-007 first.
-- -----------------------------------------------------------------------------
SELECT CASE
         WHEN EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings')
          AND EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rates')
          AND EXISTS (SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='venues')
         THEN 'PREFLIGHT OK'
         ELSE 'PREFLIGHT FAILED - run 001-007 first'
       END AS preflight;

-- =============================================================================
-- A. rates - package identity + booking semantics
-- =============================================================================

-- A.1 rates.package_key - stable machine key for a bookable package, unique per
--     venue. NULL for ordinary/day rates; UNIQUE() permits any number of NULLs.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rates' AND COLUMN_NAME='package_key');
SET @s := IF(@c=0, 'ALTER TABLE `rates` ADD COLUMN `package_key` VARCHAR(64) NULL DEFAULT NULL AFTER `unit`', 'SELECT "rates.package_key already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- A.2 rates.duration_days - inclusive number of days the package covers
--     (7/30/90/180 for the workstation packages). NULL = not a fixed package.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rates' AND COLUMN_NAME='duration_days');
SET @s := IF(@c=0, 'ALTER TABLE `rates` ADD COLUMN `duration_days` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `package_key`', 'SELECT "rates.duration_days already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- A.3 rates.billing_basis - how the price is applied to seats.
--     'per_seat' = price x guests; 'flat' = price once per venue. NULL = n/a.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rates' AND COLUMN_NAME='billing_basis');
SET @s := IF(@c=0, 'ALTER TABLE `rates` ADD COLUMN `billing_basis` ENUM(''per_seat'',''flat'') NULL DEFAULT NULL AFTER `duration_days`', 'SELECT "rates.billing_basis already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- A.4 rates.bookable - whether customers may book this rate online.
--     0 for every existing row by default; only the tagged packages set 1.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rates' AND COLUMN_NAME='bookable');
SET @s := IF(@c=0, 'ALTER TABLE `rates` ADD COLUMN `bookable` TINYINT(1) NOT NULL DEFAULT 0 AFTER `billing_basis`', 'SELECT "rates.bookable already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- A.5 UNIQUE (venue_id, package_key) - one row per package key per venue.
--     Multiple NULL package_key rows are permitted by MySQL/MariaDB unique
--     semantics, so ordinary/day rates are unaffected. Guarded via STATISTICS.
SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='rates' AND INDEX_NAME='uq_rates_venue_package');
SET @s := IF(@c=0, 'ALTER TABLE `rates` ADD UNIQUE KEY `uq_rates_venue_package` (`venue_id`, `package_key`)', 'SELECT "uq_rates_venue_package already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- A.6 Tag ONLY the four workstation package rows seeded by 007. Match on the
--     workspace venue key + the exact existing label, so only those four rows
--     change; price_kobo / label / unit / active are left untouched. Re-running
--     just re-writes identical values (idempotent).
--       label                                        package_key          days
--       Workstation 1-week package (per seat)     -> workspace-1-week      7
--       Workstation 1-month package (per seat)    -> workspace-1-month    30
--       Workstation 3-month package (per seat)    -> workspace-3-month    90
--       Workstation 6-month package (per seat)    -> workspace-6-month   180
UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`package_key`   = 'workspace-1-week',
       r.`duration_days` = 7,
       r.`billing_basis` = 'per_seat',
       r.`bookable`      = 1
 WHERE v.`key` = 'workspace'
   AND r.`label` = 'Workstation 1-week package (per seat)';

UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`package_key`   = 'workspace-1-month',
       r.`duration_days` = 30,
       r.`billing_basis` = 'per_seat',
       r.`bookable`      = 1
 WHERE v.`key` = 'workspace'
   AND r.`label` = 'Workstation 1-month package (per seat)';

UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`package_key`   = 'workspace-3-month',
       r.`duration_days` = 90,
       r.`billing_basis` = 'per_seat',
       r.`bookable`      = 1
 WHERE v.`key` = 'workspace'
   AND r.`label` = 'Workstation 3-month package (per seat)';

UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`package_key`   = 'workspace-6-month',
       r.`duration_days` = 180,
       r.`billing_basis` = 'per_seat',
       r.`bookable`      = 1
 WHERE v.`key` = 'workspace'
   AND r.`label` = 'Workstation 6-month package (per seat)';

-- =============================================================================
-- B. bookings - inclusive date range, rate reference, immutable package snapshot
-- =============================================================================

-- B.1 bookings.booking_end_date - INCLUSIVE last day of the booking. NULL keeps
--     legacy single-day behaviour (only `booking_date` is used). When set it
--     must be >= booking_date (enforced in the application; no CHECK here).
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='booking_end_date');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `booking_end_date` DATE NULL DEFAULT NULL AFTER `booking_date`', 'SELECT "bookings.booking_end_date already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.2 bookings.rate_id - the rates row that priced this booking (NULL for
--     legacy rows / manual pricing). FK ON DELETE RESTRICT so a priced booking
--     always keeps its rate row; ON UPDATE CASCADE follows rate id changes.
--     Guarded via KEY_COLUMN_USAGE so the constraint is not added twice.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='rate_id');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `rate_id` INT UNSIGNED NULL DEFAULT NULL AFTER `booking_end_date`', 'SELECT "bookings.rate_id already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @c := (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND CONSTRAINT_NAME='fk_bookings_rate' AND CONSTRAINT_TYPE='FOREIGN KEY');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD CONSTRAINT `fk_bookings_rate` FOREIGN KEY (`rate_id`) REFERENCES `rates` (`id`) ON UPDATE CASCADE ON DELETE RESTRICT', 'SELECT "fk_bookings_rate already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.3 bookings.package_key - frozen copy of rates.package_key at booking time.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='package_key');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `package_key` VARCHAR(64) NULL DEFAULT NULL AFTER `rate_id`', 'SELECT "bookings.package_key already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.4 bookings.package_label - frozen human-readable package name.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='package_label');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `package_label` VARCHAR(120) NULL DEFAULT NULL AFTER `package_key`', 'SELECT "bookings.package_label already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.5 bookings.package_days - frozen inclusive day count of the package.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='package_days');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `package_days` SMALLINT UNSIGNED NULL DEFAULT NULL AFTER `package_label`', 'SELECT "bookings.package_days already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.6 bookings.billing_basis - frozen 'per_seat' / 'flat' semantics. NULL for
--     legacy single-day bookings.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='billing_basis');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `billing_basis` ENUM(''per_seat'',''flat'') NULL DEFAULT NULL AFTER `package_days`', 'SELECT "bookings.billing_basis already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.7 bookings.package_price_kobo - IMMUTABLE snapshot of the package price in
--     kobo at booking time (catalogue price per seat or flat, per billing_basis).
--     The FINAL charge the customer pays stays in `amount_kobo`; it may differ
--     (discounts/seat multiplication) and is never overwritten by this column.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND COLUMN_NAME='package_price_kobo');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD COLUMN `package_price_kobo` INT UNSIGNED NULL DEFAULT NULL AFTER `billing_basis`', 'SELECT "bookings.package_price_kobo already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- B.8 idx_bookings_venue_range_status - serves range/overlap availability
--     lookups: WHERE venue_id = ? AND status IN (...) AND booking_date <= ?
--     AND COALESCE(booking_end_date, booking_date) >= ?. Guarded via STATISTICS.
SET @c := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bookings' AND INDEX_NAME='idx_bookings_venue_range_status');
SET @s := IF(@c=0, 'ALTER TABLE `bookings` ADD INDEX `idx_bookings_venue_range_status` (`venue_id`, `status`, `booking_date`, `booking_end_date`)', 'SELECT "idx_bookings_venue_range_status already exists"');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- No data backfill: existing bookings keep booking_end_date = NULL (single day)
-- and NULL package snapshot columns, so legacy behaviour and money are intact.

-- -----------------------------------------------------------------------------
-- 9. Verification (read-only; expected: 4 tagged package rows, all four new
--    bookings columns present). Safe to run any time.
-- -----------------------------------------------------------------------------
SELECT r.`id`, v.`key` AS venue_key, r.`package_key`, r.`duration_days`,
       r.`billing_basis`, r.`bookable`, r.`price_kobo`, r.`label`
  FROM `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
 WHERE r.`package_key` IS NOT NULL
 ORDER BY r.`duration_days`;

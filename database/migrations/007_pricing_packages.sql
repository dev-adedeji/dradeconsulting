-- =============================================================================
-- Drade Consulting - Published pricing + workspace packages (007_pricing_packages.sql)
-- -----------------------------------------------------------------------------
-- Purpose : Publish daily venue prices on `venues` and add per-seat workspace
--           package totals to `rates`. Online booking remains daily; packages
--           are shown/administratively configured only (no package checkout).
--           Workspace: 5,000 NGN per seat/day   -> 500000 kobo, unit 'day'
--           Training : 200,000 NGN per day      -> 20000000 kobo, unit 'day'
--           Outdoor  : 250,000 NGN per day      -> 25000000 kobo, unit 'day'
-- Style   : Forward-only. Idempotent. UPDATE-then-INSERT for rates so re-runs
--           update existing rows and never duplicate by venue+label.
-- Engine  : InnoDB  |  Charset: utf8mb4 / utf8mb4_unicode_ci
-- Host    : cPanel shared hosting (MySQL 8 / MariaDB).
-- Order   : AFTER database/schema.sql, 001_admin_lockout.sql, 002_admin_v2.sql.
-- Run     : mysql -u <user> -p <db> < database/migrations/007_pricing_packages.sql
-- Rollback: none (forward-only). Restore from backup to back out.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- 1. Rates table (self-sufficient on fresh installs that skipped 002). Matches
--    the 002_admin_v2 definitions so re-runs are a no-op.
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
-- 2. Published daily venue prices (kobo). UPDATE only touches existing keys;
--    fresh installs already get these from database/schema.sql seeds.
-- -----------------------------------------------------------------------------
UPDATE `venues` SET `price_kobo` = 500000,   `price_unit` = 'day' WHERE `key` = 'workspace';
UPDATE `venues` SET `price_kobo` = 20000000, `price_unit` = 'day' WHERE `key` = 'training';
UPDATE `venues` SET `price_kobo` = 25000000, `price_unit` = 'day' WHERE `key` = 'outdoor';

-- -----------------------------------------------------------------------------
-- 3. Workspace package totals (per seat; unit 'flat'). Labels are truthful:
--    the workspace daily price is 5,000 NGN/seat/day and these are discounted
--    package totals for one seat. Update-if-exists, then insert-if-missing to
--    avoid duplicates on re-run without a unique (venue_id,label) constraint.
-- -----------------------------------------------------------------------------

-- 1 week (7 days, 10% off): 5,000 x 7 x 0.90 = 31,500 NGN
UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`price_kobo` = 3150000, r.`unit` = 'flat', r.`active` = 1
 WHERE v.`key` = 'workspace' AND r.`label` = 'Workstation 1-week package (per seat)';
INSERT INTO `rates` (`venue_id`, `label`, `price_kobo`, `unit`, `active`)
SELECT v.`id`, 'Workstation 1-week package (per seat)', 3150000, 'flat', 1
  FROM `venues` v
 WHERE v.`key` = 'workspace'
   AND NOT EXISTS (SELECT 1 FROM `rates` r WHERE r.`venue_id` = v.`id`
                   AND r.`label` = 'Workstation 1-week package (per seat)');

-- 1 month (30 days, 15% off): 5,000 x 30 x 0.85 = 127,500 NGN
UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`price_kobo` = 12750000, r.`unit` = 'flat', r.`active` = 1
 WHERE v.`key` = 'workspace' AND r.`label` = 'Workstation 1-month package (per seat)';
INSERT INTO `rates` (`venue_id`, `label`, `price_kobo`, `unit`, `active`)
SELECT v.`id`, 'Workstation 1-month package (per seat)', 12750000, 'flat', 1
  FROM `venues` v
 WHERE v.`key` = 'workspace'
   AND NOT EXISTS (SELECT 1 FROM `rates` r WHERE r.`venue_id` = v.`id`
                   AND r.`label` = 'Workstation 1-month package (per seat)');

-- 3 months (90 days, 20% off): 5,000 x 90 x 0.80 = 360,000 NGN
UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`price_kobo` = 36000000, r.`unit` = 'flat', r.`active` = 1
 WHERE v.`key` = 'workspace' AND r.`label` = 'Workstation 3-month package (per seat)';
INSERT INTO `rates` (`venue_id`, `label`, `price_kobo`, `unit`, `active`)
SELECT v.`id`, 'Workstation 3-month package (per seat)', 36000000, 'flat', 1
  FROM `venues` v
 WHERE v.`key` = 'workspace'
   AND NOT EXISTS (SELECT 1 FROM `rates` r WHERE r.`venue_id` = v.`id`
                   AND r.`label` = 'Workstation 3-month package (per seat)');

-- 6 months (180 days, 30% off): 5,000 x 180 x 0.70 = 630,000 NGN
UPDATE `rates` r JOIN `venues` v ON v.`id` = r.`venue_id`
   SET r.`price_kobo` = 63000000, r.`unit` = 'flat', r.`active` = 1
 WHERE v.`key` = 'workspace' AND r.`label` = 'Workstation 6-month package (per seat)';
INSERT INTO `rates` (`venue_id`, `label`, `price_kobo`, `unit`, `active`)
SELECT v.`id`, 'Workstation 6-month package (per seat)', 63000000, 'flat', 1
  FROM `venues` v
 WHERE v.`key` = 'workspace'
   AND NOT EXISTS (SELECT 1 FROM `rates` r WHERE r.`venue_id` = v.`id`
                   AND r.`label` = 'Workstation 6-month package (per seat)');

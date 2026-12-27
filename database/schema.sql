-- =============================================================================
-- Drade Consulting — Booking & Payments schema
-- -----------------------------------------------------------------------------
-- Purpose : Create the full MySQL schema for the booking/enquiry + Paystack
--           payment system used by the public site and admin area.
-- Engine  : InnoDB (transactions + FK + row locking for double-booking safety)
-- Charset : utf8mb4 / utf8mb4_unicode_ci (full Unicode; Nigerian names, symbols)
-- Host    : cPanel shared hosting (MySQL).
-- Note    : Time zone is NOT stored here. The application sets
--           SET time_zone = '+01:00' (Africa/Lagos) per connection (PHP).
-- Safety  : This file is forward-only and idempotent-ish (CREATE ... IF NOT
--           EXISTS). It seeds reference data (venues + settings). It does NOT
--           drop or alter existing tables. Run once against the target DB.
-- NOTE    : Venue tables are created first, then `rates` (needed because
--           `bookings.rate_id` is a foreign key to rates; migration 002/007
--           also create rates and must stay compatible with this definition).
-- =============================================================================

SET NAMES utf8mb4;
SET time_zone = '+01:00'; -- Africa/Lagos (WAT, no DST). PHP also sets this per connection.

-- -----------------------------------------------------------------------------
-- venues — the physical spaces that can be booked.
-- price_kobo stores the published daily price in kobo; price_unit = 'day'.
-- 0 = "pricing on request". Workspace is charged per seat/day (price_unit
-- 'day'); training and outdoor are flat per day. Package totals live in
-- `rates` (see migration 007_pricing_packages.sql).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `venues` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `key`         VARCHAR(32) NOT NULL,
    `name`        VARCHAR(120) NOT NULL,
    `price_kobo`  INT UNSIGNED NOT NULL DEFAULT 0,
    `price_unit`  ENUM('hour','day','flat') NOT NULL DEFAULT 'flat',
    `capacity`    SMALLINT UNSIGNED NULL DEFAULT NULL,
    `active`      TINYINT(1) NOT NULL DEFAULT 1,
    `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_venues_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- rates — dedicated per-venue rate rows (day pricing and bookable packages).
-- venues.price_kobo/price_unit stay as the venue default. Created here BEFORE
-- bookings because bookings.rate_id references it; this definition matches
-- migrations 002_admin_v2.sql, 007_pricing_packages.sql and
-- 008_booking_packages_ranges.sql so CREATE ... IF NOT EXISTS is a no-op when
-- the migrations have already run.
--   package_key   stable machine key of a bookable package (NULL = day/ad-hoc);
--                 UNIQUE (venue_id, package_key) allows many NULLs.
--   duration_days inclusive number of days the package covers (7/30/90/180).
--   billing_basis 'per_seat' (price x seats) or 'flat' (price once per venue);
--                 NULL = not a package.
--   bookable      1 = customers may book this rate online. The four workstation
--                 package rows seeded by 007 are tagged by migration 008.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `rates` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `venue_id`      INT UNSIGNED NOT NULL,
    `label`         VARCHAR(120) NOT NULL,
    `price_kobo`    INT UNSIGNED NOT NULL DEFAULT 0,
    `unit`          ENUM('hour','day','flat') NOT NULL DEFAULT 'flat',
    `package_key`   VARCHAR(64) NULL DEFAULT NULL,
    `duration_days` SMALLINT UNSIGNED NULL DEFAULT NULL,
    `billing_basis` ENUM('per_seat','flat') NULL DEFAULT NULL,
    `bookable`      TINYINT(1) NOT NULL DEFAULT 0,
    `active`        TINYINT(1) NOT NULL DEFAULT 1,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_rates_venue_package` (`venue_id`, `package_key`),
    KEY `idx_rates_venue` (`venue_id`, `active`),
    CONSTRAINT `fk_rates_venue`
        FOREIGN KEY (`venue_id`) REFERENCES `venues` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- bookings — a request/enquiry that progresses to a paid, confirmed booking.
-- amount_kobo is set by staff after confirming availability (enquiry-first flow).
--
-- DATE RANGES: `booking_date` .. `booking_end_date` is an INCLUSIVE range.
--   booking_end_date = booking_date          -> 1 day
--   booking_end_date = booking_date + 6      -> 7 days (weekly package)
--   booking_end_date IS NULL                 -> legacy single-day booking
--   (only `booking_date` is used; backward-compatible with pre-package data)
-- The application enforces booking_end_date >= booking_date (no CHECK here for
-- MySQL/MariaDB portability).
--
-- PACKAGE SNAPSHOT (nullable; populated for package bookings by migration
-- 008_booking_packages_ranges.sql, which also adds these columns to existing
-- installs):
--   rate_id            -> rates(id) priced this booking (FK ON DELETE RESTRICT).
--   package_key/label  -> frozen package identity at booking time.
--   package_days       -> inclusive day count of the package.
--   billing_basis      -> 'per_seat' (total = price x seats) or 'flat'
--                         (total = price once per venue).
--   package_price_kobo -> IMMUTABLE catalogue snapshot used for pricing. The
--                         FINAL charged total is `amount_kobo` and is never
--                         derived from this column at read time.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `bookings` (
    `id`                  INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `reference`           VARCHAR(24) NOT NULL,
    `venue_id`            INT UNSIGNED NOT NULL,
    `booking_date`        DATE NOT NULL,
    `booking_end_date`    DATE NULL DEFAULT NULL,
    `rate_id`             INT UNSIGNED NULL DEFAULT NULL,
    `package_key`         VARCHAR(64) NULL DEFAULT NULL,
    `package_label`       VARCHAR(120) NULL DEFAULT NULL,
    `package_days`        SMALLINT UNSIGNED NULL DEFAULT NULL,
    `billing_basis`       ENUM('per_seat','flat') NULL DEFAULT NULL,
    `package_price_kobo`  INT UNSIGNED NULL DEFAULT NULL,
    `start_time`          TIME NOT NULL,
    `end_time`            TIME NOT NULL,
    `guests`              SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    `customer_name`       VARCHAR(100) NOT NULL,
    `customer_email`      VARCHAR(150) NOT NULL,
    `customer_phone`      VARCHAR(35) NULL DEFAULT NULL,
    `purpose`             VARCHAR(120) NULL DEFAULT NULL,
    `notes`               TEXT NULL DEFAULT NULL,
    `amount_kobo`         INT UNSIGNED NOT NULL DEFAULT 0,
    `currency`            CHAR(3) NOT NULL DEFAULT 'NGN',
    `status`              ENUM('new','reviewing','confirmed','declined','paid','cancelled','refunded')
                            NOT NULL DEFAULT 'new',
    `gateway`             VARCHAR(20) NULL DEFAULT NULL,
    `gateway_ref`         VARCHAR(80) NULL DEFAULT NULL,
    `gateway_checkout_url` VARCHAR(512) NULL DEFAULT NULL,
    `gateway_checkout_amount_kobo` INT UNSIGNED NULL DEFAULT NULL,
    `payment_verified_at` DATETIME NULL DEFAULT NULL,
    `price_set_at`        DATETIME NULL DEFAULT NULL,
    `staff_note`          TEXT NULL DEFAULT NULL,
    `created_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_bookings_reference` (`reference`),
    KEY `idx_bookings_venue_date_status` (`venue_id`, `booking_date`, `status`),
    KEY `idx_bookings_venue_range_status` (`venue_id`, `status`, `booking_date`, `booking_end_date`),
    KEY `idx_bookings_customer_email` (`customer_email`),
    KEY `idx_bookings_rate` (`rate_id`),
    CONSTRAINT `fk_bookings_venue`
        FOREIGN KEY (`venue_id`) REFERENCES `venues` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_bookings_rate`
        FOREIGN KEY (`rate_id`) REFERENCES `rates` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- availability_blocks — staff blocks; NULL start/end means whole-day block.
-- Read by the pricing/availability endpoint to subtract blocked slots.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `availability_blocks` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `venue_id`    INT UNSIGNED NOT NULL,
    `block_date`  DATE NOT NULL,
    `start_time`  TIME NULL DEFAULT NULL,
    `end_time`    TIME NULL DEFAULT NULL,
    `reason`      VARCHAR(160) NULL DEFAULT NULL,
    `created_by`  VARCHAR(100) NULL DEFAULT NULL,
    `created_at`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_blocks_venue_date` (`venue_id`, `block_date`),
    CONSTRAINT `fk_blocks_venue`
        FOREIGN KEY (`venue_id`) REFERENCES `venues` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- admin_users — single-admin bootstrap today; unique email allows more later.
-- password_hash is a bcrypt hash produced by password_hash() in PHP.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_users` (
    `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `email`         VARCHAR(150) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_login_at` DATETIME NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_admin_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- settings — editable key/value store (cancellation policy, WhatsApp, emails).
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `settings` (
    `setting_key`   VARCHAR(64) NOT NULL,
    `setting_value` TEXT NULL DEFAULT NULL,
    PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- -----------------------------------------------------------------------------
-- webhook_events — idempotency/audit for gateway webhooks.
-- UNIQUE (gateway, event_id) lets the webhook handler INSERT ... and ignore
-- duplicates (ON DUPLICATE KEY IGNORE pattern) so replays are safe.
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `webhook_events` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `gateway`        VARCHAR(20) NOT NULL,
    `event_id`       VARCHAR(120) NOT NULL,
    `payload_sha256` CHAR(64) NOT NULL,
    `received_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_gateway_event` (`gateway`, `event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =============================================================================
-- Seed data (idempotent: INSERT IGNORE keeps existing rows on re-run)
-- =============================================================================

-- Three bookable spaces. Keys are exactly: training, workspace, outdoor.
-- Prices are in kobo (NGN x 100): workspace 5,000/seat/day, training
-- 200,000/day, outdoor 250,000/day. Names match the public site wording.
INSERT IGNORE INTO `venues` (`key`, `name`, `price_kobo`, `price_unit`, `capacity`, `active`) VALUES
    ('training',  'Training & Conference Hall', 20000000, 'day', NULL, 1),
    ('workspace', 'Library & Shared Workspace', 500000, 'day', NULL, 1),
    ('outdoor',   'Outdoor Event & Garden Space', 25000000, 'day', NULL, 1);

-- Editable settings. Placeholder cancellation policy; notification recipients.
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
    ('cancellation_policy', 'Cancellation and refund terms are confirmed on request. Please contact us before cancelling a confirmed booking.'),
    ('whatsapp_enabled',    '1'),
    ('whatsapp_number',     '2347055555987'),
    ('booking_email',       'booking@dradeconsulting.com.ng'),
    ('notify_email',        'info@dradeconsulting.com.ng');

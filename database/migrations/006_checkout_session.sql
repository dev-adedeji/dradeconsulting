-- Reuse the same checkout for repeated opens of a booking payment link.
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'gateway_checkout_url');
SET @s := IF(@c = 0, 'ALTER TABLE bookings ADD COLUMN gateway_checkout_url VARCHAR(512) NULL DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'gateway_checkout_amount_kobo');
SET @s := IF(@c = 0, 'ALTER TABLE bookings ADD COLUMN gateway_checkout_amount_kobo INT UNSIGNED NULL DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @s;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

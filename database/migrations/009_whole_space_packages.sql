-- Requires 008_booking_packages_ranges.sql.
-- Seed flat packages from each venue's daily rate at migration time.
-- Re-running this migration preserves any existing package configuration.

INSERT INTO `rates` (
    `venue_id`, `label`, `price_kobo`, `unit`, `package_key`,
    `duration_days`, `billing_basis`, `bookable`, `active`
)
SELECT
    venue.`id`,
    CONCAT(package.term, ' package'),
    ROUND(venue.`price_kobo` * package.days * package.pay_percent / 100, 0),
    'flat',
    CONCAT(venue.`key`, '-', package.term),
    package.days,
    'flat',
    1,
    1
FROM `venues` AS venue
CROSS JOIN (
    SELECT '1-week' AS term, 7 AS days, 90 AS pay_percent
    UNION ALL SELECT '1-month', 30, 85
    UNION ALL SELECT '3-month', 90, 80
    UNION ALL SELECT '6-month', 180, 70
) AS package
WHERE venue.`key` IN ('training', 'outdoor')
  AND venue.`price_kobo` > 0
  AND venue.`price_unit` = 'day'
  AND NOT EXISTS (
    SELECT 1 FROM `rates` AS existing
    WHERE existing.`venue_id` = venue.`id`
      AND existing.`package_key` = CONCAT(venue.`key`, '-', package.term)
  );

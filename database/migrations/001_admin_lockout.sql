-- Drade Consulting - admin login/setup lockout (forward-only, idempotent).
-- Run this once on the live database before relying on admin lockout:
--   mysql -u <user> -p <db> < database/migrations/001_admin_lockout.sql
-- If it has not been run, the application still throttles via its file
-- counter with a fixed delay; the table just makes the limit authoritative.

CREATE TABLE IF NOT EXISTS `admin_login_attempts` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`        VARCHAR(150) NOT NULL,
  `ip`           VARCHAR(45)  NOT NULL,
  `attempted_at` DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  INDEX `idx_admin_login_attempts_email` (`email`),
  INDEX `idx_admin_login_attempts_ip` (`ip`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

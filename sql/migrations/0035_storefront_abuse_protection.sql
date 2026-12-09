-- Storefront abuse protection (docs/features/storefront-abuse-protection.md). Safe to run repeatedly.
-- Columns are added only when missing (MySQL 8 has no ADD COLUMN IF NOT EXISTS). Existing accounts count
-- as verified (DEFAULT 1); register.php creates new accounts unverified.
SET @c = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXusers' AND COLUMN_NAME = 'users_email_verified');
SET @ddl = IF(@c = 0, 'ALTER TABLE `DB_PREFIXusers` ADD COLUMN `users_email_verified` TINYINT(1) NOT NULL DEFAULT 1', 'SELECT 1');
PREPARE abuse_stmt FROM @ddl; EXECUTE abuse_stmt; DEALLOCATE PREPARE abuse_stmt;
SET @c = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXusers' AND COLUMN_NAME = 'users_email_verify_token');
SET @ddl = IF(@c = 0, 'ALTER TABLE `DB_PREFIXusers` ADD COLUMN `users_email_verify_token` CHAR(64) NULL', 'SELECT 1');
PREPARE abuse_stmt FROM @ddl; EXECUTE abuse_stmt; DEALLOCATE PREPARE abuse_stmt;
SET @c = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXusers' AND COLUMN_NAME = 'users_email_verify_expires');
SET @ddl = IF(@c = 0, 'ALTER TABLE `DB_PREFIXusers` ADD COLUMN `users_email_verify_expires` DATETIME NULL', 'SELECT 1');
PREPARE abuse_stmt FROM @ddl; EXECUTE abuse_stmt; DEALLOCATE PREPARE abuse_stmt;
SET @c = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXusers' AND COLUMN_NAME = 'billing_server_limit');
SET @ddl = IF(@c = 0, 'ALTER TABLE `DB_PREFIXusers` ADD COLUMN `billing_server_limit` INT NULL', 'SELECT 1');
PREPARE abuse_stmt FROM @ddl; EXECUTE abuse_stmt; DEALLOCATE PREPARE abuse_stmt;
CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_coupon_redemptions` (
  `coupon_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `invoice_id` INT NOT NULL,
  `redeemed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`coupon_id`, `user_id`),
  KEY `idx_coupon_redemptions_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS `DB_PREFIXbilling_rate_limit` (
  `bucket` VARCHAR(40) NOT NULL,
  `key_hash` CHAR(64) NOT NULL,
  `window_start` DATETIME NOT NULL,
  `count` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`bucket`, `key_hash`, `window_start`),
  KEY `idx_rate_limit_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

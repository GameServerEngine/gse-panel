-- Each remote server is an independent storefront location. Safe to run repeatedly.
SET @column_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXremote_servers' AND COLUMN_NAME = 'storefront_enabled');
SET @ddl = IF(@column_exists = 0, 'ALTER TABLE `DB_PREFIXremote_servers` ADD COLUMN `storefront_enabled` TINYINT(1) NOT NULL DEFAULT 1', 'SELECT 1');
PREPARE storefront_agent_switch_stmt FROM @ddl;
EXECUTE storefront_agent_switch_stmt;
DEALLOCATE PREPARE storefront_agent_switch_stmt;

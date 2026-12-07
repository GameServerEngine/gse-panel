SET @column_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXremote_servers' AND COLUMN_NAME = 'stats_enabled');
SET @ddl = IF(@column_exists = 0, 'ALTER TABLE `DB_PREFIXremote_servers` ADD COLUMN `stats_enabled` TINYINT(1) NOT NULL DEFAULT 1', 'SELECT 1');
PREPARE stats_agent_switch_stmt FROM @ddl;
EXECUTE stats_agent_switch_stmt;
DEALLOCATE PREPARE stats_agent_switch_stmt;
UPDATE `DB_PREFIXremote_servers` SET `stats_enabled` = 0 WHERE EXISTS (SELECT 1 FROM `DB_PREFIXsettings` WHERE `setting` = 'status_history_enabled' AND `value` = '0');
DELETE FROM `DB_PREFIXsettings` WHERE `setting` = 'status_history_enabled';
CREATE TABLE IF NOT EXISTS `DB_PREFIXserver_baseline` (
  `remote_server_id` INT NOT NULL,
  `measured_at` INT UNSIGNED NOT NULL,
  `cpu_model` VARCHAR(128) NOT NULL,
  `cores` SMALLINT UNSIGNED NULL,
  `cpu_score` INT UNSIGNED NULL,
  `disk_write_mb_s` DECIMAL(9,1) NULL,
  `fsync_ms_avg` DECIMAL(9,2) NULL,
  `fsync_ms_p95` DECIMAL(9,2) NULL,
  `error` VARCHAR(255) NULL,
  PRIMARY KEY (`remote_server_id`, `measured_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

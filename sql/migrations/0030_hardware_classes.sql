-- Hardware classes: every agent gets a class A (high end), B, C (low-end VPS) or D (bottom line); each game gets the lowest class it may run on.
-- NULL hardware_class = not classified yet. Safe to run twice.
SET @has_col = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXremote_servers' AND COLUMN_NAME = 'hardware_class'
);
SET @ddl = IF(@has_col > 0, 'SELECT 1',
  'ALTER TABLE `DB_PREFIXremote_servers` ADD COLUMN `hardware_class` char(1) DEFAULT NULL');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
CREATE TABLE IF NOT EXISTS DB_PREFIXcatalog_game_class (
  home_cfg_id int NOT NULL,
  min_class char(1) NOT NULL,
  updated_at datetime DEFAULT NULL,
  PRIMARY KEY (home_cfg_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

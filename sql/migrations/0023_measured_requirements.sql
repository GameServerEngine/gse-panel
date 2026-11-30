-- Measured game requirements (spec section 18).
-- game_measurement_day: a small daily summary of game_sample (which keeps raw rows only a few hours), one row per game + build + operating system + day.
-- placement_measured: per game the build the administrator says is installed now, and the approved measured numbers (approved_at 0 = nothing approved).
CREATE TABLE IF NOT EXISTS DB_PREFIXgame_measurement_day (
  game_key VARCHAR(64) NOT NULL,
  build VARCHAR(64) NOT NULL DEFAULT '',
  platform VARCHAR(8) NOT NULL DEFAULT '',
  day_start INT UNSIGNED NOT NULL,
  idle_samples INT UNSIGNED NOT NULL DEFAULT 0,
  active_samples INT UNSIGNED NOT NULL DEFAULT 0,
  unknown_samples INT UNSIGNED NOT NULL DEFAULT 0,
  max_players INT UNSIGNED NOT NULL DEFAULT 0,
  instances_json TEXT NULL,
  ram_peak_b BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ram_p95_b BIGINT UNSIGNED NOT NULL DEFAULT 0,
  cpu_peak DECIMAL(8,3) NOT NULL DEFAULT 0,
  cpu_p95 DECIMAL(8,3) NOT NULL DEFAULT 0,
  install_b BIGINT UNSIGNED NOT NULL DEFAULT 0,
  last_sample_at INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (game_key, build, platform, day_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS DB_PREFIXplacement_measured (
  home_cfg_id INT NOT NULL,
  current_build VARCHAR(64) NOT NULL DEFAULT '',
  approved_build VARCHAR(64) NOT NULL DEFAULT '',
  ram_base_mb DECIMAL(10,1) NULL,
  ram_slot_mb DECIMAL(10,2) NULL,
  cpu_base DECIMAL(6,3) NULL,
  cpu_slot DECIMAL(6,3) NULL,
  disk_gb DECIMAL(8,1) NULL,
  staging_gb DECIMAL(8,1) NULL,
  evidence_json TEXT NULL,
  approved_by INT NOT NULL DEFAULT 0,
  approved_at BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (home_cfg_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- Player count at the time of each sample (NULL = unknown), so measurements can be judged by occupancy.
SET @ddl = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXgame_sample' AND COLUMN_NAME = 'players') = 0,
  'ALTER TABLE DB_PREFIXgame_sample ADD COLUMN players SMALLINT UNSIGNED NULL AFTER state',
  'SELECT 1'));
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Resource restrictions found by the status poller, with the review state an administrator sets.
-- One row per game + agent + stable reason code (home_cfg_id 0 = a whole agent, for missing or stale telemetry).
-- state: pending (needs review), accepted (administrator agrees the game stays unavailable) or resolved (cleared; the row is kept as history).
CREATE TABLE IF NOT EXISTS DB_PREFIXplacement_alert (
  alert_id INT NOT NULL AUTO_INCREMENT,
  home_cfg_id INT NOT NULL DEFAULT 0,
  remote_server_id INT NOT NULL,
  reason_code VARCHAR(32) NOT NULL,
  state VARCHAR(10) NOT NULL DEFAULT 'pending',
  signature CHAR(32) NOT NULL DEFAULT '',
  details_json MEDIUMTEXT NULL,
  first_seen_at BIGINT NOT NULL DEFAULT 0,
  last_seen_at BIGINT NOT NULL DEFAULT 0,
  notification_id INT NOT NULL DEFAULT 0,
  reviewed_by INT NOT NULL DEFAULT 0,
  reviewed_at BIGINT NOT NULL DEFAULT 0,
  review_note VARCHAR(500) NOT NULL DEFAULT '',
  resolved_at BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (alert_id),
  UNIQUE KEY restriction_identity (home_cfg_id, remote_server_id, reason_code)
) ENGINE=InnoDB;
-- Every opening, acceptance, change and resolution of a restriction, with the notice that was sent. Never deleted.
CREATE TABLE IF NOT EXISTS DB_PREFIXplacement_alert_history (
  history_id INT NOT NULL AUTO_INCREMENT,
  alert_id INT NOT NULL,
  happened_at BIGINT NOT NULL DEFAULT 0,
  event VARCHAR(16) NOT NULL,
  notification_id INT NOT NULL DEFAULT 0,
  user_id INT NOT NULL DEFAULT 0,
  note VARCHAR(500) NOT NULL DEFAULT '',
  PRIMARY KEY (history_id),
  KEY alert_time (alert_id, happened_at)
) ENGINE=InnoDB;
-- The colour of a notice: blue, yellow or red.
SET @column_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXnotification' AND COLUMN_NAME = 'level'
);
SET @ddl = IF(@column_exists = 0,
  'ALTER TABLE `DB_PREFIXnotification` ADD COLUMN `level` VARCHAR(8) NOT NULL DEFAULT ''blue''',
  'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

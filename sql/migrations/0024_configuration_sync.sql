-- No imported baseline is seeded: only a successful administrator import establishes it.
-- Transactions must protect config rows, mod rows and the successful-import manifest together.
ALTER TABLE DB_PREFIXconfig_homes ENGINE=InnoDB;
ALTER TABLE DB_PREFIXconfig_mods ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS DB_PREFIXconfiguration_import (
  xml_file VARCHAR(64) NOT NULL,
  game_key VARCHAR(64) NOT NULL DEFAULT '',
  content_hash CHAR(64) NOT NULL DEFAULT '',
  variants_json TEXT NOT NULL,
  database_json MEDIUMTEXT NOT NULL,
  imported_xml MEDIUMTEXT NOT NULL,
  imported_at BIGINT NOT NULL DEFAULT 0,
  attempted_at BIGINT NOT NULL DEFAULT 0,
  last_error TEXT NOT NULL,
  retired_at BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (xml_file)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS DB_PREFIXconfiguration_check (
  check_id INT NOT NULL,
  checked_at BIGINT NOT NULL DEFAULT 0,
  report_json MEDIUMTEXT NOT NULL,
  PRIMARY KEY (check_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO DB_PREFIXconfiguration_check (check_id, checked_at, report_json) SELECT 1, 0, '{}'
WHERE NOT EXISTS (SELECT 1 FROM DB_PREFIXconfiguration_check WHERE check_id = 1);
ALTER TABLE DB_PREFIXnotification ADD COLUMN issue_key VARCHAR(64) NULL;
ALTER TABLE DB_PREFIXnotification ADD COLUMN resolved_at BIGINT NULL;

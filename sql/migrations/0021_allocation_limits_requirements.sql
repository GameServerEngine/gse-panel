-- Resource allocation: scoped allowances and manual game requirements. Existing billing_config values are untouched.
-- placement_limits: remote_server_id 0 = every agent, home_cfg_id 0 = every game. NULL percent = Inherit.
--   (agent, 0) = one agent, (0, game) = one game, (agent, game) = one game on one agent.
CREATE TABLE IF NOT EXISTS DB_PREFIXplacement_limits (
  remote_server_id INT NOT NULL DEFAULT 0,
  home_cfg_id INT NOT NULL DEFAULT 0,
  cpu_pct TINYINT NULL,
  ram_pct TINYINT NULL,
  disk_pct TINYINT NULL,
  updated_at BIGINT NOT NULL DEFAULT 0,
  PRIMARY KEY (remote_server_id, home_cfg_id)
) ENGINE=InnoDB;
-- placement_requirements: what a game is expected to need. home_cfg_id 0 = the general fallback for unknown games.
-- mode is default, manual or measured. An empty (NULL) field inherits the game-family guess or the general fallback.
CREATE TABLE IF NOT EXISTS DB_PREFIXplacement_requirements (
  home_cfg_id INT NOT NULL PRIMARY KEY,
  mode VARCHAR(8) NOT NULL DEFAULT 'default',
  ram_base_mb DECIMAL(10,1) NULL,
  ram_slot_mb DECIMAL(10,2) NULL,
  cpu_base DECIMAL(6,3) NULL,
  cpu_slot DECIMAL(6,3) NULL,
  disk_gb DECIMAL(8,1) NULL,
  staging_gb DECIMAL(8,1) NULL,
  updated_at BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

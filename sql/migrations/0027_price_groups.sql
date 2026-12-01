-- Commercial intelligence phase 5: pricing groups, manual game assignments and the price change log.
-- price_group: a class of games (Classic ... Intensive). The reference demand (ram/cpu/disk) classifies games and feeds the formula price.
-- A NULL margin or price means "inherited": the formula (price_groups.php) supplies it.
CREATE TABLE IF NOT EXISTS DB_PREFIXprice_group (
  group_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL,
  sort_order INT NOT NULL DEFAULT 0,
  ram_base_mb DECIMAL(10,1) NOT NULL DEFAULT 0,
  ram_slot_mb DECIMAL(10,2) NOT NULL DEFAULT 0,
  cpu_base DECIMAL(6,3) NOT NULL DEFAULT 0,
  cpu_slot DECIMAL(6,3) NOT NULL DEFAULT 0,
  disk_gb DECIMAL(8,1) NOT NULL DEFAULT 0,
  margin_pct DECIMAL(5,2) NULL,
  per_slot_price DECIMAL(10,4) NULL,
  base_slots INT NULL,
  base_price DECIMAL(10,2) NULL,
  extra_price DECIMAL(10,4) NULL,
  tier_small DECIMAL(10,2) NULL,
  tier_medium DECIMAL(10,2) NULL,
  tier_large DECIMAL(10,2) NULL,
  tier_full DECIMAL(10,2) NULL,
  updated_at BIGINT NOT NULL DEFAULT 0,
  UNIQUE KEY price_group_name (name)
) ENGINE=InnoDB;
-- price_group_game: a game put in a group by hand. No row = classified automatically.
CREATE TABLE IF NOT EXISTS DB_PREFIXprice_group_game (
  game_key VARCHAR(100) NOT NULL PRIMARY KEY,
  group_id INT NOT NULL,
  updated_at BIGINT NOT NULL DEFAULT 0,
  KEY price_group_game_group (group_id)
) ENGINE=InnoDB;
-- price_change_log: every price Assign Prices changed (offer row only; orders, subscriptions and invoices are never touched).
CREATE TABLE IF NOT EXISTS DB_PREFIXprice_change_log (
  change_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  batch VARCHAR(32) NOT NULL,
  changed_at BIGINT NOT NULL,
  admin_user VARCHAR(100) NOT NULL DEFAULT '',
  home_cfg_id INT NOT NULL,
  remote_server_id INT NOT NULL,
  field VARCHAR(60) NOT NULL,
  old_value VARCHAR(40) NULL,
  new_value VARCHAR(40) NULL,
  reason VARCHAR(200) NOT NULL DEFAULT '',
  KEY price_change_batch (batch),
  KEY price_change_game (home_cfg_id, remote_server_id)
) ENGINE=InnoDB;
-- competitor_price: what one competitor charges for a comparable product, as found by Check Competitors (information only, never a price source).
CREATE TABLE IF NOT EXISTS DB_PREFIXcompetitor_price (
  price_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  home_cfg_id INT NOT NULL,
  provider VARCHAR(100) NOT NULL,
  game VARCHAR(100) NOT NULL DEFAULT '',
  platform VARCHAR(20) NOT NULL DEFAULT '',
  configuration VARCHAR(120) NOT NULL DEFAULT '',
  slots_min INT NOT NULL DEFAULT 0,
  slots_max INT NOT NULL DEFAULT 0,
  ram_gb DECIMAL(8,2) NULL,
  location VARCHAR(100) NOT NULL DEFAULT '',
  price DECIMAL(10,4) NOT NULL,
  currency CHAR(3) NOT NULL,
  per VARCHAR(10) NOT NULL DEFAULT 'SLOT',
  period VARCHAR(10) NOT NULL DEFAULT 'monthly',
  source VARCHAR(255) NOT NULL DEFAULT '',
  collected_at BIGINT NOT NULL DEFAULT 0,
  KEY competitor_price_game (home_cfg_id)
) ENGINE=InnoDB;

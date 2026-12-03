-- Simpler resource allocation: only RAM and disk decide, and allowances exist only for the whole panel and for one agent.
-- placement_limits keeps one row per agent (remote_server_id) with ram_pct and disk_pct. NULL = use the global allowance.
-- The per-game rows, the game-on-agent rows and the CPU column are removed, because nothing reads them any more.
-- Safe to run twice: each step first checks whether it is still needed.
SET @old_layout = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXplacement_limits' AND COLUMN_NAME = 'home_cfg_id'
);
SET @ddl = IF(@old_layout = 0, 'SELECT 1',
  'DELETE FROM `DB_PREFIXplacement_limits` WHERE home_cfg_id <> 0 OR remote_server_id = 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
SET @ddl = IF(@old_layout = 0, 'SELECT 1',
  'ALTER TABLE `DB_PREFIXplacement_limits` DROP PRIMARY KEY, DROP COLUMN home_cfg_id, DROP COLUMN cpu_pct, ADD PRIMARY KEY (remote_server_id)');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
-- A row with neither percentage (an agent that only had a CPU allowance) now means nothing; "no row" says the same.
DELETE FROM DB_PREFIXplacement_limits WHERE ram_pct IS NULL AND disk_pct IS NULL;
-- The "approve measured requirements" flow is gone. A game that was on MEASURED keeps its approved numbers as its own saved
-- numbers (mode manual), so it is not suddenly judged on the defaults. Then the measured table is dropped.
-- Measured usage is still collected in game_measurement_day and shown as a hint.
SET @has_measured = (
  SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXplacement_measured'
);
SET @ddl = IF(@has_measured = 0, 'SELECT 1',
  'UPDATE `DB_PREFIXplacement_requirements` pr JOIN `DB_PREFIXplacement_measured` pm ON pm.home_cfg_id = pr.home_cfg_id
   SET pr.mode = ''manual'', pr.ram_base_mb = pm.ram_base_mb, pr.ram_slot_mb = pm.ram_slot_mb, pr.cpu_base = pm.cpu_base,
       pr.cpu_slot = pm.cpu_slot, pr.disk_gb = pm.disk_gb, pr.staging_gb = pm.staging_gb
   WHERE pr.mode = ''measured'' AND pm.approved_at > 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
DROP TABLE IF EXISTS DB_PREFIXplacement_measured;
-- Any other game still on MEASURED goes back to the defaults.
UPDATE DB_PREFIXplacement_requirements SET mode = 'default' WHERE mode = 'measured';

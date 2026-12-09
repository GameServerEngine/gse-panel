-- Optional hard RAM ceiling for a game's per-slot placement estimate.
-- Safe to run when billing install version 28 already added the column (an upgrade) or not (a fresh build).
SET @gse_has_ram_max := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'DB_PREFIXplacement_requirements' AND COLUMN_NAME = 'ram_max_mb');
SET @gse_sql := IF(@gse_has_ram_max = 0, 'ALTER TABLE `DB_PREFIXplacement_requirements` ADD COLUMN `ram_max_mb` INT NULL AFTER `ram_slot_mb`', 'SELECT 1');
PREPARE gse_stmt FROM @gse_sql;
EXECUTE gse_stmt;
DEALLOCATE PREPARE gse_stmt;

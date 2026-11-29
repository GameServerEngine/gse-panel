-- Automatic agent install: the optional jump host was removed (one simple form, direct SSH only).
-- Drops its five columns from the job table. Safe to re-run and safe on installs that never had them:
-- guarded with an information_schema check, like 0005, because DROP COLUMN IF EXISTS is not available
-- on every supported MySQL version. The runner replaces DB_PREFIX with the configured table prefix.

SET @jump_exists = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'DB_PREFIXagent_deploy_job'
    AND COLUMN_NAME = 'jump_host'
);

SET @ddl = IF(@jump_exists > 0,
  'ALTER TABLE `DB_PREFIXagent_deploy_job` DROP COLUMN `jump_host`, DROP COLUMN `jump_port`, DROP COLUMN `jump_user`, DROP COLUMN `jump_host_key`, DROP COLUMN `jump_host_key_fp`',
  'SELECT 1'
);

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

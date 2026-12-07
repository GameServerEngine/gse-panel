<?php

//- version
//- name
//- menu entries
//- sql installation queries

//* navigation.xml (OPTIONAL):

$module_title = "Backup/Restore";
$module_version = "1.2";
$db_version = 2;
$module_required = false;
$module_menus = array(
    array( 'subpage' => 'backup_admin', 'name' => 'Backup/Restore Admin', 'group' => 'admin' )
);

$install_queries = array();

// -----------------------------------------------------------------------
// db_version 1 - customer restic backup tables.
// Existing installs get these when the module upgrades from db_version 0.
// Fresh installs also get them from install/gse_panel.sql. Both use IF NOT EXISTS,
// so running them again is safe.
// -----------------------------------------------------------------------
$install_queries[1] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."restic_homes` (
        `home_id` INT UNSIGNED NOT NULL PRIMARY KEY,
        `rest_user` VARCHAR(64) NOT NULL,
        `repo_state` VARCHAR(20) NOT NULL DEFAULT 'pending',
        `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
        `delete_after` INT UNSIGNED DEFAULT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=latin1",
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."restic_snapshots` (
        `snapshot_row_id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `home_id` INT UNSIGNED NOT NULL,
        `snapshot_id` VARCHAR(64) NOT NULL,
        `kind` VARCHAR(12) NOT NULL DEFAULT 'customer',
        `comment` VARCHAR(200) NOT NULL DEFAULT '',
        `created_by` VARCHAR(120) NOT NULL DEFAULT '',
        `created_at` INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY `uniq_restic_snap` (`home_id`, `snapshot_id`),
        KEY `idx_restic_snap_kind` (`home_id`, `kind`, `created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=latin1"
);

// Adds a column only when it is missing, so the step can run again safely.
if (!function_exists('restic_module_add_column')) {
function restic_module_add_column($db, $table, $column, $definition)
{
    $rows = $db->resultQuery("SELECT COUNT(*) AS n FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
        . " AND TABLE_NAME = '" . DB_PREFIX . $table . "' AND COLUMN_NAME = '" . $column . "'");
    if (is_array($rows) && isset($rows[0]['n']) && (int)$rows[0]['n'] > 0)
        return TRUE;
    return (bool)$db->query('ALTER TABLE `' . DB_PREFIX . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
}
}

// -----------------------------------------------------------------------
// db_version 2 - backup jobs, the game of each snapshot, and the repo init flag.
// Backups and restores run as jobs on the agent; restic_jobs records them so a job
// that outlives the web request is still saved (cron/cron-backups.php).
// -----------------------------------------------------------------------
$install_queries[2] = array(
    "CREATE TABLE IF NOT EXISTS `".DB_PREFIX."restic_jobs` (
        `job_row_id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `home_id` INT UNSIGNED NOT NULL,
        `job_id` CHAR(32) NOT NULL,
        `kind` VARCHAR(12) NOT NULL,
        `home_cfg_id` INT UNSIGNED NOT NULL DEFAULT 0,
        `comment` VARCHAR(200) NOT NULL DEFAULT '',
        `created_by` VARCHAR(120) NOT NULL DEFAULT '',
        `snapshot_id` VARCHAR(64) NOT NULL DEFAULT '',
        `started_at` INT UNSIGNED NOT NULL DEFAULT 0,
        `state` VARCHAR(12) NOT NULL DEFAULT 'running',
        `exit_code` INT NOT NULL DEFAULT 0,
        `message` VARCHAR(255) NOT NULL DEFAULT '',
        `finished_at` INT UNSIGNED NOT NULL DEFAULT 0,
        UNIQUE KEY `uniq_restic_job` (`job_id`),
        KEY `idx_restic_job_state` (`state`, `home_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=latin1",
    function ($db) { return restic_module_add_column($db, 'restic_snapshots', 'home_cfg_id', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER `kind`'); },
    function ($db) { return restic_module_add_column($db, 'restic_homes', 'repo_inited', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `repo_state`'); },
);
?>

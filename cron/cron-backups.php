<?php
/*
 * CRON: cron-backups.php  (customer backups and game switches)
 *
 * What it does, each run:
 *   1. Records backup and restore jobs that finished on the game servers (restic_jobs).
 *   2. Moves game switches forward (Change game on the Edit game server page).
 *   3. Starts the first backup (baseline) of each installed game server that has none for its
 *      current game, when "Initial backup at install" is on in Backup/Restore Admin. At most one
 *      backup runs per machine at a time. Every later backup of that server only uploads changes.
 *
 * Run by hand (CLI only; a browser request gets a 404):
 *   php /var/www/html/GSE/Panel/cron/cron-backups.php
 *
 * Suggested schedule: every minute, with flock so runs never overlap.
 *   * * * * * flock -n /tmp/gse-cron-backups.lock php /var/www/html/GSE/Panel/cron/cron-backups.php >> /var/log/gse-backups.log 2>&1
 *
 * Add it with: crontab -e   (as the web server user)
 * Safe to re-run: yes. Does nothing while backups are disabled in Backup/Restore Admin.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(realpath(dirname(__FILE__)));
chdir('..'); // panel base path
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
$_SESSION = array('user_id' => 0, 'users_lang' => 'English', 'users_role' => 'admin', 'users_login' => 'backup worker');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';  // the panel log records an address
defined('CONFIG_FILE') || define('CONFIG_FILE', 'includes/config.inc.php');
require_once 'includes/functions.php';
require_once 'includes/helpers.php';
require_once 'includes/lang.php';
require_once CONFIG_FILE;
$db = createDatabaseConnection($db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix);
// Same time zone as the panel pages, so dates written here (term ends) match the rest of billing.
$panel_settings = $db->getSettings();
if (!empty($panel_settings['time_zone']))
    date_default_timezone_set($panel_settings['time_zone']);

require_once 'modules/user_games/game_switch.php';

// A failed baseline is tried again after this long.
const BACKUP_WORKER_BASELINE_RETRY = 21600;

function backup_worker_log($text)
{
    echo date('c') . ' ' . $text . "\n";
}

// Starts baselines for installed game servers that have none for their current game.
function backup_worker_baselines()
{
    global $db;
    if ((string)$db->getSetting('restic_initial_backup') !== '1')
        return;
    // Machines with a backup running, and how much the running first backups may still upload
    // (counted in full, since restic does not say how far it got).
    $busy_machines = array();
    $pending_kb = 0;
    foreach (restic_running_jobs() as $job) {
        $h = $db->getGameHome((int)$job['home_id']);
        if (!$h)
            continue;
        $busy_machines[(int)$h['remote_server_id']] = TRUE;
        if ($job['kind'] === 'baseline') {
            $d = game_switch_disk($h);
            $pending_kb += is_array($d) ? $d[1] : 0;
        }
    }
    $homes = $db->queryRows('SELECT h.`home_id`, h.`home_cfg_id`, h.`remote_server_id` FROM `DB_PREFIXserver_homes` h'
        . ' LEFT JOIN `DB_PREFIXrestic_snapshots` s ON s.`home_id` = h.`home_id` AND s.`kind` = \'baseline\' AND s.`home_cfg_id` = h.`home_cfg_id`'
        . ' WHERE s.`snapshot_row_id` IS NULL ORDER BY h.`home_id`');
    foreach ((array)$homes as $row) {
        $home_id = (int)$row['home_id'];
        if (isset($busy_machines[(int)$row['remote_server_id']]))
            continue;
        if (game_switch_open_for_home($home_id) !== NULL)
            continue;
        $recent = $db->queryRows('SELECT `job_row_id` FROM `DB_PREFIXrestic_jobs` WHERE `home_id` = ' . $home_id
            . " AND `kind` = 'baseline' AND `home_cfg_id` = " . (int)$row['home_cfg_id'] . ' AND `started_at` > ' . (time() - BACKUP_WORKER_BASELINE_RETRY));
        if (!empty($recent))
            continue;
        $home = $db->getGameHome($home_id);
        if (empty($home) || restic_home_os($home) === FALSE)
            continue;
        $install = billing_detect_install_state($home);
        if (empty($install['complete']) || !empty($install['update_active']))
            continue;
        // The first backup uploads the whole game folder: only start it when it fits on the backup server.
        $disk = game_switch_disk($home);
        if (!is_array($disk))
            continue;
        if (!restic_backup_fits($disk[1] + $pending_kb)) {
            backup_worker_log('baseline home ' . $home_id . ': not started, the backup server does not have room for '
                . round($disk[1] / 1048576, 1) . ' GB plus its reserve');
            continue;
        }
        list($ok, $result) = restic_job_launch($home, $home_id, 'baseline', 'First backup after install', 'backup worker');
        backup_worker_log('baseline home ' . $home_id . ': ' . ($ok ? 'started job ' . $result : $result));
        $busy_machines[(int)$row['remote_server_id']] = TRUE;
        if ($ok)
            $pending_kb += $disk[1];
    }
}

if (!restic_ready()) {
    exit(0);
}
$running = restic_reconcile_jobs();
$open = game_switch_advance_all();
backup_worker_baselines();
if ($running > 0 || $open > 0)
    backup_worker_log("jobs running: $running, game changes open: $open");

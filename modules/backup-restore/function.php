<?php
/*
 * Backup/Restore - customer screens and actions (restic).
 *
 * Each game server has its own restic repository on the backup server. The first backup
 * after install (baseline) holds the whole game; every later backup only uploads what
 * changed. Remote work runs as restic jobs on the game server's agent
 * (restic_job_start / restic_job_status). Passwords go in the job environment, never in argv.
 * Pruning uses the game home's own REST account (no separate admin credential).
 */
require_once __DIR__ . '/restic_lib.php';
require_once __DIR__ . '/restic_keys.php';
require_once __DIR__ . '/policy.php';

// ---------- small helpers ----------

function restic_h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function restic_csrf_token()
{
    if (empty($_SESSION['restic_csrf']))
        $_SESSION['restic_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['restic_csrf'];
}

function restic_csrf_ok()
{
    return isset($_POST['restic_csrf'], $_SESSION['restic_csrf'])
        && hash_equals($_SESSION['restic_csrf'], (string)$_POST['restic_csrf']);
}

function restic_ready()
{
    global $db;
    return (string)$db->getSetting('restic_enabled') === '1' && restic_master_key_exists();
}

// The game home if the logged-in user may use it, otherwise FALSE.
function restic_load_home($home_id)
{
    global $db;
    $home_id = (int)$home_id;
    if ($home_id <= 0)
        return FALSE;
    if ($db->isAdmin($_SESSION['user_id']))
        return $db->getGameHome($home_id);
    return $db->getUserGameHome($_SESSION['user_id'], $home_id);
}

// Limits for restic jobs on the agent. The panel polls every few seconds and stops
// waiting after the wait limit; the job keeps running and the backup worker records it.
const RESTIC_JOB_POLL_SECONDS = 2;
const RESTIC_JOB_WAIT_SECONDS = 600;
// Short jobs (repo probe and init, forget) are waited for in full up to this limit.
const RESTIC_SHORT_JOB_SECONDS = 120;
// A job the agent still reports as running after this long is given up as failed.
const RESTIC_JOB_GIVE_UP_SECONDS = 172800;

function restic_remote($cfg)
{
    include_once __DIR__ . '/../../includes/lib_remote.php';
    return new RemoteLibrary($cfg['agent_ip'], $cfg['agent_port'], $cfg['encryption_key'], $cfg['timeout']);
}

// Runs one short restic command (probe, init, forget) on the game's agent and waits for it.
// Returns array(exit code, output), or FALSE if the agent did not start the job.
function restic_job_run($cfg, $env, $argv)
{
    if ($argv === FALSE)
        return FALSE;
    $remote = restic_remote($cfg);
    $job_id = bin2hex(random_bytes(16));
    if ($remote->restic_job_start($job_id, json_encode($argv), json_encode($env)) !== 'started')
        return FALSE;
    $deadline = time() + RESTIC_SHORT_JOB_SECONDS;
    while (time() < $deadline) {
        sleep(RESTIC_JOB_POLL_SECONDS);
        $status = $remote->restic_job_status($job_id);
        if ($status === FALSE)
            return FALSE;
        if ($status['state'] === 'done')
            return array((int)$status['exit'], $status['output']);
        if ($status['state'] !== 'running')
            return array(-1, 'The game server lost the job.');
    }
    return array(-1, 'The job is still running on the game server.');
}

// Run a local command with stdin. Used for the ssh call to the DR box.
function restic_pipe_stdin($command, $stdin, &$output)
{
    $spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
    $proc = proc_open($command, $spec, $pipes);
    if (!is_resource($proc)) {
        $output = '';
        return -1;
    }
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc);
}

// ---------- panel database ----------

function restic_home_row($home_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXrestic_homes` WHERE `home_id` = ' . (int)$home_id);
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

function restic_home_ensure($home_id)
{
    global $db;
    $row = restic_home_row($home_id);
    if ($row !== NULL)
        return $row;
    $user = 'home-' . (int)$home_id;
    $db->query('INSERT INTO `DB_PREFIXrestic_homes` (`home_id`, `rest_user`, `repo_state`, `created_at`) VALUES ('
        . (int)$home_id . ", '" . $db->realEscapeSingle($user) . "', 'pending', " . time() . ')');
    return restic_home_row($home_id);
}

function restic_snapshot_rows($home_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXrestic_snapshots` WHERE `home_id` = ' . (int)$home_id
        . ' ORDER BY `created_at` DESC, `snapshot_row_id` DESC');
    return is_array($rows) ? $rows : array();
}

function restic_snapshot_row_for($home_id, $snapshot_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXrestic_snapshots` WHERE `home_id` = ' . (int)$home_id
        . " AND `snapshot_id` = '" . $db->realEscapeSingle($snapshot_id) . "'");
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

function restic_snapshot_forget_row($home_id, $snapshot_id)
{
    global $db;
    $db->query('DELETE FROM `DB_PREFIXrestic_snapshots` WHERE `home_id` = ' . (int)$home_id
        . " AND `snapshot_id` = '" . $db->realEscapeSingle($snapshot_id) . "'");
}

// The newest snapshot of one kind for this home, optionally only for one game (home_cfg_id).
function restic_latest_snapshot($home_id, $kind, $home_cfg_id = 0)
{
    global $db;
    $sql = 'SELECT * FROM `DB_PREFIXrestic_snapshots` WHERE `home_id` = ' . (int)$home_id
        . " AND `kind` = '" . $db->realEscapeSingle($kind) . "'";
    if ((int)$home_cfg_id > 0)
        $sql .= ' AND `home_cfg_id` = ' . (int)$home_cfg_id;
    $rows = $db->queryRows($sql . ' ORDER BY `created_at` DESC, `snapshot_row_id` DESC LIMIT 1');
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

function restic_job_row($job_row_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXrestic_jobs` WHERE `job_row_id` = ' . (int)$job_row_id);
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

// Running jobs, for one home or (home_id 0) for all homes.
function restic_running_jobs($home_id = 0)
{
    global $db;
    $sql = "SELECT * FROM `DB_PREFIXrestic_jobs` WHERE `state` = 'running'";
    if ((int)$home_id > 0)
        $sql .= ' AND `home_id` = ' . (int)$home_id;
    $rows = $db->queryRows($sql . ' ORDER BY `job_row_id`');
    return is_array($rows) ? $rows : array();
}

function restic_job_finish($job_row_id, $state, $exit, $snapshot_id, $message)
{
    global $db;
    $db->query("UPDATE `DB_PREFIXrestic_jobs` SET `state` = '" . $db->realEscapeSingle($state) . "', `exit_code` = " . (int)$exit
        . ", `snapshot_id` = '" . $db->realEscapeSingle((string)$snapshot_id) . "', `message` = '"
        . $db->realEscapeSingle(substr((string)$message, 0, 255)) . "', `finished_at` = " . time()
        . ' WHERE `job_row_id` = ' . (int)$job_row_id . " AND `state` = 'running'");
}

// ---------- repo access ----------

// Environment for one restic job. The repo URL (with its REST password) and the
// restic password travel here, never in argv.
function restic_home_env($master, $home_id, $rest_user)
{
    return array(
        'RESTIC_REPOSITORY' => restic_home_repo_url($master, $home_id, $rest_user),
        'RESTIC_PASSWORD' => restic_home_repo_password($master, $home_id),
    );
}

// The rest-server base URL from Backup/Restore Admin, or FALSE if it is not set or not valid.
function restic_configured_rest_base()
{
    global $db;
    return restic_rest_base_valid($db->getSetting('restic_rest_url'));
}

function restic_home_repo_url($master, $home_id, $rest_user)
{
    $base = restic_configured_rest_base();
    if ($base === FALSE)
        return FALSE;
    return restic_repo_url_auth($rest_user, restic_home_rest_password($master, $home_id), $base);
}

// Creates or updates this home's REST account on the DR box. The DR helper writes the
// bcrypt htpasswd line and reloads rest-server. Returns TRUE or an error message.
function restic_provision_home($home_id, $master)
{
    global $db;
    $target_host = (string)$db->getSetting('restic_target_host');
    $target_user = (string)$db->getSetting('restic_target_user');
    if ($target_host === '' || $target_user === '')
        return 'The backup target is not set in Backup/Restore Admin.';
    if (restic_configured_rest_base() === FALSE)
        return 'The backup server address is not set in Backup/Restore Admin.';

    $rest_user = 'home-' . (int)$home_id;
    $hash = password_hash(restic_home_rest_password($master, $home_id), PASSWORD_BCRYPT);
    if ($hash === FALSE)
        return 'Could not prepare the backup account.';

    // rest_user is built in code as home-<id> only, so it is sent without quotes.
    $remote_cmd = 'sudo -n /usr/local/sbin/restic-home-admin set ' . $rest_user;
    $ssh = 'ssh -o BatchMode=yes -o ConnectTimeout=10 '
        . escapeshellarg($target_user . '@' . $target_host) . ' ' . escapeshellarg($remote_cmd);
    $rc = restic_pipe_stdin($ssh, $rest_user . ':' . $hash . "\n", $out);
    if ($rc !== 0)
        return 'Could not create the backup account on the backup server (exit ' . $rc . ').';

    $db->query("UPDATE `DB_PREFIXrestic_homes` SET `repo_state` = 'ready' WHERE `home_id` = " . (int)$home_id);
    return TRUE;
}

// Free KiB on the backup server's repo storage, or -1 when it cannot be read.
function restic_backup_space_kb()
{
    global $db;
    $target_host = (string)$db->getSetting('restic_target_host');
    $target_user = (string)$db->getSetting('restic_target_user');
    if ($target_host === '' || $target_user === '')
        return -1;
    $ssh = 'ssh -o BatchMode=yes -o ConnectTimeout=10 ' . escapeshellarg($target_user . '@' . $target_host) . ' '
        . escapeshellarg('sudo -n /usr/local/sbin/restic-home-admin space');
    if (restic_pipe_stdin($ssh, '', $out) !== 0 || !preg_match('/free_kb (\d+)/', $out, $m))
        return -1;
    return (int)$m[1];
}

// Room kept free on the backup server; backups that would go below it are not started. The disk is
// shared with the Proxmox VM backups, so 150 GB stays free for them.
const RESTIC_BACKUP_RESERVE_KB = 157286400;

// True when a backup of about $size_kb fits on the backup server with the reserve left.
function restic_backup_fits($size_kb)
{
    $free = restic_backup_space_kb();
    return $free >= 0 && $free - (int)$size_kb >= RESTIC_BACKUP_RESERVE_KB;
}

// Makes sure this home has a REST account and a repository. Returns the job environment,
// or an error message string.
function restic_repo_ready($cfg, $home_id)
{
    if (restic_configured_rest_base() === FALSE)
        return 'The backup server address is not set in Backup/Restore Admin.';
    $master = restic_master_key_load();
    if ($master === FALSE)
        return 'Customer backups are not enabled.';
    $row = restic_home_ensure($home_id);
    if ($row === NULL)
        return 'Could not record the backup account for this game server.';
    if ($row['repo_state'] !== 'ready') {
        $ok = restic_provision_home($home_id, $master);
        if ($ok !== TRUE)
            return $ok;
        $row = restic_home_row($home_id);
    }
    $env = restic_home_env($master, $home_id, $row['rest_user']);
    if ((string)$row['repo_inited'] !== '1') {
        // Create the repo the first time only: probe with `cat config`, init when that fails.
        $probe = restic_job_run($cfg, $env, restic_build_probe_argv());
        if ($probe === FALSE)
            return 'The game server did not answer.';
        if ($probe[0] !== 0) {
            $init = restic_job_run($cfg, $env, restic_build_init_argv());
            if ($init === FALSE || $init[0] !== 0) {
                // Another request may have created it in the meantime.
                $again = restic_job_run($cfg, $env, restic_build_probe_argv());
                if ($again === FALSE || $again[0] !== 0)
                    return 'The backup repository could not be created from the game server.';
            }
        }
        global $db;
        $db->query('UPDATE `DB_PREFIXrestic_homes` SET `repo_inited` = 1 WHERE `home_id` = ' . (int)$home_id);
    }
    return $env;
}

// ---------- jobs ----------
// Backups and restores run as jobs on the game's agent. Each one has a row in restic_jobs,
// so a job that outlives the web request is still recorded (by the next page view or the
// backup worker, cron/cron-backups.php).

// Starts a backup (kind baseline, customer or switch) or a restore (kind restore, with
// $snapshot_id). Returns array(TRUE, job_row_id) or array(FALSE, message).
function restic_job_launch($cfg, $home_id, $kind, $comment = '', $user = '', $snapshot_id = '')
{
    global $db;
    $os = restic_home_os($cfg);
    if ($os === FALSE)
        return array(FALSE, 'Backups are not available for this game server (unknown operating system).');
    if (!empty(restic_running_jobs($home_id)))
        return array(FALSE, 'A backup or restore of this game server is still running. Try again when it has finished.');

    if ($kind === 'restore')
        $argv = restic_build_restore_argv($snapshot_id, $home_id, $os);
    else
        $argv = restic_build_backup_argv(restic_game_home_path($home_id, $os), $home_id, $kind, $os);
    if ($argv === FALSE)
        return array(FALSE, 'This backup request is not valid.');

    $env = restic_repo_ready($cfg, $home_id);
    if (!is_array($env))
        return array(FALSE, $env);

    $job_id = bin2hex(random_bytes(16));
    if (restic_remote($cfg)->restic_job_start($job_id, json_encode($argv), json_encode($env)) !== 'started')
        return array(FALSE, 'The game server did not start the job.');

    $db->query('INSERT INTO `DB_PREFIXrestic_jobs` (`home_id`, `job_id`, `kind`, `home_cfg_id`, `comment`, `created_by`, `snapshot_id`, `started_at`, `state`) VALUES ('
        . (int)$home_id . ", '" . $job_id . "', '" . $db->realEscapeSingle($kind) . "', " . (int)$cfg['home_cfg_id'] . ", '"
        . $db->realEscapeSingle($comment) . "', '" . $db->realEscapeSingle($user) . "', '"
        . $db->realEscapeSingle($kind === 'restore' ? $snapshot_id : '') . "', " . time() . ", 'running')");
    $rows = $db->queryRows("SELECT `job_row_id` FROM `DB_PREFIXrestic_jobs` WHERE `job_id` = '" . $job_id . "'");
    return array(TRUE, (int)$rows[0]['job_row_id']);
}

// Reads one running job from its agent and records the result. Returns the job's state:
// running, done or failed (unchanged state when the agent did not answer).
function restic_job_reconcile($job, $cfg = NULL)
{
    global $db;
    if ($job['state'] !== 'running')
        return $job['state'];
    if ($cfg === NULL)
        $cfg = $db->getGameHome((int)$job['home_id']);
    if (empty($cfg)) {
        restic_job_finish($job['job_row_id'], 'failed', -1, '', 'The game server no longer exists.');
        return 'failed';
    }
    $status = restic_remote($cfg)->restic_job_status($job['job_id']);
    if ($status === FALSE)
        return 'running';
    if ($status['state'] === 'running') {
        if (time() - (int)$job['started_at'] > RESTIC_JOB_GIVE_UP_SECONDS) {
            restic_job_finish($job['job_row_id'], 'failed', -1, '', 'The job ran too long and was given up.');
            return 'failed';
        }
        return 'running';
    }
    // Exit 3: the snapshot was saved but some files could not be read (they changed or vanished
    // while the server ran). It is kept, with a note.
    $partial = $status['state'] === 'done' && (int)$status['exit'] === 3 && $job['kind'] !== 'restore'
        && restic_parse_backup_snapshot_id($status['output']) !== NULL;
    if (!$partial && ($status['state'] !== 'done' || (int)$status['exit'] !== 0)) {
        $tail = trim(substr((string)$status['output'], -200));
        if ($status['state'] === 'done' && (int)$status['exit'] === 10) {
            // restic exit 10: the repository has no config (an interrupted first set-up). Check and
            // create it again before the next backup instead of failing the same way every time.
            global $db;
            $db->query('UPDATE `DB_PREFIXrestic_homes` SET `repo_inited` = 0 WHERE `home_id` = ' . (int)$job['home_id']);
        }
        restic_job_finish($job['job_row_id'], 'failed', (int)$status['exit'], '', 'Exit ' . $status['exit'] . ($tail !== '' ? ': ' . $tail : ''));
        return 'failed';
    }
    if ($job['kind'] === 'restore') {
        restic_job_finish($job['job_row_id'], 'done', 0, $job['snapshot_id'], 'Restored.');
        return 'done';
    }
    $snapshot_id = restic_parse_backup_snapshot_id($status['output']);
    if ($snapshot_id === NULL) {
        restic_job_finish($job['job_row_id'], 'failed', 0, '', 'The backup finished without a snapshot id.');
        return 'failed';
    }
    $db->query('INSERT IGNORE INTO `DB_PREFIXrestic_snapshots` (`home_id`, `snapshot_id`, `kind`, `home_cfg_id`, `comment`, `created_by`, `created_at`) VALUES ('
        . (int)$job['home_id'] . ", '" . $db->realEscapeSingle($snapshot_id) . "', '" . $db->realEscapeSingle($job['kind']) . "', "
        . (int)$job['home_cfg_id'] . ", '" . $db->realEscapeSingle($job['comment']) . "', '" . $db->realEscapeSingle($job['created_by']) . "', "
        . (int)$job['started_at'] . ')');
    restic_job_finish($job['job_row_id'], 'done', (int)$status['exit'], $snapshot_id, $partial ? 'Saved; some files could not be read.' : 'Saved.');
    if ($job['kind'] === 'customer')
        restic_prune_customers($cfg, (int)$job['home_id']);
    return 'done';
}

// Checks every running job of one home (or all homes). Returns the number still running.
function restic_reconcile_jobs($home_id = 0)
{
    $running = 0;
    foreach (restic_running_jobs($home_id) as $job) {
        if (restic_job_reconcile($job) === 'running')
            $running++;
    }
    return $running;
}

// Waits up to $seconds for a job to finish. Returns the job row as it is then.
function restic_job_wait($job_row_id, $seconds, $cfg = NULL)
{
    set_time_limit((int)$seconds + 60);
    $deadline = time() + (int)$seconds;
    do {
        sleep(RESTIC_JOB_POLL_SECONDS);
        $job = restic_job_row($job_row_id);
        if ($job === NULL || restic_job_reconcile($job, $cfg) !== 'running')
            return restic_job_row($job_row_id);
    } while (time() < $deadline);
    return restic_job_row($job_row_id);
}

// Keeps the newest RESTIC_CUSTOMER_LIMIT customer snapshots. Baseline and switch snapshots
// are never pruned here. Returns a message for the user ('' when nothing needed removing).
function restic_prune_customers($cfg, $home_id)
{
    $customers = array();
    foreach (restic_snapshot_rows($home_id) as $row) {
        if ($row['kind'] === 'customer')
            $customers[] = $row;
    }
    $ids = restic_prune_ids_from_rows($customers, RESTIC_CUSTOMER_LIMIT);
    if (empty($ids))
        return '';
    $ok = restic_forget_snapshots($cfg, $home_id, $ids);
    return $ok ? 'Removed ' . count($ids) . ' older backup(s).' : 'Older backups could not be removed yet; the next backup will try again.';
}

// Forgets snapshots in the repo and removes their panel rows. Returns TRUE on success.
function restic_forget_snapshots($cfg, $home_id, $ids)
{
    $master = restic_master_key_load();
    $row = restic_home_row($home_id);
    if ($master === FALSE || $row === NULL)
        return FALSE;
    $res = restic_job_run($cfg, restic_home_env($master, $home_id, $row['rest_user']), restic_build_forget_argv($ids));
    if ($res === FALSE || $res[0] !== 0)
        return FALSE;
    foreach ($ids as $id)
        restic_snapshot_forget_row($home_id, $id);
    return TRUE;
}

// ---------- customer actions ----------

// Customer backup: needs a comment. Waits for the job; a long backup finishes in the background.
// Returns array(ok, message).
function restic_do_backup($cfg, $home_id)
{
    $comment = trim((string)(isset($_POST['comment']) ? $_POST['comment'] : ''));
    if (!restic_comment_valid($comment))
        return array(FALSE, 'Enter a comment of 1 to 200 characters on one line.');
    $user = isset($_SESSION['users_login']) ? (string)$_SESSION['users_login'] : '';
    list($ok, $job_row_id) = restic_job_launch($cfg, $home_id, 'customer', $comment, $user);
    if (!$ok)
        return array(FALSE, $job_row_id);
    $job = restic_job_wait($job_row_id, RESTIC_JOB_WAIT_SECONDS, $cfg);
    if ($job['state'] === 'running')
        return array(TRUE, 'The backup is still running. It appears in the list when it has finished.');
    if ($job['state'] !== 'done')
        return array(FALSE, 'The backup failed on the game server. ' . $job['message']);
    return array(TRUE, 'Backup saved.');
}

// Restores one snapshot into place: stops the game server, then makes its folder exactly what
// the backup holds. Only backups of the game the server runs now can be restored here.
// Returns array(ok, message).
function restic_do_restore($cfg, $home_id)
{
    global $db;
    $snapshot_id = (string)(isset($_POST['snapshot_id']) ? $_POST['snapshot_id'] : '');
    if (!restic_snapshot_id_valid($snapshot_id))
        return array(FALSE, 'Pick a backup to restore.');
    if (trim((string)(isset($_POST['confirm']) ? $_POST['confirm'] : '')) !== 'RESTORE')
        return array(FALSE, 'Type RESTORE in the box to confirm.');
    $snap = restic_snapshot_row_for($home_id, $snapshot_id);
    if ($snap === NULL)
        return array(FALSE, 'That backup does not belong to this game server.');
    if (!restic_snapshot_fits_game($snap, $cfg))
        return array(FALSE, 'That backup is of another game. Change back to that game to use it.');

    require_once __DIR__ . '/../gamemanager/home_maintenance.php';
    list($stopped, $stop_message) = home_maintenance_stop($db, $home_id);
    if (!$stopped)
        return array(FALSE, $stop_message . ' Nothing was restored.');

    $user = isset($_SESSION['users_login']) ? (string)$_SESSION['users_login'] : '';
    list($ok, $job_row_id) = restic_job_launch($cfg, $home_id, 'restore', 'Restore', $user, $snapshot_id);
    if (!$ok)
        return array(FALSE, $job_row_id);
    $job = restic_job_wait($job_row_id, RESTIC_JOB_WAIT_SECONDS, $cfg);
    if ($job['state'] === 'running')
        return array(TRUE, 'The restore is still running. Start the server when this page no longer shows it running.');
    if ($job['state'] !== 'done')
        return array(FALSE, 'The restore failed on the game server. ' . $job['message']);
    return array(TRUE, 'Restore finished. You can start the game server again.');
}

// True when a snapshot holds the game this server runs now (rows from before games were
// recorded have home_cfg_id 0 and are accepted).
function restic_snapshot_fits_game($snap, $cfg)
{
    return (int)$snap['home_cfg_id'] === 0 || (int)$snap['home_cfg_id'] === (int)$cfg['home_cfg_id'];
}

// Deletes one saved customer backup: forgets it in the repo, then removes its panel row.
// Returns array(ok, message).
function restic_do_delete($cfg, $home_id)
{
    $snapshot_id = (string)(isset($_POST['snapshot_id']) ? $_POST['snapshot_id'] : '');
    if (!restic_snapshot_id_valid($snapshot_id))
        return array(FALSE, 'Pick a backup to delete.');
    if (strcasecmp(trim((string)(isset($_POST['confirm']) ? $_POST['confirm'] : '')), 'DELETE') !== 0)
        return array(FALSE, 'Type delete in the box to confirm.');
    $snap = restic_snapshot_row_for($home_id, $snapshot_id);
    if ($snap === NULL)
        return array(FALSE, 'That backup does not belong to this game server.');
    if ($snap['kind'] !== 'customer')
        return array(FALSE, 'Only backups you made can be deleted here.');
    if (!restic_forget_snapshots($cfg, $home_id, array($snapshot_id)))
        return array(FALSE, 'The delete failed. Nothing was deleted.');
    return array(TRUE, 'Backup deleted.');
}

function restic_render_delete_confirm($cfg, $home_id)
{
    $snapshot_id = (string)(isset($_POST['snapshot_id']) ? $_POST['snapshot_id'] : '');
    $snap = restic_snapshot_row_for($home_id, $snapshot_id);
    echo '<center>';
    if ($snap === NULL || !restic_snapshot_id_valid($snapshot_id) || $snap['kind'] !== 'customer') {
        restic_render_notice('That backup cannot be deleted from this page.', FALSE);
        echo '</center>';
        return;
    }
    echo '<h3>Delete backup from ' . restic_h(date('Y-m-d H:i', (int)$snap['created_at'])) . '?</h3>';
    echo '<p>Comment: ' . restic_h($snap['comment']) . '</p>';
    echo '<p><strong>This removes the backup from the backup storage. It cannot be undone.</strong></p>';
    echo '<form method="POST" action="?m=backup-restore&amp;home_id=' . (int)$home_id . '">';
    echo '<input type="hidden" name="home_id" value="' . (int)$home_id . '">';
    echo '<input type="hidden" name="restic_csrf" value="' . restic_h(restic_csrf_token()) . '">';
    echo '<input type="hidden" name="snapshot_id" value="' . restic_h($snapshot_id) . '">';
    echo '<p><label>Type delete to confirm <input type="text" name="confirm" autocomplete="off"></label></p>';
    echo '<button type="submit" name="dothis" value="cancel">Cancel</button>&emsp;';
    echo '<button type="submit" name="dothis" value="deleteNow">Delete this backup</button>';
    echo '</form></center>';
}

// ---------- server deletion and purge ----------

// Called when a game server is deleted: its snapshots stay for 7 days, then the purge removes them.
function restic_mark_home_deleted($home_id, $now = NULL)
{
    global $db;
    $now = ($now === NULL) ? time() : (int)$now;
    $db->query("UPDATE `DB_PREFIXrestic_homes` SET `repo_state` = 'deleted', `delete_after` = "
        . restic_delete_after_ts($now) . ' WHERE `home_id` = ' . (int)$home_id);
}

// Removes the REST account and repo of every home whose delete delay has passed. Returns the home ids purged.
function restic_purge_due_homes($now = NULL)
{
    global $db;
    $now = ($now === NULL) ? time() : (int)$now;
    $purged = array();
    $rows = $db->queryRows("SELECT * FROM `DB_PREFIXrestic_homes` WHERE `repo_state` = 'deleted'");
    if (!is_array($rows))
        return $purged;
    foreach ($rows as $row) {
        if (!restic_home_purge_due($row['delete_after'], $now))
            continue;
        if (restic_purge_remote($db, $row['rest_user']) !== TRUE)
            continue;
        $db->query('DELETE FROM `DB_PREFIXrestic_snapshots` WHERE `home_id` = ' . (int)$row['home_id']);
        $db->query("UPDATE `DB_PREFIXrestic_homes` SET `repo_state` = 'purged' WHERE `home_id` = " . (int)$row['home_id']);
        $purged[] = (int)$row['home_id'];
    }
    return $purged;
}

function restic_purge_remote($db, $rest_user)
{
    $target_host = (string)$db->getSetting('restic_target_host');
    $target_user = (string)$db->getSetting('restic_target_user');
    if ($target_host === '' || $target_user === '')
        return FALSE;
    $remote_cmd = 'sudo -n /usr/local/sbin/restic-home-admin purge ' . $rest_user;
    $ssh = 'ssh -o BatchMode=yes -o ConnectTimeout=10 '
        . escapeshellarg($target_user . '@' . $target_host) . ' ' . escapeshellarg($remote_cmd);
    return restic_pipe_stdin($ssh, '', $out) === 0;
}

// ---------- screens ----------

function restic_render_notice($text, $ok = TRUE)
{
    $class = $ok ? 'ok' : 'error';
    echo '<center><div class="' . $class . '">' . restic_h($text) . '</div></center>';
}

function restic_kind_label($kind)
{
    $labels = array('baseline' => 'First backup after install', 'customer' => 'Your backup', 'switch' => 'Saved at game change');
    return isset($labels[$kind]) ? $labels[$kind] : $kind;
}

function restic_render_home($cfg, $home_id, $message = NULL, $ok = TRUE)
{
    global $db;
    echo '<center>';
    if ($message !== NULL)
        restic_render_notice($message, $ok);

    if (!restic_ready()) {
        echo '<h3>Customer backups are not enabled.</h3>';
        echo '<p>Ask an admin to turn them on in Backup/Restore Admin.</p></center>';
        return;
    }
    if (restic_home_os($cfg) === FALSE) {
        echo '<h3>Backups are not available for this game server.</h3></center>';
        return;
    }
    $running = restic_reconcile_jobs($home_id);

    echo '<h3>Backups for game server ' . restic_h(isset($cfg['home_name']) ? $cfg['home_name'] : $home_id) . '</h3>';
    echo '<p>Keeps your newest ' . RESTIC_CUSTOMER_LIMIT . ' backups. Older ones are removed when a new one is made.<br>'
        . 'Only changes since the last backup are uploaded, so backups after the first one are quick.<br>'
        . 'A backup taken while the server runs may not be consistent; stop it first for a clean copy.</p>';

    if ($running > 0) {
        echo '<p><strong>A backup or restore is running for this game server.</strong> Reload this page to see when it has finished.</p>';
    } else {
        echo '<form method="POST" action="?m=backup-restore&amp;home_id=' . (int)$home_id . '">';
        echo '<input type="hidden" name="home_id" value="' . (int)$home_id . '">';
        echo '<input type="hidden" name="restic_csrf" value="' . restic_h(restic_csrf_token()) . '">';
        echo '<p><label>Comment (required, up to 200 characters)<br>';
        echo '<input type="text" name="comment" maxlength="200" required size="60"></label></p>';
        echo '<button type="submit" name="dothis" value="backupNow">Create backup</button>';
        echo '</form>';
    }

    echo '<h4>Saved backups</h4>';
    $rows = restic_snapshot_rows($home_id);
    if (empty($rows)) {
        echo '<p>No backups yet.</p>';
    } else {
        $games = array();
        echo '<table><tr><th>Date</th><th>Kind</th><th>Game</th><th>Comment</th><th>Made by</th><th></th></tr>';
        foreach ($rows as $row) {
            $cfg_id = (int)$row['home_cfg_id'];
            if ($cfg_id > 0 && !isset($games[$cfg_id])) {
                $game = $db->getGameCfg($cfg_id);
                $games[$cfg_id] = is_array($game) ? $game['game_name'] : ('#' . $cfg_id);
            }
            echo '<tr><td>' . restic_h(date('Y-m-d H:i', (int)$row['created_at'])) . '</td>';
            echo '<td>' . restic_h(restic_kind_label($row['kind'])) . '</td>';
            echo '<td>' . restic_h($cfg_id > 0 ? $games[$cfg_id] : '') . '</td>';
            echo '<td>' . restic_h($row['comment']) . '</td>';
            echo '<td>' . restic_h($row['created_by']) . '</td><td>';
            if ($running === 0 && restic_snapshot_fits_game($row, $cfg)) {
                echo '<form method="POST" action="?m=backup-restore&amp;home_id=' . (int)$home_id . '" style="display:inline">';
                echo '<input type="hidden" name="home_id" value="' . (int)$home_id . '">';
                echo '<input type="hidden" name="restic_csrf" value="' . restic_h(restic_csrf_token()) . '">';
                echo '<input type="hidden" name="snapshot_id" value="' . restic_h($row['snapshot_id']) . '">';
                echo '<button type="submit" name="dothis" value="restoreConfirm" style="width:90px">Restore</button>';
                echo '</form>';
            }
            if ($running === 0 && $row['kind'] === 'customer') {
                echo '<form method="POST" action="?m=backup-restore&amp;home_id=' . (int)$home_id . '" style="display:inline">';
                echo '<input type="hidden" name="home_id" value="' . (int)$home_id . '">';
                echo '<input type="hidden" name="restic_csrf" value="' . restic_h(restic_csrf_token()) . '">';
                echo '<input type="hidden" name="snapshot_id" value="' . restic_h($row['snapshot_id']) . '">';
                echo '<button type="submit" name="dothis" value="deleteConfirm" style="width:90px">Delete</button>';
                echo '</form>';
            }
            echo '</td></tr>';
        }
        echo '</table>';
    }

    echo '<br><form method="POST" action="?m=backup-restore&amp;home_id=' . (int)$home_id . '">';
    echo '<input type="hidden" name="home_id" value="' . (int)$home_id . '">';
    echo '<button type="submit" name="dothis" value="cancel">Go back</button>';
    echo '</form></center>';
}

function restic_render_restore_confirm($cfg, $home_id)
{
    $snapshot_id = (string)(isset($_POST['snapshot_id']) ? $_POST['snapshot_id'] : '');
    $snap = restic_snapshot_row_for($home_id, $snapshot_id);
    echo '<center>';
    if ($snap === NULL || !restic_snapshot_id_valid($snapshot_id)) {
        restic_render_notice('That backup was not found for this game server.', FALSE);
        echo '</center>';
        return;
    }
    echo '<h3>Restore backup from ' . restic_h(date('Y-m-d H:i', (int)$snap['created_at'])) . '?</h3>';
    echo '<p>Comment: ' . restic_h($snap['comment']) . '</p>';
    echo '<p><strong>The game server is stopped, then its files are put back exactly as they were in this backup.</strong><br>'
        . 'Files added since the backup are removed. Make a backup first if you want to keep the current state.</p>';
    echo '<form method="POST" action="?m=backup-restore&amp;home_id=' . (int)$home_id . '">';
    echo '<input type="hidden" name="home_id" value="' . (int)$home_id . '">';
    echo '<input type="hidden" name="restic_csrf" value="' . restic_h(restic_csrf_token()) . '">';
    echo '<input type="hidden" name="snapshot_id" value="' . restic_h($snapshot_id) . '">';
    echo '<p><label>Type RESTORE to confirm <input type="text" name="confirm" autocomplete="off"></label></p>';
    echo '<button type="submit" name="dothis" value="cancel">Cancel</button>&emsp;';
    echo '<button type="submit" name="dothis" value="restoreNow">Restore this backup</button>';
    echo '</form></center>';
}

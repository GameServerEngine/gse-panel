<?php
/*
 * Backup/Restore - restic helpers (no database or remote access in this file).
 *
 * Snapshot kinds are restic tags: 'baseline' (made after install, never pruned),
 * 'customer' (user-made, at most RESTIC_CUSTOMER_LIMIT kept per game home) and
 * 'switch' (the old game, made before a game switch; kept until the customer switches
 * back or the server is deleted). Restic stores each piece of data once per repo, so
 * every backup after the baseline only uploads what changed.
 * Comments and display dates live in the panel database, not in restic.
 *
 * Deletes: the REST account of each game home may delete its own snapshots
 * (rest-server runs without --append-only), so prune uses the same account.
 * There is no separate admin credential for pruning.
 */

const RESTIC_CUSTOMER_LIMIT = 5;

// Upload cap in KiB/s for every backup run. 2048 KiB/s is about 2 MB/s (16 Mbit/s).
// The KCWIN agent accepts this flag only before 'backup' and only from 256 to 8192.
const RESTIC_UPLOAD_KBPS = 2048;
const RESTIC_COMMENT_MAX = 200;
const RESTIC_DELETE_DELAY_DAYS = 7;

// Base URL of the rest-server (scheme://host:port), entered in Backup/Restore Admin.
// Nothing is built in. Returns the URL without a trailing slash, or FALSE if it is not
// an http(s) URL with an IP address or host name and an optional port from 1 to 65535.
function restic_rest_base_valid($url)
{
    $url = rtrim(trim((string)$url), '/');
    if (!preg_match('#^https?://(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9.-]+)(:[0-9]{1,5})?$#', $url))
        return FALSE;
    if (preg_match('/:([0-9]{1,5})$/', $url, $m) && (int)$m[1] > 65535)
        return FALSE;
    return $url;
}

// Repo URL for one game home's REST account on the backup server, without credentials.
function restic_repo_url($rest_user, $base)
{
    return 'rest:' . $base . '/' . rawurlencode($rest_user) . '/';
}

// Repo URL with the REST account's credentials. restic's REST backend reads them only from the URL.
function restic_repo_url_auth($rest_user, $rest_password, $base)
{
    $scheme_end = strpos($base, '://') + 3;
    return 'rest:' . substr($base, 0, $scheme_end)
        . rawurlencode($rest_user) . ':' . rawurlencode($rest_password)
        . '@' . substr($base, $scheme_end) . '/' . rawurlencode($rest_user) . '/';
}

// A user comment is required for customer backups: 1..200 chars, one line, no control characters.
function restic_comment_valid($comment)
{
    $comment = (string)$comment;
    if (strlen($comment) < 1 || strlen($comment) > RESTIC_COMMENT_MAX)
        return FALSE;
    return preg_match('/^[^\x00-\x1F\x7F]+$/', $comment) === 1;
}

// restic snapshot ids are lowercase hex: 8 characters (short) or 64 (full).
function restic_snapshot_id_valid($id)
{
    return is_string($id) && preg_match('/^[0-9a-f]{8,64}$/', $id) === 1;
}

// Game server folders on the agent hosts. Restic only ever touches one game's own folder.
const RESTIC_HOME_ROOT_WINDOWS = 'C:\\GSE\\Agent\\home\\gameserver';
const RESTIC_HOME_ROOT_LINUX = '/home/gameserver';

// 'windows' or 'linux' for a game home row (server_os from remote_servers), or FALSE when unknown.
function restic_home_os($cfg)
{
    if (!is_array($cfg) || !isset($cfg['server_os']))
        return FALSE;
    $os = strtolower((string)$cfg['server_os']);
    if ($os === 'windows')
        return 'windows';
    if ($os === 'linux')
        return 'linux';
    // Older rows: tell by the folder the panel recorded for this game.
    $path = isset($cfg['home_path']) ? (string)$cfg['home_path'] : '';
    if (strpos($path, RESTIC_HOME_ROOT_WINDOWS . '\\') === 0)
        return 'windows';
    if (strpos($path, RESTIC_HOME_ROOT_LINUX . '/') === 0)
        return 'linux';
    return FALSE;
}

// Path of one game server's folder on its agent host, or FALSE for a bad id or OS.
function restic_game_home_path($home_id, $os)
{
    if (!preg_match('/^[1-9][0-9]{0,9}$/', (string)$home_id))
        return FALSE;
    if ($os === 'windows')
        return RESTIC_HOME_ROOT_WINDOWS . '\\' . $home_id;
    if ($os === 'linux')
        return RESTIC_HOME_ROOT_LINUX . '/' . $home_id;
    return FALSE;
}

function restic_path_sep($os)
{
    return $os === 'windows' ? '\\' : '/';
}

// Snapshot kinds: baseline (made after install, never pruned), customer (made by the
// customer, newest RESTIC_CUSTOMER_LIMIT kept) and switch (the old game, made before a game switch).
function restic_kind_valid($kind)
{
    return $kind === 'baseline' || $kind === 'customer' || $kind === 'switch';
}

// argv for `restic backup` of one game home directory. Passed to the agent as escaped arguments.
// The path must be exactly this game's own folder (restic_game_home_path), nothing else.
function restic_build_backup_argv($home_path, $home_id, $kind, $os, $upload_kbps = RESTIC_UPLOAD_KBPS)
{
    if (!restic_kind_valid($kind))
        return FALSE;
    $own = restic_game_home_path($home_id, $os);
    if ($own === FALSE || $home_path !== $own)
        return FALSE;
    // The agents require this exclude in every backup (an old restore staging folder name).
    return array('restic', '--limit-upload', (string)(int)$upload_kbps, 'backup', $home_path,
        '--exclude', $home_path . restic_path_sep($os) . 'restic-restore',
        '--tag', $kind, '--tag', 'home-' . (int)$home_id, '--json');
}

// argv that creates the repo only when it does not exist yet (checked with `cat config`).
function restic_build_init_argv()
{
    return array('restic', 'init');
}

function restic_build_probe_argv()
{
    return array('restic', 'cat', 'config');
}

// How restic names the game folder inside a snapshot: the Linux path as is, and a Windows
// path as /<drive>/<folders> (C:\GSE\x becomes /C/GSE/x).
function restic_snapshot_path($home_path, $os)
{
    if ($os !== 'windows')
        return $home_path;
    return '/' . str_replace('\\', '/', preg_replace('/^([A-Za-z]):/', '$1', $home_path));
}

// argv for an in-place restore: the game folder becomes exactly what the snapshot holds
// (changed files are put back, files added since are removed). The game server must be stopped.
function restic_build_restore_argv($snapshot_id, $home_id, $os)
{
    if (!restic_snapshot_id_valid($snapshot_id))
        return FALSE;
    $home = restic_game_home_path($home_id, $os);
    if ($home === FALSE)
        return FALSE;
    return array('restic', 'restore', $snapshot_id . ':' . restic_snapshot_path($home, $os),
        '--target', $home, '--delete');
}

// argv for `restic forget --prune` with explicit snapshot ids.
function restic_build_forget_argv($snapshot_ids)
{
    $ids = array();
    foreach ((array)$snapshot_ids as $id) {
        if (!restic_snapshot_id_valid($id))
            return FALSE;
        $ids[] = $id;
    }
    if (empty($ids))
        return FALSE;
    return array_merge(array('restic', 'forget', '--prune'), $ids);
}

// Pull the new snapshot id out of `restic backup --json` output, or NULL.
function restic_parse_backup_snapshot_id($output)
{
    foreach (preg_split('/\R/', (string)$output) as $line) {
        $obj = json_decode($line, TRUE);
        if (is_array($obj) && isset($obj['message_type']) && $obj['message_type'] === 'summary' && !empty($obj['snapshot_id']))
            return $obj['snapshot_id'];
    }
    return NULL;
}

// Given `restic snapshots --json` entries (each with id, time, tags), return the ids of
// customer snapshots beyond the newest RESTIC_CUSTOMER_LIMIT. Baseline snapshots are never returned.
function restic_customer_prune_list($snapshots, $limit = RESTIC_CUSTOMER_LIMIT)
{
    $customers = array();
    foreach ((array)$snapshots as $snap) {
        if (!isset($snap['id'], $snap['time'], $snap['tags']))
            continue;
        if (!in_array('customer', (array)$snap['tags'], TRUE))
            continue;
        $customers[] = array('id' => $snap['id'], 'time' => strtotime($snap['time']));
    }
    usort($customers, function ($a, $b) { return $b['time'] <=> $a['time']; });
    $extra = array_slice($customers, max(0, (int)$limit));
    return array_map(function ($c) { return $c['id']; }, $extra);
}

// Same rule as restic_customer_prune_list, for the panel's own rows
// (each row has snapshot_id, created_at and snapshot_row_id). Newest first; ties broken by row id.
function restic_prune_ids_from_rows($rows, $limit = RESTIC_CUSTOMER_LIMIT)
{
    usort($rows, function ($a, $b) {
        $by_time = (int)$b['created_at'] <=> (int)$a['created_at'];
        return $by_time !== 0 ? $by_time : (int)$b['snapshot_row_id'] <=> (int)$a['snapshot_row_id'];
    });
    $extra = array_slice($rows, max(0, (int)$limit));
    return array_map(function ($r) { return $r['snapshot_id']; }, $extra);
}

// Unix time when a deleted game server's snapshots may be purged.
function restic_delete_after_ts($deleted_at_ts)
{
    return (int)$deleted_at_ts + RESTIC_DELETE_DELAY_DAYS * 86400;
}

// True once the delete delay has passed for a home that was marked deleted.
function restic_home_purge_due($delete_after_ts, $now_ts)
{
    return (int)$delete_after_ts > 0 && (int)$now_ts >= (int)$delete_after_ts;
}

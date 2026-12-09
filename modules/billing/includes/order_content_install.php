<?php
// Installs the Server Content a customer ordered with a game, once the game itself is installed.
//
// cron/cron-content.php calls order_content_install_pending() every minute. For each server with ordered content
// that is not installed yet it does one small step and returns, so nothing here waits for the agent:
//   - the game install (or another install) is still running: wait;
//   - a content install we started has finished: record it in the content manifest (this clears the
//     "not installed yet" notice on the Server Content page);
//   - otherwise start the next content item whose requirements are installed.
// The installing itself is the Server Content code (scm_rsync_content_begin/complete, scm_server_bot_install), the same
// code the Install page uses. A failed item is tried up to ORDER_CONTENT_MAX_TRIES times; then it is given up, logged,
// and anything that needs it is skipped. The server's game install is never touched.

require_once __DIR__ . '/order_content.php';
require_once __DIR__ . '/../../addonsmanager/server_content_helpers.php';
require_once __DIR__ . '/../../addonsmanager/server_content_rsync.php';

const ORDER_CONTENT_MAX_TRIES = 3;
// result_code of a history row: 1 = failed (tried again), 2 = given up at once, 3 = does not apply to this server.
const ORDER_CONTENT_GAVE_UP = 2;
const ORDER_CONTENT_NOT_APPLICABLE = 3;
// A started content install with no agent status of its own is marked failed after this many seconds.
const ORDER_CONTENT_OPEN_TIMEOUT = 1800;
// Allowed difference between the panel database clock and the agent clock, in seconds.
const ORDER_CONTENT_CLOCK_SLACK = 60;

/**
 * What to do next with the content still to install.
 *
 * @param array $items rows of array(addon_id, name, requires (list of names), gave_up (bool), not_applicable (bool)), in order
 * @return array array('start' => the next item or null, 'blocked' => addon_id => reason)
 */
function order_content_plan(array $items): array
{
    $items = array_values(array_filter($items, function ($item) {
        return empty($item['not_applicable']);
    }));
    $byName = array();
    foreach ($items as $item) {
        $byName[strtolower($item['name'])] = $item;
    }
    // An item is blocked when something it needs was given up; that spreads to what needs the blocked item.
    $blocked = array();
    $changed = true;
    while ($changed) {
        $changed = false;
        foreach ($items as $item) {
            $id = (int)$item['addon_id'];
            if (isset($blocked[$id]) || !empty($item['gave_up'])) {
                continue;
            }
            foreach ((array)$item['requires'] as $name) {
                $need = $byName[strtolower($name)] ?? null;
                if ($need !== null && (!empty($need['gave_up']) || isset($blocked[(int)$need['addon_id']]))) {
                    $blocked[$id] = 'it needs ' . $need['name'] . ', which could not be installed';
                    $changed = true;
                    break;
                }
            }
        }
    }
    foreach ($items as $item) {
        $id = (int)$item['addon_id'];
        if (!empty($item['gave_up']) || isset($blocked[$id])) {
            continue;
        }
        $waits = false;
        foreach ((array)$item['requires'] as $name) {
            if (isset($byName[strtolower($name)])) {
                $waits = true;
            }
        }
        if (!$waits) {
            return array('start' => $item, 'blocked' => $blocked);
        }
    }
    return array('start' => null, 'blocked' => $blocked);
}

function order_content_log($db, string $text): void
{
    $db->logger('order_content_install ' . $text);
    echo date('c') . ' ' . $text . "\n";
}

/** Failed tries per addon for a server, and whether a try was given up at once or does not apply. */
function order_content_history_flags($db, int $homeId): array
{
    $rows = $db->resultQuery("SELECT addon_id, SUM(install_state = 'failed') AS tries, MAX(result_code = " . ORDER_CONTENT_GAVE_UP . ") AS gave_up,"
        . " MAX(result_code = " . ORDER_CONTENT_NOT_APPLICABLE . ") AS not_applicable"
        . " FROM `" . DB_PREFIX . "server_content_install_history` WHERE home_id = " . $homeId . " GROUP BY addon_id");
    $out = array();
    foreach (is_array($rows) ? $rows : array() as $row) {
        $out[(int)$row['addon_id']] = array('tries' => (int)$row['tries'],
            'code' => !empty($row['gave_up']) ? ORDER_CONTENT_GAVE_UP : (!empty($row['not_applicable']) ? ORDER_CONTENT_NOT_APPLICABLE : 0));
    }
    return $out;
}

/** The ordered content of a server that is not installed yet, with what the plan needs to know. */
function order_content_items($db, int $homeId): array
{
    $pending = order_content_pending_for_home($db, DB_PREFIX, $homeId);
    if (!$pending) {
        return array();
    }
    $flags = order_content_history_flags($db, $homeId);
    $items = array();
    foreach ($pending as $row) {
        $id = (int)$row['addon_id'];
        $addon = $db->resultQuery("SELECT * FROM `" . DB_PREFIX . "addons` WHERE addon_id = " . $id);
        if (empty($addon[0])) {
            continue;
        }
        $f = $flags[$id] ?? array('tries' => 0, 'code' => 0);
        $requires = array_filter(array_map('trim', explode('|', (string)$addon[0]['requires_addons'])));
        $items[] = array(
            'addon_id' => $id,
            'name' => (string)$row['name'],
            'requires' => $requires,
            'gave_up' => $f['tries'] >= ORDER_CONTENT_MAX_TRIES || $f['code'] === ORDER_CONTENT_GAVE_UP,
            'not_applicable' => $f['code'] === ORDER_CONTENT_NOT_APPLICABLE,
            'addon' => $addon[0],
        );
    }
    return $items;
}

/** Records an attempt that failed without reaching the agent, so it counts towards the tries. */
function order_content_record_failure($db, int $homeId, array $item, string $message, int $code = 1): void
{
    $historyId = scm_record_install_start($db, $homeId, $item['addon_id'], 0, (string)$item['addon']['url'],
        (string)$item['addon']['content_version'], (string)$item['addon']['install_method'], 'disabled');
    scm_record_install_done($db, $historyId, 'failed', $code, $message);
}

/** The install that started and is not recorded as finished yet: array(id, addon_id) or null. */
function order_content_open_install($db, int $homeId, array $pendingIds): ?array
{
    $rows = $db->resultQuery("SELECT id, addon_id, UNIX_TIMESTAMP(started_at) AS started_ts, UNIX_TIMESTAMP() AS now_ts FROM `" . DB_PREFIX . "server_content_install_history` WHERE home_id = " . $homeId
        . " AND install_state = 'started' AND install_method = 'rsync' ORDER BY id DESC");
    foreach (is_array($rows) ? $rows : array() as $row) {
        if (in_array((int)$row['addon_id'], $pendingIds, true)) {
            return array('id' => (int)$row['id'], 'addon_id' => (int)$row['addon_id'],
                'started_ts' => (int)$row['started_ts'], 'age' => max(0, (int)$row['now_ts'] - (int)$row['started_ts']));
        }
    }
    return null;
}

/** The server's game context (home info with game folder, game XML), or a reason it cannot be used. */
function order_content_home_context($db, int $homeId, &$error): ?array
{
    $home = $db->getGameHome($homeId);
    if (!$home) {
        $error = 'the server no longer exists';
        return null;
    }
    $remote = new RemoteLibrary($home['agent_ip'], $home['agent_port'], $home['encryption_key'], $home['timeout']);
    if ($remote->status_chk() !== 1) {
        $error = 'the agent is offline';
        return null;
    }
    $install = billing_detect_install_state($home);
    if (empty($install['complete']) || !empty($install['update_active'])) {
        $error = 'the game install is not finished';
        return null;
    }
    $xml = read_server_config(SERVER_CONFIG_LOCATION . '/' . $home['home_cfg_file'], os_for_install_row($home));
    $pathError = '';
    $home = $xml ? with_game_root($home, $xml, $pathError) : false;
    if (!$home) {
        $error = 'the game files folder is not valid';
        return null;
    }
    $status = installation_status_for_home($remote, $homeId);
    if ($status['found'] && installation_state_is_active($status['state'])) {
        $error = 'an installation is running';
        return null;
    }
    return array('home' => $home, 'xml' => $xml, 'remote' => $remote, 'status' => $status);
}

/** Whether the agent's status is of the install started at $startTs (not an earlier install such as the game's). */
function order_content_status_is_ours(array $status, int $startTs): bool
{
    $began = strtotime((string)($status['record']['started_at'] ?? ''));
    return !empty($status['found']) && $began !== false && $began >= $startTs - ORDER_CONTENT_CLOCK_SLACK;
}

/** Records the finished content install the agent reported; an install the agent never reports on times out as failed. */
function order_content_finish_open($db, array $ctx, array $open, array $items): void
{
    $item = null;
    foreach ($items as $candidate) {
        if ($candidate['addon_id'] === $open['addon_id']) {
            $item = $candidate;
        }
    }
    $homeId = (int)$ctx['home']['home_id'];
    $status = $ctx['status'];
    if ($item === null) {
        return;
    }
    if (!order_content_status_is_ours($status, (int)$open['started_ts'])) {
        if ((int)$open['age'] >= ORDER_CONTENT_OPEN_TIMEOUT) {
            scm_record_install_done($db, $open['id'], 'failed', 1, 'the agent reported no status for this install');
            order_content_log($db, "home $homeId: {$item['name']} FAILED: the agent reported no status for this install within " . (ORDER_CONTENT_OPEN_TIMEOUT / 60) . ' minutes');
        }
        return;
    }
    if (installation_state_is_completed($status['state'])) {
        $error = scm_rsync_content_complete($db, $ctx['home'], $homeId, $item['addon_id'], $item['addon'], $open['id'], 0);
        order_content_log($db, "home $homeId: {$item['name']} " . ($error === '' ? 'installed' : "FAILED: $error"));
        if ($error !== '') {
            scm_record_install_done($db, $open['id'], 'failed', 1, $error);
        }
        return;
    }
    $error = scm_rsync_content_failed($db, $ctx['home'], $homeId, $item['addon_id'], $item['addon'], $open['id'], $status);
    order_content_log($db, "home $homeId: {$item['name']} FAILED: $error");
}

/** Starts one item. Rsync content keeps running on the agent; a Server Bot item is finished here. */
function order_content_start_item($db, array $ctx, array $item): void
{
    $home = $ctx['home'];
    $homeId = (int)$home['home_id'];
    $addon = $item['addon'];
    $method = scm_get_install_method_default($addon['install_method'] ?? '');
    $name = $item['name'];
    if ($method === 'server_bot') {
        if (!in_array($addon['bot_os_support'] ?? 'any', scm_server_bot_supported_os_values($home), true)) {
            order_content_record_failure($db, $homeId, $item, 'does not apply to this operating system', ORDER_CONTENT_NOT_APPLICABLE);
            order_content_log($db, "home $homeId: $name skipped, it is not for this operating system");
            return;
        }
        $historyId = scm_record_install_start($db, $homeId, $item['addon_id'], 0, (string)$addon['url'], (string)$addon['content_version'], $method, 'disabled');
        $message = '';
        $ok = scm_server_bot_install($db, $ctx['remote'], $home, $ctx['xml'], $item['addon_id'], $addon, 0, $historyId, array(), $message);
        order_content_log($db, "home $homeId: $name " . ($ok ? 'installed' : "FAILED: $message"));
        return;
    }
    if ($method !== 'rsync') {
        order_content_record_failure($db, $homeId, $item, "install method $method is not installed automatically", ORDER_CONTENT_GAVE_UP);
        order_content_log($db, "home $homeId: $name FAILED: install method $method is not installed automatically; the customer installs it from Server Content");
        return;
    }
    $ipPorts = $db->getHomeIpPorts($homeId);
    $modId = !empty($home['mods']) && is_array($home['mods']) ? key($home['mods']) : 0;
    $postScript = '';
    if (!empty($ipPorts[0])) {
        $postScript = scm_resolve_post_script($db, $home, $ctx['xml'], $addon, $modId, $ipPorts[0]['ip'], $ipPorts[0]['port']);
    }
    $historyId = 0;
    $error = scm_rsync_content_begin($db, $ctx['remote'], $home, $homeId, $item['addon_id'], $addon, $postScript, 0, $historyId);
    if ($error !== '' && $historyId === 0) {
        order_content_record_failure($db, $homeId, $item, $error);
    }
    order_content_log($db, "home $homeId: $name " . ($error === '' ? 'install started' : "FAILED: $error"));
}

/** One step for one server. Returns without waiting. */
function order_content_install_home($db, int $homeId): void
{
    $items = order_content_items($db, $homeId);
    if (!$items) {
        return;
    }
    $error = '';
    $ctx = order_content_home_context($db, $homeId, $error);
    if ($ctx === null) {
        // An install we started may be the thing that is running; the game install not being finished is normal.
        return;
    }
    $open = order_content_open_install($db, $homeId, array_column($items, 'addon_id'));
    if ($open !== null) {
        order_content_finish_open($db, $ctx, $open, $items);
        return;
    }
    // Server Bot items finish at once, so keep going until an rsync install is started or nothing is left to do.
    for ($i = 0; $i <= count($items); $i++) {
        $plan = order_content_plan($items);
        foreach ($plan['blocked'] as $id => $reason) {
            order_content_record_blocked($db, $homeId, $items, (int)$id, $reason);
        }
        if ($plan['start'] === null) {
            return;
        }
        order_content_start_item($db, $ctx, $plan['start']);
        if (scm_get_install_method_default($plan['start']['addon']['install_method'] ?? '') === 'rsync') {
            return;
        }
        $items = order_content_items($db, $homeId);
    }
}

/** An item that needs content that failed is given up once, so it is logged once. */
function order_content_record_blocked($db, int $homeId, array $items, int $addonId, string $reason): void
{
    foreach ($items as $item) {
        if ($item['addon_id'] === $addonId) {
            order_content_record_failure($db, $homeId, $item, $reason, ORDER_CONTENT_GAVE_UP);
            order_content_log($db, "home $homeId: {$item['name']} skipped, $reason");
        }
    }
}

/** Servers that have ordered content waiting, then one step for each. Returns the number of servers looked at. */
function order_content_install_pending($db): int
{
    order_content_ensure_table($db->getMysqli(), $db->getTablePrefix());
    scm_ensure_phase2_schema($db);
    $rows = $db->resultQuery("SELECT DISTINCT home_id FROM `" . DB_PREFIX . "billing_invoice_content` WHERE home_id > 0 ORDER BY home_id");
    $count = 0;
    foreach (is_array($rows) ? $rows : array() as $row) {
        order_content_install_home($db, (int)$row['home_id']);
        $count++;
    }
    return $count;
}

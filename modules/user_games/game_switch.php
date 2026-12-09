<?php
/*
 * Game switch: a game server changes to another game on the same machine.
 *
 * Steps (state column of game_switches):
 *   queued      stop the server, start a backup of the old game (kind 'switch')
 *   backing_up  wait for the backup; then check the disk again, move the old folder aside
 *               (switch-old-<id>), set the new game in the panel and start a fresh install,
 *               or a restore of the backup the customer saved when they left that game
 *   installing / restoring   wait for it
 *   then        convert the paid time, delete the old folder, done
 * If anything fails before the new game is in place, the old folder is moved back and the
 * panel rows are put back as they were (rolled_back). The old files are only deleted after
 * the new game installed. Billing changes only at the end.
 *
 * The switch page and cron/cron-backups.php both call game_switch_advance(); a database lock
 * keeps them from working on the same switch at once.
 */
require_once __DIR__ . '/game_switch_lib.php';
require_once __DIR__ . '/../backup-restore/function.php';
require_once __DIR__ . '/../gamemanager/home_maintenance.php';
require_once __DIR__ . '/../billing/create_servers.php';
require_once __DIR__ . '/../billing/includes/catalog_pricing.php';
require_once __DIR__ . '/../billing/includes/catalog_storefront.php';
require_once __DIR__ . '/../billing/includes/order_product.php';

// An install that has not finished after this long is given up and the old game comes back.
const GAME_SWITCH_INSTALL_LIMIT = 21600;
// When the installer stopped without the game's files in place, wait this long before giving up
// (the agent can report the install as stopped for a moment while it changes steps).
const GAME_SWITCH_INSTALL_GRACE = 180;

function game_switch_open_states()
{
    return array('queued', 'backing_up', 'installing', 'restoring');
}

// A mysqli link for the billing and catalog helpers, opened from the panel config.
function game_switch_mysqli()
{
    static $link = NULL;
    if ($link instanceof mysqli)
        return $link;
    global $db_host, $db_user, $db_pass, $db_name, $db_port;
    mysqli_report(MYSQLI_REPORT_OFF);
    $link = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : 3306);
    if ($link)
        $link->set_charset('utf8mb4');
    return $link ?: NULL;
}

function game_switch_prefix()
{
    global $table_prefix;
    return (string)$table_prefix;
}

function game_switch_row($switch_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXgame_switches` WHERE `switch_id` = ' . (int)$switch_id);
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

// The switch still running for this game server, or NULL.
function game_switch_open_for_home($home_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXgame_switches` WHERE `home_id` = ' . (int)$home_id
        . " AND `state` IN ('" . implode("','", game_switch_open_states()) . "') ORDER BY `switch_id` DESC LIMIT 1");
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

function game_switch_latest_for_home($home_id)
{
    global $db;
    $rows = $db->queryRows('SELECT * FROM `DB_PREFIXgame_switches` WHERE `home_id` = ' . (int)$home_id
        . ' ORDER BY `switch_id` DESC LIMIT 1');
    return (is_array($rows) && isset($rows[0])) ? $rows[0] : NULL;
}

function game_switch_update($switch_id, $fields)
{
    global $db;
    $sets = array('`updated_at` = ' . time());
    foreach ($fields as $k => $v) {
        $sets[] = '`' . $k . '` = ' . (is_int($v) ? $v : "'" . $db->realEscapeSingle((string)$v) . "'");
    }
    $db->query('UPDATE `DB_PREFIXgame_switches` SET ' . implode(', ', $sets) . ' WHERE `switch_id` = ' . (int)$switch_id);
}

function game_switch_end($switch_id, $state, $message)
{
    global $db;
    game_switch_update($switch_id, array('state' => $state, 'message' => substr($message, 0, 255), 'finished_at' => time()));
    $db->logger('Game switch #' . (int)$switch_id . ' ' . $state . ': ' . $message);
}

// ---------- what can be chosen, and what it costs ----------

// The active order of a game server, or NULL (servers made by an admin have none).
function game_switch_order($home_id)
{
    $my = game_switch_mysqli();
    if ($my === NULL)
        return NULL;
    $p = game_switch_prefix();
    $res = $my->query("SELECT * FROM `{$p}billing_orders` WHERE home_id = '" . (int)$home_id . "' AND status = 'Active' ORDER BY order_id DESC LIMIT 1");
    $row = $res ? $res->fetch_assoc() : NULL;
    return $row ?: NULL;
}

// The daily price the customer pays now, and the period their price is locked for.
function game_switch_current_daily($order)
{
    if ($order === NULL)
        return array(0.0, 'monthly');
    $lock = billing_order_lock(game_switch_mysqli(), game_switch_prefix(), (int)$order['order_id']);
    if ($lock && (float)$lock['unit_price'] > 0)
        return array(billing_locked_period_price((float)$lock['unit_price'], (string)$lock['period'], 'day'), game_switch_catalog_period($lock['period']));
    $qty = max(1, (int)$order['qty']);
    $price = (float)$order['price'] / $qty;
    $period = game_switch_catalog_period($order['invoice_duration']);
    return array($price > 0 ? billing_locked_period_price($price, $period, 'day') : 0.0, $period);
}

// The enabled catalog offer of one game at one location, with its tiers, or NULL.
function game_switch_offer($home_cfg_id, $remote_server_id)
{
    $my = game_switch_mysqli();
    if ($my === NULL)
        return NULL;
    $p = game_switch_prefix();
    $res = $my->query("SELECT offer_id FROM `{$p}catalog_offer` WHERE home_cfg_id = " . (int)$home_cfg_id
        . ' AND remote_server_id = ' . (int)$remote_server_id . ' AND enabled = 1 LIMIT 1');
    $row = $res ? $res->fetch_assoc() : NULL;
    if (!$row)
        return NULL;
    $offer = catalog_load_offer_by_id($my, $p, (int)$row['offer_id']);
    if ($offer === NULL)
        return NULL;
    $offer['tiers'] = catalog_load_tiers_for_offer($my, $p, (int)$offer['offer_id']);
    return $offer;
}

// Unit price per period for an offer at a slot count: array(unit_price, slots, tier_key) or NULL.
function game_switch_offer_price($offer, $period, $slots)
{
    $params = array('slots' => (int)$slots);
    if ((string)$offer['pricing_mode'] === 'tiers') {
        $pick = NULL;
        foreach ($offer['tiers'] as $t) {
            if ((int)$t['slot_count'] >= (int)$slots && ($pick === NULL || (int)$t['slot_count'] < (int)$pick['slot_count']))
                $pick = $t;
        }
        if ($pick === NULL) {
            foreach ($offer['tiers'] as $t) {
                if ($pick === NULL || (int)$t['slot_count'] > (int)$pick['slot_count'])
                    $pick = $t;
            }
        }
        if ($pick === NULL)
            return NULL;
        $params = array('tier_key' => $pick['tier_key']);
    }
    $calc = catalog_calculate_price($offer, $period, 1, $params, $offer['tiers']);
    if (isset($calc['error']))
        return NULL;
    return array((float)$calc['unit_price'], (int)$calc['slots'], isset($params['tier_key']) ? $params['tier_key'] : NULL);
}

// Reads a game XML for an OS without letting the reader print its own notices into the page.
function game_switch_read_xml($cfg_file, $os)
{
    ob_start();
    $xml = read_server_config(SERVER_CONFIG_LOCATION . '/' . $cfg_file, $os);
    ob_end_clean();
    return $xml;
}

// The machine's operating system as the game XML reader names it.
function game_switch_machine_os($home)
{
    $os = restic_home_os($home);
    return $os === FALSE ? '' : $os;
}

// Games this server can change to. Customers: games offered at this location. Admins also get
// every other game whose configuration supports the machine's operating system (no price).
// Returns a list of array(home_cfg_id, game_name, offer or NULL), sorted by name.
function game_switch_choices($home, $is_admin)
{
    global $db;
    $list = array();
    $my = game_switch_mysqli();
    if ($my !== NULL) {
        $p = game_switch_prefix();
        $res = $my->query("SELECT co.home_cfg_id FROM `{$p}catalog_offer` co WHERE co.remote_server_id = " . (int)$home['remote_server_id']
            . ' AND co.enabled = 1 AND co.home_cfg_id <> ' . (int)$home['home_cfg_id']);
        while ($res && ($row = $res->fetch_assoc())) {
            $offer = game_switch_offer((int)$row['home_cfg_id'], (int)$home['remote_server_id']);
            $cfg = $db->getGameCfg((int)$row['home_cfg_id']);
            if ($offer === NULL || !is_array($cfg))
                continue;
            $list[(int)$row['home_cfg_id']] = array('home_cfg_id' => (int)$row['home_cfg_id'], 'game_name' => $cfg['game_name'], 'offer' => $offer);
        }
    }
    if ($is_admin) {
        $os = game_switch_machine_os($home);
        foreach ((array)$db->getGameCfgs() as $cfg) {
            $id = (int)$cfg['home_cfg_id'];
            if ($id === (int)$home['home_cfg_id'] || isset($list[$id]) || $os === '')
                continue;
            if (!game_switch_read_xml($cfg['home_cfg_file'], $os))
                continue;
            $list[$id] = array('home_cfg_id' => $id, 'game_name' => $cfg['game_name'], 'offer' => NULL);
        }
    }
    usort($list, function ($a, $b) { return strcasecmp($a['game_name'], $b['game_name']); });
    return $list;
}

// Current slot count of the server (the order's slots, else the game mod's max players).
function game_switch_current_slots($home, $order)
{
    if ($order !== NULL && (int)$order['max_players'] > 0)
        return (int)$order['max_players'];
    foreach ((array)$home['mods'] as $mod) {
        if ((int)$mod['max_players'] > 0)
            return (int)$mod['max_players'];
    }
    return 1;
}

// KiB the new game needs free on the disk before the switch.
function game_switch_need_kb($new_cfg)
{
    $my = game_switch_mysqli();
    $req = NULL; $staging = NULL; $measured = NULL;
    if ($my !== NULL) {
        $p = game_switch_prefix();
        $res = @$my->query("SELECT disk_gb, staging_gb FROM `{$p}placement_requirements` WHERE home_cfg_id = " . (int)$new_cfg['home_cfg_id']);
        if ($res && ($row = $res->fetch_assoc())) {
            $req = $row['disk_gb'];
            $staging = $row['staging_gb'];
        }
        $res = @$my->query("SELECT MAX(disk_b) AS b FROM `{$p}game_sample` WHERE game_key = '" . $my->real_escape_string($new_cfg['game_key']) . "'");
        if ($res && ($row = $res->fetch_assoc()))
            $measured = $row['b'];
    }
    return game_switch_needed_kb($req, $staging, $measured);
}

// Free KiB on the game disk and KiB used by this game: array(free, used) or a message.
function game_switch_disk($home)
{
    $r = restic_remote($home)->home_switch_slot('space', (int)$home['home_id']);
    if ($r === FALSE)
        return 'The game server machine did not answer, or its agent is too old for game changes.';
    if ($r[0] !== 'ok' || (int)$r[1] < 0)
        return 'The free disk space could not be read on the game server machine.';
    return array((int)$r[1], (int)$r[2]);
}

// Everything the switch page shows before the customer confirms, and what the switch uses.
// Returns array('errors' => list, ...facts).
function game_switch_quote($home, $new_cfg_id, $slots, $is_admin, $now = NULL)
{
    global $db;
    $now = ($now === NULL) ? time() : (int)$now;
    $q = array('errors' => array(), 'home_cfg_id' => (int)$new_cfg_id);

    $new_cfg = $db->getGameCfg((int)$new_cfg_id);
    if (!is_array($new_cfg) || (int)$new_cfg_id === (int)$home['home_cfg_id']) {
        $q['errors'][] = 'Pick a different game.';
        return $q;
    }
    $q['game_name'] = $new_cfg['game_name'];
    $offer = game_switch_offer((int)$new_cfg_id, (int)$home['remote_server_id']);
    if ($offer === NULL && !$is_admin) {
        $q['errors'][] = 'That game is not offered at this location.';
        return $q;
    }
    $os = game_switch_machine_os($home);
    if ($os === '' || !game_switch_read_xml($new_cfg['home_cfg_file'], $os)) {
        $q['errors'][] = 'That game does not run on this machine\'s operating system.';
        return $q;
    }

    $order = game_switch_order((int)$home['home_id']);
    list($old_daily, $period) = game_switch_current_daily($order);
    $slots = (int)$slots > 0 ? (int)$slots : game_switch_current_slots($home, $order);
    $new_unit = 0.0;
    $tier_key = NULL;
    if ($offer !== NULL) {
        $slots = game_switch_clamp_slots($slots, $offer['slot_min_qty'], $offer['slot_max_qty']);
        $price = game_switch_offer_price($offer, $period, $slots);
        if ($price === NULL) {
            $q['errors'][] = 'The price of that game could not be worked out.';
            return $q;
        }
        list($new_unit, $slots, $tier_key) = $price;
        $q['slot_min'] = max(1, (int)$offer['slot_min_qty']);
        $q['slot_max'] = max($q['slot_min'], (int)$offer['slot_max_qty']);
    }
    $new_daily = $new_unit > 0 ? billing_locked_period_price($new_unit, $period, 'day') : 0.0;
    $q += array('slots' => $slots, 'offer_id' => $offer ? (int)$offer['offer_id'] : 0, 'pricing_mode' => $offer ? (string)$offer['pricing_mode'] : '',
        'tier_key' => $tier_key, 'period' => $period, 'new_unit_price' => $new_unit, 'old_daily' => $old_daily, 'new_daily' => $new_daily,
        'order_id' => $order ? (int)$order['order_id'] : 0);

    // Paid time, kept by value.
    $priced = $order !== NULL && $old_daily > 0 && $new_daily > 0;
    $q['priced'] = $priced;
    if ($order !== NULL) {
        $repo_home = array('next_invoice_date' => $home['next_invoice_date'] ?? NULL, 'billing_expires_at' => $home['billing_expires_at'] ?? NULL,
            'server_expiration_date' => $home['server_expiration_date'] ?? NULL);
        $end = BillingLifecycleService::currentTermEnd($repo_home, $order);
        $q['old_end_ts'] = $end !== NULL ? strtotime($end) : 0;
        $q['new_end_ts'] = $priced ? game_switch_new_end_ts($now, $q['old_end_ts'], $old_daily, $new_daily) : $q['old_end_ts'];
        if ($priced) {
            $my = game_switch_mysqli();
            $repo = new BillingRepository($my, game_switch_prefix());
            if ($repo->findOpenRenewalInvoiceForHome((int)$home['home_id']))
                $q['errors'][] = 'This server has an open renewal invoice. Pay or cancel it before changing the game.';
            if (!$is_admin && $q['new_end_ts'] - $now < 86400)
                $q['errors'][] = 'After the change less than a day of paid time would be left. Renew the server first.';
        }
    }

    // Room for the new game while the old one is still on the disk.
    $q['need_kb'] = game_switch_need_kb($new_cfg);
    $disk = game_switch_disk($home);
    if (!is_array($disk)) {
        $q['errors'][] = $disk;
    } else {
        $q['free_kb'] = $disk[0];
        $q['used_kb'] = $disk[1];
        if ($disk[0] < $q['need_kb'])
            $q['errors'][] = sprintf('Not enough free disk space on this machine for the new game (%.1f GB free, %.1f GB needed). Ask support to move the server.',
                $disk[0] / 1048576, $q['need_kb'] / 1048576);
    }

    if (game_switch_open_for_home((int)$home['home_id']) !== NULL)
        $q['errors'][] = 'A game change for this server is already running.';
    if (!empty(restic_running_jobs((int)$home['home_id'])))
        $q['errors'][] = 'A backup or restore of this server is running. Try again when it has finished.';
    if (!$is_admin) {
        $wait = game_switch_customer_wait(game_switch_recent_customer_times((int)$home['home_id']), $now);
        if ($wait > 0)
            $q['errors'][] = 'The game of this server can be changed once a day. Try again in ' . game_switch_span_text($wait) . '.';
    }
    if (!restic_ready()) {
        $q['errors'][] = 'Backups are not enabled, so the old game cannot be saved. Ask support to enable them.';
    } elseif (isset($q['used_kb'])) {
        // Without a baseline of the current game the switch backup uploads the whole folder;
        // with one it uploads only changes (a tenth is a generous guess).
        $base = restic_latest_snapshot((int)$home['home_id'], 'baseline', (int)$home['home_cfg_id']);
        if (!restic_backup_fits($base === NULL ? $q['used_kb'] : (int)($q['used_kb'] / 10)))
            $q['errors'][] = 'The backup storage is too full to save the current game. Contact support.';
    }

    // A backup saved when the server last left this game can be put back instead of a fresh install.
    $q['saved'] = restic_latest_snapshot((int)$home['home_id'], 'switch', (int)$new_cfg_id);
    return $q;
}

// Start times of the customer switches that count for the once-a-day rule.
function game_switch_recent_customer_times($home_id)
{
    global $db;
    $rows = $db->queryRows('SELECT `created_at` FROM `DB_PREFIXgame_switches` WHERE `home_id` = ' . (int)$home_id
        . ' AND `by_admin` = 0 AND `created_at` > ' . (time() - GAME_SWITCH_CUSTOMER_INTERVAL)
        . " AND `state` IN ('queued','backing_up','installing','restoring','done')");
    return is_array($rows) ? array_column($rows, 'created_at') : array();
}

// Records the switch and takes its first step. Returns array(TRUE, switch_id) or array(FALSE, message).
function game_switch_start($home, $quote, $user_id, $is_admin, $use_saved)
{
    global $db;
    if (!empty($quote['errors']))
        return array(FALSE, implode(' ', $quote['errors']));
    $restore = ($use_saved && is_array($quote['saved'])) ? $quote['saved']['snapshot_id'] : '';
    $plan = $quote;
    unset($plan['errors'], $plan['saved']);
    $db->query('INSERT INTO `DB_PREFIXgame_switches` (`home_id`, `user_id`, `by_admin`, `old_home_cfg_id`, `new_home_cfg_id`, `slots`, `restore_snapshot_id`, `state`, `plan`, `created_at`, `updated_at`) VALUES ('
        . (int)$home['home_id'] . ', ' . (int)$user_id . ', ' . ($is_admin ? 1 : 0) . ', ' . (int)$home['home_cfg_id'] . ', ' . (int)$quote['home_cfg_id'] . ', '
        . (int)$quote['slots'] . ", '" . $db->realEscapeSingle($restore) . "', 'queued', '" . $db->realEscapeSingle(json_encode($plan)) . "', " . time() . ', ' . time() . ')');
    $row = game_switch_open_for_home((int)$home['home_id']);
    if ($row === NULL)
        return array(FALSE, 'The game change could not be recorded.');
    $db->logger('Game switch #' . $row['switch_id'] . ' requested for HOME ID:' . (int)$home['home_id'] . ' from home_cfg_id '
        . (int)$home['home_cfg_id'] . ' to ' . (int)$quote['home_cfg_id'] . ($is_admin ? ' by admin' : ''));
    game_switch_advance((int)$row['switch_id']);
    return array(TRUE, (int)$row['switch_id']);
}

// ---------- moving a switch forward ----------

// Moves every open switch forward (cron). Returns the number still open.
function game_switch_advance_all()
{
    global $db;
    $rows = $db->queryRows("SELECT `switch_id` FROM `DB_PREFIXgame_switches` WHERE `state` IN ('" . implode("','", game_switch_open_states()) . "')");
    $open = 0;
    foreach ((array)$rows as $r) {
        $state = game_switch_advance((int)$r['switch_id']);
        if (in_array($state, game_switch_open_states(), TRUE))
            $open++;
    }
    return $open;
}

// Takes the next step of one switch if it can. Returns its state afterwards.
function game_switch_advance($switch_id)
{
    global $db;
    $lock = 'gse_game_switch_' . (int)$switch_id;
    $got = $db->queryRows("SELECT GET_LOCK('" . $lock . "', 0) AS got");
    if (!is_array($got) || (int)$got[0]['got'] !== 1) {
        $row = game_switch_row($switch_id);
        return $row ? $row['state'] : '';
    }
    try {
        $row = game_switch_row($switch_id);
        if ($row === NULL)
            return '';
        switch ($row['state']) {
            case 'queued':
                game_switch_step_queued($row);
                break;
            case 'backing_up':
                game_switch_step_backing_up($row);
                break;
            case 'installing':
                game_switch_step_installing($row);
                break;
            case 'restoring':
                game_switch_step_restoring($row);
                break;
        }
        $row = game_switch_row($switch_id);
        return $row['state'];
    } finally {
        $db->queryRows("SELECT RELEASE_LOCK('" . $lock . "')");
    }
}

function game_switch_step_queued($row)
{
    global $db;
    $home = $db->getGameHome((int)$row['home_id']);
    if (empty($home)) {
        game_switch_end($row['switch_id'], 'failed', 'The game server no longer exists.');
        return;
    }
    list($ok, $msg) = home_maintenance_stop($db, (int)$row['home_id']);
    if (!$ok) {
        game_switch_end($row['switch_id'], 'failed', $msg . ' Nothing was changed.');
        return;
    }
    $new_cfg = $db->getGameCfg((int)$row['new_home_cfg_id']);
    $comment = 'Saved before changing to ' . (is_array($new_cfg) ? $new_cfg['game_name'] : 'another game');
    list($ok, $job) = restic_job_launch($home, (int)$row['home_id'], 'switch', substr($comment, 0, 200), 'game change');
    if (!$ok) {
        game_switch_end($row['switch_id'], 'failed', 'The old game could not be backed up: ' . $job . ' Nothing was changed.');
        return;
    }
    game_switch_update($row['switch_id'], array('state' => 'backing_up', 'job_row_id' => (int)$job));
}

function game_switch_step_backing_up($row)
{
    global $db;
    $job = restic_job_row((int)$row['job_row_id']);
    $state = $job ? restic_job_reconcile($job) : 'failed';
    if ($state === 'running')
        return;
    if ($state !== 'done') {
        game_switch_end($row['switch_id'], 'failed', 'The backup of the old game failed, so nothing was changed. '
            . ($job ? $job['message'] : '') . ' Start the server again from its page.');
        return;
    }
    $home = $db->getGameHome((int)$row['home_id']);
    $plan = json_decode((string)$row['plan'], TRUE);

    // The server may have been started while the backup ran.
    list($ok, $msg) = home_maintenance_stop($db, (int)$row['home_id']);
    if (!$ok) {
        game_switch_end($row['switch_id'], 'failed', $msg . ' Nothing was changed; the backup was kept.');
        return;
    }
    $disk = game_switch_disk($home);
    if (!is_array($disk) || $disk[0] < (int)$plan['need_kb']) {
        game_switch_end($row['switch_id'], 'failed', 'Not enough free disk space for the new game any more. Nothing was changed; the backup was kept.');
        return;
    }
    $old_setup = game_switch_capture_setup($home);
    $park = restic_remote($home)->home_switch_slot('park', (int)$row['home_id']);
    if ($park === FALSE || $park[0] !== 'ok') {
        game_switch_end($row['switch_id'], 'failed', 'The old game folder could not be moved aside (' . ($park ? $park[1] : 'no answer')
            . '). Nothing was changed; the backup was kept.');
        return;
    }
    game_switch_update($row['switch_id'], array('old_setup' => json_encode($old_setup)));

    $err = game_switch_apply_game($home, (int)$row['new_home_cfg_id'], (int)$row['slots'], $old_setup);
    if ($err !== '') {
        game_switch_rollback($row, $err);
        return;
    }

    if ($row['restore_snapshot_id'] !== '') {
        $home = $db->getGameHome((int)$row['home_id']);
        list($ok, $job) = restic_job_launch($home, (int)$row['home_id'], 'restore', 'Game change', 'game change', $row['restore_snapshot_id']);
        if (!$ok) {
            game_switch_rollback($row, 'The saved game could not be restored: ' . $job);
            return;
        }
        game_switch_update($row['switch_id'], array('state' => 'restoring', 'job_row_id' => (int)$job));
        return;
    }
    $err = game_switch_start_install((int)$row['home_id']);
    if ($err !== '') {
        game_switch_rollback($row, $err);
        return;
    }
    game_switch_update($row['switch_id'], array('state' => 'installing'));
}

// Starts a fresh install of the server's (new) game. Returns '' or a message.
function game_switch_start_install($home_id)
{
    global $db;
    $home = $db->getGameHome((int)$home_id);
    if (empty($home) || empty($home['mods']))
        return 'The new game has no install profile.';
    $mod_id = (int)key($home['mods']);
    $res = gamemanager_trigger_update_install($db, $home, $mod_id, array('settings' => $db->getSettings(), 'install_mode' => 'install'));
    if (empty($res['started']) && empty($res['completed']))
        return 'The install of the new game did not start: ' . (string)($res['message'] ?? 'unknown error');
    return '';
}

function game_switch_step_installing($row)
{
    global $db;
    $home = $db->getGameHome((int)$row['home_id']);
    $state = billing_detect_install_state($home);
    if (!empty($state['complete']) && empty($state['update_active'])) {
        game_switch_finish($row);
        return;
    }
    $age = time() - (int)$row['updated_at'];
    if ($state['remote_status'] !== 'online')
        return;    // machine unreachable: try again on the next run
    if (!empty($state['update_active'])) {
        if (time() - (int)$row['created_at'] > GAME_SWITCH_INSTALL_LIMIT)
            game_switch_rollback($row, 'The install of the new game took too long.');
        return;
    }
    // The installer is not running and the game is not in place.
    if ($age > GAME_SWITCH_INSTALL_GRACE)
        game_switch_rollback($row, 'The install of the new game failed. ' . (string)$state['reason']);
}

function game_switch_step_restoring($row)
{
    $job = restic_job_row((int)$row['job_row_id']);
    $state = $job ? restic_job_reconcile($job) : 'failed';
    if ($state === 'running')
        return;
    if ($state !== 'done') {
        game_switch_rollback($row, 'The saved game could not be restored. ' . ($job ? $job['message'] : ''));
        return;
    }
    game_switch_finish($row);
}

// The new game is in place: convert the paid time, delete the old folder.
function game_switch_finish($row)
{
    global $db;
    $home = $db->getGameHome((int)$row['home_id']);
    $plan = json_decode((string)$row['plan'], TRUE);
    $billing = game_switch_apply_billing($home, $plan, (int)$row['slots'], (int)$row['old_home_cfg_id']);
    game_switch_update($row['switch_id'], array('billing_result' => json_encode($billing)));

    $discard = restic_remote($home)->home_switch_slot('discard', (int)$row['home_id']);
    $note = ($discard === FALSE || $discard[0] !== 'ok') ? ' The old game folder could not be deleted yet; an admin should remove switch-old-' . (int)$row['home_id'] . '.' : '';
    if ($row['restore_snapshot_id'] !== '')
        restic_forget_snapshots($home, (int)$row['home_id'], array($row['restore_snapshot_id']));
    game_switch_end($row['switch_id'], 'done', 'Changed to ' . $plan['game_name'] . '. ' . $billing['message'] . $note);
}

// Puts the old game back: the old folder returns and the panel rows are restored. Billing was not touched.
function game_switch_rollback($row, $reason)
{
    global $db;
    $home = $db->getGameHome((int)$row['home_id']);
    $setup = json_decode((string)game_switch_row($row['switch_id'])['old_setup'], TRUE);
    if (is_array($setup))
        game_switch_restore_setup((int)$row['home_id'], $setup);
    $home = $db->getGameHome((int)$row['home_id']);
    $unpark = $home ? restic_remote($home)->home_switch_slot('unpark', (int)$row['home_id']) : FALSE;
    $back = $unpark !== FALSE && $unpark[0] === 'ok';
    $folder = $back ? 'The old game is back as it was.'
        : 'The old game folder could not be moved back (' . ($unpark ? $unpark[1] : 'no answer') . '); an admin must restore it from the backup.';
    // The backup made for this switch is not needed when the old folder is back.
    if ($back && $home) {
        global $db;
        $snaps = $db->queryRows("SELECT `snapshot_id` FROM `DB_PREFIXrestic_snapshots` WHERE `home_id` = " . (int)$row['home_id']
            . " AND `kind` = 'switch' AND `home_cfg_id` = " . (int)$row['old_home_cfg_id'] . ' AND `created_at` >= ' . (int)$row['created_at']);
        if (!empty($snaps))
            restic_forget_snapshots($home, (int)$row['home_id'], array_column($snaps, 'snapshot_id'));
    }
    game_switch_end($row['switch_id'], 'rolled_back', $reason . ' ' . $folder);
}

// ---------- panel rows of the game ----------

// What the panel stores about the game of this server, so it can be put back.
function game_switch_capture_setup($home)
{
    $my = game_switch_mysqli();
    $p = game_switch_prefix();
    $mods = array();
    $res = $my->query("SELECT * FROM `{$p}game_mods` WHERE home_id = " . (int)$home['home_id']);
    while ($res && ($r = $res->fetch_assoc()))
        $mods[] = $r;
    $res = $my->query("SELECT home_cfg_id, last_param FROM `{$p}server_homes` WHERE home_id = " . (int)$home['home_id']);
    $sh = $res ? $res->fetch_assoc() : array();
    return array('home_cfg_id' => (int)$sh['home_cfg_id'], 'last_param' => $sh['last_param'], 'mods' => $mods);
}

function game_switch_restore_setup($home_id, $setup)
{
    $my = game_switch_mysqli();
    $p = game_switch_prefix();
    $my->query("DELETE FROM `{$p}game_mods` WHERE home_id = " . (int)$home_id);
    foreach ($setup['mods'] as $m) {
        $cols = array();
        $vals = array();
        foreach ($m as $k => $v) {
            $cols[] = '`' . $my->real_escape_string($k) . '`';
            $vals[] = $v === NULL ? 'NULL' : "'" . $my->real_escape_string((string)$v) . "'";
        }
        $my->query("INSERT INTO `{$p}game_mods` (" . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ')');
    }
    $lp = $setup['last_param'] === NULL ? 'NULL' : "'" . $my->real_escape_string((string)$setup['last_param']) . "'";
    $my->query("UPDATE `{$p}server_homes` SET home_cfg_id = " . (int)$setup['home_cfg_id'] . ", last_param = {$lp} WHERE home_id = " . (int)$home_id);
}

// Sets the new game on the server: game type, its default mod with the slot count, and no saved
// start settings (the new game has none yet). Keeps the server's ports. Returns '' or a message.
function game_switch_apply_game($home, $new_cfg_id, $slots, $old_setup)
{
    global $db;
    $mod = billing_resolve_mod_cfg_id($db, (int)$new_cfg_id, 0, (int)$home['remote_server_id']);
    if (empty($mod['ok']))
        return 'The new game has no install profile: ' . (string)($mod['error'] ?? '');
    $my = game_switch_mysqli();
    $p = game_switch_prefix();
    $my->query("DELETE FROM `{$p}game_mods` WHERE home_id = " . (int)$home['home_id']);
    $my->query("UPDATE `{$p}home_ip_ports` SET force_mod_id = 0 WHERE home_id = " . (int)$home['home_id']);
    $my->query("UPDATE `{$p}server_homes` SET home_cfg_id = " . (int)$new_cfg_id . ', last_param = NULL WHERE home_id = ' . (int)$home['home_id']);
    $mod_id = $db->addModToGameHome((int)$home['home_id'], (int)$mod['mod_cfg_id']);
    if ($mod_id === FALSE)
        return 'The new game could not be set on the server.';
    $old = isset($old_setup['mods'][0]) ? $old_setup['mods'][0] : array();
    $db->updateGameModParams((int)$slots > 0 ? (int)$slots : 1, '',
        isset($old['cpu_affinity']) && $old['cpu_affinity'] !== NULL ? $old['cpu_affinity'] : BILLING_CPU_AFFINITY_NA,
        isset($old['nice']) ? (int)$old['nice'] : 0, (int)$home['home_id'], (int)$mod['mod_cfg_id']);
    return '';
}

// ---------- billing ----------

// Converts the paid time by value and moves the order to the new game. Returns a summary array.
function game_switch_apply_billing($home, $plan, $slots, $old_cfg_id)
{
    $order = game_switch_order((int)$home['home_id']);
    if ($order === NULL)
        return array('changed' => FALSE, 'message' => 'No order is linked to this server, so billing did not change.');
    $my = game_switch_mysqli();
    $p = game_switch_prefix();
    $new_cfg = $GLOBALS['db']->getGameCfg((int)$plan['home_cfg_id']);
    $result = array('changed' => FALSE, 'order_id' => (int)$order['order_id']);

    list($old_daily, $period) = game_switch_current_daily($order);
    $new_unit = (float)$plan['new_unit_price'];
    $new_daily = $new_unit > 0 ? billing_locked_period_price($new_unit, $period, 'day') : 0.0;

    // The order follows the new game.
    $stmt = $my->prepare("UPDATE `{$p}billing_orders` SET home_cfg_id = ?, offer_id = ?, service_name = ?, max_players = ? WHERE order_id = ?");
    $name = is_array($new_cfg) ? $new_cfg['game_name'] : '';
    $offer_id = (int)$plan['offer_id'];
    $cfg_id = (int)$plan['home_cfg_id'];
    $order_id = (int)$order['order_id'];
    $stmt->bind_param('iisii', $cfg_id, $offer_id, $name, $slots, $order_id);
    $stmt->execute();
    $stmt->close();

    if ($old_daily <= 0 || $new_daily <= 0) {
        $result['message'] = 'The paid time did not change (no price on this server).';
        return $result;
    }

    // The new locked price: renewals charge this from now on.
    $qty = max(1, (int)$order['qty']);
    $detail = json_encode(array('offer_id' => $offer_id, 'pricing_mode' => $plan['pricing_mode'], 'slots' => $slots,
        'tier_key' => $plan['tier_key'], 'period' => $period, 'game_switch_from' => (int)$old_cfg_id));
    $total = round($new_unit * $qty, 2);
    $res = $my->query("SELECT lock_id FROM `{$p}catalog_order_price` WHERE order_id = {$order_id} ORDER BY lock_id DESC LIMIT 1");
    $lock = $res ? $res->fetch_assoc() : NULL;
    if ($lock) {
        $stmt = $my->prepare("UPDATE `{$p}catalog_order_price` SET offer_id = ?, pricing_mode = ?, period = ?, slots = ?, unit_price = ?, total_price = ?, pricing_detail = ? WHERE lock_id = ?");
        $lock_id = (int)$lock['lock_id'];
        $mode = (string)$plan['pricing_mode'];
        $stmt->bind_param('issiddsi', $offer_id, $mode, $period, $slots, $new_unit, $total, $detail, $lock_id);
    } else {
        $stmt = $my->prepare("INSERT INTO `{$p}catalog_order_price` (order_id, offer_id, pricing_mode, period, slots, quantity, unit_price, total_price, pricing_detail) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $mode = (string)$plan['pricing_mode'];
        $stmt->bind_param('iissiidds', $order_id, $offer_id, $mode, $period, $slots, $qty, $new_unit, $total, $detail);
    }
    $stmt->execute();
    $stmt->close();
    $my->query("UPDATE `{$p}billing_orders` SET price = " . (float)$total . " WHERE order_id = {$order_id}");

    // Paid time by value, from now (the time the server spent changing counts as used).
    $repo = new BillingRepository($my, $p);
    $life = new BillingLifecycleService($repo);
    $repo_home = $repo->getServerHomeBilling((int)$home['home_id']);
    $end = $repo_home ? BillingLifecycleService::currentTermEnd($repo_home, $order) : NULL;
    if ($end === NULL) {
        $result['message'] = 'The new price is set; the server has no term end to convert.';
        return $result;
    }
    $now = time();
    $new_end = max($now + 3600, game_switch_new_end_ts($now, strtotime($end), $old_daily, $new_daily));
    $result += array('old_end' => $end, 'new_end' => date('Y-m-d H:i:s', $new_end), 'old_daily' => $old_daily, 'new_daily' => $new_daily);
    if (abs($new_end - strtotime($end)) < 60) {
        $result['message'] = 'The paid time stays the same (until ' . $end . ').';
        return $result;
    }
    $change = $life->adminChangeServiceTerm($order_id, date('Y-m-d H:i:s', $new_end), array('allow_shortening' => TRUE));
    if (empty($change['success'])) {
        $result['message'] = 'The paid time could not be converted (' . ($change['error'] ?? 'error') . '); an admin must set the end date to ' . date('Y-m-d H:i', $new_end) . '.';
        return $result;
    }
    $result['changed'] = TRUE;
    $result['message'] = 'Paid time now ends ' . date('Y-m-d H:i', $new_end) . ' (was ' . substr($end, 0, 16) . ').';
    return $result;
}

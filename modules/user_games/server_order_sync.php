<?php
/*
 * server_order_sync.php
 *
 * Every game server in the panel has exactly one billing_orders row, whichever way it was made:
 *   - ordered and paid on the order site (provision_body.php creates it),
 *   - made by an administrator (Add Game Server, clone, reseller assign, API, or an older server
 *     that predates this rule). These get an open-ended $0 order: Active, no end date.
 *
 * gse_convert_home_to_paid() turns such an order into a normal paid one (owner, slots, price,
 * period, expiry) and switches the server's renewal billing on, the same way a paid order does.
 */

require_once __DIR__ . '/billing_integration.php';

if (!function_exists('gse_orders_table_exists')) {
    function gse_orders_table_exists($db): bool
    {
        $rows = $db->resultQuery("SHOW TABLES LIKE 'DB_PREFIXbilling_orders'");
        return is_array($rows) && count($rows) > 0;
    }
}

if (!function_exists('gse_game_player_cap')) {
    /** The player cap in the game's XML (0 when the XML sets none). */
    function gse_game_player_cap(string $configFile): int
    {
        if (!function_exists('catalog_game_max_players')) {
            $f = dirname(__DIR__) . '/billing/includes/catalog_os.php';
            if (is_file($f)) {
                require_once $f;
            }
        }
        return function_exists('catalog_game_max_players') ? catalog_game_max_players($configFile) : 0;
    }
}

if (!function_exists('gse_home_order_row')) {
    function gse_home_order_row($db, int $homeId): ?array
    {
        $rows = $db->resultQuery("SELECT * FROM DB_PREFIXbilling_orders WHERE home_id = '" . intval($homeId) . "' ORDER BY order_id DESC LIMIT 1");
        return !empty($rows[0]) ? $rows[0] : null;
    }
}

if (!function_exists('gse_ensure_order_for_home')) {
    /** Make sure the server has an order. Returns the order id, or 0 when it could not be made. */
    function gse_ensure_order_for_home($db, int $homeId): int
    {
        $have = gse_home_order_row($db, $homeId);
        if ($have) {
            return (int)$have['order_id'];
        }
        $rows = $db->resultQuery(
            "SELECT sh.*, ch.home_cfg_file FROM DB_PREFIXserver_homes sh
             JOIN DB_PREFIXconfig_homes ch ON ch.home_cfg_id = sh.home_cfg_id
             WHERE sh.home_id = " . intval($homeId) . " LIMIT 1"
        );
        if (empty($rows[0])) {
            return 0;
        }
        $h = $rows[0];
        $mods = $db->resultQuery("SELECT max_players FROM DB_PREFIXgame_mods WHERE home_id = " . intval($homeId) . " AND max_players > 0 ORDER BY mod_id LIMIT 1");
        $max = !empty($mods[0]['max_players']) ? (int)$mods[0]['max_players'] : 0;
        $cap = gse_game_player_cap((string)$h['home_cfg_file']);
        if ($max <= 0) {
            $max = $cap > 0 ? $cap : 16;
        }
        if ($cap > 0) {
            $max = min($max, $cap);
        }
        $id = admin_register_server_in_billing(
            $db, intval($h['user_id_main']), intval($h['home_cfg_id']), intval($h['remote_server_id']),
            (string)$h['home_name'], $max, '', !empty($h['ftp_status']) && $h['ftp_status'] !== 'disabled', $homeId,
            (string)($h['control_password'] ?? ''), (string)($h['ftp_password'] ?? '')
        );
        return $id ? (int)$id : 0;
    }
}

if (!function_exists('gse_ensure_orders_for_all_homes')) {
    /** Give every server without an order its open-ended admin order. Returns how many were made. */
    function gse_ensure_orders_for_all_homes($db): int
    {
        if (!gse_orders_table_exists($db)) {
            return 0;
        }
        $made = 0;
        $rows = $db->resultQuery(
            "SELECT sh.home_id FROM DB_PREFIXserver_homes sh
             WHERE NOT EXISTS (SELECT 1 FROM DB_PREFIXbilling_orders o WHERE o.home_id = CAST(sh.home_id AS CHAR))"
        );
        if (!is_array($rows)) {
            return 0;
        }
        foreach ($rows as $r) {
            if (gse_ensure_order_for_home($db, (int)$r['home_id']) > 0) {
                $made++;
            }
        }
        return $made;
    }
}

if (!function_exists('gse_order_is_admin_open')) {
    /** True for an admin-made order that has not been converted to paid yet. */
    function gse_order_is_admin_open(?array $order): bool
    {
        return $order !== null && (string)($order['payment_txid'] ?? '') === 'admin-created';
    }
}

if (!function_exists('gse_convert_home_to_paid')) {
    /**
     * @param string $period 'month' or 'year' (what renewal billing understands)
     * @return array [bool ok, string message]
     */
    function gse_convert_home_to_paid($db, int $homeId, int $userId, int $maxPlayers, float $price, string $period, int $expiresTs): array
    {
        $rows = $db->resultQuery(
            "SELECT sh.home_id, ch.home_cfg_file FROM DB_PREFIXserver_homes sh
             JOIN DB_PREFIXconfig_homes ch ON ch.home_cfg_id = sh.home_cfg_id WHERE sh.home_id = " . intval($homeId) . " LIMIT 1"
        );
        if (empty($rows[0])) {
            return array(false, 'That server does not exist.');
        }
        if (!$db->getUserById($userId)) {
            return array(false, 'Choose an owner.');
        }
        $cap = gse_game_player_cap((string)$rows[0]['home_cfg_file']);
        if ($maxPlayers < 1 || ($cap > 0 && $maxPlayers > $cap)) {
            return array(false, 'Max players must be from 1 to ' . ($cap > 0 ? $cap : 'the game limit') . '.');
        }
        if ($price <= 0) {
            return array(false, 'A paid server needs a price above 0.');
        }
        if (!in_array($period, array('month', 'year'), true)) {
            return array(false, 'Billing period must be monthly or yearly.');
        }
        if ($expiresTs <= time()) {
            return array(false, 'The expiration date must be in the future.');
        }
        $orderId = gse_ensure_order_for_home($db, $homeId);
        if ($orderId <= 0) {
            return array(false, 'The order for this server could not be created.');
        }
        $end = date('Y-m-d H:i:s', $expiresTs);
        $priceSql = number_format($price, 2, '.', '');

        // Owner: same steps as the Change owner form on this page.
        $home = $db->getGameHomeWithoutMods($homeId);
        if ((int)$home['user_id_main'] !== $userId) {
            $old = $db->getUserGameHome((int)$home['user_id_main'], $homeId);
            $db->unassignHomeFrom('user', (int)$home['user_id_main'], $homeId);
            if ($db->changeUserIdMain($homeId, $userId) !== true) {
                return array(false, 'The owner could not be changed.');
            }
            $db->assignHomeTo('user', $userId, $homeId, is_array($old) && isset($old['access_rights']) ? $old['access_rights'] : 'ufpetc');
        }
        $db->query("UPDATE DB_PREFIXbilling_orders SET user_id = " . $userId . ", max_players = " . $maxPlayers
            . ", price = " . $priceSql . ", invoice_duration = '" . $period . "', end_date = '" . $end . "', status = 'Active',"
            . " payment_txid = 'admin-converted', paid_ts = '" . date('Y-m-d H:i:s') . "' WHERE order_id = " . $orderId);
        $db->query("UPDATE DB_PREFIXgame_mods SET max_players = " . $maxPlayers . " WHERE home_id = " . intval($homeId));
        $db->query("UPDATE DB_PREFIXserver_homes SET billing_enabled = 1, billing_status = 'Active', billing_suspended = 0,"
            . " billing_price = " . $priceSql . ", billing_players = " . $maxPlayers . ", billing_rate_type = '" . ($period === 'year' ? 'yearly' : 'monthly') . "',"
            . " next_invoice_date = '" . $end . "', server_expiration_date = '" . $end . "', billing_expires_at = '" . $end . "'"
            . " WHERE home_id = " . intval($homeId));
        $db->logger('Converted to paid server. HOME ID:' . $homeId . ' owner:' . $userId . ' players:' . $maxPlayers . ' price:' . $priceSql . '/' . $period . ' until ' . $end);
        return array(true, 'Converted to a paid server. Renewal invoices start from ' . $end . '.');
    }
}

if (!function_exists('gse_render_convert_to_paid')) {
    /** Admin block for the server edit page. $handled receives the message of a submitted form. */
    function gse_render_convert_to_paid($db, array $home_info, string $handledMessage = '', bool $handledOk = true): void
    {
        $homeId = (int)$home_info['home_id'];
        $order = gse_home_order_row($db, $homeId);
        $open = $order === null || gse_order_is_admin_open($order);
        $cfgFile = (string)($home_info['home_cfg_file'] ?? '');
        if ($cfgFile === '') {
            $c = $db->resultQuery("SELECT home_cfg_file FROM DB_PREFIXconfig_homes WHERE home_cfg_id = " . intval($home_info['home_cfg_id'] ?? 0) . " LIMIT 1");
            $cfgFile = !empty($c[0]['home_cfg_file']) ? (string)$c[0]['home_cfg_file'] : '';
        }
        $cap = gse_game_player_cap($cfgFile);
        echo "<h3>Billing</h3>";
        if ($handledMessage !== '') {
            echo $handledOk ? "<div class='success'>" . htmlentities($handledMessage) . "</div>" : "<div class='failure'>" . htmlentities($handledMessage) . "</div>";
        }
        echo "<table class='center' id='billing_settings'>";
        if (!$open) {
            $end = !empty($order['end_date']) ? htmlentities((string)$order['end_date']) : 'no end date';
            echo "<tr><td class='right'>Order:</td><td class='left'>#" . (int)$order['order_id'] . " &mdash; " . htmlentities((string)$order['status'])
                . ", " . (int)$order['max_players'] . " players, $" . number_format((float)$order['price'], 2) . " per " . htmlentities((string)$order['invoice_duration'])
                . ", ends " . $end . "</td></tr></table>";
            return;
        }
        $maxNow = $order ? (int)$order['max_players'] : ($cap > 0 ? $cap : 16);
        echo "<tr><td class='right'>Status:</td><td class='left'>Admin server, free, no end date.</td></tr>";
        echo "<tr><td colspan='2' class='info'>Convert it to a paid server to set its owner, player slots, price and expiration. Renewal invoices then start like any ordered server.</td></tr>";
        echo "<tr><td class='right'>Convert to paid:</td><td class='left'>";
        echo "<form action='?m=user_games&p=edit&home_id=" . $homeId . "' method='post'>";
        echo "<input type='hidden' name='home_id' value='" . $homeId . "' />";
        echo "Owner <select name='convert_user_id'>";
        $cur = (int)$home_info['user_id_main'];
        foreach ((array)$db->getUserList() as $u) {
            if (is_null($u['users_parent'])) {
                echo "<option value='" . (int)$u['user_id'] . "'" . ((int)$u['user_id'] === $cur ? " selected" : "") . ">" . htmlentities($u['users_login']) . "</option>";
            }
        }
        echo "</select><br>";
        echo "Max players <input type='number' name='convert_max_players' min='1'" . ($cap > 0 ? " max='" . $cap . "'" : "") . " value='" . min($maxNow, $cap > 0 ? $cap : $maxNow) . "' style='width:80px' />"
            . ($cap > 0 ? " (game limit " . $cap . ")" : "") . "<br>";
        echo "Price $ <input type='text' name='convert_price' value='' size='8' placeholder='0.00' /> per "
            . "<select name='convert_period'><option value='month'>month</option><option value='year'>year</option></select><br>";
        echo "Expires <input type='date' name='convert_expires' value='" . date('Y-m-d', strtotime('+31 days')) . "' /><br>";
        echo "<input type='submit' name='convert_to_paid' value='Convert to paid server' />";
        echo "</form></td></tr></table>";
    }
}

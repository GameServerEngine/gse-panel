<?php
// Server content (mods and extras) a customer ticks on the order page.
//
// The order page offers the content an admin set up for the game (catalog_load_game_content). Ticked ids are
// checked against that list again here, what the content requires is added, and the result is stored in
// billing_invoice_content with the invoice. When the server is provisioned the rows are linked to the new home,
// and the customer's Server Content page lists them until they are installed. cron/cron-content.php installs them
// once the game install has finished (order_content_install.php).

function order_content_install_sql(string $prefix): array
{
    return array(
        "CREATE TABLE IF NOT EXISTS `{$prefix}billing_invoice_content` (
            `invoice_id` INT(11) NOT NULL,
            `addon_id` INT(11) NOT NULL,
            `name` VARCHAR(80) NOT NULL,
            `home_id` INT(11) NOT NULL DEFAULT 0,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`invoice_id`, `addon_id`),
            KEY `idx_bic_home` (`home_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    );
}

function order_content_ensure_table(mysqli $db, string $prefix): void
{
    static $done = array();
    if (isset($done[$prefix])) {
        return;
    }
    foreach (order_content_install_sql($prefix) as $sql) {
        $db->query($sql);
    }
    $done[$prefix] = true;
}

/** 'windows' or 'linux' for an agent's server_os value; '' when it is not known (then nothing is filtered). */
function order_content_os(string $serverOs): string
{
    $serverOs = trim($serverOs);
    if ($serverOs === '') {
        return '';
    }
    return stripos($serverOs, 'win') !== false ? 'windows' : 'linux';
}

/** Whether content marked for $support ('any', 'linux', 'windows', 'win') works on $os. The installer follows the same rule. */
function order_content_supports_os(string $support, string $os): bool
{
    $support = strtolower(trim($support));
    if ($os === '' || $support === '' || $support === 'any') {
        return true;
    }
    return $support === $os || ($os === 'windows' && $support === 'win');
}

/** The offered content that works on $os, leaving out anything that needs content that does not. */
function order_content_usable(array $offered, string $os): array
{
    $usable = array_values(array_filter($offered, function ($row) use ($os) {
        return order_content_supports_os((string)($row['os_support'] ?? 'any'), $os);
    }));
    do {
        $before = count($usable);
        $names = array_map('strtolower', array_column($usable, 'name'));
        $usable = array_values(array_filter($usable, function ($row) use ($names) {
            foreach ((array)$row['requires'] as $required) {
                if (!in_array(strtolower((string)$required), $names, true)) {
                    return false;
                }
            }
            return true;
        }));
    } while (count($usable) < $before);
    return $usable;
}

/**
 * The content to store for an order: the ticked ids that are really offered for this game, plus everything
 * those need (followed through, so a requirement of a requirement is added too).
 *
 * @param array $offered rows from catalog_load_game_content (addon_id, name, requires)
 * @param mixed $ticked  $_POST['content'] as it came in
 * @param string $os     'windows' or 'linux' (order_content_os) of the chosen location; content that does not work there is dropped
 * @return array list of array('addon_id' => int, 'name' => string), in the order the content is offered
 */
function order_content_resolve(array $offered, $ticked, string $os = ''): array
{
    $offered = order_content_usable($offered, $os);
    $byId = array();
    $byName = array();
    foreach ($offered as $row) {
        $byId[(int)$row['addon_id']] = $row;
        $byName[strtolower((string)$row['name'])] = (int)$row['addon_id'];
    }
    $want = array();
    $queue = array();
    foreach ((array)$ticked as $id) {
        $id = (int)$id;
        if ($id > 0 && isset($byId[$id])) {
            $queue[] = $id;
        }
    }
    while ($queue) {
        $id = array_shift($queue);
        if (isset($want[$id])) {
            continue;
        }
        $want[$id] = true;
        foreach ((array)$byId[$id]['requires'] as $name) {
            $reqId = $byName[strtolower((string)$name)] ?? 0;
            if ($reqId > 0 && !isset($want[$reqId])) {
                $queue[] = $reqId;
            }
        }
    }
    $out = array();
    foreach ($offered as $row) {
        if (isset($want[(int)$row['addon_id']])) {
            $out[] = array('addon_id' => (int)$row['addon_id'], 'name' => (string)$row['name']);
        }
    }
    return $out;
}

function order_content_save_invoice(mysqli $db, string $prefix, int $invoiceId, array $chosen): void
{
    if ($invoiceId < 1 || !$chosen) {
        return;
    }
    order_content_ensure_table($db, $prefix);
    $stmt = $db->prepare("INSERT IGNORE INTO `{$prefix}billing_invoice_content` (invoice_id, addon_id, name) VALUES (?,?,?)");
    if (!$stmt) {
        return;
    }
    foreach ($chosen as $row) {
        $addonId = (int)$row['addon_id'];
        $name = (string)$row['name'];
        $stmt->bind_param('iis', $invoiceId, $addonId, $name);
        $stmt->execute();
    }
    $stmt->close();
}

/**
 * Called once the server exists: the invoice's content now belongs to that server.
 * $db is the panel database object here (provisioning), not mysqli.
 */
function order_content_link_home($db, string $prefix, int $invoiceId, int $homeId): void
{
    if ($invoiceId < 1 || $homeId < 1) {
        return;
    }
    $db->query("UPDATE `{$prefix}billing_invoice_content` SET home_id = " . $homeId
        . " WHERE invoice_id = " . $invoiceId . " AND home_id = 0");
}

/** From the ordered rows of a server, the ones whose content is not in the server's content manifest yet. */
function order_content_pending(array $ordered, array $installedAddonIds): array
{
    $installed = array_flip(array_map('intval', $installedAddonIds));
    $out = array();
    foreach ($ordered as $row) {
        if (!isset($installed[(int)$row['addon_id']])) {
            $out[] = array('addon_id' => (int)$row['addon_id'], 'name' => (string)$row['name']);
        }
    }
    return $out;
}

/**
 * Content ordered with a server that is not installed yet, for its Server Content page.
 * $db is the panel database object.
 */
function order_content_pending_for_home($db, string $prefix, int $homeId): array
{
    if ($homeId < 1) {
        return array();
    }
    $ordered = $db->resultQuery("SELECT addon_id, name FROM `{$prefix}billing_invoice_content` WHERE home_id = " . $homeId
        . " ORDER BY created_at, addon_id");
    if (!is_array($ordered) || !$ordered) {
        return array();
    }
    // Installed, or recorded as not applying to this server (result_code 3, see order_content_install.php).
    $manifest = $db->resultQuery("SELECT addon_id FROM `{$prefix}server_content_manifest` WHERE home_id = " . $homeId
        . " AND install_state = 'installed'"
        . " UNION SELECT addon_id FROM `{$prefix}server_content_install_history` WHERE home_id = " . $homeId . " AND result_code = 3");
    $ids = array();
    foreach (is_array($manifest) ? $manifest : array() as $row) {
        $ids[] = (int)$row['addon_id'];
    }
    return order_content_pending($ordered, $ids);
}

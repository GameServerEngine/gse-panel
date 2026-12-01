<?php
/**
 * Pricing groups in the database (tables price_group and price_group_game) for administrators.
 * The rules are in price_groups.php. The six starting groups are written the first time the groups are read.
 */
require_once __DIR__ . '/price_groups.php';
require_once __DIR__ . '/cost_model.php';

/** Writes the six starting groups when the table is empty. Safe to call again. */
function price_group_store_seed(mysqli $db, string $prefix): void
{
    $count = catalog_admin_rows($db, "SELECT COUNT(*) AS n FROM `{$prefix}price_group`");
    if ((int)($count[0]['n'] ?? 0) > 0) {
        return;
    }
    foreach (price_group_builtin_rows() as $order => $row) {
        catalog_admin_run(
            $db,
            "INSERT INTO `{$prefix}price_group` (name, sort_order, ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            'siddddd' . 'i',
            array($row['name'], ($order + 1) * 10, $row['ram_base_mb'], $row['ram_slot_mb'], $row['cpu_base'], $row['cpu_slot'], $row['disk_gb'], time())
        );
    }
}

/** All groups, smallest first. Seeds the starting groups on first use. */
function price_group_store_groups(mysqli $db, string $prefix): array
{
    price_group_store_seed($db, $prefix);
    return price_group_sorted(catalog_admin_rows($db, "SELECT * FROM `{$prefix}price_group`"));
}

/** Manual assignments as game key => group id. */
function price_group_store_assignments(mysqli $db, string $prefix): array
{
    $out = array();
    foreach (catalog_admin_rows($db, "SELECT game_key, group_id FROM `{$prefix}price_group_game`") as $row) {
        $out[(string)$row['game_key']] = (int)$row['group_id'];
    }
    return $out;
}

/** Saves one group (name, reference demand, margin override, price overrides). Returns an error text or ''. */
function price_group_store_save(mysqli $db, string $prefix, int $groupId, array $v): string
{
    try {
        $fields = array_merge(array('name', 'ram_base_mb', 'ram_slot_mb', 'cpu_base', 'cpu_slot', 'disk_gb', 'margin_pct'), array_keys(price_group_price_fields()));
        $values = array();
        foreach ($fields as $field) {
            $values[] = $v[$field];
        }
        $values[] = time();
        if ($groupId > 0) {
            $values[] = $groupId;
            catalog_admin_run($db, "UPDATE `{$prefix}price_group` SET " . implode(' = ?, ', $fields) . ' = ?, updated_at = ? WHERE group_id = ?', 'sddddd' . 'ddidddddd' . 'ii', $values);
        } else {
            $order = catalog_admin_rows($db, "SELECT COALESCE(MAX(sort_order), 0) + 10 AS next FROM `{$prefix}price_group`");
            array_unshift($values, (int)$order[0]['next']);
            catalog_admin_run($db, "INSERT INTO `{$prefix}price_group` (sort_order, " . implode(', ', $fields) . ', updated_at) VALUES (?' . str_repeat(', ?', count($fields) + 1) . ')', 'i' . 'sddddd' . 'ddidddddd' . 'i', $values);
        }
    } catch (Throwable $e) {
        return 'The pricing group was not saved: ' . $e->getMessage();
    }
    return '';
}

/** Restore inherited defaults: removes the group's own margin and prices so the formula applies again. */
function price_group_store_restore(mysqli $db, string $prefix, int $groupId): string
{
    try {
        $sets = array('margin_pct = NULL');
        foreach (array_keys(price_group_price_fields()) as $field) {
            $sets[] = $field . ' = NULL';
        }
        catalog_admin_run($db, "UPDATE `{$prefix}price_group` SET " . implode(', ', $sets) . ', updated_at = ? WHERE group_id = ?', 'ii', array(time(), $groupId));
    } catch (Throwable $e) {
        return 'The defaults were not restored: ' . $e->getMessage();
    }
    return '';
}

/** Deletes a group. Its manually assigned games go back to automatic classification. */
function price_group_store_delete(mysqli $db, string $prefix, int $groupId): string
{
    try {
        $db->begin_transaction();
        catalog_admin_run($db, "DELETE FROM `{$prefix}price_group_game` WHERE group_id = ?", 'i', array($groupId));
        catalog_admin_run($db, "DELETE FROM `{$prefix}price_group` WHERE group_id = ?", 'i', array($groupId));
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return 'The pricing group was not deleted: ' . $e->getMessage();
    }
    return '';
}

/** Puts a game in a group by hand ($groupId > 0) or back to automatic ($groupId = 0). */
function price_group_store_assign(mysqli $db, string $prefix, string $gameKey, int $groupId): string
{
    try {
        if ($groupId <= 0) {
            catalog_admin_run($db, "DELETE FROM `{$prefix}price_group_game` WHERE game_key = ?", 's', array($gameKey));
            return '';
        }
        $found = catalog_admin_rows($db, "SELECT group_id FROM `{$prefix}price_group` WHERE group_id = " . $groupId);
        if (!$found) {
            return 'That pricing group does not exist.';
        }
        catalog_admin_run(
            $db,
            "INSERT INTO `{$prefix}price_group_game` (game_key, group_id, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE group_id = VALUES(group_id), updated_at = VALUES(updated_at)",
            'sii',
            array($gameKey, $groupId, time())
        );
    } catch (Throwable $e) {
        return 'The assignment was not saved: ' . $e->getMessage();
    }
    return '';
}

/** The cost-setting layer of a group (its margin override), to put before the global layer in cost_store_layers(). */
function price_group_layer(?array $group): array
{
    if ($group === null) {
        return array();
    }
    return array(array('source' => 'Pricing group ' . $group['name'], 'values' => array('margin_pct' => $group['margin_pct'] === null ? null : (float)$group['margin_pct'])));
}

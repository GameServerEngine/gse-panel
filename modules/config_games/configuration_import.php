<?php
/** Orchestrates the existing addGameCfg importer; each file and its manifest commit together. */
require_once __DIR__ . '/configuration_sync.php';

function configuration_import_one($panelDb, string $prefix, string $path): string
{
    $connection = $panelDb->getMysqli();
    $name = basename($path);
    $started = false;
    try {
        $file = configuration_file_state($path);
        if ($file['error'] !== '') {
            throw new RuntimeException($file['error']);
        }
        // Refuse writes before migration 0024 has established transactional storage and tracking.
        $saved = configuration_query($connection, "SELECT * FROM `{$prefix}configuration_import` WHERE xml_file = ?", array($name))[0] ?? null;
        if ($saved && (int)$saved['imported_at'] > 0 && $saved['game_key'] !== $file['game_key']) {
            throw new RuntimeException('Game key changed. Use a separate XML for a different identity and review the original configuration dependencies.');
        }
        $identities = configuration_query($connection, "SELECT home_cfg_file FROM `{$prefix}config_homes` WHERE game_key = ?", array($file['game_key']));
        foreach ($identities as $identity) {
            if ($identity['home_cfg_file'] !== $name && is_file(dirname($path) . '/' . $identity['home_cfg_file'])) {
                throw new RuntimeException('This game key is already used by ' . $identity['home_cfg_file']);
            }
        }
        $config = read_server_config_for_import($path);
        if ($config === false) {
            throw new RuntimeException('Configuration could not be processed by the importer');
        }
        if (!$connection->begin_transaction()) {
            throw new RuntimeException('Could not start configuration import transaction');
        }
        $started = true;
        if ($saved && (int)$saved['imported_at'] > 0) {
            $previous = json_decode($saved['database_json'], true);
            if (!is_array($previous)) throw new RuntimeException('Import identity metadata is unreadable; restore its backup before importing.');
            configuration_restore_identities($connection, $prefix, $previous);
        }
        if (!$panelDb->addGameCfg($config)) {
            throw new RuntimeException('Configuration or mod update failed; previous import retained');
        }
        $allStates = configuration_database_states($connection, $prefix);
        $state = $allStates[$name] ?? array();
        $primary = null;
        foreach ($state as $row) {
            if ($row['game_key'] === $file['game_key']) {
                $primary = $row;
            }
        }
        if (!$primary || $primary['game_name'] !== $file['game_name']) {
            throw new RuntimeException('Imported game identity does not match XML');
        }
        $mods = array_column($primary['mods'], 'mod_name', 'mod_key');
        foreach ($file['mods'] as $key => $modName) {
            if (!isset($mods[$key]) || $mods[$key] !== $modName) {
                throw new RuntimeException('Imported mod is missing or incomplete: ' . $key);
            }
        }
        $content = file_get_contents($path);
        if ($content === false || hash('sha256', $content) !== $file['content_hash']) {
            throw new RuntimeException('XML changed during import; run Update Configurations again');
        }
        // A successful administrator import can reconcile a rename by stable game key and preserved IDs.
        // Any older platform records remain backed by their archived XML; nothing commercial is deleted.
        $savedState = $saved ? (json_decode($saved['database_json'], true) ?: array()) : array();
        $retiredAt = array_intersect(array_column($savedState, 'home_cfg_id'), array_column($state, 'home_cfg_id')) ? (int)($saved['retired_at'] ?? 0) : 0;
        $oldFiles = configuration_query($connection, "SELECT xml_file, database_json, retired_at FROM `{$prefix}configuration_import` WHERE game_key = ? AND xml_file <> ? AND imported_at > 0", array($file['game_key'], $name));
        foreach ($oldFiles as $old) {
            if (is_file(dirname($path) . '/' . $old['xml_file'])) continue;
            $oldState = json_decode($old['database_json'], true) ?: array();
            if (array_intersect(array_column($oldState, 'home_cfg_id'), array_column($state, 'home_cfg_id'))) {
                if ((int)$old['retired_at'] > 0) $retiredAt = (int)$old['retired_at'];
                configuration_query($connection, "UPDATE `{$prefix}configuration_import` SET retired_at = ?, database_json = ?, last_error = '' WHERE xml_file = ?", array(time(), json_encode($allStates[$old['xml_file']] ?? array()), $old['xml_file']));
            }
        }
        configuration_record_import($connection, $prefix, $file, $state, $content, $retiredAt);
        if (!$connection->commit()) {
            throw new RuntimeException('Configuration import could not be committed');
        }
        return '';
    } catch (Throwable $e) {
        if ($started) {
            $connection->rollback();
        }
        $error = substr($e->getMessage(), 0, 2000);
        configuration_record_failure($connection, $prefix, $name, $error);
        return $error;
    }
}

/** Repair missing rows with their original IDs. A conflicting reused ID requires administrator review. */
function configuration_restore_identities($connection, string $prefix, array $previous): void
{
    foreach ($previous as $game) {
        $rows = configuration_query($connection, "SELECT home_cfg_id, game_key FROM `{$prefix}config_homes` WHERE home_cfg_id = ? OR game_key = ?", array($game['home_cfg_id'], $game['game_key']));
        if (!$rows) {
            configuration_query($connection, "INSERT INTO `{$prefix}config_homes` (home_cfg_id, game_key, game_name, home_cfg_file) VALUES (?, ?, ?, ?)", array($game['home_cfg_id'], $game['game_key'], $game['game_name'], $game['home_cfg_file']));
        } elseif (count($rows) !== 1 || (string)$rows[0]['home_cfg_id'] !== (string)$game['home_cfg_id'] || $rows[0]['game_key'] !== $game['game_key']) {
            throw new RuntimeException('A previously imported configuration ID conflicts with another record. Restore the original IDs before importing.');
        }
        foreach ($game['mods'] as $mod) {
            $rows = configuration_query($connection, "SELECT mod_cfg_id, home_cfg_id, mod_key FROM `{$prefix}config_mods` WHERE mod_cfg_id = ? OR (home_cfg_id = ? AND mod_key = ?)", array($mod['mod_cfg_id'], $mod['home_cfg_id'], $mod['mod_key']));
            if (!$rows) {
                configuration_query($connection, "INSERT INTO `{$prefix}config_mods` (mod_cfg_id, home_cfg_id, mod_key, mod_name) VALUES (?, ?, ?, ?)", array($mod['mod_cfg_id'], $mod['home_cfg_id'], $mod['mod_key'], $mod['mod_name']));
            } elseif (count($rows) !== 1 || (string)$rows[0]['mod_cfg_id'] !== (string)$mod['mod_cfg_id'] || (string)$rows[0]['home_cfg_id'] !== (string)$mod['home_cfg_id'] || $rows[0]['mod_key'] !== $mod['mod_key']) {
                throw new RuntimeException('A previously imported mod ID conflicts with another record. Restore the original IDs before importing.');
            }
        }
    }
}

/** Bulk import preserves IDs and never creates, prices or enables commercial offers. */
function configuration_import_all($panelDb, string $prefix, string $directory): array
{
    configuration_prefix($prefix);
    $connection = $panelDb->getMysqli();
    if (!configuration_lock($connection, $prefix)) {
        throw new RuntimeException('Another configuration update is running. Try again shortly.');
    }
    $result = array('imported' => array(), 'updated' => array(), 'failed' => array());
    try {
        $files = configuration_scan($directory);
        $previous = configuration_database_states($connection, $prefix);
        foreach ($files as $name => $file) {
            if ($file['error'] !== '') {
                configuration_record_failure($connection, $prefix, $name, $file['error']);
                $result['failed'][$name] = $file['error'];
                continue;
            }
            $error = configuration_import_one($panelDb, $prefix, $directory . '/' . $name);
            if ($error !== '') {
                $result['failed'][$name] = $error;
            } else {
                $result[isset($previous[$name]) ? 'updated' : 'imported'][] = $name;
            }
        }
    } finally {
        configuration_lock($connection, $prefix, true);
    }
    $result['report'] = configuration_recheck($connection, $prefix, true, $directory);
    return $result;
}

/** Used by every XML editor save, under the same lock as bulk imports. */
function configuration_import_saved_file($panelDb, string $path): string
{
    if (substr($path, -4) !== '.xml') {
        return ''; // NAME.xml.inactive (or .bak) is only saved to disk; it is imported when it is made live.
    }
    $prefix = $panelDb->getTablePrefix();
    $connection = $panelDb->getMysqli();
    if (!configuration_lock($connection, $prefix)) {
        return 'Another configuration update is running. XML saved; run Update Configurations shortly.';
    }
    try {
        $error = configuration_import_one($panelDb, $prefix, $path);
    } catch (Throwable $e) {
        $error = 'XML saved, but database import could not finish. Complete panel migrations and run Update Configurations.';
    } finally {
        configuration_lock($connection, $prefix, true);
    }
    configuration_recheck($connection, $prefix, true);
    return $error;
}

/** All direct configuration references, plus server mod assignments, including future tables. */
function configuration_dependencies($connection, string $prefix, string $name): array
{
    $ids = configuration_query($connection, "SELECT home_cfg_id FROM `{$prefix}config_homes` WHERE home_cfg_file = ?", array($name));
    $saved = configuration_query($connection, "SELECT database_json FROM `{$prefix}configuration_import` WHERE xml_file = ?", array($name));
    $previous = json_decode($saved[0]['database_json'] ?? '[]', true) ?: array();
    $values = array_values(array_unique(array_merge(array_column($ids, 'home_cfg_id'), array_column($previous, 'home_cfg_id'))));
    if (!$values) {
        return array();
    }
    $placeholders = implode(',', array_fill(0, count($values), '?'));
    $mods = configuration_query($connection, "SELECT mod_cfg_id FROM `{$prefix}config_mods` WHERE home_cfg_id IN ({$placeholders})", $values);
    $modIds = array_column($mods, 'mod_cfg_id');
    foreach ($previous as $row) {
        $modIds = array_merge($modIds, array_column($row['mods'], 'mod_cfg_id'));
    }
    $modIds = array_values(array_unique($modIds));
    $references = configuration_query($connection, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('home_cfg_id', 'mod_cfg_id')");
    $counts = array();
    foreach ($references as $ref) {
        $table = $ref['TABLE_NAME'];
        if (!preg_match('/\A[A-Za-z0-9_]+\z/', $table) || strpos($table, $prefix) !== 0 ||
            in_array($table, array($prefix . 'config_homes', $prefix . 'config_mods'), true)) {
            continue;
        }
        $column = $ref['COLUMN_NAME'];
        if ($column === 'mod_cfg_id' && !$modIds) continue;
        $where = $column === 'home_cfg_id' ? "home_cfg_id IN ({$placeholders})"
            : 'mod_cfg_id IN (' . implode(',', array_fill(0, count($modIds), '?')) . ')';
        $count = configuration_query($connection, "SELECT COUNT(*) AS total FROM `{$table}` WHERE {$where}", $column === 'home_cfg_id' ? $values : $modIds)[0]['total'];
        if ($count) {
            $counts[$table] = ($counts[$table] ?? 0) + (int)$count;
        }
    }
    return $counts;
}

/** Explicit review only. Never deletes servers, pricing, services, invoices or subscriptions. */
function configuration_reconcile_removed($panelDb, string $name, bool $remove): string
{
    if ($name !== basename($name) || !preg_match('/\A[A-Za-z0-9_.-]+\.xml\z/', $name)) {
        return 'Invalid configuration filename';
    }
    $prefix = configuration_prefix($panelDb->getTablePrefix());
    $connection = $panelDb->getMysqli();
    if (!configuration_lock($connection, $prefix)) {
        return 'Another configuration update is running';
    }
    try {
        if (file_exists(__DIR__ . '/server_configs/' . $name)) {
            return 'Retirement applies to removed XML files. Keep the file to continue importing it.';
        }
        $dependencies = configuration_dependencies($connection, $prefix, $name);
        $saved = configuration_manifest($connection, $prefix)[$name] ?? null;
        if ($remove && $dependencies) {
            return 'Configuration is still referenced: ' . implode(', ', array_keys($dependencies)) . '. Retain it for existing installations.';
        }
        if (!$remove && $dependencies && empty($saved['imported_xml'])) {
            return 'No successfully imported XML backup exists. Restore this XML and import it before retirement, so existing installations can still read it.';
        }
        $current = configuration_database_states($connection, $prefix)[$name] ?? array();
        if (!$remove && $saved && (int)$saved['imported_at'] > 0 && json_decode($saved['database_json'], true) !== $current) {
            return 'Imported database records have changed or disappeared. Restore or repair them before retaining this configuration.';
        }
        $connection->begin_transaction();
        if ($remove) {
            configuration_query($connection, "DELETE FROM `{$prefix}config_mods` WHERE home_cfg_id IN (SELECT home_cfg_id FROM `{$prefix}config_homes` WHERE home_cfg_file = ?)", array($name));
            configuration_query($connection, "DELETE FROM `{$prefix}config_homes` WHERE home_cfg_file = ?", array($name));
        }
        if (!$saved) {
            $state = configuration_database_states($connection, $prefix)[$name] ?? array();
            configuration_save_manifest($connection, $prefix, $name, array('', '', '[]', json_encode($state), '', 0, time(), '', time()));
        } else {
            $state = configuration_database_states($connection, $prefix)[$name] ?? array();
            configuration_query($connection, "UPDATE `{$prefix}configuration_import` SET retired_at = ?, database_json = ?, last_error = '' WHERE xml_file = ?", array(time(), json_encode($state), $name));
        }
        $connection->commit();
    } catch (Throwable $e) {
        $connection->rollback();
        return 'Could not reconcile configuration: ' . $e->getMessage();
    } finally {
        configuration_lock($connection, $prefix, true);
    }
    configuration_recheck($connection, $prefix, true);
    return '';
}

/** Administrator delete from the Game Configuration menu: removes the XML file and every database record for it, unless a customer server still uses it. */
function configuration_delete($panelDb, string $name): string
{
    if ($name !== basename($name) || !preg_match('/\A[A-Za-z0-9_.-]+\.xml\z/', $name)) {
        return 'Invalid configuration filename';
    }
    $prefix = configuration_prefix($panelDb->getTablePrefix());
    $connection = $panelDb->getMysqli();
    if (!configuration_lock($connection, $prefix)) {
        return 'Another configuration update is running';
    }
    try {
        $homes = array_column(configuration_query($connection, "SELECT home_cfg_id FROM `{$prefix}config_homes` WHERE home_cfg_file = ?", array($name)), 'home_cfg_id');
        if ($homes) {
            $ph = implode(',', array_fill(0, count($homes), '?'));
            $used = (int)configuration_query($connection, "SELECT COUNT(*) AS total FROM `{$prefix}server_homes` WHERE home_cfg_id IN ({$ph})", $homes)[0]['total'];
            if ($used) {
                return "Cannot delete: {$used} game server(s) still use this configuration. Remove those servers first.";
            }
            $mods = array_column(configuration_query($connection, "SELECT mod_cfg_id FROM `{$prefix}config_mods` WHERE home_cfg_id IN ({$ph})", $homes), 'mod_cfg_id');
            $refs = configuration_query($connection, "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ('home_cfg_id', 'mod_cfg_id')");
        }
        $connection->begin_transaction();
        if ($homes) {
            foreach ($refs as $ref) {
                $table = $ref['TABLE_NAME'];
                if (!preg_match('/\A[A-Za-z0-9_]+\z/', $table) || strpos($table, $prefix) !== 0 ||
                    in_array($table, array($prefix . 'config_homes', $prefix . 'config_mods'), true)) continue;
                if ($ref['COLUMN_NAME'] === 'home_cfg_id') {
                    configuration_query($connection, "DELETE FROM `{$table}` WHERE home_cfg_id IN ({$ph})", $homes);
                } elseif ($mods) {
                    configuration_query($connection, "DELETE FROM `{$table}` WHERE mod_cfg_id IN (" . implode(',', array_fill(0, count($mods), '?')) . ')', $mods);
                }
            }
            configuration_query($connection, "DELETE FROM `{$prefix}config_mods` WHERE home_cfg_id IN ({$ph})", $homes);
            configuration_query($connection, "DELETE FROM `{$prefix}config_homes` WHERE home_cfg_id IN ({$ph})", $homes);
        }
        configuration_query($connection, "DELETE FROM `{$prefix}configuration_import` WHERE xml_file = ?", array($name));
        $connection->commit();
        $path = __DIR__ . '/server_configs/' . $name;
        if (is_file($path) && !@unlink($path)) {
            return 'Database records removed, but the XML file could not be deleted. Remove it by hand.';
        }
    } catch (Throwable $e) {
        $connection->rollback();
        return 'Could not delete configuration: ' . $e->getMessage();
    } finally {
        configuration_lock($connection, $prefix, true);
    }
    configuration_recheck($connection, $prefix, true);
    return '';
}

/** Separate from import: an administrator explicitly allows existing offers to apply again. */
function configuration_activate_retired($panelDb, string $name, ?string $directory = null): string
{
    if ($name !== basename($name) || !preg_match('/\A[A-Za-z0-9_.-]+\.xml\z/', $name)) return 'Invalid configuration filename';
    $prefix = configuration_prefix($panelDb->getTablePrefix());
    $connection = $panelDb->getMysqli();
    if (!configuration_lock($connection, $prefix)) return 'Another configuration update is running';
    try {
        $file = configuration_file_state(($directory ?? __DIR__ . '/server_configs') . '/' . $name);
        $saved = configuration_manifest($connection, $prefix)[$name] ?? null;
        $current = configuration_database_states($connection, $prefix)[$name] ?? array();
        if (!$saved || !$saved['retired_at'] || !(int)$saved['imported_at'] || !in_array($file['game_key'], array_column($current, 'game_key'), true) || $file['error'] !== '' || $saved['content_hash'] !== $file['content_hash'] ||
            json_decode($saved['database_json'], true) !== $current || $saved['last_error'] !== '') {
            return 'Restore the XML and successfully import it before making this configuration active again.';
        }
        configuration_query($connection, "UPDATE `{$prefix}configuration_import` SET retired_at = 0 WHERE xml_file = ?", array($name));
    } catch (Throwable $e) {
        return 'Configuration could not be reactivated. Review the panel error log.';
    } finally {
        configuration_lock($connection, $prefix, true);
    }
    configuration_recheck($connection, $prefix, true, $directory);
    return '';
}


/**
 * Make a live configuration inactive: its offers are switched off and NAME.xml is renamed to
 * NAME.xml.inactive. Database rows and IDs are kept (hidden and not sellable while the .xml is
 * missing) so making it live again restores the same configuration unchanged.
 */
function configuration_deactivate($panelDb, string $name, ?string $directory = null): string
{
    if ($name !== basename($name) || !preg_match('/\A[A-Za-z0-9_.-]+\.xml\z/', $name)) return 'Invalid configuration filename';
    $directory = $directory ?? __DIR__ . '/server_configs';
    $live = $directory . '/' . $name;
    $inactive = $live . '.inactive';
    if (!is_file($live)) return 'Configuration file not found';
    if (file_exists($inactive)) return 'An inactive copy of this configuration already exists. Rename or remove it first.';
    $prefix = configuration_prefix($panelDb->getTablePrefix());
    $connection = $panelDb->getMysqli();
    if (!configuration_lock($connection, $prefix)) return 'Another configuration update is running';
    try {
        $homes = array_column(configuration_query($connection, "SELECT home_cfg_id FROM `{$prefix}config_homes` WHERE home_cfg_file = ?", array($name)), 'home_cfg_id');
        if ($homes) {
            $ph = implode(',', array_fill(0, count($homes), '?'));
            $used = (int)configuration_query($connection, "SELECT COUNT(*) AS total FROM `{$prefix}server_homes` WHERE home_cfg_id IN ({$ph})", $homes)[0]['total'];
            if ($used) {
                return "Cannot make inactive: {$used} game server(s) still use this configuration. Remove or move those servers first.";
            }
            configuration_query($connection, "UPDATE `{$prefix}catalog_offer` SET enabled = 0 WHERE home_cfg_id IN ({$ph})", $homes);
        }
        if (!@rename($live, $inactive)) {
            return 'Offers were switched off, but the XML file could not be renamed. Check the permissions of the server_configs folder.';
        }
    } catch (Throwable $e) {
        return 'Could not make the configuration inactive: ' . $e->getMessage();
    } finally {
        configuration_lock($connection, $prefix, true);
    }
    configuration_recheck($connection, $prefix, true, $directory);
    return '';
}

/**
 * Make an inactive configuration live: NAME.xml.inactive is validated, renamed to NAME.xml and imported.
 * If the import fails the file goes back to NAME.xml.inactive. Offers are never switched back on here.
 */
function configuration_activate_inactive($panelDb, string $name, ?string $directory = null): string
{
    if ($name !== basename($name) || !preg_match('/\A[A-Za-z0-9_.-]+\.xml\z/', $name)) return 'Invalid configuration filename';
    $directory = $directory ?? __DIR__ . '/server_configs';
    $live = $directory . '/' . $name;
    $inactive = $live . '.inactive';
    if (!is_file($inactive)) return 'Inactive configuration file not found';
    if (file_exists($live)) return 'A live configuration with this name already exists.';
    $state = configuration_file_state($inactive);
    if ($state['error'] !== '') return 'Fix the XML before making it live: ' . $state['error'];
    if (!@rename($inactive, $live)) return 'The XML file could not be renamed. Check the permissions of the server_configs folder.';
    $error = configuration_import_saved_file($panelDb, $live);
    if ($error !== '') {
        @rename($live, $inactive);
        configuration_recheck($panelDb->getMysqli(), $panelDb->getTablePrefix(), true, $directory);
        return 'Not made live, the import failed and the file stays inactive: ' . $error;
    }
    configuration_recheck($panelDb->getMysqli(), $panelDb->getTablePrefix(), true, $directory);
    return '';
}

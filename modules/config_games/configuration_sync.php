<?php
/** XML/database synchronization. No scan is run by including this file. */
require_once __DIR__ . '/server_config_parser.php';

function configuration_prefix(string $prefix): string
{
    if (!preg_match('/\A[A-Za-z0-9_]*\z/', $prefix) || $prefix === 'DB_PREFIX') {
        throw new InvalidArgumentException('Invalid database table prefix');
    }
    return $prefix;
}

/** Small prepared-query helper; accepts the panel's mysqli connection. */
function configuration_query($connection, string $sql, array $values = array()): array
{
    $stmt = $connection->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Configuration database query could not be prepared');
    }
    if ($values) {
        $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    }
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException('Configuration database query failed');
    }
    $result = $stmt->get_result();
    $rows = array();
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

/** Validate content and describe the identities the existing importer should create. */
function configuration_file_state(string $file): array
{
    $row = array('xml_file' => basename($file), 'game_key' => '', 'game_name' => basename($file),
        'content_hash' => '', 'variants' => array(), 'mods' => array(), 'error' => '');
    $content = @file_get_contents($file);
    if ($content === false || is_link($file)) {
        $row['error'] = 'Configuration is unreadable or is a symbolic link';
        return $row;
    }
    $row['content_hash'] = hash('sha256', $content);
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    try {
        $dom = new DOMDocument();
        if (!$dom->loadXML($content, LIBXML_NONET) || $dom->doctype !== null ||
            !$dom->schemaValidate(__DIR__ . '/schema_server_config.xml')) {
            $messages = array_map(function ($e) { return trim($e->message); }, libxml_get_errors());
            throw new RuntimeException('Invalid XML: ' . implode('; ', $messages));
        }
        $xml = simplexml_import_dom($dom);
        $row['game_key'] = trim((string)$xml->game_key);
        $row['game_name'] = (string)$xml->game_name;
        if ($row['game_key'] === '' || trim($row['game_name']) === '' || strlen($row['game_key']) > 64 || strlen($row['xml_file']) > 64) {
            throw new RuntimeException('Missing or oversized configuration identity');
        }
        $row['variants'] = config_os_names($dom);
        sort($row['variants']);
        foreach ($row['variants'] as $os) {
            $copy = clone $dom;
            apply_os_block($copy, $os);
            $variant = simplexml_import_dom($copy);
            if (trim((string)$variant->server_exec_name) === '') {
                throw new RuntimeException('Missing executable for ' . $os);
            }
        }
        foreach (config_import_mods($dom) as $key => $mod) {
            $row['mods'][$key] = (string)$mod->name;
        }
        ksort($row['mods']);
    } catch (Throwable $e) {
        $row['error'] = substr($e->getMessage(), 0, 2000);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
    return $row;
}

function configuration_scan(string $directory): array
{
    if (!is_dir($directory) || !is_readable($directory)) {
        throw new RuntimeException('Game configuration directory is not readable');
    }
    $files = glob(rtrim($directory, '/') . '/*.xml');
    if ($files === false) {
        throw new RuntimeException('Game configuration directory could not be listed');
    }
    sort($files);
    $rows = array();
    $keys = array();
    foreach ($files as $file) {
        $row = configuration_file_state($file);
        $rows[$row['xml_file']] = $row;
        if ($row['game_key'] !== '') {
            $keys[$row['game_key']][] = $row['xml_file'];
        }
    }
    foreach ($keys as $names) {
        if (count($names) > 1) {
            foreach ($names as $name) {
                $rows[$name]['error'] = 'Duplicate game key in ' . implode(', ', $names);
            }
        }
    }
    return $rows;
}

/** Compare imported fields and IDs, leaving commercial data and custom pre/post commands alone. */
function configuration_database_states($connection, string $prefix): array
{
    configuration_prefix($prefix);
    $rows = configuration_query($connection, "SELECT home_cfg_id, game_key, game_name, home_cfg_file FROM `{$prefix}config_homes` ORDER BY home_cfg_id");
    $mods = configuration_query($connection, "SELECT mod_cfg_id, home_cfg_id, mod_key, mod_name FROM `{$prefix}config_mods` ORDER BY mod_cfg_id");
    $byId = array();
    foreach ($mods as $mod) {
        $byId[(string)$mod['home_cfg_id']][] = array_map('strval', $mod);
    }
    $states = array();
    foreach ($rows as $row) {
        $row = array_map('strval', $row);
        $row['mods'] = $byId[$row['home_cfg_id']] ?? array();
        $states[$row['home_cfg_file']][] = $row;
    }
    return $states;
}

/** Pure comparison: equal counts and changed timestamps can never establish equivalence. */
function configuration_compare(array $files, array $manifest, array $database, array $shelvedNames = array()): array
{
    $counts = array('new' => 0, 'modified' => 0, 'removed' => 0, 'invalid' => 0, 'missing_database' => 0, 'unverified' => 0, 'failed' => 0);
    $issues = array();
    $retired = array();
    $shelved = array();
    foreach ($files as $name => $file) {
        $saved = $manifest[$name] ?? null;
        $current = $database[$name] ?? array();
        $keys = array_column($current, 'game_key');
        $status = '';
        $error = $file['error'];
        if ($error !== '') {
            $status = 'invalid';
        } elseif ($saved && (int)$saved['retired_at'] > 0 && $saved['content_hash'] === $file['content_hash'] &&
            json_decode($saved['database_json'], true) === $current && $saved['last_error'] === '' && configuration_expected_present($file, $current)) {
            $retired[] = $name; // Restoring the source alone never republishes existing offers.
        } elseif ($saved && $saved['last_error'] !== '') {
            $status = 'failed';
            $error = $saved['last_error'];
        } elseif (!in_array($file['game_key'], $keys, true)) {
            $status = $saved && $saved['imported_at'] > 0 ? 'missing_database' : 'new';
        } elseif (!$saved || !(int)$saved['imported_at']) {
            $status = 'unverified';
        } elseif ($saved['content_hash'] !== $file['content_hash']) {
            $status = 'modified';
        } elseif (!configuration_expected_present($file, $current)) {
            $status = 'missing_database';
        } elseif (json_decode($saved['database_json'], true) !== $current) {
            $status = 'missing_database';
        }
        if ($status === 'modified') {
            $oldVariants = json_decode($saved['variants_json'], true) ?: array();
            $added = array_diff($file['variants'], $oldVariants);
            $removed = array_diff($oldVariants, $file['variants']);
            $error = 'XML content changed since the last successful import.';
            if ($added) $error .= ' Operating systems added: ' . implode(', ', $added) . '.';
            if ($removed) $error .= ' Operating systems removed: ' . implode(', ', $removed) . '.';
        } elseif ($status === 'unverified') {
            $error = 'A successful administrator update is required to establish a trustworthy import baseline.';
        } elseif ($status === 'missing_database') {
            $error = 'Expected configuration/mod records, imported fields or IDs are missing or changed.';
        }
        if ($status !== '') {
            $counts[$status]++;
            $issues[] = array('xml_file' => $name, 'game_name' => $file['game_name'], 'status' => $status, 'error' => $error);
        }
    }
    foreach (array_unique(array_merge(array_keys($manifest), array_keys($database))) as $name) {
        if (isset($files[$name])) {
            continue;
        }
        if (isset($manifest[$name]) && !(int)$manifest[$name]['imported_at'] && empty($database[$name]) && !(int)$manifest[$name]['retired_at']) {
            continue; // A failed file that never created any database state was removed again.
        }
        if (isset($manifest[$name]) && (int)$manifest[$name]['retired_at'] > 0) {
            $retired[] = $name;
            if (json_decode($manifest[$name]['database_json'], true) !== ($database[$name] ?? array())) {
                $counts['missing_database']++;
                $issues[] = array('xml_file' => $name, 'game_name' => $name, 'status' => 'missing_database',
                    'error' => 'Retained configuration records changed or disappeared. Review existing installations before cleanup.');
            }
            continue;
        }
        if (in_array($name, $shelvedNames, true)) {
            $shelved[] = $name; // NAME.xml renamed to NAME.xml.inactive on purpose: not scanned, not sold, rows kept.
            continue;
        }
        $counts['removed']++;
        $issues[] = array('xml_file' => $name, 'game_name' => $database[$name][0]['game_name'] ?? $name, 'status' => 'removed', 'error' => 'Review dependencies before retirement or removal');
    }
    return array('xml_count' => count($files), 'imported_files' => count($database),
        'imported_variants' => array_sum(array_map('count', $database)), 'counts' => $counts,
        'issues' => $issues, 'retired' => $retired, 'shelved' => $shelved, 'synchronized' => !$issues);
}

/** Check the XML's required representation independently of the stored success snapshot. */
function configuration_expected_present(array $file, array $current): bool
{
    foreach ($current as $game) {
        if ($game['game_key'] !== $file['game_key']) continue;
        $mods = array_column($game['mods'], 'mod_name', 'mod_key');
        return $game['game_name'] === $file['game_name'] && !array_diff_assoc($file['mods'], $mods);
    }
    return false;
}

/** Last successfully imported source keeps existing installations readable after XML removal. */
function configuration_archived_xml(string $name): ?string
{
    global $db, $table_prefix;
    if ($name !== basename($name) || !isset($db)) {
        return null;
    }
    try {
        $connection = method_exists($db, 'getMysqli') ? $db->getMysqli() : $db;
        $prefix = method_exists($db, 'getTablePrefix') ? $db->getTablePrefix() : ($table_prefix ?? '');
        configuration_prefix($prefix);
        $rows = configuration_query($connection, "SELECT imported_xml FROM `{$prefix}configuration_import` WHERE xml_file = ? AND imported_at > 0", array($name));
        return !empty($rows[0]['imported_xml']) ? $rows[0]['imported_xml'] : null;
    } catch (Throwable $e) {
        return null;
    }
}

function configuration_manifest($connection, string $prefix): array
{
    $rows = configuration_query($connection, "SELECT * FROM `{$prefix}configuration_import` ORDER BY xml_file");
    return array_column($rows, null, 'xml_file');
}

/** Only called after addGameCfg succeeded and its resulting rows were verified. */
function configuration_record_import($connection, string $prefix, array $file, array $state, string $content, int $retiredAt = 0): void
{
    $values = array($file['game_key'], $file['content_hash'], json_encode($file['variants']), json_encode($state), $content, time(), time(), '', $retiredAt);
    configuration_save_manifest($connection, $prefix, $file['xml_file'], $values);
}

function configuration_save_manifest($connection, string $prefix, string $name, array $values): void
{
    $columns = array('game_key', 'content_hash', 'variants_json', 'database_json', 'imported_xml', 'imported_at', 'attempted_at', 'last_error', 'retired_at');
    $exists = configuration_query($connection, "SELECT xml_file FROM `{$prefix}configuration_import` WHERE xml_file = ?", array($name));
    if ($exists) {
        $sets = implode(', ', array_map(function ($c) { return "$c = ?"; }, $columns));
        configuration_query($connection, "UPDATE `{$prefix}configuration_import` SET {$sets} WHERE xml_file = ?", array_merge($values, array($name)));
    } else {
        configuration_query($connection, "INSERT INTO `{$prefix}configuration_import` (" . implode(', ', $columns) . ", xml_file) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", array_merge($values, array($name)));
    }
}

function configuration_record_failure($connection, string $prefix, string $name, string $error): void
{
    $saved = configuration_manifest($connection, $prefix)[$name] ?? null;
    if ($saved) {
        configuration_query($connection, "UPDATE `{$prefix}configuration_import` SET attempted_at = ?, last_error = ? WHERE xml_file = ?", array(time(), $error, $name));
    } else {
        configuration_save_manifest($connection, $prefix, $name, array('', '', '[]', '[]', '', 0, time(), $error, 0));
    }
}

/** Same lock for importing, scanning and retiring, across poller and web requests. */
function configuration_lock($connection, string $prefix, bool $release = false): bool
{
    $database = configuration_query($connection, 'SELECT DATABASE() AS name')[0]['name'];
    $name = 'configuration_sync_' . substr(hash('sha256', $database . ':' . $prefix), 0, 36);
    $function = $release ? 'RELEASE_LOCK' : 'GET_LOCK';
    $rows = configuration_query($connection, "SELECT {$function}(?" . ($release ? '' : ', 0') . ') AS acquired', array($name));
    return (int)($rows[0]['acquired'] ?? 0) === 1;
}

/** Safe periodic entry point. Called once per panel loop, including when there are no agents. */
function configuration_recheck($connection, string $prefix, bool $force = false, ?string $directory = null): ?array
{
    $locked = false;
    try {
        configuration_prefix($prefix);
        $cached = configuration_query($connection, "SELECT checked_at, report_json FROM `{$prefix}configuration_check` WHERE check_id = 1")[0] ?? null;
        if (!$force && $cached && time() - (int)$cached['checked_at'] < 300) {
            return json_decode($cached['report_json'], true);
        }
        $locked = configuration_lock($connection, $prefix);
        if (!$locked) {
            return null;
        }
        // Re-read after acquiring the lock: another checker may have just finished.
        $cached = configuration_query($connection, "SELECT checked_at, report_json FROM `{$prefix}configuration_check` WHERE check_id = 1")[0];
        if (!$force && time() - (int)$cached['checked_at'] < 300) {
            return json_decode($cached['report_json'], true);
        }
        $scanDir = $directory ?? __DIR__ . '/server_configs';
        $files = configuration_scan($scanDir);
        $shelvedNames = array();
        foreach (glob($scanDir . '/*.xml.inactive') ?: array() as $shelvedFile) $shelvedNames[] = substr(basename($shelvedFile), 0, -strlen('.inactive'));
        $report = configuration_compare($files, configuration_manifest($connection, $prefix), configuration_database_states($connection, $prefix), $shelvedNames);
        $report['inactive_count'] = count($shelvedNames);
        require_once __DIR__ . '/../notifications/configuration_notice.php';
        configuration_update_notice($connection, $prefix, $report);
        configuration_query($connection, "UPDATE `{$prefix}configuration_check` SET checked_at = ?, report_json = ? WHERE check_id = 1", array(time(), json_encode($report)));
        return $report;
    } catch (Throwable $e) {
        error_log('Configuration synchronization check failed: ' . $e->getMessage());
        return null;
    } finally {
        if ($locked) {
            try { configuration_lock($connection, $prefix, true); } catch (Throwable $e) { error_log('Configuration lock release failed'); }
        }
    }
}

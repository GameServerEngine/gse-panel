<?php
/*
 * Saving and loading the PRIVATE financial data (spec sections 10 and 13). Administrator pages only.
 *   agent_costs   : what each Remote Agent costs per month (one row per agent; unknown = NULL, never 0).
 *   billing_config: the financial settings. The '__global__' row holds the defaults, a game's own row holds
 *                   that game's overrides. An empty (NULL) column inherits. Columns are named fin_<setting>.
 * Never include this file from a renter page, the storefront or a public export.
 */
require_once __DIR__ . '/cost_model.php';
require_once __DIR__ . '/catalog_admin.php';

/** The agent cost fields: name => label. All money, per month. */
function cost_store_agent_fields(): array
{
    return array(
        'monthly_cost' => 'Monthly machine or VM cost',
        'hardware_cost' => 'Allocated underlying hardware cost',
        'licensing_cost' => 'Licensing cost',
        'backup_cost' => 'Backup cost',
        'other_cost' => 'Other monthly operating expenses',
    );
}

/**
 * Reads one number from a form value. Blank means unknown (null). Returns array(value, error).
 * $max is the largest allowed value.
 */
function cost_store_parse_number($raw, string $label, float $max): array
{
    $text = trim((string)$raw);
    if ($text === '') {
        return array(null, '');
    }
    if (!is_numeric($text) || (float)$text < 0 || (float)$text > $max) {
        return array(null, $label . ' must be a number from 0 to ' . $max . ', or empty.');
    }
    return array((float)$text, '');
}

/** Reads a currency code (three letters) from a form value. Blank means unknown. Returns array(value, error). */
function cost_store_parse_currency($raw): array
{
    $text = strtoupper(trim((string)$raw));
    if ($text === '') {
        return array(null, '');
    }
    if (!preg_match('/^[A-Z]{3}$/', $text)) {
        return array(null, 'Currency must be a three letter code such as USD, or empty.');
    }
    return array($text, '');
}

/** Reads the agent cost form (post keys cost_<field>, cost_currency, cost_occupancy). Returns array(values, error). */
function cost_store_read_agent_post(array $post): array
{
    $values = array();
    foreach (cost_store_agent_fields() as $field => $label) {
        list($values[$field], $error) = cost_store_parse_number($post['cost_' . $field] ?? '', $label, 1000000);
        if ($error !== '') {
            return array(array(), $error);
        }
    }
    list($values['currency'], $error) = cost_store_parse_currency($post['cost_currency'] ?? '');
    if ($error === '') {
        list($values['occupancy_pct'], $error) = cost_store_parse_number($post['cost_occupancy'] ?? '', 'Commercial occupancy override', 100);
    }
    if ($error === '' && $values['occupancy_pct'] !== null && $values['occupancy_pct'] < 1) {
        $error = 'Commercial occupancy override must be from 1 to 100, or empty.';
    }
    return $error === '' ? array($values, '') : array(array(), $error);
}

/**
 * Reads a settings form (post keys <prefix>margin_pct, <prefix>occupancy_pct, ...). A blank field is null (inherit).
 * Margin plus fee must stay below 100 so a price can be calculated. Returns array(values, error).
 */
function cost_store_read_settings_post(array $post, string $namePrefix): array
{
    $limits = array('margin_pct' => 99, 'occupancy_pct' => 100, 'fee_pct' => 99, 'fixed_fee' => 1000000, 'support_allowance' => 1000000, 'extra_cost' => 1000000);
    $labels = cost_model_setting_labels();
    $values = array();
    foreach ($limits as $field => $max) {
        list($values[$field], $error) = cost_store_parse_number($post[$namePrefix . $field] ?? '', $labels[$field], $max);
        if ($error !== '') {
            return array(array(), $error);
        }
    }
    if ($values['occupancy_pct'] !== null && $values['occupancy_pct'] < 1) {
        return array(array(), $labels['occupancy_pct'] . ' must be from 1 to 100, or empty.');
    }
    list($values['currency'], $error) = cost_store_parse_currency($post[$namePrefix . 'currency'] ?? '');
    if ($error !== '') {
        return array(array(), $error);
    }
    if (($values['margin_pct'] ?? 0) + ($values['fee_pct'] ?? 0) >= 100) {
        return array(array(), 'Target gross margin plus payment fee must be below 100%.');
    }
    return array($values, '');
}

/** The saved costs of one agent. Every field is null when nothing was saved. */
function cost_store_agent_costs(mysqli $db, string $prefix, int $agentId): array
{
    $empty = array('monthly_cost' => null, 'hardware_cost' => null, 'licensing_cost' => null, 'backup_cost' => null,
        'other_cost' => null, 'currency' => null, 'occupancy_pct' => null);
    try {
        $rows = catalog_admin_rows($db, "SELECT * FROM `{$prefix}agent_costs` WHERE remote_server_id = " . $agentId . ' LIMIT 1');
    } catch (Throwable $e) {
        return $empty; // the table is not there yet
    }
    if (empty($rows)) {
        return $empty;
    }
    foreach ($empty as $field => $unused) {
        $empty[$field] = $rows[0][$field] === null ? null : ($field === 'currency' ? (string)$rows[0][$field] : (float)$rows[0][$field]);
    }
    return $empty;
}

/** Saves the costs of one agent. Returns an error text or ''. */
function cost_store_save_agent_costs(mysqli $db, string $prefix, int $agentId, array $v): string
{
    try {
        catalog_admin_run(
            $db,
            "REPLACE INTO `{$prefix}agent_costs`
             (remote_server_id, monthly_cost, hardware_cost, licensing_cost, backup_cost, other_cost, currency, occupancy_pct, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            'idddddsdi',
            array($agentId, $v['monthly_cost'], $v['hardware_cost'], $v['licensing_cost'], $v['backup_cost'], $v['other_cost'], $v['currency'], $v['occupancy_pct'], time())
        );
    } catch (Throwable $e) {
        return 'The agent costs were not saved: ' . $e->getMessage();
    }
    return '';
}

/** The saved settings of one billing_config row ('__global__' or a game key), as setting => value or null. */
function cost_store_settings(mysqli $db, string $prefix, string $gameKey): array
{
    $values = array();
    foreach (cost_model_setting_labels() as $field => $label) {
        $values[$field] = null;
    }
    try {
        $rows = catalog_admin_rows($db, "SELECT * FROM `{$prefix}billing_config` WHERE game_key = '" . $db->real_escape_string($gameKey) . "' ORDER BY config_id ASC LIMIT 1");
    } catch (Throwable $e) {
        return $values;
    }
    foreach ($values as $field => $unused) {
        if (isset($rows[0]['fin_' . $field])) {
            $values[$field] = $field === 'currency' ? (string)$rows[0]['fin_' . $field] : (float)$rows[0]['fin_' . $field];
        }
    }
    return $values;
}

/** Saves the settings of one billing_config row, creating the row when there is none. Returns an error text or ''. */
function cost_store_save_settings(mysqli $db, string $prefix, string $gameKey, array $v): string
{
    try {
        $rows = catalog_admin_rows($db, "SELECT config_id FROM `{$prefix}billing_config` WHERE game_key = '" . $db->real_escape_string($gameKey) . "' ORDER BY config_id ASC LIMIT 1");
        if (empty($rows)) {
            catalog_admin_run($db, "INSERT INTO `{$prefix}billing_config` (game_key) VALUES (?)", 's', array($gameKey));
            $rows = catalog_admin_rows($db, "SELECT config_id FROM `{$prefix}billing_config` WHERE game_key = '" . $db->real_escape_string($gameKey) . "' ORDER BY config_id ASC LIMIT 1");
        }
        catalog_admin_run(
            $db,
            "UPDATE `{$prefix}billing_config` SET fin_margin_pct = ?, fin_occupancy_pct = ?, fin_currency = ?, fin_fee_pct = ?,
             fin_fixed_fee = ?, fin_support_allowance = ?, fin_extra_cost = ? WHERE config_id = ?",
            'ddsddddi',
            array($v['margin_pct'], $v['occupancy_pct'], $v['currency'], $v['fee_pct'], $v['fixed_fee'], $v['support_allowance'], $v['extra_cost'], (int)$rows[0]['config_id'])
        );
    } catch (Throwable $e) {
        return 'The financial settings were not saved: ' . $e->getMessage();
    }
    return '';
}

/**
 * The layers for cost_model_resolve(), most specific first. The agent's own occupancy override and
 * the other layers (pricing group in phase 5, game-agent offer) are passed in $extraLayers.
 */
function cost_store_layers(mysqli $db, string $prefix, string $gameKey = '', array $extraLayers = array()): array
{
    $layers = $extraLayers;
    if ($gameKey !== '' && $gameKey !== '__global__') {
        $layers[] = array('source' => 'Game override', 'values' => cost_store_settings($db, $prefix, $gameKey));
    }
    $layers[] = array('source' => 'Global setting', 'values' => cost_store_settings($db, $prefix, '__global__'));
    return $layers;
}

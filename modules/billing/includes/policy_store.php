<?php
/**
 * The configured refund and performance policy, read from and saved to the global billing_config row.
 * The rules and wording are in policies.php.
 *
 * The storefront reads the settings through policy_store_current(). A page that has no database
 * connection gets the defaults, which are today's behaviour.
 */
require_once __DIR__ . '/policies.php';
require_once __DIR__ . '/billing_autopay.php';

/** The settings an administrator saved, or the defaults when nothing is saved or the columns are missing. */
function policy_store_settings(mysqli $db, string $prefix): array
{
    try {
        $result = $db->query("SELECT * FROM `{$prefix}billing_config` WHERE game_key IS NULL ORDER BY config_id ASC LIMIT 1");
        $row = $result ? $result->fetch_assoc() : null;
    } catch (Throwable $e) {
        $row = null;
    }
    if (!$row) {
        return policy_defaults();
    }
    return policy_clean(array(
        'refund_preset' => $row['refund_policy'] ?? null,
        'refund_full_days' => $row['refund_full_days'] ?? null,
        'refund_auto' => $row['refund_auto'] ?? 0,
        'performance_preset' => $row['performance_policy'] ?? null,
        'performance_target_pct' => $row['performance_target_pct'] ?? null,
    ));
}

/** Saves the settings from the admin form. Returns array(ok, message). */
function policy_store_save(mysqli $db, string $prefix, array $in): array
{
    $s = policy_clean($in);
    $id = billing_config_global_row_id($db, $prefix);
    if ($id <= 0) {
        return array(false, 'Could not create the billing settings row.');
    }
    $stmt = $db->prepare(
        "UPDATE `{$prefix}billing_config`
         SET refund_policy = ?, refund_full_days = ?, refund_auto = ?, performance_policy = ?, performance_target_pct = ?
         WHERE config_id = ?"
    );
    if (!$stmt) {
        return array(false, 'The policy columns are missing. Run the billing module update (database version 24).');
    }
    $stmt->bind_param('siisdi', $s['refund_preset'], $s['refund_full_days'], $s['refund_auto'], $s['performance_preset'], $s['performance_target_pct'], $id);
    $stmt->execute();
    $stmt->close();
    return array(true, 'Policies saved. New orders use them; existing orders keep the policy they were bought under.');
}

/** The snapshot for an order being placed now (stored on the invoice as JSON). */
function policy_store_new_snapshot_json(mysqli $db, string $prefix, int $now): string
{
    return policy_snapshot_json(policy_snapshot_build(policy_store_settings($db, $prefix), $now));
}

/**
 * The policy the storefront describes: the live settings as a snapshot. The storefront text is always
 * generated from this, so what a visitor reads is what a new order is sold under.
 * Cached for the request, because several placeholders ask for it on one page.
 */
function policy_store_current(bool $forget = false): array
{
    static $cached = null;
    if ($forget) {
        $cached = null;
    }
    if ($cached !== null) {
        return $cached;
    }
    $settings = policy_defaults();
    $db = function_exists('billing_website_connection') ? billing_website_connection() : null;
    if ($db instanceof mysqli) {
        $settings = policy_store_settings($db, (string)($GLOBALS['table_prefix'] ?? ''));
    }
    $cached = policy_snapshot_build($settings, 0);
    return $cached;
}

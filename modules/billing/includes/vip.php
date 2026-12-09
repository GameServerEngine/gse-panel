<?php
/*
 * Server ownership limits and the VIP role. Settings and defaults: includes/abuse_protection.php.
 *
 *   admin                         no limit
 *   vip                           no limit
 *   user, never owned a server
 *   for 24 hours                  5 servers   (billing_limit_servers_new, billing_limit_established_hours)
 *   user, owned a server 24 h+    10 servers  (billing_limit_servers_established)
 *   user, owned a server 30 days+ becomes vip on login or when an order is placed (billing_vip_days)
 *
 * "Owned since" is the earliest billing_orders.paid_ts of the user: the moment the first game server order
 * was paid. Every paid order counts, also one that was later cancelled or has expired. paid_ts is set
 * by BillingRepository when an order is paid and is never changed afterwards, so it is more reliable than
 * order_date (which is also set for orders that were never paid). Orders without paid_ts are ignored.
 * A VIP is never demoted automatically. An admin can set or remove VIP in User admin.
 */

require_once __DIR__ . '/abuse_protection.php';
require_once __DIR__ . '/order_guard.php'; // billing_guard_column_exists; order_guard.php loads this file back

if (!function_exists('billing_limit_for_account')) {
    /**
     * The number of game servers an account may own, or null for no limit. Pure rule, no database.
     * $override is the per-account limit an admin set by hand (0 = none). $ownedSince is a unix time or null.
     */
    function billing_limit_for_account(string $role, int $override, ?int $ownedSince, int $now, array $cfg): ?int
    {
        if ($role === 'admin' || $role === 'vip') {
            return null;
        }
        if ($override > 0) {
            return $override;
        }
        $established = $ownedSince !== null && ($now - $ownedSince) >= $cfg['established_hours'] * 3600;
        return $established ? $cfg['servers_established'] : $cfg['servers_new'];
    }
}

if (!function_exists('billing_vip_is_due')) {
    /** True when a normal user has owned a game server for at least $vipDays days. Pure rule. */
    function billing_vip_is_due(string $role, ?int $ownedSince, int $now, int $vipDays): bool
    {
        return $role === 'user' && $ownedSince !== null && ($now - $ownedSince) >= $vipDays * 86400;
    }
}

if (!function_exists('billing_limit_settings')) {
    function billing_limit_settings(mysqli $db, string $prefix): array
    {
        return array(
            'servers_new' => billing_abuse_int($db, $prefix, 'billing_limit_servers_new'),
            'servers_established' => billing_abuse_int($db, $prefix, 'billing_limit_servers_established'),
            'established_hours' => billing_abuse_int($db, $prefix, 'billing_limit_established_hours'),
        );
    }
}

if (!function_exists('billing_account_row')) {
    /** The account's role, hand-set limit and first paid time (unix), or null when the account does not exist. */
    function billing_account_row(mysqli $db, string $prefix, int $userId): ?array
    {
        $hasLimit = billing_guard_column_exists($db, $prefix . 'users', 'billing_server_limit');
        $limitSql = $hasLimit ? 'COALESCE(u.billing_server_limit, 0)' : '0';
        $stmt = $db->prepare("SELECT u.users_role, {$limitSql},
                (SELECT UNIX_TIMESTAMP(MIN(o.paid_ts)) FROM `{$prefix}billing_orders` o WHERE o.user_id = u.user_id AND o.paid_ts IS NOT NULL)
            FROM `{$prefix}users` u WHERE u.user_id = ?");
        if (!$stmt) {
            throw new RuntimeException('account query failed: ' . $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$row) {
            return null;
        }
        return array('role' => (string)$row[0], 'override' => (int)$row[1], 'owned_since' => $row[2] === null ? null : (int)$row[2]);
    }
}

if (!function_exists('billing_promote_vip')) {
    /**
     * Makes the user a VIP when they have owned a game server long enough. Called on login and when an order
     * is placed. Returns true when the user is a VIP afterwards. Never demotes, never touches admins.
     */
    function billing_promote_vip(mysqli $db, string $prefix, int $userId): bool
    {
        $account = billing_account_row($db, $prefix, $userId);
        if ($account === null) {
            return false;
        }
        if ($account['role'] === 'vip') {
            return true;
        }
        if (!billing_vip_is_due($account['role'], $account['owned_since'], time(), billing_abuse_int($db, $prefix, 'billing_vip_days'))) {
            return false;
        }
        $stmt = $db->prepare("UPDATE `{$prefix}users` SET users_role = 'vip' WHERE user_id = ? AND users_role = 'user'");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
        return true;
    }
}

if (!function_exists('billing_promote_vip_safely')) {
    /** For the login pages: a failure here must never block a sign-in. */
    function billing_promote_vip_safely($db, string $prefix, int $userId): void
    {
        if (!($db instanceof mysqli)) {
            return;
        }
        try {
            billing_promote_vip($db, $prefix, $userId);
        } catch (Throwable $e) {
            error_log('billing_promote_vip: ' . $e->getMessage());
        }
    }
}

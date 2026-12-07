<?php
/*
 * One check for every place a customer can add or pay for a new game server (admin-created orders do not
 * call it). The cart is unpaid invoices, so:
 *   adding to the cart  billing_order_guard($db, $prefix, $userId, $qty)
 *                       running servers + new servers already unpaid in the cart + $qty <= the account's limit,
 *                       and new servers unpaid in the cart + $qty <= billing_limit_unpaid
 *   paying              billing_order_guard($db, $prefix, $userId, 0, $invoices)
 *                       running servers + new servers among the invoices being paid <= the account's limit
 * A new server is an invoice for no existing server (home_id 0) that is not a service invoice. Renewals of
 * existing servers and service invoices are never limited. Unpaid invoices older than 24 hours do not count.
 * Settings and their defaults: includes/abuse_protection.php.
 */

require_once __DIR__ . '/abuse_protection.php';

if (!function_exists('billing_guard_column_exists')) {
    function billing_guard_column_exists(mysqli $db, string $table, string $column): bool
    {
        static $cache = array();
        $key = $table . '.' . $column;
        if (!array_key_exists($key, $cache)) {
            // INFORMATION_SCHEMA, not SHOW COLUMNS: a missing table gives 0 rows instead of an exception.
            $stmt = $db->prepare("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $stmt->bind_param('ss', $table, $column);
            $stmt->execute();
            $cache[$key] = (int)$stmt->get_result()->fetch_row()[0] > 0;
            $stmt->close();
        }
        return $cache[$key];
    }
}

if (!function_exists('billing_guard_scalar')) {
    function billing_guard_scalar(mysqli $db, string $sql, int $userId): int
    {
        $stmt = $db->prepare($sql);
        if (!$stmt) {
            throw new RuntimeException('order guard query failed: ' . $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $row ? (int)$row[0] : 0;
    }
}

if (!function_exists('billing_invoice_is_new_server')) {
    /** Whether an invoice row orders a new game server (not a renewal, not a service). */
    function billing_invoice_is_new_server(array $invoice): bool
    {
        return (int)($invoice['home_id'] ?? 0) <= 0 && strtolower((string)($invoice['invoice_kind'] ?? 'game')) !== 'service';
    }
}

if (!function_exists('billing_account_server_limit')) {
    /** The number of game servers the account may run: its own override, else the new or established limit. */
    function billing_account_server_limit(mysqli $db, string $prefix, int $userId): int
    {
        if (billing_guard_column_exists($db, $prefix . 'users', 'billing_server_limit')) {
            $override = billing_guard_scalar($db, "SELECT COALESCE(billing_server_limit, 0) FROM `{$prefix}users` WHERE user_id = ?", $userId);
            if ($override > 0) {
                return $override;
            }
        }
        $days = billing_abuse_int($db, $prefix, 'billing_limit_established_days');
        $established = billing_guard_scalar($db,
            "SELECT COUNT(*) FROM `{$prefix}billing_invoices` WHERE user_id = ? AND payment_status = 'paid'
             AND paid_date IS NOT NULL AND paid_date <= NOW() - INTERVAL {$days} DAY", $userId) > 0;
        return billing_abuse_int($db, $prefix, $established ? 'billing_limit_servers_established' : 'billing_limit_servers_new');
    }
}

if (!function_exists('billing_order_guard')) {
    /**
     * Returns ['ok' => bool, 'reason' => code, 'message' => text for the customer].
     * Recently cancelled servers (immediate cancellations in the last 24 hours) count as running.
     * Reasons: ok, invalid_request, not_found, email_unverified, unpaid_limit, server_limit, unavailable.
     */
    function billing_order_guard(mysqli $db, string $prefix, int $userId, int $newServers, array $payingInvoices = array()): array
    {
        $fail = static function (string $reason, string $message): array {
            return array('ok' => false, 'reason' => $reason, 'message' => $message);
        };
        if ($userId <= 0 || $newServers < 0) {
            return $fail('invalid_request', 'Please sign in and choose a server.');
        }
        try {
            if (billing_guard_scalar($db, "SELECT COUNT(*) FROM `{$prefix}users` WHERE user_id = ?", $userId) === 0) {
                return $fail('not_found', 'Your account could not be found.');
            }
            if (billing_abuse_setting($db, $prefix, 'billing_email_verification') === '1'
                && billing_guard_column_exists($db, $prefix . 'users', 'users_email_verified')
                && billing_guard_scalar($db, "SELECT COALESCE(users_email_verified, 1) FROM `{$prefix}users` WHERE user_id = ?", $userId) === 0) {
                return $fail('email_unverified', 'Please confirm your email address before ordering. We sent you a link; you can ask for a new one on the Confirm email page.');
            }

            // Game servers the account runs now (paid orders that are still active).
            $running = billing_guard_scalar($db, "SELECT COUNT(*) FROM `{$prefix}billing_orders` WHERE user_id = ? AND status = 'Active'", $userId);
            // Servers cancelled at once in the last 24 hours still count, so buying, cancelling for a refund and
            // buying again cannot churn installs on the machines.
            if (billing_guard_column_exists($db, $prefix . 'billing_cancellation_requests', 'mode')) {
                $running += billing_guard_scalar($db,
                    "SELECT COUNT(DISTINCT c.order_id) FROM `{$prefix}billing_cancellation_requests` c
                     JOIN `{$prefix}billing_orders` o ON o.order_id = c.order_id
                     WHERE c.user_id = ? AND c.mode = 'immediate' AND c.status <> 'rejected'
                       AND c.requested_at >= NOW() - INTERVAL 24 HOUR AND o.status <> 'Active'", $userId);
            }
            $limit = billing_account_server_limit($db, $prefix, $userId);

            if ($newServers > 0) {
                $unpaid = billing_guard_scalar($db,
                    "SELECT COUNT(*) FROM `{$prefix}billing_invoices` WHERE user_id = ? AND payment_status = 'unpaid'
                     AND COALESCE(home_id, 0) <= 0 AND COALESCE(invoice_kind, 'game') <> 'service'
                     AND invoice_date >= NOW() - INTERVAL 24 HOUR", $userId);
                $maxUnpaid = billing_abuse_int($db, $prefix, 'billing_limit_unpaid');
                if ($unpaid + $newServers > $maxUnpaid) {
                    return $fail('unpaid_limit', 'You can have ' . $maxUnpaid . ' unpaid ' . ($maxUnpaid === 1 ? 'server' : 'servers')
                        . ' in your cart at a time. Pay for or remove one before adding another.');
                }
                $total = $running + $unpaid + $newServers;
            } else {
                $paying = 0;
                foreach ($payingInvoices as $invoice) {
                    if (is_array($invoice) && billing_invoice_is_new_server($invoice)) {
                        $paying++;
                    }
                }
                $total = $running + $paying;
            }
            if ($total > $limit) {
                return $fail('server_limit', 'This account can run up to ' . $limit . ' game ' . ($limit === 1 ? 'server' : 'servers')
                    . ' right now. Contact support if you need more.');
            }
        } catch (Throwable $e) {
            error_log('billing_order_guard: ' . $e->getMessage());
            return $fail('unavailable', 'Ordering is temporarily unavailable. Please try again shortly.');
        }
        return array('ok' => true, 'reason' => 'ok', 'message' => '');
    }
}

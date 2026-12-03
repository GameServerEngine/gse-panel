<?php
/**
 * What an order or invoice is made of, without the retired billing_services table.
 *
 * An order and its invoices carry offer_id, home_cfg_id and service_name themselves. The price
 * the customer agreed to is the catalog_order_price row written when the order is paid.
 */

if (!function_exists('billing_period_key')) {
    /** Reduces day/daily, month/monthly and year/yearly to d, m or y. Anything else counts as monthly. */
    function billing_period_key(string $period): string
    {
        $period = strtolower(trim($period));
        if ($period === 'day' || $period === 'daily') {
            return 'd';
        }
        if ($period === 'year' || $period === 'yearly') {
            return 'y';
        }
        return 'm';
    }
}

if (!function_exists('billing_locked_period_price')) {
    /**
     * The locked price of one period, stated for another period.
     * A month is 30 days and a year is 12 months, the same rule the order page used when it priced a service.
     */
    function billing_locked_period_price(float $unitPrice, string $lockedPeriod, string $wantedPeriod): float
    {
        $from = billing_period_key($lockedPeriod);
        $to = billing_period_key($wantedPeriod);
        if ($from === $to) {
            return round($unitPrice, 4);
        }
        $perMonth = $unitPrice;
        if ($from === 'd') {
            $perMonth = $unitPrice * 30;
        } elseif ($from === 'y') {
            $perMonth = $unitPrice / 12;
        }
        if ($to === 'd') {
            return round($perMonth / 30, 4);
        }
        if ($to === 'y') {
            return round($perMonth * 12, 4);
        }
        return round($perMonth, 4);
    }
}

if (!function_exists('billing_order_lock')) {
    /** The locked catalog price of an order (unit_price, total_price, period, offer_id), or null when there is none. */
    function billing_order_lock(mysqli $db, string $prefix, int $orderId): ?array
    {
        if ($orderId <= 0) {
            return null;
        }
        try {
            $stmt = $db->prepare(
                "SELECT unit_price, total_price, period, offer_id FROM `{$prefix}catalog_order_price` WHERE order_id = ? ORDER BY lock_id DESC LIMIT 1"
            );
            if (!$stmt) {
                return null;
            }
            $stmt->bind_param('i', $orderId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

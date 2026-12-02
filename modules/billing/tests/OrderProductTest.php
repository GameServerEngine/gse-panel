<?php
// The order's product details and locked price, and a guard that nothing reads the retired services table.
require_once __DIR__ . '/../includes/order_product.php';

function order_product_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

// The same period gives the stored price back untouched.
order_product_same(12.5, billing_locked_period_price(12.5, 'monthly', 'month'), 'monthly stays monthly');
order_product_same(120.0, billing_locked_period_price(120.0, 'yearly', 'year'), 'yearly stays yearly');
// Monthly to yearly and back, the rule the order page used for a services row.
order_product_same(150.0, billing_locked_period_price(12.5, 'monthly', 'year'), 'a year is twelve months');
order_product_same(10.0, billing_locked_period_price(120.0, 'yearly', 'month'), 'a month is a twelfth of a year');
// Daily is thirty to the month, so a year from a daily price is 360 days.
order_product_same(30.0, billing_locked_period_price(1.0, 'daily', 'month'), 'a month is thirty days');
order_product_same(360.0, billing_locked_period_price(1.0, 'daily', 'year'), 'a year from a daily price');
order_product_same(1.0, billing_locked_period_price(30.0, 'monthly', 'day'), 'a day is a thirtieth of a month');
// Unknown periods count as monthly.
order_product_same(9.0, billing_locked_period_price(9.0, '', 'month'), 'an unknown period counts as monthly');

// Only the schema steps and the one-time rename may mention the retired table.
$root = dirname(__DIR__, 3);
$allowed = array('modules/billing/module.php', 'modules/billing/includes/order_product.php', 'modules/billing/add_to_cart.php');
$found = array();
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/modules', FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    $rel = substr($path, strlen($root) + 1);
    if (substr($path, -4) !== '.php' || strpos($rel, '/tests/') !== false || in_array($rel, $allowed, true)) {
        continue;
    }
    if (preg_match('/billing_services(?!_retired)/', file_get_contents($path)) && strpos($rel, 'reseller') === false) {
        $found[] = $rel;
    }
}
$cron = $root . '/cron/cron-shop.php';
if (is_file($cron) && strpos(file_get_contents($cron), 'billing_services') !== false) {
    $found[] = 'cron/cron-shop.php';
}
order_product_same(array(), $found, 'no code outside the schema steps reads billing_services');

echo "OrderProductTest passed\n";

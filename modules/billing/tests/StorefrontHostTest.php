<?php
// Run with PHP_SAPI = cli, so including the helper defines its functions without blocking.
require_once dirname(__DIR__) . '/includes/storefront_host.php';

$fail = 0;
function sh_check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) { $fail++; }
}

sh_check('same host matches', billing_is_storefront_host('order.example.com', 'order.example.com'));
sh_check('case and port are ignored', billing_is_storefront_host('Order.Example.com:443', 'order.example.com'));
sh_check('panel host does not match', !billing_is_storefront_host('panel.example.com', 'order.example.com'));
sh_check('no storefront host blocks everything', !billing_is_storefront_host('order.example.com', ''));
sh_check('empty request host with empty setting does not match', !billing_is_storefront_host('', ''));
sh_check('a longer host name does not match', !billing_is_storefront_host('order.example.com.evil.net', 'order.example.com'));

exit($fail === 0 ? 0 : 1);

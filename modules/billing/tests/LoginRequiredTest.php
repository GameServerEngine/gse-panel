<?php
// Run with PHP_SAPI = cli, so including the gate file defines its helpers without redirecting.
require_once dirname(__DIR__) . '/includes/login_required.php';

$fail = 0;
function lr_check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) { $fail++; }
}

lr_check('empty session is not logged in', !billing_session_is_logged_in(array()));
lr_check('zero ids are not logged in', !billing_session_is_logged_in(array('user_id' => 0, 'website_user_id' => '0')));
lr_check('panel user id counts as logged in', billing_session_is_logged_in(array('user_id' => 5)));
lr_check('storefront user id counts as logged in', billing_session_is_logged_in(array('website_user_id' => 7)));
lr_check('return path keeps page and query', billing_login_return_path('/billing/order.php', 'game=7&x=1') === '/order.php?game=7&x=1');
lr_check('return path drops odd characters', billing_login_return_path('/order.php', "a=1\r\nSet-Cookie: x") === '/order.php?a=1Set-Cookie:x');
lr_check('return path with no query is just the page', billing_login_return_path('/billing/renew_server.php', '') === '/renew_server.php');

echo $fail ? "Login required tests FAILED.\n" : "All login required tests passed.\n";
exit($fail ? 1 : 0);

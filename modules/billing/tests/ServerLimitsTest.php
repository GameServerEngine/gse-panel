<?php
// Server ownership limits and the VIP role: the pure rules (no database).
// Run with: php modules/billing/tests/ServerLimitsTest.php
require_once __DIR__ . '/../includes/vip.php';
require_once __DIR__ . '/../../../includes/user_roles.php';

$failures = 0;
function sl_check(bool $ok, string $name): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        echo "FAIL: {$name}\n";
    }
}

$cfg = array('servers_new' => 5, 'servers_established' => 10, 'established_hours' => 24);
$now = 1800000000;
$hour = 3600;
$day = 86400;

// A user who has never owned a server: 5.
sl_check(billing_limit_for_account('user', 0, null, $now, $cfg) === 5, 'new user with no server gets 5');
// Owned a server for 23 hours: still 5. For exactly 24 hours: 10.
sl_check(billing_limit_for_account('user', 0, $now - 23 * $hour, $now, $cfg) === 5, '23 hours of owning is still 5');
sl_check(billing_limit_for_account('user', 0, $now - 24 * $hour, $now, $cfg) === 10, '24 hours of owning gives 10');
sl_check(billing_limit_for_account('user', 0, $now - 40 * $day, $now, $cfg) === 10, '40 days as a plain user is 10');
// Unlimited roles.
sl_check(billing_limit_for_account('vip', 0, $now - 40 * $day, $now, $cfg) === null, 'vip has no limit');
sl_check(billing_limit_for_account('vip', 3, null, $now, $cfg) === null, 'vip has no limit even with an old hand-set limit');
sl_check(billing_limit_for_account('admin', 0, null, $now, $cfg) === null, 'admin has no limit');
// A hand-set limit wins for a normal user.
sl_check(billing_limit_for_account('user', 25, null, $now, $cfg) === 25, 'a hand-set limit wins');
// The numbers come from settings.
$cfg2 = array('servers_new' => 2, 'servers_established' => 4, 'established_hours' => 1);
sl_check(billing_limit_for_account('user', 0, $now - 2 * $hour, $now, $cfg2) === 4, 'thresholds and limits are settings');

// Automatic promotion at 30 days.
sl_check(!billing_vip_is_due('user', $now - 29 * $day, $now, 30), 'not due after 29 days');
sl_check(billing_vip_is_due('user', $now - 30 * $day, $now, 30), 'due after 30 days');
sl_check(!billing_vip_is_due('user', null, $now, 30), 'never owned a server: not due');
sl_check(!billing_vip_is_due('admin', $now - 90 * $day, $now, 30), 'an admin is not changed to vip');
sl_check(!billing_vip_is_due('banned', $now - 90 * $day, $now, 30), 'a banned user is not changed to vip');
sl_check(!billing_vip_is_due('subuser', $now - 90 * $day, $now, 30), 'a subuser is not changed to vip');
sl_check(!billing_vip_is_due('vip', $now - 90 * $day, $now, 30), 'a vip is already vip (nothing to do, never demoted)');
sl_check(billing_vip_is_due('user', $now - 10 * $day, $now, 7), 'the day count is a setting');

// VIP behaves as a normal user everywhere else.
sl_check(panel_session_role('vip') === 'user', 'vip is a user in the session');
sl_check(panel_session_role('admin') === 'admin' && panel_session_role('subuser') === 'subuser' && panel_session_role('banned') === 'banned' && panel_session_role('user') === 'user', 'other roles are unchanged');
sl_check(panel_role_is_user('vip') && panel_role_is_user('user') && !panel_role_is_user('admin'), 'panel_role_is_user accepts vip and user only');

// The order page never tells a customer why a location is unavailable.
$orderPage = (string)file_get_contents(__DIR__ . '/../order.php') . (string)file_get_contents(__DIR__ . '/../configuration.js')
    . (string)file_get_contents(__DIR__ . '/../includes/configuration_quote.php');
sl_check(strpos($orderPage, 'location_reasons') === false, 'no location reason is sent to the order page');

// Defaults of the settings.
$d = billing_abuse_defaults();
sl_check($d['billing_limit_servers_new'] === '5' && $d['billing_limit_servers_established'] === '10'
    && $d['billing_limit_established_hours'] === '24' && $d['billing_vip_days'] === '30', 'default settings are 5, 10, 24 hours, 30 days');

echo $failures === 0 ? "ServerLimitsTest passed\n" : "ServerLimitsTest: {$failures} failure(s)\n";
exit($failures === 0 ? 0 : 1);

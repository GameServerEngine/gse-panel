<?php
// Storefront abuse protection on a real MySQL server: migration 0035 and module step 32 (both idempotent),
// the order guard (server and unpaid limits, established accounts, per-account override, email gate),
// one coupon use per account, the rate limiter, Turnstile, and email verification tokens.
//
// Connection uses the same environment variables as WebsiteStorageMysqlTest.php (the password is never printed):
//   GSE_PLACEMENT_TEST_HOST or GSE_PLACEMENT_TEST_SOCKET   without either, the test is skipped
//   GSE_PLACEMENT_TEST_PORT, GSE_PLACEMENT_TEST_USER, GSE_PLACEMENT_TEST_PASSWORD
//   GSE_PLACEMENT_TEST_DB  must start with placement_test, gse_resource_validation or gse_storefront_test
// Run with: timeout 120 php modules/billing/tests/StorefrontAbuseMysqlTest.php

$host = getenv('GSE_PLACEMENT_TEST_HOST') ?: '';
$socket = getenv('GSE_PLACEMENT_TEST_SOCKET') ?: '';
if ($host === '' && $socket === '') {
    echo "StorefrontAbuseMysqlTest SKIPPED (no test database configured)\n";
    exit(0);
}
$dbName = getenv('GSE_PLACEMENT_TEST_DB') ?: 'placement_test';
if (!preg_match('/^(placement_test|gse_resource_validation|gse_storefront_test)[A-Za-z0-9_]*$/', $dbName)) {
    fwrite(STDERR, "Refusing database '$dbName': the name must start with placement_test, gse_resource_validation or gse_storefront_test\n");
    exit(1);
}

define('DB_PREFIX', 'sat_');
require_once __DIR__ . '/../module.php';
require_once __DIR__ . '/../includes/order_guard.php';
require_once __DIR__ . '/../includes/coupon_helper.php';
require_once __DIR__ . '/../includes/abuse_protection.php';

// account_verification.php sends mail through mailer.php; the test replaces it with a recorder.
$GLOBALS['sat_mail'] = array();
function billing_send_mail(string $to, string $subject, string $text): bool
{
    $GLOBALS['sat_mail'][] = array($to, $subject, $text);
    return true;
}
function billing_public_url(string $path): string
{
    return 'https://order.example.test/' . $path;
}
require_once __DIR__ . '/../includes/account_verification.php';

$db = new mysqli($socket !== '' ? 'localhost' : $host, getenv('GSE_PLACEMENT_TEST_USER') ?: 'root',
    getenv('GSE_PLACEMENT_TEST_PASSWORD') ?: '', $dbName, (int)(getenv('GSE_PLACEMENT_TEST_PORT') ?: 3306), $socket !== '' ? $socket : null);
$db->set_charset('utf8mb4');
$p = 'sat_';

/** The panel's database object for module steps: it swaps DB_PREFIX for the test prefix. */
class SatPanelDb
{
    public $link;
    public function __construct(mysqli $link) { $this->link = $link; }
    public function query($sql) { return $this->link->query(str_replace('DB_PREFIX', 'sat_', $sql)); }
    public function resultQuery($sql)
    {
        $res = $this->query($sql);
        return $res instanceof mysqli_result ? $res->fetch_all(MYSQLI_ASSOC) : false;
    }
}

$failures = 0;
$checks = 0;
function sat_check(bool $ok, string $name): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: {$name}\n";
    }
}

function sat_reset(mysqli $db, string $p): void
{
    foreach (array('users', 'settings', 'billing_orders', 'billing_invoices', 'billing_coupons', 'billing_coupon_redemptions', 'billing_rate_limit', 'billing_cancellation_requests') as $t) {
        $db->query("DROP TABLE IF EXISTS `{$p}{$t}`");
    }
    // Only the columns the code reads; the panel's real tables have many more.
    $db->query("CREATE TABLE `{$p}users` (user_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, users_login VARCHAR(64) NOT NULL UNIQUE,
        users_email VARCHAR(128) NOT NULL DEFAULT '', users_role VARCHAR(30) NOT NULL DEFAULT 'user') ENGINE=InnoDB");
    $db->query("CREATE TABLE `{$p}settings` (`setting` VARCHAR(63) NOT NULL PRIMARY KEY, `value` VARCHAR(1024) NOT NULL) ENGINE=InnoDB");
    $db->query("CREATE TABLE `{$p}billing_orders` (order_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, status VARCHAR(16) NOT NULL,
        order_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, paid_ts DATETIME NULL) ENGINE=InnoDB");
    $db->query("CREATE TABLE `{$p}billing_invoices` (invoice_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, home_id INT NULL,
        invoice_kind VARCHAR(16) NULL, payment_status VARCHAR(16) NOT NULL, invoice_date DATETIME NOT NULL, paid_date DATETIME NULL) ENGINE=InnoDB");
    $db->query("CREATE TABLE `{$p}billing_cancellation_requests` (request_id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, user_id INT NOT NULL,
        mode VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'pending', requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
    $db->query("CREATE TABLE `{$p}billing_coupons` (coupon_id INT NOT NULL PRIMARY KEY, current_uses INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
    $GLOBALS['billing_abuse_setting_cache'] = array();
}

function sat_user(mysqli $db, string $p, string $login): int
{
    $db->query("INSERT INTO `{$p}users` (users_login, users_email) VALUES ('{$login}', '{$login}@example.test')");
    return (int)$db->insert_id;
}

function sat_unpaid(mysqli $db, string $p, int $userId, int $homeId = 0, string $kind = 'game', string $age = '0 HOUR'): void
{
    $db->query("INSERT INTO `{$p}billing_invoices` (user_id, home_id, invoice_kind, payment_status, invoice_date)
                VALUES ({$userId}, {$homeId}, '{$kind}', 'unpaid', NOW() - INTERVAL {$age})");
}

function sat_running(mysqli $db, string $p, int $userId, int $n): void
{
    for ($i = 0; $i < $n; $i++) {
        $db->query("INSERT INTO `{$p}billing_orders` (user_id, status, paid_ts) VALUES ({$userId}, 'Active', NOW())");
    }
}

function sat_setting(mysqli $db, string $p, string $k, string $v): void
{
    $db->query("REPLACE INTO `{$p}settings` (`setting`, `value`) VALUES ('{$k}', '{$v}')");
    $GLOBALS['billing_abuse_setting_cache'] = array();
}

try {
    // --- Migration 0035 (MySQL 8 safe, run twice) and module step 32 (run twice) ---
    sat_reset($db, $p);
    $sql = str_replace('DB_PREFIX', $p, file_get_contents(__DIR__ . '/../../../sql/migrations/0035_storefront_abuse_protection.sql'));
    for ($run = 1; $run <= 2; $run++) {
        sat_check($db->multi_query($sql) === true, "migration 0035 run {$run} starts: " . $db->error);
        do {
            if ($r = $db->store_result()) { $r->free(); }
        } while ($db->more_results() && $db->next_result());
        sat_check($db->errno === 0, "migration 0035 run {$run} finishes: " . $db->error);
    }
    $cols = array();
    $res = $db->query("SHOW COLUMNS FROM `{$p}users`");
    while ($row = $res->fetch_assoc()) { $cols[] = $row['Field']; }
    foreach (array('users_email_verified', 'users_email_verify_token', 'users_email_verify_expires', 'billing_server_limit') as $c) {
        sat_check(in_array($c, $cols, true), "migration adds users.{$c}");
    }
    sat_check((bool)$db->query("SELECT 1 FROM `{$p}billing_rate_limit` LIMIT 1"), 'migration creates billing_rate_limit');
    sat_check((bool)$db->query("SELECT 1 FROM `{$p}billing_coupon_redemptions` LIMIT 1"), 'migration creates billing_coupon_redemptions');

    sat_reset($db, $p);
    $panelDb = new SatPanelDb($db);
    for ($run = 1; $run <= 2; $run++) {
        foreach ($install_queries[32] as $i => $q) {
            $ok = is_callable($q) ? (bool)$q($panelDb) : (bool)$panelDb->query($q);
            sat_check($ok, "module step 32 query {$i} run {$run}: " . $db->error);
        }
    }

    // --- Server and unpaid limits for a new account (default 5 servers, 2 unpaid; set to 3 here to keep the checks short) ---
    sat_setting($db, $p, 'billing_limit_servers_new', '3');
    $u = sat_user($db, $p, 'newbie');
    sat_check(billing_order_guard($db, $p, $u, 1)['ok'], 'a new account may add its first server');
    sat_unpaid($db, $p, $u);
    sat_unpaid($db, $p, $u);
    $r = billing_order_guard($db, $p, $u, 1);
    sat_check(!$r['ok'] && $r['reason'] === 'unpaid_limit', 'a third unpaid server is refused');
    sat_unpaid($db, $p, $u, 55);          // a renewal does not count as an unpaid new server
    sat_unpaid($db, $p, $u, 0, 'service'); // nor does a service invoice
    sat_check(billing_order_guard($db, $p, $u, 1)['reason'] === 'unpaid_limit', 'renewals and services are not counted, the two new ones still are');
    $db->query("DELETE FROM `{$p}billing_invoices` WHERE user_id = {$u}");
    sat_unpaid($db, $p, $u, 0, 'game', '25 HOUR');
    sat_unpaid($db, $p, $u, 0, 'game', '30 HOUR');
    sat_check(billing_order_guard($db, $p, $u, 1)['ok'], 'unpaid servers older than 24 hours no longer block the cart');
    $db->query("DELETE FROM `{$p}billing_invoices` WHERE user_id = {$u}");

    sat_running($db, $p, $u, 2);
    sat_check(billing_order_guard($db, $p, $u, 1)['ok'], 'two running plus one new is within 3');
    sat_unpaid($db, $p, $u);
    $r = billing_order_guard($db, $p, $u, 1);
    sat_check(!$r['ok'] && $r['reason'] === 'server_limit', 'two running, one unpaid and one more is over 3');
    $newInvoice = array('home_id' => 0, 'invoice_kind' => 'game');
    sat_check(billing_order_guard($db, $p, $u, 0, array($newInvoice))['ok'], 'paying for the third server is allowed');
    $r = billing_order_guard($db, $p, $u, 0, array($newInvoice, $newInvoice));
    sat_check(!$r['ok'] && $r['reason'] === 'server_limit', 'paying for two new servers with two running is refused');
    sat_check(billing_order_guard($db, $p, $u, 0, array(array('home_id' => 9), array('home_id' => 0, 'invoice_kind' => 'service')))['ok'],
        'renewals and services are always payable');
    sat_running($db, $p, $u, 1);
    sat_check(billing_order_guard($db, $p, $u, 0, array(array('home_id' => 12)))['ok'], 'a full account can still renew');

    // --- Buy, cancel at once, buy again ---
    $c = sat_user($db, $p, 'churner');
    sat_running($db, $p, $c, 2);
    sat_check(billing_order_guard($db, $p, $c, 1)['ok'], 'two running and one more is fine');
    $db->query("UPDATE `{$p}billing_orders` SET status = 'Cancelled' WHERE user_id = {$c}");
    $db->query("INSERT INTO `{$p}billing_cancellation_requests` (order_id, user_id, mode, status) SELECT order_id, user_id, 'immediate', 'completed' FROM `{$p}billing_orders` WHERE user_id = {$c}");
    sat_running($db, $p, $c, 1);
    $r = billing_order_guard($db, $p, $c, 1);
    sat_check(!$r['ok'] && $r['reason'] === 'server_limit', 'servers cancelled at once today still count toward the limit');
    $db->query("UPDATE `{$p}billing_cancellation_requests` SET requested_at = NOW() - INTERVAL 25 HOUR WHERE user_id = {$c}");
    sat_check(billing_order_guard($db, $p, $c, 1)['ok'], 'after 24 hours they no longer count');
    $db->query("UPDATE `{$p}billing_cancellation_requests` SET requested_at = NOW(), status = 'rejected' WHERE user_id = {$c}");
    sat_check(billing_order_guard($db, $p, $c, 1)['ok'], 'a rejected cancellation does not count');
    $db->query("UPDATE `{$p}billing_cancellation_requests` SET status = 'pending' WHERE user_id = {$c}");
    $db->query("UPDATE `{$p}billing_orders` SET status = 'Active' WHERE user_id = {$c}");
    sat_check(billing_order_guard($db, $p, $c, 0, array(array('home_id' => 3)))['ok'] && billing_account_server_limit($db, $p, $c) === 3
        && billing_order_guard($db, $p, $c, 0, array(array('home_id' => 0)))['reason'] === 'server_limit', 'a pending cancellation of a running server is counted once');

    // --- Established accounts, per-account override ---
    // "Owned since" is the earliest paid_ts of the user's orders.
    $db->query("INSERT INTO `{$p}billing_orders` (user_id, status, paid_ts) VALUES ({$u}, 'Cancelled', NOW() - INTERVAL 25 HOUR)");
    sat_check(billing_account_server_limit($db, $p, $u) === 10, 'an account that owned a server 25 hours ago gets the established limit (10)');
    $v = sat_user($db, $p, 'recent');
    $db->query("INSERT INTO `{$p}billing_orders` (user_id, status, paid_ts) VALUES ({$v}, 'Active', NOW() - INTERVAL 23 HOUR)");
    sat_check(billing_account_server_limit($db, $p, $v) === 3, 'an account that first paid 23 hours ago keeps the new limit');
    $db->query("INSERT INTO `{$p}billing_orders` (user_id, status) VALUES ({$v}, 'in-cart')");  // an order never paid has no paid_ts and is ignored
    sat_check(billing_abuse_set_user_limit($db, $p, 'recent', 25)[0], 'an admin can set a per-account limit');
    sat_check(billing_account_server_limit($db, $p, $v) === 25, 'the per-account limit wins');
    sat_check(billing_abuse_set_user_limit($db, $p, 'recent', 0)[0] && billing_account_server_limit($db, $p, $v) === 3, 'setting 0 removes the override');
    sat_check(!billing_abuse_set_user_limit($db, $p, 'nobody', 5)[0], 'an unknown username is reported');
    sat_check(billing_order_guard($db, $p, 999999, 1)['reason'] === 'not_found', 'an unknown account is refused');
    sat_check(billing_order_guard($db, $p, 0, 1)['reason'] === 'invalid_request', 'no account is refused');

    // --- VIP: promoted at 30 days on order or login, never demoted, unlimited; admins unlimited ---
    $w = sat_user($db, $p, 'veteran');
    $db->query("INSERT INTO `{$p}billing_orders` (user_id, status, paid_ts) VALUES ({$w}, 'Active', NOW() - INTERVAL 29 DAY)");
    sat_check(!billing_promote_vip($db, $p, $w), 'a user who owned a server for 29 days is not a VIP');
    $db->query("UPDATE `{$p}billing_orders` SET paid_ts = NOW() - INTERVAL 31 DAY WHERE user_id = {$w}");
    sat_running($db, $p, $w, 12);
    $r = billing_order_guard($db, $p, $w, 1);
    sat_check($r['ok'], 'placing an order promotes after 30 days and a VIP is not limited (13 servers)');
    sat_check($db->query("SELECT users_role FROM `{$p}users` WHERE user_id = {$w}")->fetch_row()[0] === 'vip', 'the role stored on the user is vip');
    $db->query("UPDATE `{$p}billing_orders` SET status = 'Cancelled' WHERE user_id = {$w}");
    billing_promote_vip($db, $p, $w);
    sat_check($db->query("SELECT users_role FROM `{$p}users` WHERE user_id = {$w}")->fetch_row()[0] === 'vip', 'a VIP is never demoted automatically');
    $a = sat_user($db, $p, 'boss');
    $db->query("UPDATE `{$p}users` SET users_role = 'admin' WHERE user_id = {$a}");
    sat_running($db, $p, $a, 20);
    sat_check(billing_order_guard($db, $p, $a, 1)['ok'] && billing_account_server_limit($db, $p, $a) === null, 'an admin has no limit');
    $db->query("UPDATE `{$p}billing_orders` SET paid_ts = NOW() - INTERVAL 90 DAY WHERE user_id = {$a}");
    billing_promote_vip($db, $p, $a);
    sat_check($db->query("SELECT users_role FROM `{$p}users` WHERE user_id = {$a}")->fetch_row()[0] === 'admin', 'an admin is never changed to vip');
    $n = sat_user($db, $p, 'blocked');
    sat_running($db, $p, $n, 3);
    $r = billing_order_guard($db, $p, $n, 1);
    sat_check(!$r['ok'] && $r['message'] === 'This account can run up to 3 game servers right now. Contact support if you need more.', 'the customer message has the limit in it');

    // --- Admin settings save ---
    list($ok) = billing_abuse_save($db, $p, array('billing_limit_servers_new' => '5', 'billing_limit_unpaid' => '999',
        'billing_limit_servers_established' => '12', 'billing_limit_established_hours' => '24', 'billing_turnstile_site_key' => 'site', 'billing_turnstile_secret_key' => 'sec'));
    sat_check($ok && billing_abuse_int($db, $p, 'billing_limit_servers_new') === 5, 'saved limits are read back at once');
    sat_check(billing_abuse_int($db, $p, 'billing_limit_unpaid') === 50, 'limits are clamped');
    billing_abuse_save($db, $p, array('billing_turnstile_site_key' => 'site2', 'billing_turnstile_secret_key' => ''));
    sat_check(billing_abuse_setting($db, $p, 'billing_turnstile_secret_key') === 'sec', 'an empty secret field keeps the saved secret');
    billing_abuse_save($db, $p, array('billing_turnstile_clear' => '1'));
    sat_check(billing_abuse_setting($db, $p, 'billing_turnstile_site_key') === '' && billing_abuse_setting($db, $p, 'billing_turnstile_secret_key') === '',
        'clearing removes both Turnstile keys');

    // --- Email verification ---
    $w = sat_user($db, $p, 'fresh');
    sat_check(billing_verification_start($db, $p, $w, 'fresh@example.test', 'fresh') === 'off', 'verification is off by default');
    sat_check(billing_order_guard($db, $p, $w, 1)['ok'], 'with verification off a new account can order');
    sat_setting($db, $p, 'billing_email_verification', '1');
    $GLOBALS['sat_mail'] = array();
    sat_check(billing_verification_start($db, $p, $w, 'fresh@example.test', 'fresh') === 'sent', 'with verification on a link is sent');
    sat_check(count($GLOBALS['sat_mail']) === 1 && $GLOBALS['sat_mail'][0][0] === 'fresh@example.test', 'the link goes to the account email');
    $r = billing_order_guard($db, $p, $w, 1);
    sat_check(!$r['ok'] && $r['reason'] === 'email_unverified', 'an unconfirmed account cannot order');
    preg_match('/token=([a-f0-9]{64})/', $GLOBALS['sat_mail'][0][2], $m);
    $token = $m[1] ?? '';
    $stored = $db->query("SELECT users_email_verify_token FROM `{$p}users` WHERE user_id = {$w}")->fetch_row()[0];
    sat_check($token !== '' && $stored === hash('sha256', $token), 'only the hash of the token is stored');
    sat_check(billing_verification_confirm($db, $p, str_repeat('a', 64)) === 0, 'a wrong token is refused');
    sat_check(billing_verification_confirm($db, $p, 'nonsense') === 0, 'a malformed token is refused');
    sat_check(billing_verification_confirm($db, $p, $token) === $w, 'the right token confirms the account');
    sat_check(billing_verification_confirm($db, $p, $token) === 0, 'a token works only once');
    sat_check(billing_order_guard($db, $p, $w, 1)['ok'], 'a confirmed account can order');
    billing_verification_send($db, $p, $w, 'fresh@example.test', 'fresh');
    preg_match('/token=([a-f0-9]{64})/', end($GLOBALS['sat_mail'])[2], $m);
    $db->query("UPDATE `{$p}users` SET users_email_verify_expires = NOW() - INTERVAL 1 MINUTE WHERE user_id = {$w}");
    sat_check(billing_verification_confirm($db, $p, $m[1]) === 0, 'an expired token is refused');
    sat_setting($db, $p, 'billing_email_verification', '0');
    sat_check(billing_order_guard($db, $p, $w, 1)['ok'], 'turning verification off lets waiting accounts order again');

    // --- One coupon use per account ---
    $db->query("INSERT INTO `{$p}billing_coupons` (coupon_id) VALUES (7)");
    sat_check(!billing_coupon_used_by_account($db, $p, 7, $u), 'an unused coupon is free to use');
    sat_check(billing_coupon_record_use($db, $p, 7, $u, 100), 'the first use is recorded');
    sat_check(billing_coupon_used_by_account($db, $p, 7, $u), 'the coupon is now used by that account');
    sat_check(!billing_coupon_used_by_account($db, $p, 7, $v), 'another account may still use it');
    sat_check(!billing_coupon_record_use($db, $p, 7, $u, 101), 'a second use by the same account is reported');
    sat_check((int)$db->query("SELECT current_uses FROM `{$p}billing_coupons` WHERE coupon_id = 7")->fetch_row()[0] === 2, 'every paid use is still counted');
    $coupon = array('coupon_id' => 7, 'is_active' => 1, 'discount_percent' => 10, 'game_filter_type' => 'all', 'game_filter_list' => '',
        'current_uses' => 0, 'max_uses' => null, 'expires' => null);
    $inv = array(array('invoice_id' => 1, 'home_cfg_id' => 1, 'total_due' => 10.0));
    $val = billing_coupon_validate_for_invoices($coupon, $inv, array(), $db, $p, $u);
    sat_check(!$val['valid'] && $val['reason'] === 'already_used', 'the cart refuses a coupon the account already used');
    $coupon['usage_type'] = 'permanent';
    sat_check(billing_coupon_validate_for_invoices($coupon, $inv, array(), $db, $p, $u)['valid'], 'a permanent coupon may be used again');
    $coupon['usage_type'] = 'one_time';
    sat_check(billing_coupon_validate_for_invoices($coupon, $inv, array(), $db, $p, $v)['valid'], 'another account may use the one-time coupon');

    // --- Rate limiter ---
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $allowed = 0;
    for ($i = 0; $i < 5; $i++) {
        if (billing_rate_allowed($db, $p, 'register_ip', billing_client_ip(), 3, 3600)) { $allowed++; }
    }
    sat_check($allowed === 3, 'three sign-ups per hour from one address are allowed, then refused');
    sat_check(billing_rate_allowed($db, $p, 'register_ip', '198.51.100.1', 3, 3600), 'another address has its own count');
    sat_check(billing_rate_allowed($db, $p, 'reset_ip', billing_client_ip(), 3, 3600), 'another bucket has its own count');
    $raw = $db->query("SELECT COUNT(*) FROM `{$p}billing_rate_limit` WHERE key_hash = '" . hash('sha256', '203.0.113.9') . "'")->fetch_row()[0];
    sat_check((int)$raw >= 1, 'addresses are stored hashed');
    for ($i = 0; $i < 5; $i++) {
        billing_rate_hit($db, $p, 'login_fail', '203.0.113.9|bob', 900);
    }
    sat_check(billing_rate_count($db, $p, 'login_fail', '203.0.113.9|bob', 900) === 5, 'failed sign-ins are counted per address and name');
    sat_check(billing_rate_count($db, $p, 'login_fail', '203.0.113.9|alice', 900) === 0, 'other names are not locked');

    // --- Turnstile ---
    $GLOBALS['billing_abuse_setting_cache'] = array();
    sat_check(billing_turnstile_passes($db, $p, function () { return '{"success":false}'; }), 'Turnstile passes everything while it has no keys');
    sat_check(billing_turnstile_widget($db, $p) === '', 'no widget is shown while it has no keys');
    sat_setting($db, $p, 'billing_turnstile_site_key', 'site');
    sat_setting($db, $p, 'billing_turnstile_secret_key', 'secret');
    $_POST = array();
    sat_check(!billing_turnstile_passes($db, $p, function () { return '{"success":true}'; }), 'a form without a Turnstile answer is refused');
    $_POST['cf-turnstile-response'] = 'tok';
    $sent = null;
    sat_check(billing_turnstile_passes($db, $p, function ($url, $fields) use (&$sent) { $sent = $fields; return '{"success":true}'; }), 'a good answer passes');
    sat_check(is_array($sent) && $sent['secret'] === 'secret' && $sent['response'] === 'tok', 'the secret and answer are sent to Cloudflare');
    sat_check(!billing_turnstile_passes($db, $p, function () { return '{"success":false}'; }), 'a bad answer is refused');
    sat_check(!billing_turnstile_passes($db, $p, function () { return ''; }), 'no reply from Cloudflare is refused');
    sat_check(strpos(billing_turnstile_widget($db, $p), 'data-sitekey="site"') !== false, 'the widget carries the site key');
} finally {
    foreach (array('users', 'settings', 'billing_orders', 'billing_invoices', 'billing_coupons', 'billing_coupon_redemptions', 'billing_rate_limit', 'billing_cancellation_requests') as $t) {
        $db->query("DROP TABLE IF EXISTS `{$p}{$t}`");
    }
}

echo "StorefrontAbuseMysqlTest: {$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);

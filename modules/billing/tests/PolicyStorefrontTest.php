<?php
/*
 * Storefront wording is generated from the configured policies, the settings save and load, and no hardcoded
 * refund or uptime claim is left in the storefront files. SQLite stand-in, no network.
 * Run: php modules/billing/tests/PolicyStorefrontTest.php
 */
require_once __DIR__ . '/policy_rerun.inc';
policy_test_rerun_without_mysqli(__FILE__);
require_once __DIR__ . '/policy_sqlite.inc';
require_once __DIR__ . '/../includes/brand.php';
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/website_homepage.php';
require_once __DIR__ . '/../includes/policy_store.php';

$p = 't_';
$db = new mysqli();
policy_test_schema($db, $p);
$GLOBALS['db'] = $db;
$GLOBALS['table_prefix'] = $p;

function ps_fill(string $text): string
{
    policy_store_current(true);
    return billing_placeholder_fill($text);
}

// ---- no saved settings: today's behaviour, and the wording says so
$settings = policy_store_settings($db, $p);
policy_check($settings === policy_defaults(), 'with no saved row the settings are the defaults');
policy_check(ps_fill('{refund_headline}') === 'Cancel any time', 'default headline matches the prorated rule');
policy_check(strpos(ps_fill('{refund_claim}'), 'first 30 days for a full refund') !== false, 'default claim states the 30-day full refund');
policy_check(ps_fill('{performance_claim}') === '', 'default promises no uptime');

// ---- saving a policy changes the wording, everywhere the placeholders are used
list($ok) = policy_store_save($db, $p, array('refund_preset' => 'guarantee_30', 'refund_auto' => '1', 'performance_preset' => 'auto', 'performance_target_pct' => '99.5'));
policy_check($ok, 'saving the policies works');
$saved = policy_store_settings($db, $p);
policy_check($saved['refund_preset'] === 'guarantee_30' && $saved['refund_auto'] === 1 && $saved['performance_preset'] === 'auto' && $saved['performance_target_pct'] === 99.5, 'the saved policies read back');
policy_check(ps_fill('{refund_headline_caps}') === '30-DAY MONEY-BACK GUARANTEE', 'a 30-day guarantee makes the homepage tile say so');
policy_check(strpos(ps_fill('{refund_claim}'), 'within 30 days') !== false, 'and the claim says 30 days');
policy_check(strpos(ps_fill('{performance_claim}'), '99.5%') !== false && strpos(ps_fill('{performance_claim}'), 'service time') !== false, 'the uptime sentence names the target and says service time');

list($ok) = policy_store_save($db, $p, array('refund_preset' => 'none', 'performance_preset' => 'none'));
policy_check(stripos(ps_fill('{refund_headline} {refund_claim}'), 'money-back') === false && stripos(ps_fill('{refund_headline} {refund_claim}'), 'full refund') === false, 'with "no refunds" the storefront does not promise a refund');
policy_check(ps_fill('{performance_claim}') === '', 'with "no guarantee" there is no uptime sentence');

list($ok) = policy_store_save($db, $p, array('refund_preset' => 'bogus', 'performance_preset' => 'bogus', 'performance_target_pct' => 'abc'));
$saved = policy_store_settings($db, $p);
policy_check($saved['refund_preset'] === 'prorated' && $saved['performance_preset'] === 'none', 'unknown presets from a form fall back to the defaults');
policy_check(count(rf_count($db, $p)) === 1, 'saving again reuses the one global settings row');

function rf_count(mysqli $db, string $p): array
{
    $rows = array();
    $result = $db->query("SELECT config_id FROM {$p}billing_config WHERE game_key IS NULL");
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

// ---- a new order gets a copy of the settings as they are now
policy_store_save($db, $p, array('refund_preset' => 'guarantee_14', 'refund_auto' => '0'));
$json = policy_store_new_snapshot_json($db, $p, strtotime('2026-12-01 10:00:00'));
policy_store_save($db, $p, array('refund_preset' => 'none'));
$snapshot = policy_snapshot_read($json);
policy_check($snapshot['refund']['preset'] === 'guarantee_14' && $snapshot['taken_at'] === '2026-12-01 10:00:00', 'the snapshot keeps the policy and the time it was taken, whatever is saved later');

// ---- the shipped storefront text uses the placeholders, not fixed claims
$homepage = billing_homepage_default_sections();
$benefit = null;
foreach ($homepage as $section) {
    if ($section['id'] === 'benefits') {
        $benefit = $section['items'][0];
    }
}
policy_check($benefit !== null && $benefit['title'] === '{refund_headline_caps}' && $benefit['text'] === '{refund_claim}', 'the homepage benefit tile is written from the refund policy');
$profile = require __DIR__ . '/../content/gameserverengine.php';
$trust = $profile['home']['trust'] ?? array();
$found = false;
foreach ($trust as $card) {
    if ($card['title'] === '{refund_headline}' && $card['text'] === '{refund_claim}') {
        $found = true;
    }
}
policy_check($found, 'the content profile trust card is written from the refund policy');

// ---- no hardcoded refund, guarantee or uptime claim in the storefront files
$root = dirname(__DIR__);
$files = array_merge(glob($root . '/*.php'), glob($root . '/content/*.php'), glob($root . '/includes/*.php'), glob($root . '/js/*.js'), glob($root . '/css/*.css'));
$allowed = array('policies.php', 'policy_store.php', 'cancellation_flow.php', 'compensation.php', 'website_placeholders.php', 'stripe_billing.php', 'website_product.php', 'website_seo.php', 'website_product_admin.php');
$claim = '/money-back|money back|full refund within|no questions asked|uptime guarantee|99\.9+\s*%|100\s*% uptime|guaranteed uptime|\bSLA\b/i';
$offenders = array();
foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $allowed, true) || strpos($name, 'admin_') === 0 || strpos($file, '/data/') !== false) {
        continue;
    }
    if (preg_match($claim, (string)file_get_contents($file))) {
        $offenders[] = $name;
    }
}
policy_check($offenders === array(), 'no hardcoded refund or uptime claim in the storefront files' . ($offenders ? ': ' . implode(', ', $offenders) : ''));

policy_finish();

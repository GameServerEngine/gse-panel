<?php
/*
 * Cost, price and margin rules (spec sections 10 and 13) and the proof that private financial data stays private.
 * No database. Run: php modules/billing/tests/CostModelTest.php
 */
require_once __DIR__ . '/../includes/cost_model.php';
require_once __DIR__ . '/../includes/cost_store.php';

$failures = 0;
function cost_check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

function cost_near($a, $b): bool
{
    return $a !== null && abs($a - $b) < 0.005;
}

// ---- price = cost / (1 - margin): the spec examples at 67%, no extra fees
foreach (array(1 => 3.03, 5 => 15.15, 10 => 30.30, 50 => 151.52) as $cost => $expected) {
    $price = cost_model_price($cost, 0, 67, 0);
    cost_check($price['ok'] && cost_near($price['price'], $expected), "cost $cost gives price $expected");
}

// ---- cost per occupied instance
$one = cost_model_cost_per_instance(50, 1, 75);
cost_check(cost_near($one['cost'], 66.67), 'a 50 machine with 1 instance at 75% costs 66.67 per occupied instance');
$price = cost_model_price($one['cost'], 0, 67, 0);
cost_check(abs($price['price'] - 202.02) < 0.01, 'and sells for about 202.02');
$twenty = cost_model_cost_per_instance(50, 20, 75);
cost_check(cost_near($twenty['cost'], 3.33) && $twenty['occupied'] == 15, '50 with 20 instances at 75% is 3.33 for 15 occupied');

// ---- unknown cost and zero capacity
$none = cost_model_cost_per_instance(null, 10, 75);
cost_check($none['status'] === 'cost_not_configured' && $none['message'] === 'Cost Not Configured' && $none['cost'] === null, 'unknown cost reads Cost Not Configured');
$zero = cost_model_cost_per_instance(50, 0, 75);
cost_check($zero['status'] === 'insufficient_capacity' && $zero['message'] === 'Incompatible or insufficient capacity', 'capacity 0 reads incompatible or insufficient capacity');
cost_check(cost_model_cost_per_instance(0.0, 10, 75)['cost'] === 0.0, 'a cost of exactly 0 is a real cost, not unknown');
cost_check(cost_model_cost_per_instance(50, 10, 0)['status'] === 'bad_occupancy', 'occupancy 0 is rejected');

// ---- invalid denominators
cost_check(!cost_model_price(10, 0, 100, 0)['ok'], 'margin 100% is rejected');
cost_check(!cost_model_price(10, 0, 70, 30)['ok'], 'margin + fee = 100% is rejected');
cost_check(!cost_model_price(10, 0, 80, 30)['ok'], 'margin + fee above 100% is rejected');
cost_check(cost_near(cost_model_price(10, 1, 60, 3)['price'], 11 / 0.37), 'price = (cost + fixed fees) / (1 - margin - fee rate)');

// ---- margin versus markup
cost_check(abs(cost_model_markup_pct(67) - 203.03) < 0.01, 'a 67% margin is a 203.03% markup, not 67%');
cost_check(abs(cost_model_margin_from_markup(100) - 50) < 0.001, 'a 100% markup is a 50% margin');
cost_check(cost_model_markup_pct(100) === null, 'a 100% margin has no markup');

// ---- infrastructure-only margin versus margin with the configured extra costs
$settings = array('fee_pct' => 3, 'fixed_fee' => 0.30, 'support_allowance' => 1.0, 'extra_cost' => 0.7);
$margins = cost_model_margins(30.30, 10.0, $settings);
cost_check(abs($margins['infrastructure_margin_pct'] - 66.997) < 0.01, 'infrastructure-only margin ignores fees and extras');
cost_check(abs($margins['contribution'] - (30.30 - 10 - 0.909 - 2.0)) < 0.001, 'contribution subtracts the fee rate, fixed fee, support and extra cost');
cost_check($margins['full_margin_pct'] < $margins['infrastructure_margin_pct'], 'the margin with extra costs is lower');
cost_check(cost_model_margins(0, 10, $settings)['full_margin_pct'] === null, 'no price, no margin');

// ---- the whole summary
$sum = cost_model_summary(50, 20, array('margin_pct' => 67, 'occupancy_pct' => 75), null);
cost_check($sum['status'] === 'ok' && cost_near($sum['cost_per_instance'], 3.33) && cost_near($sum['suggested_price'], 10.10), 'summary: 50 / 20 at 75% / 67%');
cost_check(cost_model_summary(null, 20, array('margin_pct' => 67, 'occupancy_pct' => 75))['message'] === 'Cost Not Configured', 'summary: unknown cost');
cost_check(cost_model_summary(50, 20, array('margin_pct' => 70, 'occupancy_pct' => 75, 'fee_pct' => 30))['status'] === 'bad_margin', 'summary: impossible margin');

// ---- total monthly operating cost of an agent: unknown stays unknown
cost_check(cost_model_agent_total(array()) === null, 'no cost at all is unknown, not 0');
cost_check(cost_model_agent_total(array('licensing_cost' => 5.0)) === null, 'a licence alone does not make the machine cost known');
cost_check(cost_model_agent_total(array('monthly_cost' => 50.0, 'licensing_cost' => 5.0, 'backup_cost' => 2.5, 'other_cost' => null)) === 57.5, 'the total adds the known parts');
cost_check(cost_model_agent_total(array('hardware_cost' => 30.0, 'other_cost' => 4.0)) === 34.0, 'owned hardware allocation counts as the machine cost');

// ---- inheritance: most specific first, unset inherits, source is shown
$layers = array(
    array('source' => 'Game-agent override', 'values' => array('margin_pct' => null)),
    array('source' => 'Game override', 'values' => array('margin_pct' => 80.0, 'currency' => null)),
    array('source' => 'Pricing group override', 'values' => array('margin_pct' => 70.0, 'fee_pct' => 2.9)),
    array('source' => 'Global setting', 'values' => array('margin_pct' => 60.0, 'occupancy_pct' => 50.0)),
);
cost_check(cost_model_resolve($layers, 'margin_pct') === array('value' => 80.0, 'source' => 'Game override'), 'game override beats group and global; empty game-agent inherits');
cost_check(cost_model_resolve($layers, 'fee_pct')['source'] === 'Pricing group override', 'a value set only on the group comes from the group');
cost_check(cost_model_resolve($layers, 'occupancy_pct')['source'] === 'Global setting', 'a value set only globally comes from global');
cost_check(cost_model_resolve($layers, 'currency') === array('value' => 'USD', 'source' => 'Built-in default'), 'nothing set: built-in default');
cost_check(cost_model_resolve(array(), 'margin_pct') === array('value' => 67.0, 'source' => 'Built-in default'), 'the default margin is 67%');
cost_check(cost_model_resolve(array(), 'occupancy_pct')['value'] === 75.0, 'the default occupancy is 75%');
cost_check(cost_model_resolve(array(), 'support_allowance') === array('value' => null, 'source' => 'Not set'), 'optional settings are not set by default');

// ---- form parsing: blank is unknown, bad input is refused
list($values, $error) = cost_store_read_agent_post(array('cost_monthly_cost' => '50', 'cost_licensing_cost' => '', 'cost_currency' => 'usd', 'cost_occupancy' => ''));
cost_check($error === '' && $values['monthly_cost'] === 50.0 && $values['licensing_cost'] === null && $values['currency'] === 'USD' && $values['occupancy_pct'] === null, 'agent form: blank stays null');
cost_check(cost_store_read_agent_post(array('cost_monthly_cost' => '-1'))[1] !== '', 'agent form: negative cost refused');
cost_check(cost_store_read_agent_post(array('cost_occupancy' => '150'))[1] !== '', 'agent form: occupancy above 100 refused');
cost_check(cost_store_read_agent_post(array('cost_currency' => 'dollars'))[1] !== '', 'agent form: bad currency refused');
list($values, $error) = cost_store_read_settings_post(array('fin_margin_pct' => '70', 'fin_fee_pct' => '2.9'), 'fin_');
cost_check($error === '' && $values['margin_pct'] === 70.0 && $values['occupancy_pct'] === null, 'settings form: blank inherits (null)');
cost_check(cost_store_read_settings_post(array('fin_margin_pct' => '70', 'fin_fee_pct' => '30'), 'fin_')[1] !== '', 'settings form: margin + fee of 100 refused');

// ---- PRIVACY: private financial data never reaches renter pages, the storefront or public exports
$root = dirname(__DIR__, 3);
$private = '/cost_model|cost_store|cost_view|agent_costs|fin_margin_pct|fin_occupancy_pct|fin_fee_pct|fin_fixed_fee|fin_support_allowance|fin_extra_cost|Total monthly operating cost|capacity_money|price_assign|price_group|price_change_log|bulk_actions|bulk_post|bulk_view/';
$mayUse = array('cost_model.php', 'cost_store.php', 'cost_view.php', 'admin_catalog.php', 'module.php', 'catalog_admin.php',
    // Game Catalog bulk actions, pricing groups and Assign Prices: administrators only
    'price_groups.php', 'price_group_store.php', 'price_assign.php', 'price_assign_store.php', 'bulk_actions.php', 'bulk_actions_store.php', 'bulk_post.php', 'bulk_view.php',
    // Hardware classes: administrators only (applies a class by copying offers through the bulk actions)
    'hardware_class.php');
$leaks = array();
$files = array_merge(glob($root . '/modules/billing/*.php'), glob($root . '/modules/billing/includes/*.php'), array($root . '/tools/export_public_resources.php'));
foreach ($files as $file) {
    $isAdminPage = strpos(basename($file), 'admin_') === 0 || basename($file) === 'panel_admin.php';
    if ($isAdminPage || in_array(basename($file), $mayUse, true)) {
        continue;
    }
    if (preg_match($private, (string)file_get_contents($file))) {
        $leaks[] = basename($file);
    }
}
cost_check($leaks === array(), 'no renter, storefront or export file mentions private financial code or tables' . ($leaks ? ': ' . implode(', ', $leaks) : ''));

$out = sys_get_temp_dir() . '/public_resources_' . getmypid() . '.js';
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/export_public_resources.php') . ' ' . escapeshellarg($out) . ' 2>&1', $lines, $code);
$export = is_file($out) ? (string)file_get_contents($out) : '';
@unlink($out);
cost_check($code === 0 && strlen($export) > 1000, 'the public export was generated');
cost_check(!preg_match('/monthly_cost|hardware_cost|licensing_cost|backup_cost|operating cost|margin|occupancy|fin_|agent_costs/i', $export), 'the public export has no cost, margin or occupancy');

echo $failures === 0 ? "CostModelTest passed\n" : "CostModelTest FAILED: $failures\n";
exit($failures === 0 ? 0 : 1);

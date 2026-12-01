<?php
/*
 * Pricing group rules (spec section 14). No database.
 * Run: php modules/billing/tests/PriceGroupsTest.php
 */
require_once __DIR__ . '/../includes/game_profiles.php';
require_once __DIR__ . '/../includes/placement_estimate.php';
require_once __DIR__ . '/../includes/cost_model.php';
require_once __DIR__ . '/../includes/price_groups.php';

$failures = 0;
function pg_check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

$groups = array();
foreach (price_group_builtin_rows() as $i => $row) {
    $row['group_id'] = $i + 1;
    $row['sort_order'] = ($i + 1) * 10;
    foreach (array_keys(price_group_price_fields()) as $field) {
        $row[$field] = null;
    }
    $row['margin_pct'] = null;
    $groups[] = $row;
}
$settings = cost_model_defaults();

// ---- the six starting groups
$names = array_column($groups, 'name');
pg_check($names === array('Classic', 'Lightweight', 'Standard', 'Advanced', 'Heavy', 'Intensive'), 'six starting groups in order');

// ---- classification from the effective resource profile
function pg_group_of(string $gameKey, array $groups, ?array $manual = null): string
{
    $demand = price_group_demand_of_game($gameKey, $manual, null, null);
    return price_group_classify($demand, $groups)['name'];
}
pg_check(pg_group_of('teamspeak3', $groups) === 'Classic', 'a voice server is Classic');
pg_check(pg_group_of('cstrike', $groups) === 'Classic', 'Counter-Strike 1.6 (goldsrc) is Classic');
pg_check(pg_group_of('csgo', $groups) === 'Standard', 'CS:GO is Standard');
pg_check(pg_group_of('rust', $groups) === 'Heavy', 'Rust is Heavy');
// An administrator's manual requirement changes the group: classification uses the EFFECTIVE profile.
$manual = array('mode' => 'manual', 'ram_base_mb' => 30000, 'ram_slot_mb' => 100, 'cpu_base' => 4, 'cpu_slot' => 0.2, 'disk_gb' => 300);
pg_check(pg_group_of('cstrike', $groups, $manual) === 'Intensive', 'a manual requirement moves the game to a bigger group');
// Bigger than every group: the last group.
pg_check(price_group_classify(array('ram_mb' => 1e9, 'cpu' => 1e6, 'disk_gb' => 1e9), $groups)['name'] === 'Intensive', 'a game bigger than every group goes to the last group');
// One resource over the limit is enough to move up (disk here).
$small = array('ram_mb' => 100, 'cpu' => 0.1, 'disk_gb' => 6);
pg_check(price_group_classify($small, $groups)['name'] === 'Lightweight', 'every resource must fit: 6 GB disk does not fit Classic');

// ---- manual assignment wins, an unknown group id is ignored
$demand = price_group_demand_of_game('teamspeak3', null, null, null);
$found = price_group_for_game('teamspeak3', $demand, $groups, array('teamspeak3' => 5));
pg_check($found['manual'] && $found['group']['name'] === 'Heavy', 'a manual assignment wins over the profile');
$found = price_group_for_game('teamspeak3', $demand, $groups, array('teamspeak3' => 99));
pg_check(!$found['manual'] && $found['group']['name'] === 'Classic', 'a manual assignment to a deleted group falls back to automatic');

// ---- defaults for all three methods, from the formula and not hard-coded
$defaults = price_group_defaults($groups[0], $settings);
pg_check($defaults['per_slot_price'] === 0.47 && $defaults['base_slots'] === 10 && $defaults['base_price'] > 0 && $defaults['extra_price'] > 0, 'Classic has per-slot and base-plus-extra defaults');
pg_check($defaults['tier_small'] > 0 && $defaults['tier_small'] < $defaults['tier_medium'] && $defaults['tier_medium'] < $defaults['tier_large'] && $defaults['tier_large'] < $defaults['tier_full'], 'tier defaults grow with size');
$previous = 0.0;
$growing = true;
foreach ($groups as $group) {
    $perSlot = price_group_defaults($group, $settings)['per_slot_price'];
    $growing = $growing && $perSlot > $previous;
    $previous = $perSlot;
}
pg_check($growing, 'a heavier group costs more per slot');

// The formula follows the margin: a lower margin gives a lower price.
$low = $settings;
$low['margin_pct'] = 50.0;
pg_check(price_group_defaults($groups[2], $low)['per_slot_price'] < price_group_defaults($groups[2], $settings)['per_slot_price'], 'a lower target margin lowers the inherited price');
// Price = cost / (1 - margin): check the Classic per-slot number by hand. Share = max(0.513 GB/256, 0.5 cores/64, 5/8000) = 0.5/64.
$expected = round(((300.0 * (0.5 / 64) / 0.75) / 0.33) / 20, 2);
pg_check(abs($defaults['per_slot_price'] - $expected) < 0.0001, 'per-slot default = cost / (1 - margin) worked out by hand');
// A margin the cost model rejects gives no price (never a made-up one).
$bad = $settings;
$bad['margin_pct'] = 100.0;
pg_check(price_group_defaults($groups[0], $bad)['per_slot_price'] === null, 'an impossible margin gives no default price');

// ---- own values override, empty ones inherit, restore goes back to the formula
$own = $groups[0];
$own['per_slot_price'] = '0.80';
$own['tier_full'] = '40.00';
$effective = price_group_effective($own, $settings);
pg_check($effective['per_slot_price']['value'] === 0.8 && $effective['per_slot_price']['source'] === 'Group override', 'a group price overrides the formula');
pg_check($effective['base_price']['source'] === 'Formula' && $effective['base_price']['value'] === $defaults['base_price'], 'an empty group price inherits the formula');
$restored = $own;
foreach (array_keys(price_group_price_fields()) as $field) {
    $restored[$field] = null;
}
pg_check(price_group_effective($restored, $settings)['per_slot_price']['value'] === $defaults['per_slot_price'], 'restore inherited defaults returns the formula price');

// ---- tier price for an offer: formula at the tier's own slot count, or the group's price scaled
pg_check(price_group_tier_price($groups[0], 'medium', 20, $settings) === $defaults['tier_medium'], 'inherited tier price = formula at the tier size');
pg_check(price_group_tier_price($own, 'full', 40, $settings) === 20.0, 'an own tier price is scaled by slots (40 of 80 slots = half)');

// ---- editing a group: thresholds and prices are validated, empty prices inherit
$post = array('name' => 'Heavy Plus', 'ram_base_mb' => '6000', 'ram_slot_mb' => '200', 'cpu_base' => '2', 'cpu_slot' => '0.1', 'disk_gb' => '120',
    'margin_pct' => '55', 'per_slot_price' => '', 'base_slots' => '12', 'base_price' => '9.5');
$read = price_group_read_post($post);
pg_check($read['ok'] && $read['values']['margin_pct'] === 55.0 && $read['values']['per_slot_price'] === null && $read['values']['base_slots'] === 12, 'a valid group is read; empty fields inherit');
pg_check(!price_group_read_post(array_merge($post, array('name' => '')))['ok'], 'a group needs a name');
pg_check(!price_group_read_post(array_merge($post, array('margin_pct' => '100')))['ok'], 'a margin of 100% is refused');
pg_check(!price_group_read_post(array_merge($post, array('base_price' => '-1')))['ok'], 'a negative price is refused');
pg_check(!price_group_read_post(array_merge($post, array('ram_base_mb' => 'abc')))['ok'], 'a threshold must be a number');

exit($failures ? 1 : 0);

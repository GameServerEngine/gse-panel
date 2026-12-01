<?php
/*
 * Assign Prices rules (spec sections 15 and 16). No database.
 * Run: php modules/billing/tests/PriceAssignTest.php
 */
require_once __DIR__ . '/../includes/game_profiles.php';
require_once __DIR__ . '/../includes/placement_estimate.php';
require_once __DIR__ . '/../includes/price_assign.php';

$failures = 0;
function pa_check(bool $ok, string $name): void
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
    $row['margin_pct'] = null;
    foreach (array_keys(price_group_price_fields()) as $field) {
        $row[$field] = null;
    }
    $groups[$row['name']] = $row;
}
$settings = cost_model_defaults();

function pa_offer(array $over = array()): array
{
    return array_merge(array(
        'offer_id' => 1, 'remote_server_id' => 1, 'enabled' => 1, 'pricing_mode' => 'per_slot', 'slot_min_qty' => 1, 'slot_max_qty' => 100,
        'per_slot_price_monthly' => 0, 'base_slots' => 0, 'base_price_monthly' => 0, 'extra_price_per_slot_monthly' => 0, 'tiers' => array(),
    ), $over);
}

function pa_game(array $groups, array $settings, array $over = array()): array
{
    $group = $groups['Standard'];
    return array_merge(array(
        'home_cfg_id' => 7, 'name' => 'Test Game', 'config_ok' => true, 'group' => $group, 'group_manual' => false, 'settings' => $settings,
        'offers' => array(pa_offer()), 'last_assigned' => array(), 'competitor' => null, 'discount_pct' => 0,
        // generic cost of a server of that size on the reference machine
        'cost_for' => function (array $offer, int $slots) use ($group, $settings): ?float {
            return price_group_formula_cost($group, $slots, $settings);
        },
    ), $over);
}

function pa_find(array $changes, string $label): array
{
    foreach ($changes as $change) {
        if ($change['field'] === $label) {
            return $change;
        }
    }
    return array();
}

// ---- all three pricing methods are populated; the saved method is not touched
$changes = price_assign_changes(pa_game($groups, $settings), 'missing');
$fields = array_column($changes, 'field');
pa_check(count($changes) === 8 && in_array('Per-slot price', $fields, true) && in_array('Base plus extra: base price', $fields, true) && in_array('Tier Full price', $fields, true), 'per-slot, base-plus-extra and all four tiers are proposed');
pa_check(!in_array('Pricing method', $fields, true) && strpos(json_encode($changes), 'pricing_mode') === false, 'the pricing method is never part of the changes');
pa_check(pa_find($changes, 'Per-slot price')['status'] === 'will_change' && pa_find($changes, 'Per-slot price')['checked'], 'a missing price is proposed and ticked');
$first = pa_find($changes, 'Per-slot price');
pa_check(isset($first['extra']['warnings'], $first['extra']['cost'], $first['extra']['margin'], $first['extra']['competitor'], $first['extra']['group']), 'the preview has group, cost, margin, competitor and warnings');

// ---- overwrite modes
$custom = pa_game($groups, $settings, array('offers' => array(pa_offer(array('per_slot_price_monthly' => 0.40, 'base_price_monthly' => 9.99)))));
$changes = price_assign_changes($custom, 'missing');
pa_check(pa_find($changes, 'Per-slot price')['status'] === 'unchanged' && pa_find($changes, 'Base plus extra: base price')['status'] === 'unchanged', 'missing-only keeps every price that is already set');
pa_check(pa_find($changes, 'Tier Small price')['status'] === 'will_change', 'missing-only still fills the missing tier price');
$changes = price_assign_changes($custom, 'inherited');
pa_check(pa_find($changes, 'Per-slot price')['status'] === 'unchanged' && strpos(pa_find($changes, 'Per-slot price')['reason'], 'custom') !== false, 'inherited mode keeps a hand-made price');
$changes = price_assign_changes($custom, 'custom');
$row = pa_find($changes, 'Per-slot price');
pa_check($row['status'] === 'will_change' && $row['override'] === 'protected' && !$row['checked'], 'custom mode includes a hand-made price but leaves it unticked');

// a price equal to what Assign Prices saved last time is inherited, not custom
$assigned = pa_game($groups, $settings, array('offers' => array(pa_offer(array('per_slot_price_monthly' => 0.40))), 'last_assigned' => array('per_slot' => 0.40)));
$row = pa_find(price_assign_changes($assigned, 'inherited'), 'Per-slot price');
pa_check($row['status'] === 'will_change' && $row['override'] === 'inherited' && $row['checked'], 'a price that Assign Prices set earlier is refreshed in inherited mode');
// offers with different prices count as hand-made
$mixed = pa_game($groups, $settings, array('offers' => array(pa_offer(array('per_slot_price_monthly' => 0.40)), pa_offer(array('remote_server_id' => 2, 'per_slot_price_monthly' => 0.55)))));
$row = pa_find(price_assign_changes($mixed, 'custom'), 'Per-slot price');
pa_check(strpos($row['existing'], 'mixed') === 0 && $row['override'] === 'protected', 'different prices on different agents are shown as mixed and protected');

// ---- unknown modes fall back to the safe one
pa_check(price_assign_mode_name('everything') === 'missing', 'an unknown overwrite mode means missing-only');

// ---- fixed-cost-aware per-slot price
$heavy = $groups['Heavy'];
list($wide) = price_assign_per_slot($heavy, 1, 100, $settings);
list($narrow) = price_assign_per_slot($heavy, 1, 10, $settings);
pa_check($narrow > $wide, 'a game that sells at most 10 slots is priced per slot from a 10-slot order (fixed cost spread over fewer slots)');
$group = $groups['Heavy'];
$heavyGame = pa_game($groups, $settings, array('group' => $group, 'offers' => array(pa_offer()),
    'cost_for' => function (array $offer, int $slots) use ($group, $settings): ?float {
        return price_group_formula_cost($group, $slots, $settings);
    }));
$warnings = price_assign_changes($heavyGame, 'missing')[0]['extra']['warnings'];
pa_check(strpos($warnings, 'Below estimated cost: Minimum order') !== false, 'a 6 GB game with a one-slot minimum warns that the minimum order does not cover its cost');
// the group's own per-slot price is used as it is
$own = $groups['Standard'];
$own['per_slot_price'] = '0.65';
list($ownPrice, $ownSource) = price_assign_per_slot($own, 1, 100, $settings);
pa_check($ownPrice === 0.65 && $ownSource === 'Group override', 'a group per-slot price is used as typed');

// ---- orders use the existing checkout price calculation
$offer = pa_offer(array('pricing_mode' => 'base_plus_extra', 'slot_min_qty' => 5, 'slot_max_qty' => 50));
$values = array('per_slot' => 1.0, 'base_slots' => 10, 'base_price' => 12.0, 'extra_price' => 0.5);
$orders = price_assign_orders($offer, $values, function () { return null; }, 20);
pa_check($orders[0]['slots'] === 5 && $orders[0]['revenue'] === 12.0, 'minimum order of a base-plus-extra offer: the base price');
pa_check($orders[1]['slots'] === 20 && $orders[1]['revenue'] === 17.0 && $orders[1]['discounted'] === 13.6, 'typical order = base + extra slots, with the period discount applied');
pa_check($orders[2]['slots'] === 50 && $orders[2]['revenue'] === 32.0, 'maximum order uses all slots');
$tierOffer = pa_offer(array('pricing_mode' => 'tiers', 'slot_max_qty' => 100, 'tiers' => array(
    'small' => array('slot_count' => 25, 'price_monthly' => 10), 'medium' => array('slot_count' => 50, 'price_monthly' => 18),
    'large' => array('slot_count' => 75, 'price_monthly' => 25), 'full' => array('slot_count' => 100, 'price_monthly' => 30))));
$orders = price_assign_orders($tierOffer, array('tier_small' => 11.0), function () { return 5.0; }, 0);
pa_check($orders[0]['revenue'] === 11.0 && $orders[1]['revenue'] === 18.0 && $orders[2]['revenue'] === 30.0, 'a tier offer is evaluated by its tiers (small, medium, full)');
pa_check($orders[0]['margin_pct'] === 54.55, 'margin = (revenue - cost) / revenue');

// ---- warnings keep three kinds apart and never block
$orders = array(
    array('label' => 'Typical order', 'slots' => 20, 'revenue' => 10.0, 'discounted' => 9.0, 'cost' => 12.0, 'margin_pct' => -20.0, 'problem' => ''),
);
$w = price_assign_warnings($orders, array('margin_pct' => 67.0), null, 0.5);
pa_check(count($w) === 1 && strpos($w[0], 'Below estimated cost') === 0, 'revenue below cost is its own warning');
$orders[0] = array('label' => 'Typical order', 'slots' => 20, 'revenue' => 20.0, 'discounted' => 18.0, 'cost' => 10.0, 'margin_pct' => 50.0, 'problem' => '');
$w = price_assign_warnings($orders, array('margin_pct' => 67.0), null, 1.0);
pa_check(count($w) === 1 && strpos($w[0], 'Below target margin') === 0, 'margin under the target is its own warning');
$orders[0]['discounted'] = 8.0;
$w = price_assign_warnings($orders, array('margin_pct' => 67.0), null, 1.0);
pa_check(strpos($w[0], 'largest period discount') !== false, 'a discount that makes the rental unprofitable is flagged');
$orders[0]['cost'] = null;
$orders[0]['margin_pct'] = null;
$w = price_assign_warnings($orders, array('margin_pct' => 67.0), null, 1.0);
pa_check(count($w) === 1 && strpos($w[0], 'Unknown cost') === 0, 'a missing cost is an unknown-cost warning, not a below-cost one');

// ---- competitors are information only
$range = array('count' => 3, 'lowest' => 0.20, 'typical' => 0.30, 'highest' => 0.50);
$beaten = pa_game($groups, $settings, array('competitor' => $range));
$changes = price_assign_changes($beaten, 'missing');
$perSlot = pa_find($changes, 'Per-slot price');
$proposed = (float)$perSlot['proposed'];
pa_check($proposed > 0.20 && strpos($perSlot['extra']['warnings'], 'Information: a comparable competitor') !== false, 'a cheaper competitor is shown as information and our price is not lowered to it');
pa_check(strpos($perSlot['extra']['competitor'], '0.20 to 0.50') === 0, 'the competitor range is shown');
$costBelow = pa_game($groups, $settings, array('competitor' => array('count' => 1, 'lowest' => 0.01, 'typical' => 0.01, 'highest' => 0.01)));
pa_check((float)pa_find(price_assign_changes($costBelow, 'missing'), 'Per-slot price')['proposed'] === $proposed, 'the proposed price does not depend on competitor prices');

// ---- blocked cases
$none = pa_game($groups, $settings, array('offers' => array()));
$changes = price_assign_changes($none, 'missing');
pa_check(count($changes) === 1 && $changes[0]['status'] === 'blocked' && strpos($changes[0]['blocked_reason'], 'Assign All Agents') !== false, 'a game with no agent is blocked');
$removed = pa_game($groups, $settings, array('config_ok' => false));
pa_check(price_assign_changes($removed, 'missing')[0]['status'] === 'blocked', 'a game whose configuration was removed is blocked');
$badMargin = $settings;
$badMargin['margin_pct'] = 100.0;
$changes = price_assign_changes(pa_game($groups, $badMargin), 'missing');
pa_check(pa_find($changes, 'Per-slot price')['status'] === 'blocked', 'a price that cannot be worked out is blocked, not guessed');
$narrowOffer = pa_game($groups, $settings, array('offers' => array(pa_offer(array('slot_min_qty' => 1, 'slot_max_qty' => 5)))));
pa_check(pa_find(price_assign_changes($narrowOffer, 'missing'), 'Base plus extra: included slots')['status'] === 'will_change', 'included slots are moved inside the offer range');

// ---- the code never touches orders, subscriptions or invoices
// Every table the Assign Prices code writes to is on this list.
$source = file_get_contents(__DIR__ . '/../includes/price_assign.php') . file_get_contents(__DIR__ . '/../includes/price_assign_store.php');
preg_match_all('/(?:UPDATE|INSERT INTO|DELETE FROM|REPLACE INTO)\s+`\{\$prefix\}(\w+)`/', $source, $written);
$allowed = array('catalog_offer', 'catalog_tier', 'price_change_log');
pa_check($written[1] !== array() && array_diff(array_unique($written[1]), $allowed) === array(), 'Assign Prices writes only offers, tiers and its own log (never orders, subscriptions or invoices)');
// And it does not read them either.
$code = '';
foreach (token_get_all($source) as $token) {
    if (is_array($token) && !in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
        $code .= $token[1];
    }
}
pa_check(preg_match('/catalog_order|invoice|subscription|billing_orders/i', $code) === 0, 'Assign Prices code never mentions orders, subscriptions or invoices');

exit($failures ? 1 : 0);

<?php
/*
 * Game Catalog bulk actions (spec sections 19 and 20): Assign All Agents, Remove Unsupported OS, Enable and Disable Sale,
 * Evaluate Resources, Check Competitors. No database, no network.
 * Run: php modules/billing/tests/BulkActionsTest.php
 */
require_once __DIR__ . '/../includes/bulk_actions.php';

$failures = 0;
function ba_check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

function ba_agent(int $id, string $os, int $install = 1): array
{
    return array('remote_server_id' => $id, 'remote_server_name' => 'agent' . $id, 'server_os' => $os, 'install_enabled' => $install);
}

function ba_offer(int $agent, int $enabled, float $price = 0.5, array $over = array()): array
{
    return array_merge(array('offer_id' => $agent, 'remote_server_id' => $agent, 'enabled' => $enabled, 'pricing_mode' => 'per_slot',
        'slot_min_qty' => 1, 'slot_max_qty' => 50, 'per_slot_price_monthly' => $price, 'base_slots' => 0, 'base_price_monthly' => 0, 'tiers' => array()), $over);
}

function ba_game(array $offers, array $os = array('linux'), bool $configOk = true): array
{
    $byAgent = array();
    foreach ($offers as $offer) {
        $byAgent[$offer['remote_server_id']] = $offer;
    }
    return array('home_cfg_id' => 5, 'name' => 'Urban Terror', 'config_ok' => $configOk, 'game_os' => $os, 'offers' => $byAgent);
}

function ba_find(array $changes, string $field): array
{
    foreach ($changes as $change) {
        if ($change['field'] === $field) {
            return $change;
        }
    }
    return array();
}

$linux = ba_agent(1, 'linux');
$windows = ba_agent(2, 'windows');
$unknown = ba_agent(3, '');
$noInstall = ba_agent(4, 'linux', 0);
$agents = array($linux, $windows, $unknown, $noInstall, ba_agent(5, 'linux'));

// ---- Assign All Agents / new agent inheritance
$game = ba_game(array(ba_offer(1, 1)));
$changes = bulk_assign_agent_changes($game, $agents);
ba_check(ba_find($changes, 'Sell on agent5 (#5)')['status'] === 'will_change', 'a new compatible agent gets the game');
ba_check(ba_find($changes, 'Sell on agent1 (#1)')['status'] === 'unchanged', 'an agent that already has the game is left alone');
ba_check(ba_find($changes, 'Sell on agent2 (#2)')['status'] === 'blocked' && strpos(ba_find($changes, 'Sell on agent2 (#2)')['blocked_reason'], 'does not support Windows') !== false, 'a Windows agent is blocked for a Linux-only game');
ba_check(ba_find($changes, 'Sell on agent3 (#3)')['status'] === 'blocked' && strpos(ba_find($changes, 'Sell on agent3 (#3)')['blocked_reason'], 'not known') !== false, 'an agent with an unknown OS stays unavailable');
ba_check(ba_find($changes, 'Sell on agent4 (#4)')['status'] === 'blocked' && strpos(ba_find($changes, 'Sell on agent4 (#4)')['blocked_reason'], 'Installation is switched off') !== false, 'an agent with installation switched off is respected');

// exclusions and disabled games are never reactivated
$excluded = ba_game(array(ba_offer(1, 1), ba_offer(5, 0)));
$row = ba_find(bulk_assign_agent_changes($excluded, $agents), 'Sell on agent5 (#5)');
ba_check($row['status'] === 'unchanged' && $row['existing'] === 'off' && $row['override'] === 'protected', 'an agent the administrator switched off stays excluded');
$disabled = ba_game(array(ba_offer(1, 0)));
$changes = bulk_assign_agent_changes($disabled, $agents);
ba_check(count($changes) === 1 && $changes[0]['status'] === 'blocked' && strpos($changes[0]['blocked_reason'], 'commercially disabled') !== false, 'a commercially disabled game is not reactivated or given new agents');
$draft = ba_game(array());
ba_check(bulk_assign_agent_changes($draft, $agents)[0]['status'] === 'blocked', 'a game that was never enabled is not given agents');
$unpriced = ba_game(array(ba_offer(1, 1, 0.0)));
$row = ba_find(bulk_assign_agent_changes($unpriced, $agents), 'Sell on agent5 (#5)');
ba_check($row['status'] === 'blocked' && strpos($row['blocked_reason'], 'no price') !== false, 'an unpriced game is not made available');
ba_check(bulk_offer_priced(ba_offer(1, 1, 0.5, array('pricing_mode' => 'tiers'))) === false, 'a tiers offer without tier prices is unpriced');
$tierOffer = ba_offer(1, 1, 0.0, array('pricing_mode' => 'tiers', 'tiers' => array('small' => array('price_monthly' => 5), 'medium' => array('price_monthly' => 9), 'large' => array('price_monthly' => 12), 'full' => array('price_monthly' => 15))));
ba_check(bulk_offer_priced($tierOffer), 'a tiers offer with all four tier prices is priced');
$removedConfig = ba_game(array(ba_offer(1, 1)), array('linux'), false);
ba_check(ba_find(bulk_assign_agent_changes($removedConfig, $agents), 'Sell on agent5 (#5)')['status'] === 'blocked', 'a game whose configuration was removed is not given new agents');

// ---- Remove Unsupported OS
$mixed = ba_game(array(ba_offer(1, 1), ba_offer(2, 1), ba_offer(3, 1), ba_offer(5, 0)));
$changes = bulk_unsupported_os_changes($mixed, $agents);
$win = ba_find($changes, 'Sell on agent2 (#2)');
ba_check($win['status'] === 'will_change' && $win['existing'] === 'on' && $win['proposed'] === 'off' && $win['checked'], 'an offer on an unsupported OS is proposed for removal and ticked');
ba_check(ba_find($changes, 'Sell on agent1 (#1)') === array(), 'an offer that fits the agent OS is not listed');
$unk = ba_find($changes, 'Sell on agent3 (#3)');
ba_check($unk['status'] === 'blocked' && strpos($unk['blocked_reason'], 'stays unavailable') !== false, 'an unknown OS is not removed, it stays unavailable');
$off = bulk_unsupported_os_changes(ba_game(array(ba_offer(2, 0))), $agents);
ba_check($off[0]['status'] === 'unchanged', 'an unsupported offer that is already off is unchanged');
// the change is a switch-off, never a delete
ba_check(strpos(json_encode($changes), 'delete') === false, 'the removal is described as switching off');
// A game that supports both systems is fine on both.
ba_check(bulk_unsupported_os_changes(ba_game(array(ba_offer(2, 1)), array('windows', 'linux')), $agents) === array(), 'a game that supports both systems has nothing to remove');
// A game with no OS tag in its XML keeps its legacy behaviour (matches any known OS).
ba_check(bulk_unsupported_os_changes(ba_game(array(ba_offer(2, 1)), array()), $agents) === array(), 'a legacy game without an OS tag is not flagged');
ba_check(catalog_os_matches(array('linux'), 'windows') === false && catalog_os_matches(array('linux'), '') === false, 'OS mismatch and unknown OS both still refuse orders (catalog_os rule)');

// ---- Enable Sale / Disable Sale
$off = ba_game(array(ba_offer(1, 0), ba_offer(2, 0), ba_offer(5, 0)));
$changes = bulk_enable_sale_changes($off, $agents);
ba_check(ba_find($changes, 'Sell on agent1 (#1)')['status'] === 'will_change' && ba_find($changes, 'Sell on agent2 (#2)')['status'] === 'blocked', 'enable sale switches on compatible offers and blocks the incompatible one');
$free = ba_game(array(ba_offer(1, 0, 0.0)));
ba_check(bulk_enable_sale_changes($free, $agents)[0]['status'] === 'blocked', 'an unpriced game cannot be put on sale');
$partial = ba_game(array(ba_offer(1, 1), ba_offer(5, 0)));
ba_check(ba_find(bulk_enable_sale_changes($partial, $agents), 'Sell on agent5 (#5)')['status'] === 'unchanged', 'enable sale keeps an exclusion on a game that is already on sale');
ba_check(bulk_enable_sale_changes(ba_game(array()), $agents)[0]['status'] === 'blocked', 'enable sale on a game without offers explains what to do first');
$changes = bulk_disable_sale_changes($partial, $agents);
ba_check(ba_find($changes, 'Sell on agent1 (#1)')['status'] === 'will_change' && ba_find($changes, 'Sell on agent5 (#5)')['status'] === 'unchanged', 'disable sale switches off what is on');
ba_check(strpos(ba_find($changes, 'Sell on agent1 (#1)')['reason'], 'existing customers are not affected') !== false, 'disable sale says existing customers are not affected');

// ---- Evaluate Resources
$evaluated = array('home_cfg_id' => 5, 'name' => 'Urban Terror', 'profile_text' => 'family (guess:source)', 'group_name' => 'Heavy', 'auto_group_name' => 'Standard', 'group_manual' => true);
$changes = bulk_evaluate_changes($evaluated);
$group = ba_find($changes, 'Pricing group');
ba_check($group['status'] === 'will_change' && $group['override'] === 'protected' && !$group['checked'], 'a group set by hand that differs from the profile is proposed unticked');
$evaluated['group_manual'] = false;
$evaluated['group_name'] = 'Standard';
ba_check(ba_find(bulk_evaluate_changes($evaluated), 'Pricing group')['status'] === 'unchanged', 'an automatic group needs no change');

// ---- Check Competitors (the page text comes from a fixture, never from the network)
$index = competitor_parse_index('<a class="x_tile" href="/en/gameserver/rent-urban-terror-server"><div class="x_name">Urban Terror</div></a><a class="x_tile" href="/en/gameserver/rent-rust-server"><div class="x_name">Rust</div></a><a class="x_tile" href="/en/gameserver/rent-rust-console-server"><div class="x_name">Rust Console</div></a>');
$page = '{\"hosterSlug\":\"zap\",\"hosterName\":\"ZAP\",\"slotsMin\":10,\"slotsMax\":50,\"price\":0.4,\"currency\":\"EUR\",\"pricePer\":\"SLOT\",\"platform\":\"PC\"}'
    . '{\"hosterSlug\":\"gp\",\"hosterName\":\"GP\",\"slotsMin\":10,\"slotsMax\":50,\"price\":0.9,\"currency\":\"EUR\",\"pricePer\":\"SLOT\",\"platform\":\"PC\"}';
$fetch = function (string $path) use ($page): string {
    return $page;
};
$changes = bulk_competitor_changes($game, '', $fetch, $index, '2026-12-01');
ba_check(count($changes) === 1 && $changes[0]['status'] === 'will_change' && count($changes[0]['payload']) === 2 && $changes[0]['payload'][0]['collected'] === '2026-12-01', 'competitor research keeps every row with its source and date');
ba_check(strpos($changes[0]['reason'], 'no price is changed') !== false, 'competitor research changes no price');
$rust = $game;
$rust['name'] = 'Rust';
ba_check(bulk_competitor_changes($rust, '', $fetch, $index, '2026-12-01')[0]['status'] === 'will_change', 'an exact name wins over a longer name that also matches');
$other = $game;
$other['name'] = 'Terraria';
ba_check(bulk_competitor_changes($other, '', $fetch, $index, '2026-12-01')[0]['status'] === 'blocked', 'a game without a match on the price site is not guessed');
$ambiguous = $game;
$ambiguous['name'] = 'Ru';
ba_check(bulk_competitor_changes($ambiguous, '', $fetch, $index, '2026-12-01')[0]['status'] === 'blocked', 'an ambiguous name is not guessed');

// ---- stale and forced-blocked changes are rejected by the shared validation
$fresh = bulk_assign_agent_changes($game, $agents);
$seen = array();
foreach ($fresh as $change) {
    $seen[$change['key']] = bulk_fingerprint($change);
}
$result = bulk_validate_selection(array('5|Sell on agent2 (#2)', '5|Sell on agent5 (#5)'), $seen, $fresh);
ba_check(count($result['apply']) === 1 && $result['apply'][0]['field'] === 'Sell on agent5 (#5)' && isset($result['rejected']['5|Sell on agent2 (#2)']), 'ticking a blocked association does not apply it');
$changedMeanwhile = bulk_assign_agent_changes(ba_game(array(ba_offer(1, 1), ba_offer(5, 1))), $agents);
$result = bulk_validate_selection(array('5|Sell on agent5 (#5)'), $seen, $changedMeanwhile);
ba_check($result['apply'] === array(), 'an association somebody else already made is rejected as no longer needed');

// ---- the store never deletes customer data, orders, invoices, games or files
$store = file_get_contents(__DIR__ . '/../includes/bulk_actions_store.php') . file_get_contents(__DIR__ . '/../includes/bulk_actions.php');
preg_match_all('/DELETE FROM\s+`\{\$prefix\}(\w+)`/', $store, $deleted);
ba_check(array_diff(array_unique($deleted[1]), array('competitor_price')) === array(), 'the only rows deleted by bulk actions are the old competitor research rows');
preg_match_all('/(?:UPDATE|INSERT INTO|REPLACE INTO)\s+`\{\$prefix\}(\w+)`/', $store, $written);
ba_check(array_diff(array_unique($written[1]), array('catalog_offer', 'competitor_price')) === array(), 'bulk actions write only offers and competitor research (plus helpers for tiers and groups)');
$code = '';
foreach (token_get_all($store) as $token) {
    if (is_array($token) && !in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true)) {
        $code .= $token[1];
    }
}
ba_check(preg_match('/unlink|rmdir|file_put_contents|DROP |TRUNCATE|invoice|billing_orders|catalog_order|subscription|home_cfg_file\s*=/i', $code) === 0, 'bulk actions never touch files, orders, invoices or subscriptions');
// OS mismatch is enforced on the order path too, whatever the catalog rows say.
$orderPath = file_get_contents(__DIR__ . '/../includes/placement_store.php');
ba_check(strpos($orderPath, 'catalog_offer_os_reason') !== false, 'the order path (placement_decision) still refuses an OS mismatch');

exit($failures ? 1 : 0);

<?php
// Game Catalog resource allocation: reading forms, preview of unsaved changes, dashboard counts. No database.
//   php modules/billing/tests/AllocationAdminTest.php

require_once __DIR__ . '/../includes/allocation_view.php';

function aa_assert($ok, $message)
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

// The page helpers normally come from admin_catalog.php.
function cat_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function cat_url(array $params = array()): string
{
    return 'home.php?' . http_build_query($params);
}

$GB = 1073741824;
$now = 1800000000;
// game3 in the spec: 20 GB RAM, 9.8 GB in use, plenty of disk and CPU.
$game3 = array('sampled_at' => $now - 60, 'is_up' => 1, 'cores' => 8, 'cpu_pct' => 10.0,
    'mem_total_b' => 20 * $GB, 'mem_used_b' => 9.8 * $GB, 'disk_total_b' => 500 * $GB, 'disk_used_b' => 100 * $GB);
$noHeld = array('ram_bytes' => 0, 'disk_bytes' => 0, 'cpu_cores' => 0.0);
$global = array('cpu' => 70, 'ram' => 70, 'disk' => 85);
$dayz = array('mode' => 'manual', 'ram_base_mb' => 6666.0, 'ram_slot_mb' => 0.0, 'cpu_base' => 1.0, 'cpu_slot' => 0.0, 'disk_gb' => 20.0, 'staging_gb' => 5.0);
$noOverrides = array('cpu' => null, 'ram' => null, 'disk' => null);

/* ---------- reading forms ---------- */
aa_assert(allocation_parse_percent('85') === 85, 'a percent is read');
aa_assert(allocation_parse_percent('') === null && allocation_parse_percent('inherit') === null, 'empty and inherit mean Inherit');
aa_assert(allocation_parse_percent('0') === false && allocation_parse_percent('101') === false && allocation_parse_percent('7.5') === false, 'bad percents are refused');
list($values, $error) = allocation_read_limits(array('g_cpu' => '60', 'g_ram_inherit' => '1', 'g_ram' => '90', 'g_disk' => '80'), 'g');
aa_assert($error === '' && $values === array('cpu' => 60, 'ram' => null, 'disk' => 80), 'a ticked Inherit box wins over the number');
list($values, $error) = allocation_read_limits(array('g_cpu' => '60', 'g_ram' => '500', 'g_disk' => '80'), 'g');
aa_assert($error !== '', 'a limit over 100 is refused by the server');
list($row, $error) = allocation_read_requirements(array('r_mode' => 'manual', 'r_ram_base_mb' => '6666', 'r_disk_gb' => ''), 'r');
aa_assert($error === '' && $row['mode'] === 'manual' && $row['ram_base_mb'] === 6666.0 && $row['disk_gb'] === null, 'requirements are read and a blank box inherits');
list($row, $error) = allocation_read_requirements(array('r_mode' => 'bogus'), 'r');
aa_assert($error !== '', 'an unknown requirement mode is refused');
list($row, $error) = allocation_read_requirements(array('r_mode' => 'manual', 'r_ram_base_mb' => '-5'), 'r');
aa_assert($error !== '', 'a negative requirement is refused');

/* ---------- 14, 15: preview of the RAM example (test 15: changes are previewed before saving) ---------- */
$requirementRows = array(7 => $dayz);
$decide = function (array $limitRows, array $reqRows, array $sample, int $game = 7, int $agent = 3) use ($noHeld, $global, $now) {
    return allocation_decide_pair($sample, $noHeld, 'dayz', $game, $agent, 1, $reqRows, $limitRows, $global, $now);
};
$before = $decide(array(), $requirementRows, $game3);
aa_assert(!$before['allowed'] && in_array('ram_limit', $before['reason_codes'], true), 'DayZ on game3 is refused by the 70% RAM allowance');
aa_assert($before['projected_pct']['ram'] > 81 && $before['projected_pct']['ram'] < 82, 'projected RAM use is about 81.5%');

$changes = array('limits' => array('3:7' => array('cpu' => null, 'ram' => 85, 'disk' => null)));
$limitRows = array();
$reqRows = $requirementRows;
$globalCopy = $global;
allocation_apply_changes($changes, $limitRows, $reqRows, $globalCopy);
$after = $decide($limitRows, $reqRows, $game3);
aa_assert($after['allowed'] && $after['limit_sources']['ram'] === 'game_on_agent', 'a proposed 85% RAM allowance makes it pass, from the game-on-agent rule');
aa_assert(!$decide(array(), $requirementRows, $game3)['allowed'], 'previewing changes nothing saved: the saved rows still refuse');

$busy = $decide($limitRows, $reqRows, array_merge($game3, array('cpu_pct' => 95.0)));
aa_assert(!$busy['allowed'] && in_array('cpu_limit', $busy['reason_codes'], true), 'it stays unavailable when CPU fails even with the RAM allowance raised');
$full = $decide($limitRows, $reqRows, array_merge($game3, array('disk_used_b' => 499 * $GB)));
aa_assert(!$full['allowed'] && in_array('disk_physical', $full['reason_codes'], true), 'no allowance can authorise an install the disk cannot hold');

/* ---------- 13, 38: requirements change, and another game is not affected ---------- */
$lowRam = $reqRows;
$lowRam[7]['ram_base_mb'] = 1024.0;
aa_assert($decide(array(), $lowRam, $game3)['allowed'], 'lowering the game requirement makes it available (test 13)');
$other = $decide($limitRows, $reqRows, $game3, 8);
aa_assert(!in_array('game_on_agent', $other['limit_sources'], true), 'another game does not see the DayZ-on-game3 allowance (test 38)');
$agentRow = array('3:0' => array('cpu' => null, 'ram' => 90, 'disk' => null));
aa_assert($decide($agentRow, $reqRows, $game3, 8)['limit_sources']['ram'] === 'agent', 'an agent allowance applies to every game on that agent');

/* ---------- 14: all four scopes come from the page forms ---------- */
list($changes, $error) = allocation_game_changes(array(
    'req_mode' => 'manual', 'req_ram_base_mb' => '7000',
    'game_cpu_inherit' => '1', 'game_ram' => '80', 'game_disk_inherit' => '1',
    'pair3_cpu_inherit' => '1', 'pair3_ram' => '85', 'pair3_disk_inherit' => '1',
), 7, array(3));
aa_assert($error === '' && $changes['limits']['0:7']['ram'] === 80 && $changes['limits']['3:7']['ram'] === 85, 'the game page reads the game and game-on-agent allowances');
aa_assert($changes['requirements'][7]['ram_base_mb'] === 7000.0, 'the game page reads the requirements');
list($changes, $error) = allocation_game_changes(array('req_mode' => 'default'), 7, array(3));
aa_assert($error === '' && $changes['limits']['3:7'] === $noOverrides && $changes['requirements'][7] === null, 'a blank form means Inherit everywhere and default requirements');

$post = array('global_cpu' => '70', 'global_ram' => '75', 'global_disk' => '85', 'fallback_ram_base_mb' => '3000',
    'agent3_cpu_inherit' => '1', 'agent3_ram_inherit' => '1', 'agent3_disk' => '90');
list($changes, $error) = allocation_global_changes($post, array(3));
aa_assert($error === '' && $changes['global']['ram'] === 75 && $changes['limits']['3:0'] === array('cpu' => null, 'ram' => null, 'disk' => 90), 'global and agent allowances are read');
aa_assert($changes['requirements'][0]['ram_base_mb'] === 3000.0, 'the fallback requirement is read');
$post['global_ram_inherit'] = '1';
$post['global_ram'] = '';
list($changes, $error) = allocation_global_changes($post, array(3));
aa_assert($error !== '', 'a global allowance cannot be Inherit');
list($changes, $error) = allocation_global_changes(array_merge($post, array('global_ram' => '75', 'fallback_ram_base_mb' => '')), array(3));
aa_assert($changes['requirements'][0] === null, 'a blank fallback form removes the saved fallback row (reset)');

/* ---------- 4: dashboard counts and filters ---------- */
$pair = function ($id, $name, $agent, $loc, $decision, $os = '', $mode = 'default') {
    return array('home_cfg_id' => $id, 'game_name' => $name, 'agent_id' => $agent, 'agent_name' => 'a' . $agent, 'location' => $loc,
        'os_reason' => $os, 'mode' => $mode, 'decision' => $decision);
};
$pairs = array(
    $pair(1, 'DayZ', 3, 'Kansas City', $before, '', 'manual'),
    $pair(1, 'DayZ', 4, 'Dallas', $after, '', 'manual'),
    $pair(2, 'Rust', 3, 'Kansas City', $before),
    $pair(3, 'ACC', 4, 'Dallas', $before, 'No Windows server at this location'),
);
$summary = allocation_summary($pairs);
aa_assert($summary['available'] === 1 && $summary['restricted'] === 2 && $summary['pending_review'] === 2, 'dashboard counts open and restricted games; an OS mismatch is not a resource restriction');
aa_assert($summary['manual_games'] === 1 && $summary['default_games'] === 1, 'dashboard counts games by requirement mode');
$filter = array('game' => '', 'agent' => 0, 'location' => '', 'resource' => '', 'status' => 'pending');
aa_assert(count(allocation_filter_pairs($pairs, $filter)) === 2, 'the restrictions list shows only restricted pairs');
aa_assert(count(allocation_filter_pairs($pairs, array_merge($filter, array('status' => 'available')))) === 1, 'the available filter works');
aa_assert(count(allocation_filter_pairs($pairs, array_merge($filter, array('game' => 'rust')))) === 1, 'the game filter works');
aa_assert(count(allocation_filter_pairs($pairs, array_merge($filter, array('resource' => 'ram')))) === 2, 'the resource filter keeps RAM restrictions');
aa_assert(count(allocation_filter_pairs($pairs, array_merge($filter, array('resource' => 'disk')))) === 0, 'the resource filter drops other resources');

/* ---------- times and drawing ---------- */
aa_assert(allocation_central_time(1800000000) === '2027-01-15 02:00 CST', 'times are shown in US Central');
ob_start();
alloc_render_calculation($before);
alloc_slider('ram', null, true, 70, 'global default');
$html = ob_get_clean();
aa_assert(strpos($html, 'RAM allowance') === false && strpos($html, 'not enough RAM left') !== false, 'the calculation table names the resource that fails');
aa_assert(strpos($html, 'Inherit (70% from global default)') !== false && strpos($html, 'disabled') !== false, 'an Inherit slider says where its value comes from');

echo "All allocation admin tests passed\n";

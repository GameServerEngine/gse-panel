<?php
// Game Catalog resource allocation: only RAM and disk decide, allowances (global and per agent), the review table's
// numbers and drawing. No database.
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
$noHeld = array('ram_bytes' => 0, 'disk_bytes' => 0);
$global = array('ram' => 70, 'disk' => 85);
$dayz = array('mode' => 'manual', 'ram_base_mb' => 6666.0, 'ram_slot_mb' => 0.0, 'disk_gb' => 20.0, 'staging_gb' => 5.0);
$decide = function (array $limitRows, array $reqRows, array $sample, int $agent = 3) use ($noHeld, $global, $now) {
    return allocation_decide_pair($sample, $noHeld, 'dayz', 7, $agent, 1, $reqRows, $limitRows, $global, $now);
};

/* ---------- reading the allowance form ---------- */
aa_assert(allocation_parse_percent('85') === 85, 'a percent is read');
aa_assert(allocation_parse_percent('') === null, 'an empty box means use the global number');
aa_assert(allocation_parse_percent('0') === false && allocation_parse_percent('101') === false && allocation_parse_percent('7.5') === false, 'bad percents are refused');
list($g, $agents, $error) = allocation_read_allowances(array('headroom_ram_pct' => '75', 'headroom_disk_pct' => '90',
    'agent3_ram' => '85', 'agent3_disk' => '', 'agent4_ram' => '', 'agent4_disk' => ''), array(3, 4));
aa_assert($error === '' && $g === array('ram' => 75, 'disk' => 90) && $agents[3] === array('ram' => 85, 'disk' => null) && $agents[4] === array('ram' => null, 'disk' => null),
    'global and per-agent allowances are read, empty means inherit');
list($g, $agents, $error) = allocation_read_allowances(array('headroom_ram_pct' => '75', 'headroom_disk_pct' => '90', 'agent3_ram' => '500'), array(3));
aa_assert($error !== '', 'an agent allowance over 100 is refused by the server');
list($g, $agents, $error) = allocation_read_allowances(array('headroom_ram_pct' => '', 'headroom_disk_pct' => '90'), array());
aa_assert($error !== '', 'the global allowance cannot be empty');
list($g, $agents, $error) = allocation_read_allowances(array('headroom_cpu_pct' => '50', 'headroom_ram_pct' => '70', 'headroom_disk_pct' => '85', 'agent3_cpu' => '10'), array(3));
aa_assert($error === '' && !isset($g['cpu']) && !isset($agents[3]['cpu']), 'a CPU allowance in the form is ignored: there is none');

/* ---------- which allowance applies ---------- */
$limits = placement_resolve_limits($global, null);
aa_assert($limits['ram'] === 70.0 && $limits['disk'] === 85.0 && $limits['sources']['ram'] === 'global' && !isset($limits['cpu']), 'the global allowance applies when the agent has none, and there is no CPU allowance');
$limits = placement_resolve_limits($global, array('ram' => 90, 'disk' => null));
aa_assert($limits['ram'] === 90.0 && $limits['sources']['ram'] === 'agent' && $limits['sources']['disk'] === 'global', 'an agent allowance overrides only the resource it sets');
aa_assert(placement_resolve_limits(array('ram' => 70, 'disk' => 150))['disk'] === 100.0, 'disk is capped at 100: it is a physical limit');

/* ---------- RAM and disk decide, CPU never does ---------- */
$requirementRows = array(7 => $dayz);
$before = $decide(array(), $requirementRows, $game3);
aa_assert(!$before['allowed'] && in_array('ram_limit', $before['reason_codes'], true), 'DayZ on game3 is refused by the 70% RAM allowance');
aa_assert($before['projected_pct']['ram'] > 81 && $before['projected_pct']['ram'] < 82, 'projected RAM use is about 81.5%');
$after = $decide(array(3 => array('ram' => 85, 'disk' => null)), $requirementRows, $game3);
aa_assert($after['allowed'] && $after['limit_sources']['ram'] === 'agent', 'a 85% RAM allowance on the agent makes it pass');
aa_assert(!$decide(array(), $requirementRows, $game3, 4)['allowed'], 'another agent keeps the global allowance');
$busy = $decide(array(3 => array('ram' => 85, 'disk' => null)), $requirementRows, array_merge($game3, array('cpu_pct' => 99.0)));
aa_assert($busy['allowed'] && $busy['current']['cpu_pct'] === 99.0, 'a 99% busy CPU does not make the game unavailable; it is only reported');
$noCpu = $decide(array(3 => array('ram' => 85, 'disk' => null)), $requirementRows, array_merge($game3, array('cpu_pct' => null, 'cores' => null)));
aa_assert($noCpu['allowed'] && $noCpu['current']['cpu_pct'] === null, 'an unknown CPU does not block either');
$noRam = $decide(array(), $requirementRows, array_merge($game3, array('mem_total_b' => null)));
aa_assert(!$noRam['allowed'] && in_array('ram_unknown', $noRam['reason_codes'], true), 'unknown RAM still never passes');
$noDisk = $decide(array(3 => array('ram' => 85, 'disk' => null)), $requirementRows, array_merge($game3, array('disk_total_b' => 0)));
aa_assert(!$noDisk['allowed'] && in_array('disk_unknown', $noDisk['reason_codes'], true), 'unknown disk still never passes');
$full = $decide(array(3 => array('ram' => 85, 'disk' => 100)), $requirementRows, array_merge($game3, array('disk_used_b' => 499 * $GB)));
aa_assert(!$full['allowed'] && in_array('disk_physical', $full['reason_codes'], true), 'no allowance can authorise an install the disk cannot hold');
$lowRam = $requirementRows;
$lowRam[7]['ram_base_mb'] = 1024.0;
aa_assert($decide(array(), $lowRam, $game3)['allowed'], 'lowering the game requirement makes it available');
aa_assert(array_keys($before['limits']) === array('ram', 'disk') && array_keys($before['projected_pct']) === array('ram', 'disk'), 'the decision has no CPU limit or CPU projection');

/* ---------- the RAM and disk boxes ---------- */
// A game with 100 MB per player ordered for 10 players: a 3 GB RAM box is 3072 MB, so base RAM is 3072 - 1000.
$numbers = allocation_requirement_from_boxes(3.0, 20.0, 100.0, 10);
aa_assert($numbers === array(2072.0, 100.0, 20.0), 'the RAM box is the smallest order: base RAM is the box minus the per-player part');
$numbers = allocation_requirement_from_boxes(4.0, 20.0, 100.0, 10);
aa_assert(round($numbers[0] + $numbers[1] * 10, 3) === 4096.0, 'saving a different RAM value gives the smallest order exactly that RAM');
$numbers = allocation_requirement_from_boxes(0.5, 20.0, 100.0, 10);
aa_assert($numbers[0] === 0.0 && round($numbers[1] * 10, 3) === 512.0, 'a box smaller than the per-player part shrinks the per-player part');
$saved = array('mode' => 'manual', 'ram_base_mb' => $numbers[0], 'ram_slot_mb' => $numbers[1], 'disk_gb' => 20.0);
aa_assert(placement_effective_demand('dayz', 10, $saved)['ram_bytes'] === 512 * 1048576, 'the saved numbers give the typed RAM for the smallest order');
list($rows, $error) = allocation_read_review(array('ram' => array(7 => '6,5'), 'disk' => array(7 => '20'), 'servers' => array(7 => array('3', '4', '4'))), array(7));
aa_assert($error === '' && $rows[7]['ram_gb'] === 6.5 && $rows[7]['servers'] === array(3, 4), 'the review form is read: a comma is a decimal point and servers are unique ids');
list($rows, $error) = allocation_read_review(array('ram' => array(7 => 'abc'), 'disk' => array(7 => '20')), array(7));
aa_assert($error !== '', 'RAM that is not a number is refused');
list($rows, $error) = allocation_read_review(array('ram' => array(7 => '6'), 'disk' => array(7 => '0')), array(7));
aa_assert($error !== '', 'a disk of 0 is refused: no game needs nothing');
list($rows, $error) = allocation_read_review(array('ram' => array(7 => '6'), 'disk' => array(7 => '20')), array(7));
aa_assert($error === '' && $rows[7]['servers'] === array(), 'no server ticked means the game is switched off everywhere');
aa_assert(allocation_game_min_slots(array(array('enabled' => 1, 'slot_min_qty' => 10), array('enabled' => 1, 'slot_min_qty' => 5), array('enabled' => 0, 'slot_min_qty' => 1))) === 5,
    'the smallest enabled order decides the slot count');

/* ---------- drawing ---------- */
$server = array('agent_id' => 3, 'name' => 'game3', 'location' => 'Dallas', 'ticked' => true, 'reason' => 'not enough RAM left', 'cpu_seen' => 41.2);
ob_start();
alloc_render_review_row(array('home_cfg_id' => 7, 'game_name' => 'DayZ', 'guess' => true, 'ram_gb' => 6.51, 'disk_gb' => 20.0, 'seen_ram' => '2.1 GB', 'servers' => array($server)));
$html = ob_get_clean();
aa_assert(strpos($html, 'name="ram[7]"') !== false && strpos($html, 'value="6.51"') !== false && strpos($html, 'seen: 2.1 GB') !== false, 'the RAM box is filled in and shows what was seen');
aa_assert(strpos($html, 'name="servers[7][]"') !== false && strpos($html, ' checked') !== false && strpos($html, 'Unavailable: not enough RAM left') !== false, 'a ticked server that does not fit says Unavailable');
aa_assert(strpos($html, 'CPU seen: 41%') !== false && strpos($html, 'name="accept_one" value="7"') !== false, 'the CPU is a note and the check mark accepts this row');
aa_assert(strpos($html, 'cpu') === false || strpos(strtolower($html), 'name="cpu') === false, 'there is no CPU box');
ob_start();
alloc_render_server_box(7, array_merge($server, array('ticked' => false, 'reason' => '', 'cpu_seen' => null)));
$html = ob_get_clean();
aa_assert(strpos($html, 'Unavailable') === false && strpos($html, 'CPU seen') === false && strpos($html, ' checked') === false, 'an unticked server shows no result and no CPU note');

echo "All allocation admin tests passed\n";

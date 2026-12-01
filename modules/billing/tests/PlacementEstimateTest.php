<?php
// The one allocation decision: plain logic, no database.
//   php modules/billing/tests/PlacementEstimateTest.php

require_once __DIR__ . '/../includes/placement_estimate.php';
require_once __DIR__ . '/../includes/storefront_locations.php';
require_once __DIR__ . '/../includes/catalog_os.php';

function pe_assert($ok, $message)
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$GB = 1073741824;
$now = 1800000000;
$limits = array('cpu' => 70, 'ram' => 70, 'disk' => 85);
$noHeld = array('ram_bytes' => 0, 'disk_bytes' => 0, 'cpu_cores' => 0.0);
$sample = function (array $over = array()) use ($now, $GB) {
    return array_merge(array('sampled_at' => $now - 60, 'is_up' => 1, 'cores' => 8, 'cpu_pct' => 10.0,
        'mem_total_b' => 16 * $GB, 'mem_used_b' => 4 * $GB, 'disk_total_b' => 500 * $GB, 'disk_used_b' => 100 * $GB), $over);
};
$decide = function ($s, $demand, $held = null, $lim = null) use ($noHeld, $limits, $now) {
    return placement_allocation_decide($s, $demand, $held ?? $noHeld, $lim ?? $limits, $now);
};

/* ---------- 1, 2: defaults, and a nonzero fallback for an unknown family ---------- */
$cs = placement_guess_demand('cstrike', 16);
pe_assert($cs['source'] === 'guess:goldsrc' && $cs['ram_bytes'] === (256 + 8 * 16) * 1048576, 'T1 a game without measurements uses its family default: 256 MB plus 8 MB a slot');
$unknown = placement_guess_demand('some_game_nobody_knows', 32);
pe_assert($unknown['source'] === 'general' && $unknown['ram_bytes'] > 0 && $unknown['disk_bytes'] > 0 && $unknown['cpu_cores'] > 0 && $unknown['staging_bytes'] > 0,
    'T2 an unidentified game family uses nonzero fallback requirements (RAM, CPU, disk and staging)');
$changed = placement_effective_demand('some_game_nobody_knows', 0, null, array('ram_base_mb' => 5000, 'disk_gb' => 30));
pe_assert($changed['ram_bytes'] === 5000 * 1048576 && $changed['disk_bytes'] === 30 * $GB && $changed['cpu_cores'] > 0, 'T2 the general fallback is configurable and an empty field keeps the built-in number');

/* ---------- 3: a manual requirement beats the default, field by field ---------- */
$manual = array('mode' => 'manual', 'ram_base_mb' => 9000, 'ram_slot_mb' => null, 'cpu_base' => null, 'cpu_slot' => null, 'disk_gb' => null, 'staging_gb' => null);
$m = placement_effective_demand('rust', 10, $manual);
pe_assert($m['sources']['ram_base_mb'] === 'manual' && $m['sources']['ram_slot_mb'] === 'family:rust' && $m['source'] === 'mixed'
    && $m['ram_bytes'] === (9000 + 30 * 10) * 1048576, 'T3 a manual requirement takes precedence over the default; empty fields inherit');
$default = placement_effective_demand('rust', 10, array_merge($manual, array('mode' => 'default')));
pe_assert($default['source'] === 'guess:rust', 'T3 mode DEFAULT ignores the manual numbers');
$measuredOff = placement_effective_demand('rust', 10, array_merge($manual, array('mode' => 'measured')), null, null);
pe_assert($measuredOff['source'] === 'guess:rust', 'T3 mode MEASURED with nothing approved falls back to the default, never to zero');

/* ---------- 4 to 8: scoped allowances ---------- */
$global = array('cpu' => 70, 'ram' => 70, 'disk' => 85);
$r = placement_resolve_limits($global);
pe_assert($r['ram'] == 70 && $r['sources']['ram'] === 'global', 'T4 the global allowance applies when no override exists');
$r = placement_resolve_limits($global, array('cpu' => null, 'ram' => 80, 'disk' => null));
pe_assert($r['ram'] == 80 && $r['sources']['ram'] === 'game' && $r['cpu'] == 70, 'T5 a game override applies');
$r = placement_resolve_limits($global, array('cpu' => null, 'ram' => 80, 'disk' => null), array('cpu' => null, 'ram' => 75, 'disk' => null));
pe_assert($r['ram'] == 75 && $r['sources']['ram'] === 'agent', 'T6 an agent override beats the game override');
$r = placement_resolve_limits($global, array('cpu' => null, 'ram' => 80, 'disk' => null), array('cpu' => 60, 'ram' => 75, 'disk' => null), array('cpu' => null, 'ram' => 85, 'disk' => null));
pe_assert($r['ram'] == 85 && $r['sources']['ram'] === 'game_on_agent', 'T7 a game-on-agent override beats every less specific one');
pe_assert($r['cpu'] == 60 && $r['sources']['cpu'] === 'agent' && $r['disk'] == 85 && $r['sources']['disk'] === 'global', 'T8 each resource inherits on its own');
$r = placement_resolve_limits($global, null, null, array('cpu' => null, 'ram' => null, 'disk' => 100));
pe_assert($r['disk'] == 100, 'an allowance of 100 percent is the most a disk can have');
$r = placement_resolve_limits($global, null, null, array('cpu' => 0, 'ram' => 500, 'disk' => 'abc'));
pe_assert($r['cpu'] == 70 && $r['ram'] == 70 && $r['disk'] == 85, 'an invalid override is ignored (inherits)');

/* ---------- 38: a game override does not touch other games ---------- */
$dayzLimits = placement_resolve_limits($global, null, null, array('cpu' => null, 'ram' => 85, 'disk' => null));
$otherLimits = placement_resolve_limits($global, null, null, null);
$ramHeavy = $sample(array('mem_used_b' => 5 * $GB)); // 31% used of 16 GB; DayZ adds about 40%
$dayz = placement_effective_demand('dayz', 10);
$cstrike = placement_effective_demand('cstrike', 10);
pe_assert($decide($ramHeavy, $dayz, null, $dayzLimits)['allowed'] && !$decide($ramHeavy, $dayz, null, $otherLimits)['allowed'],
    'T38 DayZ passes with its 85 percent RAM allowance and fails without it');
pe_assert($decide($ramHeavy, $cstrike, null, $otherLimits)['allowed'], 'T38 an unrelated game keeps the global allowance and its own result');

/* ---------- 24, 25: disk is a hard physical limit; unknown disk never passes ---------- */
$full = $sample(array('disk_used_b' => 497 * $GB));
$d = $decide($full, placement_effective_demand('cs2', 10), null, array('cpu' => 100, 'ram' => 100, 'disk' => 100));
pe_assert(!$d['allowed'] && in_array('disk_physical', $d['reason_codes'], true), 'T24 not enough physical disk cannot be overridden, even with a 100 percent allowance');
$d = $decide($sample(array('disk_used_b' => 140 * $GB)), array('ram_bytes' => 0, 'disk_bytes' => 10 * $GB, 'staging_bytes' => 400 * $GB, 'cpu_cores' => 0), null, array('cpu' => 100, 'ram' => 100, 'disk' => 100));
pe_assert(in_array('disk_physical', $d['reason_codes'], true), 'T24 the staging space has to fit too');
$d = $decide($sample(array('disk_used_b' => 440 * $GB)), array('ram_bytes' => 0, 'disk_bytes' => 10 * $GB, 'staging_bytes' => 1 * $GB, 'cpu_cores' => 0));
pe_assert(in_array('disk_limit', $d['reason_codes'], true) && !in_array('disk_physical', $d['reason_codes'], true), 'disk over the allowance but physically free is disk_limit, not disk_physical');
foreach (array('disk_total_b' => 0, 'disk_used_b' => 0) as $k => $_) {
    $zero = $sample(array('disk_total_b' => 0, 'disk_used_b' => 0)); // the Windows agent reporting 0/0
}
$d = $decide($zero, $cs);
pe_assert(!$d['allowed'] && $d['reason_codes'] === array('disk_unknown'), 'T25 a machine reporting disk 0 of 0 is refused as disk_unknown, not treated as unlimited');
$d = $decide($sample(array('disk_total_b' => null, 'disk_used_b' => null)), $cs);
pe_assert($d['reason_codes'] === array('disk_unknown'), 'T25 a missing disk reading is refused as disk_unknown');

/* ---------- missing, stale, invalid and exhausted are different reasons ---------- */
pe_assert($decide(null, $cs)['reason_codes'] === array('host_no_data'), 'no reading of the machine: host_no_data');
pe_assert($decide($sample(array('sampled_at' => $now - 7200)), $cs)['reason_codes'] === array('host_stale_data'), 'an old reading: host_stale_data');
pe_assert($decide($sample(array('sampled_at' => $now - 1700)), $cs)['allowed'], 'a reading under 30 minutes old counts');
pe_assert($decide($sample(array('is_up' => 0)), $cs)['reason_codes'] === array('host_not_answering'), 'a fresh reading that says down: host_not_answering');
$d = $decide($sample(array('mem_total_b' => null, 'mem_used_b' => null, 'cores' => null, 'cpu_pct' => null)), $cs);
pe_assert($d['reason_codes'] === array('ram_unknown', 'cpu_unknown') && $d['confidence'] === 'incomplete', 'missing RAM and CPU numbers are refused with their own codes, and all failures are listed');
pe_assert($decide($sample(array('mem_used_b' => 12 * $GB)), $unknown)['reason_codes'] === array('ram_limit'), 'a machine over its RAM allowance: ram_limit');
pe_assert($decide($sample(array('cpu_pct' => 95.0)), $unknown)['reason_codes'] === array('cpu_limit'), 'a machine over its CPU allowance: cpu_limit');
$held = array('ram_bytes' => 7 * $GB, 'disk_bytes' => 0, 'cpu_cores' => 0.0);
pe_assert(!$decide($sample(), $cs, $held)['allowed'] && $decide($sample(), $cs)['allowed'], 'orders already reserved on the machine count against it');

/* ---------- the structured decision carries what the administrator needs ---------- */
$d = $decide($sample(), $cs, null, array('cpu' => 70, 'ram' => 80, 'disk' => 85, 'sources' => array('cpu' => 'global', 'ram' => 'game', 'disk' => 'global')));
pe_assert($d['allowed'] && $d['reason'] === '' && $d['totals']['ram_bytes'] == 16 * $GB && $d['current']['ram_bytes'] == 4 * $GB
    && $d['requested']['ram_bytes'] == $cs['ram_bytes'] && $d['limits']['ram'] == 80 && $d['limit_sources']['ram'] === 'game'
    && $d['requirement_source'] === 'guess:goldsrc' && $d['sampled_at'] === $now - 60 && $d['confidence'] === 'fresh'
    && $d['projected_pct']['ram'] > 25 && $d['projected_pct']['ram'] < 30, 'the decision reports totals, current, requested, projected, limits and their sources, requirement source, time and confidence');
pe_assert(placement_estimate_decide($sample(), $cs, $noHeld, $limits, $now) === '' && placement_estimate_decide(null, $cs, $noHeld, $limits, $now) !== '', 'the old text form still works');

/* ---------- 29: operating system ---------- */
pe_assert(catalog_agent_os('') === 'unknown' && catalog_agent_os('any') === 'unknown', 'T29 an empty or "any" OS is unknown, not "matches everything"');
pe_assert(!catalog_os_matches(array(), '') && !catalog_os_matches(array('windows'), 'any') && catalog_os_matches(array('windows'), 'Windows') && !catalog_os_matches(array('windows'), 'linux'),
    'T29 an unknown agent OS never passes; a mismatch is refused; a match passes');
pe_assert(catalog_offer_os_reason(array('home_cfg_file' => 'acc.xml', 'server_os' => '')) !== '', 'T29 an offer on an agent with an unknown OS has a reason');

/* ---------- 30: a location stays open while one compatible machine qualifies ---------- */
$offers = array(array('offer_id' => 1, 'city_location_id' => 5), array('offer_id' => 2, 'city_location_id' => 5));
$cities = array(array('location_id' => 5, 'name' => 'Dallas', 'region_name' => 'Texas'));
$blocked = array(1 => 'the machine did not report its disk size'); // the first machine has a reporting problem
$groups = storefront_build_location_groups($offers, $cities, $blocked);
pe_assert($groups[0]['cities'][0]['state'] === 'available' && $groups[0]['cities'][0]['offer']['offer_id'] === 2, 'T30 the location is available through its second machine');

/* ---------- 39: the smallest order decides general availability ---------- */
// (storefront_available_variant and the game list call placement with storefront_min_slots(), the smallest order.)
$small = placement_effective_demand('rust', 4);
$large = placement_effective_demand('rust', 64);
$tight = $sample(array('mem_used_b' => (int)(3.5 * $GB)));
pe_assert($decide($tight, $small)['allowed'] && !$decide($tight, $large)['allowed'], 'T39 a larger order gets its own evaluation and can be refused while the small one is allowed');

/* ---------- the guesses ---------- */
pe_assert(placement_game_family('csgo128') === 'csgo' && placement_game_family('csgo_win32') === 'csgo', 'CS:GO keys (with or without a platform suffix) are CS:GO');
pe_assert(placement_game_family('cs2') === 'cs2' && placement_guess_demand('cs2', 10)['disk_bytes'] === 71106011864, 'CS2 uses its measured install size (71,106,011,864 bytes)');
pe_assert(placement_game_family('GarrysMod_win32') === 'garrysmod' && placement_game_family('dods_win32') === 'source' && placement_game_family('dod_win32') === 'goldsrc', 'Garry\'s Mod, DoD:S and DoD are told apart');
pe_assert(placement_game_family('urban_terror_4') === 'quake3' && placement_game_family('feedthebeast_win32') === 'modpack' && placement_game_family('arma2oa') === 'arma2' && placement_game_family('arma3_win64') === 'arma3', 'Urban Terror, Feed The Beast, Arma 2 OA and Arma 3 are recognised');
pe_assert(placement_game_family('7daystodie') === 'survival' && placement_game_family('arkse_win64') === 'ark' && placement_game_family('rust') === 'rust' && placement_game_family('dayz') === 'dayz', '7 Days to Die, ARK, Rust and DayZ are recognised');
pe_assert(placement_game_family('totally_new_game') === null, 'an unknown game has no family (so it uses the general fallback)');
pe_assert(placement_guess_demand('rust', 50)['ram_bytes'] > placement_guess_demand('rust', 10)['ram_bytes'], 'more player slots need more RAM');
foreach (placement_guess_families() as $name => $f) {
    pe_assert($f["ram_base_mb"] > 0 && $f["cpu_base"] > 0 && $f["disk_gb"] > 0, "the guess for \"$name\" is complete");
}
echo "All placement estimate tests passed.\n";

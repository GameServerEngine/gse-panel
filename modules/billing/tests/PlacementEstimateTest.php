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
$limits = array('ram' => 70, 'disk' => 85);
$noHeld = array('ram_bytes' => 0, 'disk_bytes' => 0);
$sample = function (array $over = array()) use ($now, $GB) {
    return array_merge(array('sampled_at' => $now - 60, 'is_up' => 1, 'cores' => 8, 'cpu_pct' => 10.0,
        'mem_total_b' => 16 * $GB, 'mem_used_b' => 4 * $GB, 'disk_total_b' => 500 * $GB, 'disk_used_b' => 100 * $GB), $over);
};
$decide = function ($s, $demand, $held = null, $lim = null) use ($noHeld, $limits, $now) {
    return placement_allocation_decide($s, $demand, $held ?? $noHeld, $lim ?? $limits, $now);
};

/* ---------- 1, 2: defaults, and a nonzero fallback for an unknown family ---------- */
$cs = placement_guess_demand('cstrike', 16);
$csPerSlot = placement_effective_demand('cstrike', 16, null, 'per_slot');
pe_assert($cs['source'] === 'guess:goldsrc' && $cs['sources']['ram_base_mb'] === 'family:goldsrc' && $cs['ram_bytes'] === $csPerSlot['ram_bytes']
    && $cs['ram_bytes'] !== 8192 * 1048576, 'T1 default placement RAM is per slot (base plus per player), with the source labels unchanged');
$unknown = placement_guess_demand('some_game_nobody_knows', 32);
pe_assert($unknown['source'] === 'general' && $unknown['ram_bytes'] > 0 && $unknown['disk_bytes'] > 0 && $unknown['cpu_cores'] > 0 && $unknown['staging_bytes'] > 0,
    'T2 an unidentified game family uses nonzero fallback requirements (RAM, CPU, disk and staging)');
$bundled = game_profiles_dataset()['general'];
pe_assert(placement_effective_demand('some_game_nobody_knows', 32, null, 'flat')['ram_bytes'] === 8192 * 1048576, 'T2 flat mode (switched on explicitly) applies the single RAM setting to unknown games');
pe_assert(placement_effective_demand('dayz', 64, null, 'per_slot')['ram_bytes'] === 8704 * 1048576, 'per-slot mode preserves the DayZ base-plus-player RAM model');
pe_assert(placement_effective_demand('arma2oa', 1)['ram_bytes'] === (1536 + 30) * 1048576, 'cap: Arma 2 OA with 1 player needs 1536 MiB empty plus 30 MiB per player');
pe_assert(placement_effective_demand('arma2oa', 60)['ram_bytes'] === 2048 * 1048576 && placement_effective_demand('arma2oa', 60)['ram_max_mb'] == 2048, 'cap: Arma 2 OA is never more than 2048 MiB whatever the player count');
pe_assert(placement_effective_demand('arma2', 60)['ram_bytes'] === 2048 * 1048576, 'cap: Arma 2 shares the Arma 2 OA numbers');
pe_assert(placement_effective_demand('dayz', 64)['ram_bytes'] === 8704 * 1048576 && placement_effective_demand('dayz', 64)['ram_max_mb'] === null, 'cap: DayZ has no cap, 6144 + 64 * 40 = 8704 MiB');
$capManual = placement_effective_demand('dayz', 64, array('mode' => 'manual', 'ram_base_mb' => null, 'ram_slot_mb' => null, 'ram_max_mb' => 7000, 'cpu_base' => null, 'cpu_slot' => null, 'disk_gb' => null, 'staging_gb' => null));
pe_assert($capManual['ram_bytes'] === 7000 * 1048576 && $capManual['sources']['ram_max_mb'] === 'manual', 'cap: an administrator Max RAM override caps the estimate');
pe_assert(placement_effective_demand('dayz', 1, null, 'flat')['ram_bytes'] === placement_effective_demand('dayz', 120, null, 'flat')['ram_bytes'], 'flat RAM is independent of slot count');

/* ---------- 3: a manual requirement beats the default, field by field ---------- */
$manual = array('mode' => 'manual', 'ram_base_mb' => 9000, 'ram_slot_mb' => null, 'cpu_base' => null, 'cpu_slot' => null, 'disk_gb' => null, 'staging_gb' => null);
$m = placement_effective_demand('rust', 10, $manual);
pe_assert($m['sources']['ram_base_mb'] === 'manual' && $m['sources']['ram_slot_mb'] === 'family:rust' && $m['source'] === 'mixed'
    && $m['ram_bytes'] === (9000 + 30 * 10) * 1048576, 'T3 a manual requirement takes precedence over the default; empty fields inherit');
$default = placement_effective_demand('rust', 10, array_merge($manual, array('mode' => 'default')));
pe_assert($default['source'] === 'guess:rust' && $default['ram_bytes'] === placement_effective_demand('rust', 10)['ram_bytes'], 'T3 mode DEFAULT ignores the manual numbers and uses the dataset numbers');
$measuredOff = placement_effective_demand('rust', 10, array_merge($manual, array('mode' => 'measured')));
pe_assert($measuredOff['source'] === 'guess:rust' && $measuredOff['ram_bytes'] === placement_effective_demand('rust', 10)['ram_bytes'] && $measuredOff['ram_bytes'] > 0, 'T3 an old mode MEASURED row is read as the default numbers, never as zero');

/* ---------- 4 to 6: allowances are global and per agent only ---------- */
$global = array('ram' => 70, 'disk' => 85);
$r = placement_resolve_limits($global);
pe_assert($r['ram'] == 70 && $r['sources']['ram'] === 'global' && !isset($r['cpu']), 'T4 the global allowance applies when no override exists, and there is no CPU allowance');
$r = placement_resolve_limits($global, array('ram' => 80, 'disk' => null));
pe_assert($r['ram'] == 80 && $r['sources']['ram'] === 'agent' && $r['disk'] == 85 && $r['sources']['disk'] === 'global', 'T6 an agent override applies, and each resource inherits on its own');
$r = placement_resolve_limits($global, array('ram' => null, 'disk' => 100));
pe_assert($r['disk'] == 100, 'an allowance of 100 percent is the most a disk can have');
$r = placement_resolve_limits($global, array('ram' => 500, 'disk' => 'abc'));
pe_assert($r['ram'] == 70 && $r['disk'] == 85, 'an invalid override is ignored (inherits)');
$r = placement_resolve_limits(array('ram' => 70, 'disk' => 85), array('cpu' => 10, 'ram' => null, 'disk' => null));
pe_assert(!isset($r['cpu']), 'a CPU number in an override is ignored');

/* ---------- 38: an agent override does not touch other agents ---------- */
$agentLimits = placement_resolve_limits($global, array('ram' => 85, 'disk' => null));
$otherLimits = placement_resolve_limits($global, null);
$ramHeavy = $sample(array('mem_used_b' => 5 * $GB)); // 31% used of 16 GB; DayZ adds about 40%
$dayz = placement_effective_demand('dayz', 10);
$cstrike = placement_effective_demand('cstrike', 10);
pe_assert($decide($ramHeavy, $dayz, null, $agentLimits)['allowed'] && !$decide($ramHeavy, $dayz, null, $otherLimits)['allowed'],
    'T38 DayZ passes on the agent with an 85 percent RAM allowance and fails on one without it');
pe_assert($decide($ramHeavy, $cstrike, null, $otherLimits)['allowed'], 'T38 a small game (per-slot numbers) still fits next to the RAM-heavy load');
pe_assert(!$decide($ramHeavy, placement_effective_demand('cstrike', 10, null, 'flat'), null, $otherLimits)['allowed'], 'T38 flat RAM (switched on explicitly) applies consistently to an unrelated game');

/* ---------- 24, 25: disk is a hard physical limit; unknown disk never passes ---------- */
$full = $sample(array('disk_used_b' => 497 * $GB));
$d = $decide($full, placement_effective_demand('cs2', 10), null, array('ram' => 100, 'disk' => 100));
pe_assert(!$d['allowed'] && in_array('disk_physical', $d['reason_codes'], true), 'T24 not enough physical disk cannot be overridden, even with a 100 percent allowance');
$d = $decide($sample(array('disk_used_b' => 140 * $GB)), array('ram_bytes' => 0, 'disk_bytes' => 10 * $GB, 'staging_bytes' => 400 * $GB), null, array('ram' => 100, 'disk' => 100));
pe_assert(in_array('disk_physical', $d['reason_codes'], true), 'T24 the staging space has to fit too');
$d = $decide($sample(array('disk_used_b' => 440 * $GB)), array('ram_bytes' => 0, 'disk_bytes' => 10 * $GB, 'staging_bytes' => 1 * $GB));
pe_assert(in_array('disk_limit', $d['reason_codes'], true) && !in_array('disk_physical', $d['reason_codes'], true), 'disk over the allowance but physically free is disk_limit, not disk_physical');
foreach (array('disk_total_b' => 0, 'disk_used_b' => 0) as $k => $_) {
    $zero = $sample(array('disk_total_b' => 0, 'disk_used_b' => 0)); // the Windows agent reporting 0/0
}
$d = $decide($zero, array('ram_bytes' => 0, 'disk_bytes' => 1, 'staging_bytes' => 0));
pe_assert(!$d['allowed'] && $d['reason_codes'] === array('disk_unknown'), 'T25 a machine reporting disk 0 of 0 is refused as disk_unknown, not treated as unlimited');
$d = $decide($sample(array('disk_total_b' => null, 'disk_used_b' => null)), array('ram_bytes' => 0, 'disk_bytes' => 1, 'staging_bytes' => 0));
pe_assert($d['reason_codes'] === array('disk_unknown'), 'T25 a missing disk reading is refused as disk_unknown');

/* ---------- missing, stale, invalid and exhausted are different reasons ---------- */
pe_assert($decide(null, $cs)['reason_codes'] === array('host_no_data'), 'no reading of the machine: host_no_data');
pe_assert($decide($sample(array('sampled_at' => $now - 7200)), $cs)['reason_codes'] === array('host_stale_data'), 'an old reading: host_stale_data');
pe_assert($decide($sample(array('sampled_at' => $now - 1700)), array('ram_bytes' => 0, 'disk_bytes' => 0, 'staging_bytes' => 0))['allowed'], 'a reading under 30 minutes old counts');
pe_assert($decide($sample(array('is_up' => 0)), $cs)['reason_codes'] === array('host_not_answering'), 'a fresh reading that says down: host_not_answering');
$d = $decide($sample(array('mem_total_b' => null, 'mem_used_b' => null, 'disk_total_b' => null, 'disk_used_b' => null)), $cs);
pe_assert($d['reason_codes'] === array('ram_unknown', 'disk_unknown') && $d['confidence'] === 'incomplete', 'missing RAM and disk numbers are refused with their own codes, and all failures are listed');
pe_assert($decide($sample(array('mem_used_b' => 12 * $GB)), $unknown)['reason_codes'] === array('ram_limit'), 'a machine over its RAM allowance: ram_limit');
$d = $decide($sample(array('cpu_pct' => 95.0)), array('ram_bytes' => 0, 'disk_bytes' => 0, 'staging_bytes' => 0));
pe_assert($d['allowed'] && $d['current']['cpu_pct'] === 95.0, 'a machine at 95 percent CPU is still available: CPU is shown, never judged');
$d = $decide($sample(array('cpu_pct' => null, 'cores' => null)), array('ram_bytes' => 0, 'disk_bytes' => 0, 'staging_bytes' => 0));
pe_assert($d['allowed'] && $d['current']['cpu_pct'] === null && !in_array('cpu_unknown', $d['reason_codes'], true), 'a machine that does not report its CPU is still available');
$held = array('ram_bytes' => 7 * $GB, 'disk_bytes' => 0);
pe_assert(!$decide($sample(), $csPerSlot, $held)['allowed'] && $decide($sample(), $csPerSlot)['allowed'], 'orders already reserved on the machine count against it');

/* ---------- the structured decision carries what the administrator needs ---------- */
$d = $decide($sample(), $csPerSlot, null, array('ram' => 80, 'disk' => 85, 'sources' => array('ram' => 'agent', 'disk' => 'global')));
pe_assert($d['allowed'] && $d['reason'] === '' && $d['totals']['ram_bytes'] == 16 * $GB && $d['current']['ram_bytes'] == 4 * $GB
    && $d['requested']['ram_bytes'] == $csPerSlot['ram_bytes'] && $d['limits']['ram'] == 80 && $d['limit_sources']['ram'] === 'agent'
    && $d['requirement_source'] === 'guess:goldsrc' && $d['sampled_at'] === $now - 60 && $d['confidence'] === 'fresh'
    && $d['projected_pct']['ram'] > 25 && $d['projected_pct']['ram'] < 30, 'the decision reports totals, current, requested, projected, limits and their sources, requirement source, time and confidence');
pe_assert(placement_estimate_decide($sample(), $csPerSlot, $noHeld, $limits, $now) === '' && placement_estimate_decide(null, $csPerSlot, $noHeld, $limits, $now) !== '', 'the old text form still works');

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
$small = placement_effective_demand('rust', 4, null, 'per_slot');
$large = placement_effective_demand('rust', 64, null, 'per_slot');
$tight = $sample(array('mem_used_b' => (int)(3.5 * $GB)));
pe_assert($decide($tight, $small)['allowed'] && !$decide($tight, $large)['allowed'], 'T39 a larger order gets its own evaluation and can be refused while the small one is allowed');

/* ---------- the guesses ---------- */
pe_assert(placement_game_family('csgo128') === 'csgo' && placement_game_family('csgo_win32') === 'csgo', 'CS:GO keys (with or without a platform suffix) are CS:GO');
pe_assert(placement_game_family('cs2') === 'cs2' && placement_guess_demand('cs2', 10)['disk_bytes'] === 71106011864, 'CS2 uses its measured install size (71,106,011,864 bytes)');
pe_assert(placement_game_family('GarrysMod_win32') === 'garrysmod' && placement_game_family('dods_win32') === 'source' && placement_game_family('dod_win32') === 'goldsrc', 'Garry\'s Mod, DoD:S and DoD are told apart');
pe_assert(placement_game_family('urban_terror_4') === 'quake3' && placement_game_family('feedthebeast_win32') === 'modpack' && placement_game_family('arma2oa') === 'arma2' && placement_game_family('arma3_win64') === 'arma3', 'Urban Terror, Feed The Beast, Arma 2 OA and Arma 3 are recognised');
pe_assert(placement_game_family('7daystodie') === 'survival' && placement_game_family('arkse_win64') === 'ark' && placement_game_family('rust') === 'rust' && placement_game_family('dayz') === 'dayz', '7 Days to Die, ARK, Rust and DayZ are recognised');
pe_assert(placement_game_family('totally_new_game') === null, 'an unknown game has no family (so it uses the general fallback)');
pe_assert(placement_effective_demand('rust', 50, null, 'per_slot')['ram_bytes'] > placement_effective_demand('rust', 10, null, 'per_slot')['ram_bytes'], 'more player slots need more RAM');
foreach (placement_guess_families() as $name => $f) {
    pe_assert($f["ram_base_mb"] > 0 && $f["cpu_base"] > 0 && $f["disk_gb"] > 0, "the guess for \"$name\" is complete");
}
echo "All placement estimate tests passed.\n";

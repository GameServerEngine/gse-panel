<?php
// Placement by estimate ("allow unless proven otherwise"): plain logic, no database.
//   php modules/billing/tests/PlacementEstimateTest.php

require_once __DIR__ . '/../includes/placement_estimate.php';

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

/* ---------- missing data is never a reason to refuse ---------- */
$cs2 = placement_guess_demand('cs2', 16);
pe_assert(placement_estimate_decide(null, $cs2, $noHeld, $limits, $now) === '', 'no reading of the machine: the order is allowed');
pe_assert(placement_estimate_decide($sample(array('sampled_at' => $now - 7200)), $cs2, $noHeld, $limits, $now) === '', 'an old reading proves nothing: allowed (even one that said down)');
pe_assert(placement_estimate_decide($sample(array('sampled_at' => $now - 7200, 'is_up' => 0)), $cs2, $noHeld, $limits, $now) === '', 'a stale "down" reading does not block either');
pe_assert(placement_estimate_decide($sample(array('mem_total_b' => null, 'mem_used_b' => null, 'disk_total_b' => null, 'cores' => null, 'cpu_pct' => null)), $cs2, $noHeld, $limits, $now) === '', 'readings with no numbers (a Windows machine that reports less) are not proof: allowed');
$unknown = placement_guess_demand('some_game_nobody_knows', 32);
pe_assert($unknown['ram_bytes'] === 0 && $unknown['disk_bytes'] === 0 && $unknown['cpu_cores'] === 0.0 && $unknown['source'] === 'none', 'a game with no data and no guess needs 0 and counts as installed');
pe_assert(placement_estimate_decide($sample(), $unknown, $noHeld, $limits, $now) === '', 'so it is allowed on a machine with room');

/* ---------- proven otherwise ---------- */
pe_assert(placement_estimate_decide($sample(array('is_up' => 0)), $unknown, $noHeld, $limits, $now) === 'the machine is not answering', 'a fresh reading that says the machine is not answering blocks it');
pe_assert(placement_estimate_decide($sample(array('mem_used_b' => 12 * $GB)), $unknown, $noHeld, $limits, $now) === 'not enough RAM left (estimated)', 'a machine already over its RAM limit blocks even a game with no data');
pe_assert(placement_estimate_decide($sample(array('disk_used_b' => 450 * $GB)), $unknown, $noHeld, $limits, $now) === 'not enough disk left (estimated)', 'a machine already over its disk limit blocks');
pe_assert(placement_estimate_decide($sample(array('cpu_pct' => 95.0)), $unknown, $noHeld, $limits, $now) === 'not enough CPU left (estimated)', 'a machine already over its CPU limit blocks');
pe_assert(placement_estimate_decide($sample(array('disk_used_b' => 400 * $GB)), $cs2, $noHeld, $limits, $now) === 'not enough disk left (estimated)', 'a known game blocks when its guessed install no longer fits (CS2 is about 66 GiB)');
pe_assert(placement_estimate_decide($sample(array('mem_used_b' => 8 * $GB)), placement_guess_demand('rust', 50), $noHeld, $limits, $now) === 'not enough RAM left (estimated)', 'a known game blocks when its guessed RAM no longer fits');
$held = array('ram_bytes' => 7 * $GB, 'disk_bytes' => 0, 'cpu_cores' => 0.0);
pe_assert(placement_estimate_decide($sample(), placement_guess_demand('cstrike', 16), $held, $limits, $now) === 'not enough RAM left (estimated)', 'orders already reserved on the machine count against it');
pe_assert(placement_estimate_decide($sample(), placement_guess_demand('cstrike', 16), $noHeld, $limits, $now) === '', 'the same game fits when nothing is reserved');

/* ---------- the guesses ---------- */
$cs = placement_guess_demand('cstrike', 16);
pe_assert($cs['source'] === 'guess:goldsrc' && $cs['ram_bytes'] === (256 + 8 * 16) * 1048576, 'CS 1.6 is a light GoldSrc game: 256 MB plus 8 MB a slot');
pe_assert(placement_game_family('csgo128') === 'csgo' && placement_game_family('csgo_win32') === 'csgo', 'CS:GO keys (with or without a platform suffix) are CS:GO');
pe_assert(placement_game_family('cs2') === 'cs2' && placement_guess_demand('cs2', 10)['disk_bytes'] === 71106011864, 'CS2 uses its measured install size (71,106,011,864 bytes)');
pe_assert(placement_game_family('GarrysMod_win32') === 'garrysmod' && placement_game_family('dods_win32') === 'source' && placement_game_family('dod_win32') === 'goldsrc', 'Garry\'s Mod, DoD:S and DoD are told apart');
pe_assert(placement_game_family('urban_terror_4') === 'quake3' && placement_game_family('feedthebeast_win32') === 'modpack' && placement_game_family('arma2oa') === 'arma2' && placement_game_family('arma3_win64') === 'arma3', 'Urban Terror, Feed The Beast, Arma 2 OA and Arma 3 are recognised');
pe_assert(placement_game_family('7daystodie') === 'survival' && placement_game_family('arkse_win64') === 'ark' && placement_game_family('rust') === 'rust' && placement_game_family('dayz') === 'dayz', '7 Days to Die, ARK, Rust and DayZ are recognised');
pe_assert(placement_game_family('totally_new_game') === null, 'an unknown game has no family (so it needs 0)');
pe_assert(placement_guess_demand('rust', 50)['ram_bytes'] > placement_guess_demand('rust', 10)['ram_bytes'], 'more player slots need more RAM');
foreach (placement_guess_families() as $name => $f) {
    pe_assert(count($f) === 5 && $f[0] > 0 && $f[3] > 0, "the guess for \"$name\" is complete");
}
echo "All placement estimate tests passed.\n";

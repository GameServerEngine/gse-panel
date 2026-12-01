<?php
// The bundled game resource dataset: exact identity and precedence. No database.
//   php modules/billing/tests/GameProfilesTest.php

require_once __DIR__ . '/../includes/placement_estimate.php';

function gp_assert($ok, $message)
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$data = game_profiles_dataset();
$original = $data;
gp_assert(isset($data['version']) && $data['version'] >= 1 && !empty($data['date']), 'the dataset has a version and a date');

/* every game XML has its own row, and every row names a real family or general */
$keys = array();
foreach (glob(__DIR__ . '/../../config_games/server_configs/*.xml') as $file) {
    $xml = @simplexml_load_file($file);
    if ($xml !== false) {
        $keys[] = trim((string)$xml->game_key);
    }
}
$missing = array();
foreach ($keys as $key) {
    if (!isset($data['games'][$key])) {
        $missing[] = $key;
    }
}
gp_assert(count($keys) > 200 && $missing === array(), 'every game XML has its own dataset row' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''));
$badFamily = array();
foreach ($data['games'] as $key => $row) {
    if ($row['family'] !== 'general' && !isset($data['families'][$row['family']])) {
        $badFamily[] = $key;
    }
}
gp_assert($badFamily === array(), 'every row uses a known family or general');
$orphans = array_diff(array_keys($data['games']), $keys);
gp_assert($orphans === array(), 'no dataset row is for a game that does not exist');

/* exact identity: the cases from the phase 1 audit */
gp_assert(placement_game_family('citadelfwf') === 'survival', 'Citadel: Forged with Fire is a survival game, not light_misc and not a Source mod');
gp_assert(placement_game_family('harsh') === 'ue_shooter', 'Operation Harsh Doorstop is an Unreal Engine shooter, not a legacy mod');
$harsh = placement_effective_demand('harsh', 32);
gp_assert($harsh['ram_bytes'] >= (4096 + 40 * 32) * 1048576 && $harsh['evidence']['class'] === 'estimated' && $harsh['evidence']['confidence'] === 'low', 'Harsh Doorstop gets its own estimate, labelled estimated with low confidence');
gp_assert(placement_game_family('ets2') === null, 'Euro Truck Simulator 2 does not inherit the Quake 3 family from "et"');
gp_assert(placement_game_family('mcvietnam') === 'source', 'Military Conflict: Vietnam is not Minecraft');
gp_assert(placement_game_family('codenamecure') === null, 'Codename CURE is not Call of Duty');
gp_assert(placement_game_family('dayz_arma2co') === 'arma2' && placement_game_family('dayz_epoch_mod') === 'arma2', 'DayZ Mod and Epoch are Arma 2 mods, not DayZ Standalone');
gp_assert(placement_game_family('insurgencysandstorm') === 'ue_shooter' && placement_game_family('insurgency') === 'source', 'Insurgency Sandstorm and Insurgency are told apart');
gp_assert(placement_game_family('citadelfwf_extra') === null && placement_game_family('cs') === null && placement_game_family('etc') === null, 'a key that only starts like a known game gets the general fallback');
gp_assert(placement_game_family('CSGO_win32') === 'csgo', 'a platform suffix and capital letters are ignored for an exact key');
$general = placement_effective_demand('some_game_nobody_knows', 10);
gp_assert($general['level'] === 'general' && $general['source'] === 'general' && $general['evidence']['source'] !== '', 'an unlisted game is clearly marked as the general fallback');
gp_assert(placement_effective_demand('rust', 10)['level'] === 'family', 'a game with only a family is marked family level');

/* precedence: manual > measured > researched > bundled > family > general */
$measured = array('ram_base_mb' => 5000, 'ram_slot_mb' => 10, 'cpu_base' => 1.5, 'cpu_slot' => 0.02, 'disk_gb' => 12, 'staging_gb' => 3);
$manual = array('mode' => 'manual', 'ram_base_mb' => 9000, 'ram_slot_mb' => null, 'cpu_base' => null, 'cpu_slot' => null, 'disk_gb' => null, 'staging_gb' => null);
$measuredMode = array('mode' => 'measured');
$both = placement_effective_demand('rust', 0, $manual, null, $measured);
gp_assert($both['level'] === 'manual' && $both['ram_bytes'] === 9000 * 1048576, 'an administrator override beats everything');
$m = placement_effective_demand('rust', 0, $measuredMode, null, $measured);
gp_assert($m['level'] === 'measured' && $m['ram_bytes'] === 5000 * 1048576 && $m['sources']['disk_gb'] === 'measured', 'an approved measured profile beats the bundled numbers');

$withGame = $original;
$withGame['games']['rust'] = array('family' => 'rust', 'ram_base_mb' => 7000, 'evidence' => array('class' => 'researched', 'source' => 'test', 'confidence' => 'medium'));
$withGame['games']['arma3'] = array('family' => 'arma3', 'ram_base_mb' => 4500);
game_profiles_dataset($withGame);
$res = placement_effective_demand('rust', 0);
gp_assert($res['level'] === 'researched' && $res['ram_bytes'] === 7000 * 1048576 && $res['sources']['ram_slot_mb'] === 'family:rust' && $res['evidence']['class'] === 'researched', 'a researched game row beats the family, field by field');
$bun = placement_effective_demand('arma3', 0);
gp_assert($bun['level'] === 'bundled' && $bun['sources']['ram_base_mb'] === 'bundled:arma3', 'a bundled game row beats the family and is marked bundled');
gp_assert(placement_effective_demand('rust', 0, $manual, null, $measured)['ram_bytes'] === 9000 * 1048576, 'an administrator override still beats a researched row');
game_profiles_dataset($original);
gp_assert(placement_effective_demand('rust', 0)['ram_bytes'] === 6144 * 1048576, 'the bundled data is never changed by a lookup');

echo "All game profile tests passed.\n";

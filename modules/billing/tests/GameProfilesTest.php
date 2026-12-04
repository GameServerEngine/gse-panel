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
foreach (array_merge(glob(__DIR__ . '/../../config_games/server_configs/*.xml'), glob(__DIR__ . '/../../config_games/server_configs/inactive/*.xml'), glob(__DIR__ . '/../../config_games/server_configs/*.xml.inactive')) as $file) {
    // Total Conversion configs (<base>_mod_<name>.xml) are not sold, so they need no sizing row of their own.
    if (strpos(basename($file), '_mod_') !== false) { // also covers <base>_mod_<name>.xml.inactive
        continue;
    }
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
$harsh = placement_effective_demand('harsh', 32, null, 'per_slot');
gp_assert($harsh['ram_bytes'] >= (4096 + 40 * 32) * 1048576 && $harsh['evidence']['class'] === 'estimated' && $harsh['evidence']['confidence'] === 'low', 'Harsh Doorstop gets its own estimate, labelled estimated with low confidence');
gp_assert(placement_game_family('ets2') === null, 'Euro Truck Simulator 2 does not inherit the Quake 3 family from "et"');
gp_assert(placement_game_family('mcvietnam') === 'source', 'Military Conflict: Vietnam is not Minecraft');
gp_assert(placement_game_family('codenamecure') === null, 'Codename CURE is not Call of Duty');
gp_assert(placement_game_family('insurgencysandstorm') === 'ue_shooter' && placement_game_family('insurgency') === 'source', 'Insurgency Sandstorm and Insurgency are told apart');
gp_assert(placement_game_family('citadelfwf_extra') === null && placement_game_family('cs') === null && placement_game_family('etc') === null, 'a key that only starts like a known game gets the general fallback');
gp_assert(placement_game_family('CSGO_win32') === 'csgo', 'a platform suffix and capital letters are ignored for an exact key');
$general = placement_effective_demand('some_game_nobody_knows', 10);
gp_assert($general['level'] === 'general' && $general['source'] === 'general' && $general['evidence']['source'] !== '', 'an unlisted game is clearly marked as the general fallback');
gp_assert(placement_effective_demand('rust', 10)['level'] === 'family', 'a game with only a family is marked family level');

/* precedence: manual > researched > bundled > family > general (measured usage is only a hint on the review table) */
$manual = array('mode' => 'manual', 'ram_base_mb' => 9000, 'ram_slot_mb' => null, 'cpu_base' => null, 'cpu_slot' => null, 'disk_gb' => null, 'staging_gb' => null);
$both = placement_effective_demand('rust', 0, $manual);
gp_assert($both['level'] === 'manual' && $both['ram_bytes'] === 9000 * 1048576, 'an administrator override beats everything');
$oldMeasured = placement_effective_demand('rust', 0, array('mode' => 'measured', 'ram_base_mb' => 5000));
gp_assert($oldMeasured['level'] === 'family' && $oldMeasured['sources']['disk_gb'] !== 'measured', 'there is no measured layer: an old MEASURED row is read as the default');

$withGame = $original;
$withGame['games']['rust'] = array('family' => 'rust', 'ram_base_mb' => 7000, 'evidence' => array('class' => 'researched', 'source' => 'test', 'confidence' => 'medium'));
$withGame['games']['arma3'] = array('family' => 'arma3', 'ram_base_mb' => 4500);
game_profiles_dataset($withGame);
$res = placement_effective_demand('rust', 0, null, 'per_slot');
gp_assert($res['level'] === 'researched' && $res['ram_bytes'] === 7000 * 1048576 && $res['sources']['ram_slot_mb'] === 'family:rust' && $res['evidence']['class'] === 'researched', 'a researched game row beats the family, field by field');
$bun = placement_effective_demand('arma3', 0);
gp_assert($bun['level'] === 'bundled' && $bun['sources']['ram_base_mb'] === 'bundled:arma3', 'a bundled game row beats the family and is marked bundled');
gp_assert(placement_effective_demand('rust', 0, $manual)['ram_bytes'] === 9000 * 1048576, 'an administrator override still beats a researched row');
game_profiles_dataset($original);
gp_assert(placement_effective_demand('rust', 0, null, 'per_slot')['ram_bytes'] === 6144 * 1048576, 'the bundled data is never changed by a lookup');

echo "All game profile tests passed.\n";

/* flat ordering mode: RAM is one fixed amount per game server, whatever the slot count; the per-slot model and the source labels are untouched */
$flat10 = placement_effective_demand('dayz', 10, null, 'flat');
$flat127 = placement_effective_demand('dayz', 127, null, 'flat');
gp_assert($flat10['ram_bytes'] === placement_flat_ram_mb() * 1048576 && $flat127['ram_bytes'] === $flat10['ram_bytes'], 'flat mode asks for the same RAM at 10 and at 127 slots');
gp_assert($flat10['ram_mode'] === 'flat' && $flat10['source'] === 'guess:dayz', 'flat mode keeps the source label and reports its mode separately');
gp_assert(placement_effective_demand('dayz', 64, null, 'per_slot')['ram_bytes'] === (6144 + 40 * 64) * 1048576, 'per-slot mode still gives the family numbers (dayz at 64 slots = 8704 MiB)');
gp_assert(placement_effective_demand('dayz', 64, $manual, 'flat')['ram_bytes'] === (9000 + 40 * 64) * 1048576, 'an administrator manual row (its base, the inherited family per-slot figure) still beats flat mode');

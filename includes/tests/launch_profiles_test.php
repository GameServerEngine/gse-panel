<?php
// Launch profiles (includes/launch_profiles.php) with the 7 Days to Die game config.
$root = dirname(__DIR__, 2);
chdir($root);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/helpers.php';
require_once $root . '/modules/config_games/server_config_parser.php';
require_once $root . '/includes/launch_profiles.php';

$fail = 0;
function check($ok, $name) { global $fail; echo ($ok ? 'ok ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; }

// A pretend agent: rfile_exists answers from a list of files.
class FakeRemote { public $files = array(); function rfile_exists($path) { return in_array($path, $this->files, true) ? 1 : 0; } }
$remote = new FakeRemote();
$home = array('home_id' => 0, 'game_root' => '/home/gameserver/957/gamefiles');
$keys = function ($profiles) { return implode(',', array_map(function ($p) { return $p['key']; }, $profiles)); };

$linux = read_server_config($root . '/modules/config_games/server_configs/7daystodie.xml', 'linux');
check($linux !== false, 'the 7 Days to Die config reads for Linux');
$profiles = launch_profiles_from_xml($linux);
check($keys($profiles) === 'bepinex,bepinex_pack,standard', 'Linux has BepInEx, the uploaded pack and Standard');
check($profiles[0]['mode'] === 'wrap' && $profiles[0]['requires'] === array('run_bepinex.sh', 'BepInEx/core/BepInEx.Preloader.dll'), 'BepInEx wraps with run_bepinex.sh and needs the preloader');

$all = launch_profiles_check_files($remote, $home['game_root'], $profiles);
list($picked) = launch_profile_choose($all, 'auto');
check($picked['key'] === 'standard', 'without BepInEx files Automatic is the standard game');
list($none, $error) = launch_profile_choose($all, 'bepinex');
check($none === null && strpos($error, 'run_bepinex.sh was not found') !== false, 'a pinned profile with missing files is refused with the file name');

$remote->files = array($home['game_root'] . '/BepInEx/core/BepInEx.Preloader.dll', $home['game_root'] . '/doorstop_libs/libdoorstop_x64.so');
list($picked) = launch_profile_choose(launch_profiles_check_files($remote, $home['game_root'], $profiles), 'auto');
check($picked['key'] === 'bepinex_pack', 'an uploaded pack without run_bepinex.sh uses the doorstop environment');
check(strpos($picked['environment_variables'], 'DOORSTOP_ENABLED=1') !== false, 'that profile sets the doorstop variables');

$remote->files[] = $home['game_root'] . '/run_bepinex.sh';
list($picked) = launch_profile_choose(launch_profiles_check_files($remote, $home['game_root'], $profiles), 'auto');
check($picked['key'] === 'bepinex' && launch_agent_value($picked) === 'wrap|run_bepinex.sh', 'the official install starts through run_bepinex.sh');
list($picked) = launch_profile_choose(launch_profiles_check_files($remote, $home['game_root'], $profiles), 'standard');
check($picked['key'] === 'standard', 'the customer can still pick the standard game');

$windows = read_server_config($root . '/modules/config_games/server_configs/7daystodie.xml', 'windows');
$win_profiles = launch_profiles_from_xml($windows);
check($keys($win_profiles) === 'bepinex,standard', 'Windows has BepInEx and Standard');
check($win_profiles[1]['args'] === '--doorstop-enabled false', 'the Windows standard game switches the loader off');
check(launch_merge_args('-quit', $win_profiles[1]) === '-quit --doorstop-enabled false', 'profile arguments go at the end');

// A game without profiles gets the standard start only.
$csgo = simplexml_load_string('<game_config><cli_template>-game csgo</cli_template></game_config>');
check($keys(launch_profiles_for_home(null, $csgo, 0)) === 'standard', 'a game without profiles offers the standard game');

// Locked parameters.
$xml = simplexml_load_string('<game_config><cli_params><cli_param id="PORT" cli_string="-port" options="s"/><cli_param id="MAP" cli_string="+map" options="s"/></cli_params><reserve_ports><port type="add" id="RCON" cli_string="-rconport ">2</port></reserve_ports><locked_params>-configfile</locked_params></game_config>');
$locked = launch_locked_params($xml);
check(in_array('-port', $locked, true) && in_array('-rconport', $locked, true) && in_array('-configfile', $locked, true) && !in_array('+map', $locked, true), 'locked: port, reserved ports and locked_params, not the map');
check(launch_extra_params_problem('-maxfps 60 -port 2100', $locked) === '-port', 'extra parameters cannot set the port');
check(launch_extra_params_problem('-PORT=2100', $locked) === '-port', 'nor with = or capitals');
check(launch_extra_params_problem('-portal 1 +map de_dust2', $locked) === '', 'other parameters are fine');

// A profile's own template replaces the game's.
$tpl = simplexml_load_string('<game_config><cli_template>-a %PORT%</cli_template></game_config>');
launch_apply_template($tpl, array('cli_template' => '-b %PORT% & more'));
check((string)$tpl->cli_template === '-b %PORT% & more', 'a profile template replaces the game template');

// The BepInEx profile's pre-start still adds the Mono line once (BepInEx and Undead Legacy guides).
$script = $profiles[0]['pre_start'];
$dir = sys_get_temp_dir() . '/gse_launch_' . getmypid();
mkdir("$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono", 0700, true);
file_put_contents("$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono/config", "<configuration>\n</configuration>\n");
file_put_contents("$dir/pre.sh", $script . "\n" . $script . "\n");
shell_exec('cd ' . escapeshellarg($dir) . ' && sh pre.sh 2>/dev/null');
check(substr_count(file_get_contents("$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono/config"), 'libdl.so.2') === 1, 'the Mono line is added once');
shell_exec('rm -rf ' . escapeshellarg($dir));

// "Start with" option text: the command that runs.
$exe = '7DaysToDieServer.x86_64';
$labels = launch_option_labels($all, $exe);
check($labels['standard'] === '7DaysToDieServer.x86_64', 'label: Standard is the plain executable');
check($labels['bepinex'] === './run_bepinex.sh 7DaysToDieServer.x86_64 (run_bepinex.sh not found)', 'label: BepInEx wraps run_bepinex.sh, with the missing file');
check($labels['bepinex_pack'] === 'LD_PRELOAD=libdoorstop_x64.so 7DaysToDieServer.x86_64 (BepInEx/core/BepInEx.Preloader.dll not found)', 'label: the uploaded pack shows LD_PRELOAD');
check($labels['auto'] === 'Automatic: 7DaysToDieServer.x86_64', 'label: Automatic names the command it would pick');
$remote->files = array('/home/gameserver/957/gamefiles/run_bepinex.sh', '/home/gameserver/957/gamefiles/BepInEx/core/BepInEx.Preloader.dll');
$ready = launch_profiles_check_files($remote, $home['game_root'], $profiles);
check(launch_option_labels($ready, $exe)['auto'] === 'Automatic: ./run_bepinex.sh 7DaysToDieServer.x86_64', 'label: Automatic follows the first profile that can start');
$remote->files = array();
$windows = read_server_config($root . '/modules/config_games/server_configs/7daystodie.xml', 'windows');
$win_labels = launch_option_labels(launch_profiles_check_files($remote, 'C:/g', launch_profiles_from_xml($windows)), '7DaysToDieServer.exe');
check($win_labels['standard'] === '7DaysToDieServer.exe --doorstop-enabled false', 'label: Windows Standard shows its arguments');
$stuck = launch_profiles_check_files($remote, $home['game_root'], array(array_merge(launch_standard_profile(), array('requires' => array('x.sh')))));
check(launch_option_labels($stuck, $exe)['auto'] === 'Automatic', 'label: plain Automatic when nothing can start');
$twins = launch_profiles_check_files($remote, $home['game_root'], array(
	array_merge(launch_standard_profile(), array('key' => 'a', 'name' => 'First')),
	array_merge(launch_standard_profile(), array('key' => 'b', 'name' => 'Second')),
	array_merge(launch_standard_profile(), array('key' => 'c', 'name' => 'Third', 'args' => '-x'))));
$twin_labels = launch_option_labels($twins, $exe);
check($twin_labels['a'] === "$exe (First)" && $twin_labels['b'] === "$exe (Second)" && $twin_labels['c'] === "$exe -x", 'label: only identical options get the profile name');

exit($fail ? 1 : 0);

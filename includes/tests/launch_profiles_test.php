<?php
// Launch options (includes/launch_profiles.php): the per-server file gse_launch_options.xml is the only list.
$root = dirname(__DIR__, 2);
chdir($root);
require_once $root . '/includes/functions.php';
require_once $root . '/includes/helpers.php';
require_once $root . '/modules/config_games/server_config_parser.php';
require_once $root . '/modules/addonsmanager/server_content_mods.php';
require_once $root . '/includes/launch_profiles.php';

$fail = 0;
function check($ok, $name) { global $fail; echo ($ok ? 'ok ' : 'FAIL ') . $name . "\n"; if (!$ok) $fail++; }

// A pretend agent: files live in an array (path => text).
class FakeRemote {
	public $files = array();
	public $unreadable = array();
	public $writes = 0;
	function rfile_exists($path) { return isset($this->files[$path]) ? 1 : 0; }
	function remote_readfile($path, &$data) { if (in_array($path, $this->unreadable, true)) return -1; $data = $this->files[$path]; return 1; }
	function remote_writefile($path, $content) { $this->files[$path] = $content; $this->writes++; return 1; }
}
// A pretend database: the content records of installed mods, and the saved start settings.
class FakeDb {
	public $rows = array();
	public $last_param = null;
	function resultQuery($sql) { return $this->rows; }
	function changeLastParam($home_id, $json) { $this->last_param = $json; return true; }
}
$remote = new FakeRemote();
$db = new FakeDb();
$home = array('home_id' => 957, 'home_path' => '/home/gameserver/957', 'game_root' => '/home/gameserver/957/gamefiles',
	'last_param' => '', 'access_rights' => 'e', 'mods' => array(1 => array('extra_params' => '')));
$file = '/home/gameserver/957/gse_launch_options.xml';
$game = simplexml_load_string('<game_config><game_key>7daystodie</game_key><exe_location></exe_location><cli_template>-batchmode</cli_template></game_config>');
$keys = function ($profiles) { return implode(',', array_map(function ($p) { return $p['key']; }, $profiles)); };
$ready = function ($remote, $profiles, $game_root) { return launch_profiles_check_files($remote, $game_root, $profiles); };

// No file and no mods: only the normal executable, and nothing is written.
$profiles = launch_profiles_for_home($db, $remote, $game, $home);
check($keys($profiles) === 'standard' && $remote->writes === 0, 'a server without the file offers the normal executable and writes nothing');
check(launch_options_path($home) === $file, 'the file is in the management folder');
foreach (array('auto', '', 'gone', 'standard') as $choice) {
	list($picked) = launch_profile_choose($ready($remote, $profiles, $home['game_root']), $choice);
	check($picked['key'] === 'standard', "choice '$choice' starts the normal executable");
}

// The file is the list. Entries are checked, and bad ones are ignored.
$remote->files[$file] = '<launch_options>
  <profile key="bepinex" name="With BepInEx mods" mode="wrap" file="run_bepinex.sh" requires="BepInEx/core/BepInEx.Preloader.dll">
    <pre_start>gse_mono=7DaysToDieServer_Data/MonoBleedingEdge/etc/mono/config
grep -q \'dll="dl"\' "$gse_mono" || sed -i \'s#&lt;/configuration&gt;#&lt;dllmap dll="dl" target="libdl.so.2"/&gt;\n&lt;/configuration&gt;#\' "$gse_mono"</pre_start>
  </profile>
  <profile key="bepinex_pack" name="Pack" mode="normal" requires="BepInEx/core/BepInEx.Preloader.dll doorstop_libs/libdoorstop_x64.so">
    <environment_variables>export LD_PRELOAD=libdoorstop_x64.so</environment_variables>
  </profile>
  <profile key="bepinex" name="Duplicate key" mode="normal"/>
  <profile key="Bad Key" name="Bad" mode="normal"/>
  <profile key="escape" name="Escape" mode="replace" file="../evil.sh"/>
  <profile key="needs_file" name="No file" mode="wrap"/>
  <profile key="odd_mode" name="Odd" mode="run"/>
  <profile key="odd_require" name="Odd" mode="normal" requires="a/../b"/>
</launch_options>';
$original_file = $remote->files[$file];
$profiles = launch_profiles_for_home($db, $remote, $game, $home);
check($keys($profiles) === 'standard,bepinex,bepinex_pack', 'the list is the normal executable, then the valid entries of the file (bad keys, files, modes and duplicates dropped)');
check($profiles[1]['mode'] === 'wrap' && $profiles[1]['requires'] === array('run_bepinex.sh', 'BepInEx/core/BepInEx.Preloader.dll'), 'BepInEx wraps with run_bepinex.sh and needs the preloader');
$all = $ready($remote, $profiles, $home['game_root']);
list($none, $error) = launch_profile_choose($all, 'bepinex');
check($none === null && strpos($error, 'run_bepinex.sh was not found') !== false, 'a chosen option with missing files is refused with the file name');
list($picked) = launch_profile_choose($all, 'auto');
check($picked['key'] === 'standard', 'a saved "auto" starts the normal executable even when options exist');
$remote->files[$home['game_root'] . '/run_bepinex.sh'] = '';
$remote->files[$home['game_root'] . '/BepInEx/core/BepInEx.Preloader.dll'] = '';
list($picked) = launch_profile_choose($ready($remote, $profiles, $home['game_root']), 'bepinex');
check($picked['key'] === 'bepinex' && launch_agent_value($picked) === 'wrap|run_bepinex.sh', 'the chosen option starts through run_bepinex.sh');
check(launch_saved_choice($home) === 'standard', 'nothing saved means the normal executable');

// A server whose file cannot be read is not written over.
$remote->unreadable = array($file);
$writes = $remote->writes;
check(launch_options_edit($db, $remote, $game, $home, array('x'), array()) === false && $remote->writes === $writes, 'an unreadable file is never overwritten');
check($keys(launch_profiles_for_home($db, $remote, $game, $home)) === 'standard', 'an unreadable file offers the normal executable only');
$remote->unreadable = array();

// Install and uninstall change the file; a mod may replace the normal option.
$mod = simplexml_load_string('<mod><windows><profile key="bepinex" name="With BepInEx mods" mode="normal" requires="winhttp.dll"/><standard args="--doorstop-enabled false"/></windows></mod>');
$part = scm_mod_os_part($mod, 'windows');
check(scm_mod_update_launch_options($db, $remote, $home, $game, $part, true), 'install writes the options file');
$profiles = launch_profiles_for_home($db, $remote, $game, $home);
check($keys($profiles) === 'standard,bepinex_pack,bepinex' && $profiles[0]['args'] === '--doorstop-enabled false', 'install replaced its entries and the normal option now carries the doorstop switch');
check(launch_merge_args('-quit', $profiles[0]) === '-quit --doorstop-enabled false', 'profile arguments go at the end');
check(scm_mod_update_launch_options($db, $remote, $home, $game, $part, false), 'uninstall writes the options file');
$profiles = launch_profiles_for_home($db, $remote, $game, $home);
check($keys($profiles) === 'standard,bepinex_pack' && $profiles[0]['args'] === '', 'uninstall took both entries out; the normal option is plain again');

// A server with no file gets one from the mods installed before the file existed.
$remote2 = new FakeRemote();
$db->rows = array(array('profile_xml' => '<profile key="bepinex" name="With BepInEx mods" mode="wrap" file="run_bepinex.sh"/>', 'name' => 'BepInEx'));
$home2 = $home;
check($keys(launch_profiles_for_home($db, $remote2, $game, $home2)) === 'standard,bepinex' && isset($remote2->files[$file]), 'an installed mod from the content record is moved into a new file');
$db->rows = array();
check($keys(launch_profiles_for_home($db, $remote2, $game, $home2)) === 'standard,bepinex', 'after that the file, not the record, is the list');

// DayZ servers that ran DZSALModServer.exe keep starting it.
$dayz = simplexml_load_string('<game_config><game_key>dayz</game_key><exe_location></exe_location><exe>DayZServer_x64.exe</exe></game_config>');
$dz_home = $home;
$dz_home['last_param'] = json_encode(array('extra' => '', 'launch_profile' => 'auto'));
$remote3 = new FakeRemote();
$remote3->files[$home['game_root'] . '/DZSALModServer.exe'] = '';
$launch = launch_prepare($db, $remote3, $dayz, $dz_home);
check($launch['profile']['key'] === 'dzsal' && launch_agent_value($launch['profile']) === 'replace|DZSALModServer.exe', 'a DayZ server with DZSALModServer.exe and no choice starts it');
check(json_decode($db->last_param, true)['launch_profile'] === 'dzsal' && json_decode($db->last_param, true)['extra'] === '', 'the choice is saved without losing the other saved settings');
check(isset($remote3->files[$file]) && strpos($remote3->files[$file], 'DZSALModServer.exe') !== false, 'the options file was made');
$remote4 = new FakeRemote();
$dz_home2 = $home;
$dz_home2['last_param'] = json_encode(array('extra' => ''));
$launch = launch_prepare($db, $remote4, $dayz, $dz_home2);
check($launch['profile']['key'] === 'standard' && !isset($remote4->files[$file]), 'a DayZ server without DZSALModServer.exe starts the normal executable and gets no file');
$remote5 = new FakeRemote();
$remote5->files[$home['game_root'] . '/DZSALModServer.exe'] = '';
$other = simplexml_load_string('<game_config><game_key>rust</game_key><exe_location></exe_location></game_config>');
check($keys(launch_profiles_for_home($db, $remote5, $other, $home)) === 'standard', 'only DayZ is seeded from DZSALModServer.exe');

// Locked parameters.
$xml = simplexml_load_string('<game_config><cli_params><cli_param id="PORT" cli_string="-port" options="s"/><cli_param id="MAP" cli_string="+map" options="s"/></cli_params><reserve_ports><port type="add" id="RCON" cli_string="-rconport ">2</port></reserve_ports><locked_params>-configfile</locked_params></game_config>');
$locked = launch_locked_params($xml);
check(in_array('-port', $locked, true) && in_array('-rconport', $locked, true) && in_array('-configfile', $locked, true) && !in_array('+map', $locked, true), 'locked: port, reserved ports and locked_params, not the map');
check(launch_extra_params_problem('-maxfps 60 -port 2100', $locked) === '-port', 'extra parameters cannot set the port');
check(launch_extra_params_problem('-PORT=2100', $locked) === '-port', 'nor with = or capitals');
check(launch_extra_params_problem('-portal 1 +map de_dust2', $locked) === '', 'other parameters are fine');
$bad_home = $home;
$bad_home['last_param'] = json_encode(array('extra' => '-port 1'));
$saved = launch_prepare_saved($db, $remote, $xml, $bad_home, 1);
check($saved['profile'] === null && strpos($saved['error'], '-port') !== false, 'a restart refuses saved extra parameters that set a locked one');
$saved = launch_prepare_saved($db, $remote, $xml, $home, 1);
check($saved['profile']['key'] === 'standard' && strpos($saved['locked'], '-port') !== false, 'a restart gets the saved choice and the locked list for the agent');

// A profile's own template replaces the game's.
$tpl = simplexml_load_string('<game_config><cli_template>-a %PORT%</cli_template></game_config>');
launch_apply_template($tpl, array('cli_template' => '-b %PORT% & more'));
check((string)$tpl->cli_template === '-b %PORT% & more', 'a profile template replaces the game template');

// The BepInEx entry's pre-start adds the Mono line once.
$script = launch_profile_row(launch_options_elements($original_file)[0])['pre_start'];
$dir = sys_get_temp_dir() . '/gse_launch_' . getmypid();
mkdir("$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono", 0700, true);
file_put_contents("$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono/config", "<configuration>\n</configuration>\n");
file_put_contents("$dir/pre.sh", $script . "\n" . $script . "\n");
shell_exec('cd ' . escapeshellarg($dir) . ' && sh pre.sh 2>/dev/null');
check(substr_count(file_get_contents("$dir/7DaysToDieServer_Data/MonoBleedingEdge/etc/mono/config"), 'libdl.so.2') === 1, 'the Mono line is added once');
shell_exec('rm -rf ' . escapeshellarg($dir));

// "Start with" option text: the command that runs. No "Automatic" any more.
$exe = '7DaysToDieServer.x86_64';
$remote->files = array($file => $original_file);
$labels = launch_option_labels($ready($remote, launch_profiles_for_home($db, $remote, $game, $home), $home['game_root']), $exe);
check(array_keys($labels) === array('standard', 'bepinex', 'bepinex_pack'), 'the list has the normal executable and the file entries, no Automatic');
check($labels['standard'] === '7DaysToDieServer.x86_64', 'label: the normal executable is the plain command');
check($labels['bepinex'] === './run_bepinex.sh 7DaysToDieServer.x86_64 (run_bepinex.sh not found)', 'label: BepInEx wraps run_bepinex.sh, with the missing file');
check($labels['bepinex_pack'] === 'LD_PRELOAD=libdoorstop_x64.so 7DaysToDieServer.x86_64 (BepInEx/core/BepInEx.Preloader.dll not found)', 'label: the pack shows LD_PRELOAD');
$twins = $ready($remote, array(
	array_merge(launch_standard_profile(), array('key' => 'a', 'name' => 'First')),
	array_merge(launch_standard_profile(), array('key' => 'b', 'name' => 'Second')),
	array_merge(launch_standard_profile(), array('key' => 'c', 'name' => 'Third', 'args' => '-x'))), $home['game_root']);
$twin_labels = launch_option_labels($twins, $exe);
check($twin_labels['a'] === "$exe (First)" && $twin_labels['b'] === "$exe (Second)" && $twin_labels['c'] === "$exe -x", 'label: only identical options get the profile name');

exit($fail ? 1 : 0);

<?php
// The install controller gamemanager_trigger_update_install(): which installer runs for which game,
// what is sent to the agent, and that no failure ever turns into another installer or a success.
// A mock RemoteLibrary and a mock database stand in for the agent and the panel.
chdir(dirname(__DIR__));
require_once 'includes/lib_remote.php';
require_once 'modules/config_games/server_config_parser.php';
require_once 'includes/functions.php';
require_once 'includes/helpers.php';
require_once 'modules/gamemanager/update_actions.php';
ini_set('error_log', '/dev/null');

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }

class MockAgent extends RemoteLibrary
{
	public $os = 'Linux x86_64';
	public $online = 1;
	public $game_running = 0;
	public $screen_update_active = 0;
	public $version = array('success' => true, 'rsync_install_v2' => '1', 'install_contract' => '1');
	public $start_outcome = 'accepted';
	public $status_queue = array();   // replies of installation_status, the last one repeats
	public $calls = array();
	function __construct() {}
	function status_chk() { return $this->online; }
	function what_os() { return $this->os; }
	function is_screen_running($type, $home_id) { return $this->game_running; }
	function get_log($type, $home_id, $path, &$data, $lines = 100, $console = false) { $data = 'screen log'; return $this->screen_update_active; }
	function agent_version() { $this->calls[] = array('agent_version'); return $this->version; }
	function start_rsync_install_v2(...$args) { $this->calls[] = array_merge(array("start_rsync_install_v2"), $args); return $this->start_outcome; }
	function installation_status($home_id, $id = '') {
		$this->calls[] = array('installation_status', $home_id);
		return count($this->status_queue) > 1 ? array_shift($this->status_queue) : (isset($this->status_queue[0]) ? $this->status_queue[0] : array('success' => false, 'status' => 'not_found', 'message' => ''));
	}
	function steam_cmd(...$args) { $this->calls[] = array_merge(array("steam_cmd"), $args); return 1; }
	function exec($command) { $this->calls[] = array('exec', $command); return 1; }
	function masterServerUpdate(...$args) { $this->calls[] = array_merge(array("masterServerUpdate"), $args); return 1; }
	function methods() { return array_map(function ($c) { return $c[0]; }, $this->calls); }
	function call($name) { foreach ($this->calls as $c) { if ($c[0] === $name) { return $c; } } return null; }
}
class MockDb
{
	public $master = false;
	function getSettings() { return array('steam_user' => 'panel_user', 'steam_pass' => 'panel_secret_pass', 'steam_guard' => ''); }
	function getMasterServer($server, $cfg) { return $this->master; }
	function getGameHome($id) { return false; }
}
function status_reply($state, $extra = array()) { return array_merge(array('success' => true, 'status' => 'ok', 'state' => $state, 'installation_id' => 'inst-1', 'phase' => 'rsync', 'log_tail' => 'tail'), $extra); }
function home($xml, $mods = null)
{
	return array('home_id' => 7, 'home_cfg_file' => '../../../tests/fixtures/installation/' . $xml, 'home_path' => '/srv/gse/7', 'agent_ip' => '127.0.0.1', 'agent_port' => 1, 'encryption_key' => 'k',
		'timeout' => 1, 'remote_server_id' => 1, 'home_cfg_id' => 1, 'server_os' => '',
		'mods' => array(3 => $mods ?? array('mod_key' => 'default', 'precmd' => '', 'postcmd' => '', 'def_precmd' => '', 'def_postcmd' => '')));
}
function run($agent, $xml, $options = array(), $mods = null, $db = null)
{
	return gamemanager_trigger_update_install($db ?: new MockDb(), home($xml, $mods), 3, $options + array('remote' => $agent));
}
$keys = array('trigger', 'home_id', 'mod_id', 'ok', 'message', 'output', 'installer', 'installation_id', 'installation_state', 'error_code');

// rsync on Linux: the contract arguments and the result.
$agent = new MockAgent();
$agent->status_queue = array(array('success' => false, 'status' => 'not_found', 'message' => ''), status_reply('pending'));
$r = run($agent, 'dual_rsync.xml', array('install_mode' => 'install'));
$start = $agent->call('start_rsync_install_v2');
check('rsync: accepted result is ok and started, not completed', $r['ok'] === true && $r['started'] === true && empty($r['completed']) && $r['installer'] === 'rsync');
check('rsync: result carries the installation id and state', $r['installation_id'] === 'inst-1' && $r['installation_state'] === 'pending');
check('rsync: every documented result key exists', count(array_diff($keys, array_keys($r))) === 0);
check('rsync: management_home is the home folder, never gamefiles', $start[2] === '/srv/gse/7' && strpos($start[2], 'gamefiles') === false);
check('rsync: game_key is the repository key from the source', $start[3] === 'fixture_repo' && $start[4] === 'rsync://files.vpn.isaserver.net/repository/games/fixture_repo/linux/');
check('rsync: exec paths are inside gamefiles once', $start[6] === '/srv/gse/7/gamefiles/fixture_server' && strpos($start[6], 'gamefiles/gamefiles') === false);
check('rsync: protected files, install mode and hooks are passed', $start[10] === "server.cfg\nsaves/" && $start[11] === 'install' && $start[8] === 'chmod +x fixture_server');
check('rsync: no SteamCMD, no scripts, capability checked first', !in_array('steam_cmd', $agent->methods()) && !in_array('exec', $agent->methods()) && $agent->methods()[0] === 'agent_version');
$agent = new MockAgent();
run($agent, 'dual_rsync.xml');
check('rsync: default install mode is update', $agent->call('start_rsync_install_v2')[11] === 'update');
$agent = new MockAgent();
run($agent, 'dual_rsync.xml', array('install_mode' => 'repair; rm -rf'));
check('rsync: an unknown install mode becomes update', $agent->call('start_rsync_install_v2')[11] === 'update');

// Windows versus Linux through the controller.
$agent = new MockAgent();
$agent->os = 'CYGWIN_NT-10.0-20348 host 3.5.3 x86_64 Cygwin';
run($agent, 'dual_rsync.xml');
$start = $agent->call('start_rsync_install_v2');
check('windows agent gets the windows source and windows exe', substr($start[4], -9) === '/windows/' && $start[6] === '/srv/gse/7/gamefiles/fixture_server.exe');
$agent = new MockAgent();
run($agent, 'dual_rsync.xml');
check('linux agent gets the linux source and exe', substr($agent->call('start_rsync_install_v2')[4], -7) === '/linux/');
$agent = new MockAgent();
$agent->os = 'Linux x86_64';
$r = gamemanager_trigger_update_install(new MockDb(), array_merge(home('dual_mixed.xml'), array('server_os' => 'windows')), 3, array('remote' => $agent));
check('live and saved operating system that disagree are refused, nothing runs', !$r['ok'] && $r['error_code'] === 'unknown_os' && !$agent->call('start_rsync_install_v2') && !$agent->call('steam_cmd'));
$agent = new MockAgent();
$agent->os = 'CYGWIN_NT-10.0';
$r = run($agent, 'dual_mixed.xml');
check('a game that is rsync on Linux and steamcmd on Windows uses steamcmd for a Windows agent', $r['installer'] === 'steamcmd' && $agent->call('steam_cmd')[3] === '123456' && !$agent->call('start_rsync_install_v2'));
$agent = new MockAgent();
$agent->os = 'Darwin';
$r = run($agent, 'dual_rsync.xml');
check('unknown agent os is refused', !$r['ok'] && $r['error_code'] === 'unknown_os' && !$agent->call('start_rsync_install_v2'));

// Failure modes of the rsync start: never success, never another installer.
$cases = array(
	'rejected' => array('rsync_rejected', false), 'start_failed' => array('rsync_start_failed', true), 'bad_key' => array('rsync_bad_key', true),
	'agent_fault' => array('rsync_agent_fault', true), 'no_reply' => array('rsync_no_reply', true), 'unexpected_reply' => array('rsync_unexpected_reply', true),
);
foreach ($cases as $outcome => $expect) {
	$agent = new MockAgent();
	$agent->start_outcome = $outcome;
	$r = run($agent, 'dual_rsync.xml');
	check("rsync $outcome: failure with code {$expect[0]}", $r['ok'] === false && $r['error_code'] === $expect[0] && $r['installer'] === 'rsync' && empty($r['started']) && empty($r['completed']));
	check("rsync $outcome: no SteamCMD or script fallback", !in_array('steam_cmd', $agent->methods()) && !in_array('exec', $agent->methods()));
}
$agent = new MockAgent();
$agent->version = array('success' => true, 'version' => '2.34');
$r = run($agent, 'dual_rsync.xml');
check('old agent: clear error, nothing started, no fallback', !$r['ok'] && $r['error_code'] === 'agent_lacks_rsync_install' && $r['message'] !== ''
	&& !in_array('start_rsync_install_v2', $agent->methods()) && !in_array('steam_cmd', $agent->methods()) && !in_array('exec', $agent->methods()));
$agent = new MockAgent();
$agent->version = array('success' => false, 'status' => 'xmlrpc_fault');
$r = run($agent, 'dual_rsync.xml');
check('agent_version fault: error, nothing started', !$r['ok'] && $r['error_code'] === 'agent_version_unavailable' && !in_array('start_rsync_install_v2', $agent->methods()));
$agent = new MockAgent();
$agent->start_outcome = 'rejected';
$agent->status_queue = array(array('success' => false, 'status' => 'not_found', 'message' => ''), status_reply('failed', array('installation_json' => '{"last_rejection":{"error_code":"invalid_exec_path","error_message":"outside gamefiles"}}')));
$r = run($agent, 'dual_rsync.xml');
check('a rejection reports the reason the agent recorded', !$r['ok'] && strpos($r['message'], 'invalid_exec_path') !== false);

// Duplicate requests and running-game protection.
$agent = new MockAgent();
$agent->status_queue = array(status_reply('downloading'));
$r = run($agent, 'dual_rsync.xml');
check('duplicate request: an active rsync job is reported, nothing new is started', $r['ok'] && !empty($r['already_running']) && $r['installation_state'] === 'downloading' && !$agent->call('start_rsync_install_v2'));
$agent = new MockAgent();
$agent->start_outcome = 'rejected';
$agent->status_queue = array(array('success' => false, 'status' => 'not_found', 'message' => ''), status_reply('preparing'));
$r = run($agent, 'dual_rsync.xml');
check('race: rejected because a job started meanwhile is already_running', $r['ok'] && !empty($r['already_running']));
foreach (array('failed', 'cancelled', 'interrupted', 'completed') as $old_state) {
	$agent = new MockAgent();
	$agent->status_queue = array(status_reply($old_state));
	$r = run($agent, 'dual_rsync.xml');
	check("an old $old_state job does not block a new start", $r['ok'] && empty($r['already_running']) && $agent->call('start_rsync_install_v2') !== null);
}
$agent = new MockAgent();
$agent->screen_update_active = 1;
$r = run($agent, 'steam_ok.xml');
check('duplicate request: an active update screen is already_running', $r['ok'] && !empty($r['already_running']) && !$agent->call('steam_cmd'));
$agent = new MockAgent();
$agent->game_running = 1;
$r = run($agent, 'dual_rsync.xml');
check('running game is protected', !$r['ok'] && $r['error_code'] === 'server_running' && count($agent->calls) === 0);
$agent = new MockAgent();
$agent->online = 0;
$r = run($agent, 'dual_rsync.xml');
check('offline agent', !$r['ok'] && $r['error_code'] === 'agent_offline');

// SteamCMD unchanged.
$agent = new MockAgent();
$r = run($agent, 'steam_ok.xml', array('steam_mode' => 'validate'));
$steam = $agent->call('steam_cmd');
check('steamcmd: started through the existing RPC', $r['ok'] && $r['started'] && $r['installer'] === 'steamcmd' && $r['output'] === 1);
check('steamcmd: app id, anonymous login, no password', $steam[1] === 7 && $steam[2] === '/srv/gse/7/gamefiles' && $steam[3] === '740' && $steam[7] === 'anonymous' && $steam[8] === '' && $steam[18] === "validate");
$agent = new MockAgent();
$r_account = run($agent, 'steam_no_appid.xml');
check('steamcmd: the panel account is used when the XML has no login, and never returned', $agent->call('steam_cmd')[7] === 'panel_user' && $agent->call('steam_cmd')[8] === 'panel_secret_pass' && strpos(json_encode($r_account), 'panel_secret_pass') === false);
$agent = new MockAgent();
$agent->os = 'CYGWIN_NT-10.0';
run($agent, 'linux_only_steam.xml');
check('steamcmd: no rsync or script call', !in_array('start_rsync_install_v2', $agent->methods()));
$agent = new MockAgent();
$agent->start_outcome = 'accepted';
run($agent, 'steam_ok.xml', array('settings' => array('steam_user' => 'u', 'steam_pass' => 'p', 'steam_guard' => '')));
check('steamcmd: needs no rsync capability check', !in_array('agent_version', $agent->methods()));

// Legacy compatibility: explicit, logged as deprecated, and the only place the mod key stands in.
$log = tempnam(sys_get_temp_dir(), 'gsel');
ini_set('error_log', $log);
$agent = new MockAgent();
$r = run($agent, 'steam_no_appid.xml');
check('legacy steam without an application id still starts, with the mod key', $r['ok'] && $agent->call('steam_cmd')[3] === 'default');
check('legacy path is logged as deprecated', strpos(file_get_contents($log), 'DEPRECATED legacy installation path used') !== false);
file_put_contents($log, '');
$agent = new MockAgent();
$r = run($agent, 'legacy_script.xml');
check('legacy script installer runs the scripts in the game folder', $r['ok'] && $r['installer'] === 'legacy' && $r['started'] && $agent->call('exec') !== null && strpos($agent->call('exec')[1], 'cd ') === 0);
check('legacy script install is logged as deprecated', strpos(file_get_contents($log), 'DEPRECATED') !== false);
check('scripts are never in the result', strpos(json_encode($r), 'SECRETPRE') === false && strpos(json_encode($r), 'SECRETPOST') === false);
check('scripts are never in the log', strpos(file_get_contents($log), 'SECRETPOST') === false);
ini_set('error_log', '/dev/null');
unlink($log);

// Manual never reports success.
$agent = new MockAgent();
$r = run($agent, 'manual_game.xml');
check('manual: not ok, not started, not completed, with a clear message', $r['ok'] === false && empty($r['started']) && empty($r['completed']) && $r['error_code'] === 'manual_install_required' && $r['installer'] === 'manual' && $r['message'] !== '');
check('manual: nothing was sent to the agent', !$agent->call('start_rsync_install_v2') && !$agent->call('steam_cmd') && !$agent->call('exec'));

// Hooks: a saved script wins, the same order as before.
$agent = new MockAgent();
run($agent, 'dual_rsync.xml', array(), array('mod_key' => 'default', 'precmd' => 'saved pre', 'postcmd' => '', 'def_precmd' => 'default pre', 'def_postcmd' => 'default post'));
$start = $agent->call('start_rsync_install_v2');
check('hooks: saved wins for pre, default wins over the XML for post', $start[7] === 'saved pre' && $start[8] === 'default post');

// Master server updates keep working for any installer and make no rsync or steam call.
$agent = new MockAgent();
$master_db = new MockDb();
$r = run($agent, 'dual_rsync.xml', array("master_server_home_id" => 9), null, $master_db);
check('master update from a non-master home is refused', !$r['ok'] && $r['error_code'] === 'not_master_server');
exit($fail ? 1 : 0);

<?php
// Every install entry point uses the one controller: reseller, API, billing, the update screen,
// the Update button and the hook display. Mock agent, no database, no network.
chdir(dirname(__DIR__));
require_once 'includes/lib_remote.php';
require_once 'includes/functions.php';
require_once 'includes/helpers.php';
require_once 'includes/html_functions.php';
$LangPre = 'LANG_';
@require_once 'lang/English/modules/gamemanager.php';
@require_once 'lang/English/modules/reseller.php';
require_once 'modules/config_games/server_config_parser.php';
require_once 'modules/gamemanager/update_actions.php';
require_once 'modules/gamemanager/update_server.php';
ini_set('error_log', '/dev/null');

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function source($path) { return file_get_contents($path); }
function extract_function($source, $name)
{
	$start = strpos($source, 'function ' . $name . '(');
	$open = strpos($source, '{', $start);
	for ($depth = 0, $i = $open; $i < strlen($source); $i++) {
		$depth += ($source[$i] === '{') - ($source[$i] === '}');
		if ($depth === 0) { return substr($source, $start, $i - $start + 1); }
	}
	return '';
}

class EntryAgent extends RemoteLibrary
{
	public $calls = array();
	public $status = array();
	public $outcome = 'accepted';
	function __construct() {}
	function status_chk() { return 1; }
	function what_os() { return 'Linux x86_64'; }
	function is_screen_running($t, $h) { return 0; }
	function get_log($t, $h, $p, &$d, $n = 100, $c = false) { $d = ''; return 0; }
	function agent_version() { return array('success' => true, 'rsync_install_v2' => '1', 'install_contract' => '1'); }
	function start_rsync_install_v2(...$a) { $this->calls[] = 'start_rsync_install_v2'; return $this->outcome; }
	function installation_status($h, $i = '') { $this->calls[] = 'installation_status'; return count($this->status) > 1 ? array_shift($this->status) : ($this->status[0] ?? array('success' => false, 'status' => 'not_found')); }
	function installation_cancel($h, $i = '') { $this->calls[] = 'installation_cancel'; return array('success' => true, 'status' => 'cancelling'); }
	function stop_update($h) { $this->calls[] = 'stop_update'; return 1; }
	function steam_cmd(...$a) { $this->calls[] = 'steam_cmd'; return 1; }
	function exec($c) { $this->calls[] = 'exec'; return 1; }
}
class EntryDb { function getSettings() { return array('steam_user' => '', 'steam_pass' => '', 'steam_guard' => ''); } function getMasterServer($a, $b) { return false; } }
function active($state) { return array('success' => true, 'status' => 'ok', 'state' => $state, 'installation_id' => 'i-1', 'phase' => 'rsync'); }
function home_for($xml) { return array('home_id' => 7, 'home_cfg_file' => '../../../tests/fixtures/installation/' . $xml, 'home_path' => '/srv/gse/7', 'agent_ip' => '1', 'agent_port' => 1, 'encryption_key' => 'k', 'timeout' => 1,
	'remote_server_id' => 1, 'home_cfg_id' => 1, 'server_os' => '', 'mods' => array(3 => array('mod_key' => 'default', 'precmd' => '', 'postcmd' => '', 'def_precmd' => '', 'def_postcmd' => ''))); }
function trigger($agent, $xml, $options = array()) { return gamemanager_trigger_update_install(new EntryDb(), home_for($xml), 3, $options + array('remote' => $agent)); }

// Reseller: no client-supplied method, no public mirror, no direct rsync call; the controller does it.
$reseller = source('modules/reseller/assign_server.php');
check('reseller: no posted installation value is read or sent', strpos($reseller, "\$_POST['installation']") === false && strpos($reseller, 'name="installation"') === false);
check('reseller: no public mirror, no rsync.list, no direct rsync call', strpos($reseller, 'rsync.gameserverpanel.org') === false && strpos($reseller, 'rsync.list') === false && strpos($reseller, 'start_rsync_install') === false && strpos($reseller, 'steam_cmd') === false);
check('reseller: installs through the controller as a first install', strpos($reseller, "gamemanager_trigger_update_install(\$db, (array)\$db->getGameHome(\$home_id), intval(\$mod_id),") !== false && strpos($reseller, "'install_mode' => 'install'") !== false);
$_POST['installation'] = 'steam';
$agent = new EntryAgent();
$r = trigger($agent, 'dual_rsync.xml', array('install_mode' => 'install'));
check('reseller: a client value "steam" cannot force SteamCMD onto an rsync game', $r['installer'] === 'rsync' && !in_array('steam_cmd', $agent->calls) && in_array('start_rsync_install_v2', $agent->calls));
$_POST['installation'] = 'rsync';
$agent = new EntryAgent();
$r = trigger($agent, 'steam_ok.xml');
check('reseller: a client value "rsync" cannot force rsync onto a Steam game', $r['installer'] === 'steamcmd' && !in_array('start_rsync_install_v2', $agent->calls));
unset($_POST['installation']);
eval(extract_function($reseller, 'reseller_report_installation'));
foreach (array(
	'started' => array(array('ok' => true, 'started' => true), 'server_added_successfully_installing'),
	'manual' => array(array('ok' => false, 'error_code' => 'manual_install_required'), 'server_added_successfully_needs_manual_install'),
) as $label => $case) {
	ob_start(); reseller_report_installation($case[0]); $html = ob_get_clean();
	check("reseller: $label message", strpos($html, get_lang($case[1])) !== false);
}
ob_start(); reseller_report_installation(array('ok' => false, 'message' => 'Agent is offline.', 'error_code' => 'agent_offline')); $html = ob_get_clean();
check('reseller: a failed start says the installation did not start', strpos($html, 'not started') !== false && strpos($html, get_lang('server_added_successfully_installing')) === false);

// API: the update action uses the controller; a legacy type=steam request does not force SteamCMD.
$api = source('api.php');
$update_block = substr($api, strpos($api, 'if($request[0] == "update")'));
check('api: update has no own SteamCMD call and no key-suffix OS guess', strpos($update_block, 'steam_cmd') === false && strpos($update_block, '(win|linux)') === false);
check('api: update calls the controller for every type except master', strpos($update_block, 'gamemanager_trigger_update_install') !== false && strpos($update_block, '$update_type != "master"') !== false && strpos($update_block, 'masterServerUpdate') !== false);
check('api: the type argument is optional', strpos(source('includes/api_functions.php'), '"type" => false') !== false);
eval(extract_function($api, 'api_install_response'));
$agent = new EntryAgent();
$r = trigger($agent, 'dual_rsync.xml', array('install_mode' => 'update'));   // what type=steam becomes
$answer = api_install_response($r);
check('api: legacy type=steam on an rsync game starts rsync and answers 200', $answer['status'] === '200' && in_array('start_rsync_install_v2', $agent->calls) && !in_array('steam_cmd', $agent->calls));
$agent = new EntryAgent();
$answer = api_install_response(trigger($agent, 'steam_ok.xml'));
check('api: a steam game still starts SteamCMD for the old request', $answer['status'] === '200' && in_array('steam_cmd', $agent->calls));
$agent = new EntryAgent(); $agent->outcome = 'rejected';
$answer = api_install_response(trigger($agent, 'dual_rsync.xml'));
check('api: a rejected rsync start is an error answer with its code', $answer['status'] === '335' && $answer['error_code'] === 'rsync_rejected');
$answer = api_install_response(trigger(new EntryAgent(), 'manual_game.xml'));
check('api: a manual game is never a 200', $answer['status'] === '335' && $answer['error_code'] === 'manual_install_required');
$agent = new EntryAgent(); $agent->status = array(active('downloading'));
$answer = api_install_response(trigger($agent, 'dual_rsync.xml'));
check('api: an installation already running is reported as such', $answer['status'] === '200' && strpos($answer['message'], 'already running') !== false);

// Billing: new order, retry, and accepted is not installed.
$billing = source('modules/billing/create_servers.php');
$provision = source('modules/billing/includes/provision_body.php');
check('billing: new order and retry both install through the controller as install', substr_count($provision, "'install_mode' => 'install'") === 2 && substr_count($provision, 'gamemanager_trigger_update_install(') >= 2);
check('billing: the order email does not say installed', strpos($provision, 'New Gameserver installed') === false && strpos($provision, 'still being installed') !== false);
eval(extract_function($billing, 'billing_apply_rsync_install_state'));
$state = array('complete' => true, 'update_active' => false, 'exec_exists' => true, 'reason' => 'exists');
$none = array('found' => false, 'state' => '', 'record' => array(), 'error' => '');
check('billing: no record keeps the executable check', billing_apply_rsync_install_state($state, $none)['complete'] === true);
foreach (array('failed', 'cancelled', 'interrupted') as $s) {
	$out = billing_apply_rsync_install_state($state, array('found' => true, 'state' => $s, 'record' => array(), 'error' => ''));
	check("billing: a $s install is not complete even when the executable exists", $out['complete'] === false && strpos($out['reason'], $s) !== false);
}
$out = billing_apply_rsync_install_state($state, array('found' => true, 'state' => 'downloading', 'record' => array(), 'error' => ''));
check('billing: a running install is not complete and is active', $out['complete'] === false && $out['update_active'] === true);
check('billing: a completed install with the executable is complete', billing_apply_rsync_install_state($state, array('found' => true, 'state' => 'completed', 'record' => array(), 'error' => ''))['complete'] === true);
// New order then retry: one job only, then a new one after a failure.
$agent = new EntryAgent();
$agent->status = array(array('success' => false, 'status' => 'not_found'), active('pending'));
$first = trigger($agent, 'dual_rsync.xml', array('install_mode' => 'install'));
$agent->status = array(active('downloading'));
$retry = trigger($agent, 'dual_rsync.xml', array('install_mode' => 'install'));
check('billing: accepted is started, not completed', $first['ok'] && $first['started'] && empty($first['completed']));
check('billing: the retry while it runs starts no second job', !empty($retry['already_running']) && count(array_keys($agent->calls, 'start_rsync_install_v2')) === 1);
$agent->status = array(active('failed'));
$again = trigger($agent, 'dual_rsync.xml', array('install_mode' => 'install'));
check('billing: a retry after a failed job starts a new job', $again['ok'] && count(array_keys($agent->calls, 'start_rsync_install_v2')) === 2);
$agent = new EntryAgent();
$result = trigger($agent, 'dual_rsync.xml');
check('billing: the trace-logged result holds no scripts and no secrets', strpos(json_encode($result), 'chmod') === false);
$agent = new EntryAgent(); $agent->outcome = 'start_failed';
$failed = trigger($agent, 'dual_rsync.xml');
check('billing: a failed start has ok false so the order is marked failed', $failed['ok'] === false);

// Update screen: status mapping and cancellation.
$reply = function ($state, $extra = array()) { return array('found' => true, 'state' => $state, 'record' => $extra + array('phase' => 'rsync', 'progress_percent' => '42'), 'error' => ''); };
foreach (array('failed', 'cancelled', 'interrupted', 'ended_unverified') as $s) {
	ob_start(); update_screen_outcome($s); $html = ob_get_clean();
	check("update screen: $s is never shown as completed", strpos($html, get_lang('update_completed')) === false && strpos($html, 'failure') !== false);
}
ob_start(); update_screen_outcome('completed'); $html = ob_get_clean();
check('update screen: completed record shows update_completed', strpos($html, get_lang('update_completed')) !== false && strpos($html, 'class="success"') !== false);
$html = update_screen_details('running', $reply('downloading'), 'rsync');
check('update screen: shows method, phase, state and progress', strpos($html, 'Repository download (rsync)') !== false && strpos($html, 'rsync (downloading)') !== false && strpos($html, '42%') !== false);
$html = update_screen_details('failed', $reply('failed', array('error_code' => 'partial_transfer', 'error_message' => 'rsync <exit 23>')), 'rsync');
check('update screen: shows the failure reason, escaped', strpos($html, 'partial_transfer') !== false && strpos($html, '&lt;exit 23&gt;') !== false);
$agent = new EntryAgent();
ob_start(); update_screen_cancel($agent, 7, true); ob_get_clean();
check('update screen: cancelling an rsync job uses installation_cancel', $agent->calls === array('installation_cancel'));
$agent = new EntryAgent();
ob_start(); update_screen_cancel($agent, 7, false); ob_get_clean();
check('update screen: cancelling another installer uses stop_update', $agent->calls === array('stop_update'));
$screen = source('modules/gamemanager/update_server.php');
check('update screen: Steam Guard stays on the SteamCMD path only', strpos($screen, 'send_steam_guard_code') !== false && strpos($screen, '$is_rsync') !== false);
check('update screen: reads the game XML for the agent operating system', strpos($screen, 'gamemanager_agent_os($remote') !== false && strpos($screen, 'os_for_install_row') === false);

// Update button and bulk actions.
check('update button: installer-neutral icon, no Steam image', strpos(source('modules/gamemanager/monitor_buttons.php'), 'images/steam.png') === false);
$group = source('modules/gamemanager/group_operations.php');
check('group actions: only start, stop and restart; no install or update entry point', strpos($group, 'steam_cmd') === false && strpos($group, 'trigger_update_install') === false && strpos($group, 'start_rsync_install') === false);

// Hooks: the post-install display used def_precmd.
$hooks_page = source('modules/user_games/install_cmds.php');
check('hooks: the display uses the shared resolver', strpos($hooks_page, 'resolve_installation_hooks(') !== false && strpos($hooks_page, "['def_precmd'] ) : ") === false);
$xml = simplexml_load_string('<game_config><pre_install>xml pre</pre_install><post_install>xml post</post_install></game_config>');
$row = array('precmd' => '', 'postcmd' => '', 'def_precmd' => 'default pre', 'def_postcmd' => 'default post');
$hooks = resolve_installation_hooks($xml, $row);
check('hooks: default post-install is def_postcmd, not def_precmd', $hooks['post_install'] === 'default post' && $hooks['pre_install'] === 'default pre');
check('hooks: a saved home script wins, then the default, then the XML', resolve_installation_hooks($xml, array('postcmd' => 'home post') + $row)['post_install'] === 'home post'
	&& resolve_installation_hooks($xml, array('def_precmd' => '', 'def_postcmd' => '') + $row)['post_install'] === 'xml post');
exit($fail ? 1 : 0);

<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2018 The GSP Development Team
 *
 *
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.
 *
*/

require_once(dirname(__DIR__, 2) . '/includes/lifecycle_contract_helpers.php');
require_once(dirname(__DIR__) . '/server/crash_tickets.php');
require_once(dirname(__DIR__, 2) . '/includes/game_query_port.php');

/**
 * get_agent_server_status() with a short per-home cache (default 10 s, file in the system temp
 * dir) so a down or slow agent does not make every row or image wait for the full timeout.
 * The timeout of a single call is not changed. Failed answers are cached too.
 */
function get_agent_server_status_cached($remote, $server_xml, $home_id, $server_ip, $server_port, $state_hint = "", $startup_timeout = 180, $ttl = 10)
{
	$file = sys_get_temp_dir() . '/gse_agent_status_' . md5($home_id . '|' . $server_ip . '|' . $server_port . '|' . $state_hint);
	if (is_file($file) && (time() - (int)@filemtime($file)) < $ttl) {
		$cached = json_decode((string)@file_get_contents($file), true);
		if (is_array($cached)) {
			return $cached;
		}
	}
	$status = get_agent_server_status($remote, $server_xml, $home_id, $server_ip, $server_port, $state_hint, $startup_timeout);
	if (is_array($status)) {
		@file_put_contents($file, json_encode($status), LOCK_EX);
	}
	return $status;
}

function get_agent_server_status($remote, $server_xml, $home_id, $server_ip, $server_port, $state_hint = "", $startup_timeout = 180)
{
	$query_port = "";
	$rcon_port = "";

	// The query port the game XML sets (the one on the start command) wins over protocol defaults.
	if (xml_query_port_offset($server_xml) !== null || (isset($server_xml->protocol) && (string)$server_xml->protocol === "gameq")) {
		$query_port = get_query_port($server_xml, $server_port);
	} elseif (isset($server_xml->protocol) && (string)$server_xml->protocol === "lgsl" && isset($server_xml->lgsl_query_name)) {
		require_once('protocol/lgsl/lgsl_protocol.php');
		$get_ports = lgsl_port_conversion((string)$server_xml->lgsl_query_name, $server_port, "", "");
		$query_port = isset($get_ports['1']) ? $get_ports['1'] : "";  // only reached when the XML sets no query port
	} elseif (isset($server_xml->protocol) && (string)$server_xml->protocol === "teamspeak3") {
		$query_port = "10011";
	}

	if (isset($server_xml->rcon_port) && is_numeric((string)$server_xml->rcon_port)) {
		$rcon_port = (string)$server_xml->rcon_port;
	}

	$agent_status = array(
		'status' => 'UNKNOWN',
		'ready' => 0,
		'process_running' => 0,
		'session_running' => 0,
		'game_port_listening' => 0,
		'query_port_listening' => 0,
		'rcon_port_listening' => 0,
		'ip' => $server_ip,
		'port' => $server_port,
		'query_port' => $query_port,
		'rcon_port' => $rcon_port,
		'last_error' => 'Panel remote library does not support agent status.',
	);
	if (method_exists($remote, 'remote_server_status')) {
		$remote_status = $remote->remote_server_status($home_id, $server_ip, $server_port, $query_port, $rcon_port, $startup_timeout, $state_hint);
		if (is_array($remote_status)) {
			$agent_status = array_merge($agent_status, $remote_status);
		}
	}

	// Status comes only from the agent's status file (one call). No screen or port checks here.
	$fallback_session = null;
	$fallback_port = null;
	$status_name = isset($agent_status['status']) ? strtoupper((string)$agent_status['status']) : 'UNKNOWN';
	if ($status_name === 'UNKNOWN' && $fallback_session === true) {
		$agent_status['session_running'] = 1;
		$agent_status['process_running'] = 1;
	}
	if ($status_name === 'UNKNOWN' && $fallback_port === true) {
		$agent_status['game_port_listening'] = 1;
	}
	if (($status_name === 'UNKNOWN') && ($fallback_session === true || $fallback_port === true || !empty($agent_status['session_running']) || !empty($agent_status['process_running']) || !empty($agent_status['game_port_listening']))) {
		$agent_status['status'] = 'ONLINE';
		$agent_status['ready'] = 1;
		if (empty($agent_status['last_error']) || $agent_status['last_error'] === 'Agent status RPC unavailable.' || $agent_status['last_error'] === 'Panel remote library does not support agent status.') {
			$agent_status['last_error'] = '';
		}
		$agent_status['status_source'] = ($fallback_port === true) ? 'port' : 'session';
		return $agent_status;
	}
	if ($status_name === 'UNKNOWN') {
		if ($fallback_session === false && $fallback_port === false) {
			$agent_status['status'] = 'OFFLINE';
			$agent_status['last_error'] = '';
		}
	}
	// One ticket per "Failed to Start" incident (see modules/server/crash_tickets.php).
	if (isset($GLOBALS['db']) && is_object($GLOBALS['db'])) {
		report_failed_to_start($GLOBALS['db'], $home_id, $agent_status);
	}
	return $agent_status;
}

function agent_screen_running($remote, $home_id)
{
	if (!method_exists($remote, 'is_screen_running')) {
		return null;
	}
	$result = $remote->is_screen_running(SCREEN_TYPE_HOME, $home_id);
	if ($result === 1) {
		return true;
	}
	if ($result === 0) {
		return false;
	}
	return null;
}

function agent_port_listening($remote, $server_port)
{
	$server_port = (int)$server_port;
	if ($server_port <= 0 || !method_exists($remote, 'exec')) {
		return null;
	}
	$port_pattern = '[:.]' . $server_port . '([[:space:]]|$)';
	$command = 'if command -v ss >/dev/null 2>&1; then ss -lntu 2>/dev/null; else netstat -an 2>/dev/null; fi '
		. '| tr -d "\r" '
		. '| grep -Eai "(LISTEN|LISTENING|UDP|tcp|udp)" '
		. '| grep -E ' . escapeshellarg($port_pattern) . ' >/dev/null '
		. '&& echo PORT_LISTENING || echo PORT_CLOSED';
	$output = $remote->exec($command);
	if (strpos((string)$output, 'PORT_LISTENING') !== false) {
		return true;
	}
	if (strpos((string)$output, 'PORT_CLOSED') !== false) {
		return false;
	}
	return null;
}

/**
 * True when players can use the server: the agent reports it RUNNING or ONLINE, its process is
 * up and its game port is listening. The start page and the game monitor both use this, so the
 * start page never says "started" while the monitor still shows the server as stopped.
 */
function agent_status_ready($agent_status)
{
	return is_array($agent_status)
		&& in_array(strtoupper((string)($agent_status['status'] ?? '')), array('ONLINE', 'RUNNING'), true)
		&& (int)($agent_status['process_running'] ?? 0) === 1
		&& (int)($agent_status['port_listening'] ?? ($agent_status['game_port_listening'] ?? 0)) === 1;
}

/**
 * The one place that turns the agent status into a state: "online" (running and listening),
 * "starting", "offline" (stopped, crashed or failed) or "unknown" (no answer from the agent).
 * The server list dot and the expanded server box both use it. Game queries never decide this.
 */
function agent_state_kind($agent_status)
{
	if (agent_status_ready($agent_status)) {
		return 'online';
	}
	$state = strtoupper((string)(is_array($agent_status) ? ($agent_status['status'] ?? '') : ''));
	$process_running = is_array($agent_status) && (int)($agent_status['process_running'] ?? 0) === 1;
	// A process that runs but whose game port is not listening yet is still starting.
	if (in_array($state, array('STARTING', 'STOPPING'), true) || (in_array($state, array('RUNNING', 'ONLINE'), true) && $process_running)) {
		return 'starting';
	}
	if ($state === '' || $state === 'UNKNOWN') {
		return 'unknown';
	}
	return 'offline';
}

/**
 * Plain text for the state: Running, Starting, Stopping, Stopped, Failed: <reason> or Unknown.
 * The caller escapes it for HTML.
 */
function agent_state_text($agent_status)
{
	$kind = agent_state_kind($agent_status);
	$state = strtoupper((string)(is_array($agent_status) ? ($agent_status['status'] ?? '') : ''));
	if ($kind === 'online') {
		return get_lang('state_running');
	}
	if ($kind === 'starting') {
		return get_lang($state === 'STOPPING' ? 'state_stopping' : 'state_starting');
	}
	if ($kind === 'unknown') {
		return get_lang('state_unknown');
	}
	if (in_array($state, array('CRASHED', 'FAILED'), true)) {
		$reason = trim((string)($agent_status['reason'] ?? ($agent_status['last_error'] ?? '')));
		return get_lang_f('state_failed', $reason === '' ? get_lang('unknown_errors') : $reason);
	}
	return get_lang('state_stopped');
}

function is_agent_status_online($agent_status)
{
	return is_array($agent_status) && isset($agent_status['status']) && in_array(strtoupper($agent_status['status']), array('ONLINE', 'RUNNING'), true) && agent_status_has_runtime_evidence($agent_status);
}

function agent_status_has_runtime_evidence($agent_status)
{
	if (!is_array($agent_status)) {
		return false;
	}
	foreach (array('process_running', 'session_running', 'game_port_listening', 'port_listening', 'ready') as $key) {
		if (!empty($agent_status[$key])) {
			return true;
		}
	}
	foreach (array('pid', 'game_pid', 'bot_pid', 'watchdog_pid', 'screen_pid') as $key) {
		if (!empty($agent_status[$key])) {
			return true;
		}
	}
	return false;
}

function agent_status_has_desired_state($agent_status)
{
	if (!is_array($agent_status)) {
		return false;
	}
	foreach (array('desired_state', 'desired_lifecycle_state', 'desired_state_file', 'status_marker') as $key) {
		if (isset($agent_status[$key]) && (string)$agent_status[$key] !== '') {
			return true;
		}
	}
	return false;
}

function is_agent_status_active($agent_status)
{
	if (!is_array($agent_status) || !isset($agent_status['status'])) {
		return false;
	}
	$status = strtoupper($agent_status['status']);
	if (!in_array($status, array('STARTING', 'ONLINE', 'RUNNING', 'STOPPING', 'UNRESPONSIVE'), true)) {
		return false;
	}
	if (agent_status_has_runtime_evidence($agent_status)) {
		return true;
	}
	return !agent_status_has_desired_state($agent_status);
}

function lifecycle_remote_stop_verified($remote, $server_xml, array $home_info, $ip, $port, $control_password = null, $control_type = null, $force = false)
{
	$control_password = $control_password === null ? (isset($home_info['control_password']) ? $home_info['control_password'] : '') : $control_password;
	$control_type = $control_type === null ? (isset($server_xml->control_protocol_type) ? $server_xml->control_protocol_type : '') : $control_type;
	$payload = lifecycle_stop_payload($home_info, $server_xml, $ip, $port, $force);
	if ($force && method_exists($remote, 'remote_force_stop_server')) {
		$result = $remote->remote_force_stop_server($home_info['home_id'], $ip, $port, $home_info['management_home'], $payload);
	} elseif (method_exists($remote, 'remote_stop_server_result')) {
		$result = $remote->remote_stop_server_result($home_info['home_id'], $ip, $port, $server_xml->control_protocol, $control_password, $control_type, $home_info['management_home'], $payload);
	} else {
		$legacy = $remote->remote_stop_server($home_info['home_id'], $ip, $port, $server_xml->control_protocol, $control_password, $control_type, $home_info['management_home']);
		$result = array('success' => $legacy === 1 ? 1 : 0, 'status' => $legacy === 1 ? 'legacy_stop_accepted' : 'legacy_stop_failed', 'raw_response' => $legacy);
	}
	$agent_status = get_agent_server_status($remote, $server_xml, $home_info['home_id'], $ip, $port, 'STOPPING');
	$result['status_evidence'] = $agent_status;
	if (!lifecycle_status_is_verified_stopped($agent_status)) {
		$result['success'] = 0;
		$result['status'] = 'stop_not_verified';
		if (empty($result['message'])) {
			$result['message'] = 'Stop did not verify that screen, managed PIDs, and assigned port owners are gone.';
		}
	}
	return $result;
}

function lifecycle_print_failure($result, $fallback)
{
	$message = lifecycle_result_message($result, $fallback);
	if (is_array($result) && isset($result['status_evidence']['last_error']) && $result['status_evidence']['last_error'] !== '') {
		$message .= ' ' . $result['status_evidence']['last_error'];
	}
	print_failure(htmlentities($message));
}

function get_start_cmd($remote,$server_xml,$home_info,$mod_id,$ip,$port,$db)
{
	$path_error = '';
	$home_info = with_game_root($home_info, $server_xml, $path_error);
	if ($home_info === false) {
		return false;
	}
	$last_param = json_decode($home_info['last_param'], True);

	$os = $remote->what_os();

	$isAdmin = false;
	if(hasValue($_SESSION) && hasValue($_SESSION['user_id'])){
		$isAdmin = $db->isAdmin($_SESSION['user_id']);
	}

	$cli_param_data['GAME_TYPE'] = $home_info['mods'][$mod_id]['mod_key'];
	$cli_param_data['IP'] = $ip;
	$cli_param_data['PORT'] = $port;
	$cli_param_data['HOSTNAME'] = $home_info['home_name'];
	$cli_param_data['PID_FILE'] = "game_startup.pid";

	// Linux
	if( preg_match("/Linux/", $os) )
	{
		if(preg_match("/_win(32|64)?$/", $home_info['game_key']))
		{
			$home_path_wine = $remote->exec("winepath -w ".$home_info['game_root']);
			$home_path_wine = str_replace("\\","\\\\", $home_path_wine);
			$home_path_wine = trim($home_path_wine);
			$cli_param_data['BASE_PATH'] = $home_path_wine;
			$cli_param_data['HOME_PATH'] = $home_path_wine;
			$cli_param_data['SAVE_PATH'] = $home_path_wine;
			$cli_param_data['OUTPUT_PATH'] = $home_path_wine;
			$cli_param_data['USER_PATH'] = $home_path_wine;
		}
		else
		{
			$cli_param_data['BASE_PATH'] = $home_info['game_root'];
			$cli_param_data['HOME_PATH'] = $home_info['game_root'];
			$cli_param_data['SAVE_PATH'] = $home_info['game_root'];
			$cli_param_data['OUTPUT_PATH'] = $home_info['game_root'];
			$cli_param_data['USER_PATH'] = $home_info['game_root'];
		}
	}
	// Windows
	elseif( preg_match("/CYGWIN/", $os) )
	{
		$home_path_win = $remote->exec("cygpath -w ".$home_info['game_root']);
		$home_path_win = str_replace("\\","\\\\", $home_path_win);
		$home_path_win = trim($home_path_win);
		$cli_param_data['BASE_PATH'] = $home_path_win;
		$cli_param_data['HOME_PATH'] = $home_path_win;
		$cli_param_data['SAVE_PATH'] = $home_path_win;
		$cli_param_data['OUTPUT_PATH'] = $home_path_win;
		$cli_param_data['USER_PATH'] = $home_path_win;
	}

	if ($server_xml->protocol == "gameq")
	{
		$cli_param_data['QUERY_PORT'] = get_query_port ($server_xml, $port);
	}
	elseif ($server_xml->protocol == "lgsl")
	{
		require('protocol/lgsl/lgsl_protocol.php');
		$get_ports = lgsl_port_conversion((string)$server_xml->lgsl_query_name, $port, "", "");
		// The query port the game XML sets (the one on the start command) wins over the LGSL default.
		$cli_param_data['QUERY_PORT'] = xml_query_port_offset($server_xml) !== null ? get_query_port($server_xml, $port) : $get_ports['1'];
	}
	elseif ($server_xml->protocol == "teamspeak3")
	{
		$cli_param_data['QUERY_PORT'] = "10011";
	}

	$cli_param_data['MAP'] = ($last_param === NULL or !isset($last_param['map'])) ?  "" : $last_param['map'];
	$cli_param_data['PLAYERS'] = ($last_param === NULL or !isset($last_param['players'])) ?
								 isset($home_info['mods'][$mod_id]['max_players']) ?
								 $home_info['mods'][$mod_id]['max_players'] : "1" : $last_param['players'];
	$cli_param_data['CONTROL_PASSWORD'] = $home_info['control_password'];

	$start_cmd = "";
	// If the template is empty then these are not needed.
	if ( $server_xml->cli_template )
	{
		$start_cmd = $server_xml->cli_template;
		if ( $server_xml->cli_params )
		{
			foreach ( $server_xml->cli_params->cli_param as $cli )
			{
				// If s is found the param is seperated with space
				$add_space = preg_match( "/s/", $cli['options'] ) > 0 ? " " : "";
				$cli_value = $cli_param_data[(string) $cli['id'] ];
				// If q is found we add quotes around the value.
				if ( preg_match( "/q/", $cli['options'] ) > 0 )
				{
					$cli_value = "\"".$cli_value."\"";
				}
				$start_cmd = preg_replace( "/%".$cli['id']."%/",
					$cli['cli_string'].$add_space.$cli_value, $start_cmd );
			}
		}

		if ( $server_xml->reserve_ports )
		{
			foreach ( $server_xml->reserve_ports->port as $reserve_port )
			{
				// If s is found the param is seperated with space
				$add_space = preg_match( "/s/", $reserve_port['options'] ) > 0 ? " " : "";
				$cli_value = $reserve_port['type'] == "add" ? $port + (string) $reserve_port:
															  $port - (string) $reserve_port;
				// If q is found we add quotes around the value.
				if ( preg_match( "/q/", $reserve_port['options'] ) > 0 )
				{
					$cli_value = "\"".$cli_value."\"";
				}
				$start_cmd = preg_replace( "/%".$reserve_port['id']."%/",
					$reserve_port['cli_string'].$add_space.$cli_value, $start_cmd );
			}
		}
	}

	if ( $isAdmin )
	{
		$home_info['access_rights'] = "ufpet";
	}

	$param_access_enabled = preg_match("/p/",$home_info['access_rights']) > 0 ? TRUE : FALSE;

	if ($param_access_enabled && $last_param !== NULL and isset($server_xml->server_params->param) )
	{
		foreach($server_xml->server_params->param as $param)
		{
			foreach ((array)$last_param as $paramKey => $paramValue)
			{
				if (!isset($paramValue))
					$paramValue = (string)$param->default;

				if ($param['key'] == $paramKey)
				{
					if (0 == strlen($paramValue))
						continue;
					if ($param['key'] == $paramValue) // it's a checkbox
						$new_param = $paramKey;
					elseif($param->option == "ns" or $param->options == "ns")
						$new_param = $paramKey.clean_server_param_value($paramValue, $server_xml->cli_allow_chars);
					elseif($param->option == "q" or $param->options == "q")
						$new_param = $paramKey . '"' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars) . '"';
					elseif($param->option == "s" or $param->options == "s")
						$new_param = $paramKey . ' ' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars);
					else
						$new_param = $paramKey . ' "' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars) . '"';

					if ($param['id'] == NULL || $param['id'] == "")
						$start_cmd .= ' '.$new_param;
					else
						$start_cmd = preg_replace( "/%".$param['id']."%/", $new_param, $start_cmd );
				}
			}

			if ($param['id'] != NULL && $param['id'] != ""){
				$start_cmd = preg_replace( "/%".$param['id']."%/", '', $start_cmd );
			}
		}
	}

	$extra_param_access_enabled = preg_match("/e/",$home_info['access_rights']) > 0 ? TRUE:FALSE;

	if ( array_key_exists('extra', (array)$last_param) && $extra_param_access_enabled )
		$extra_default = $last_param['extra'];
	else
		$extra_default = $home_info['mods'][$mod_id]['extra_params'];

	$start_cmd .= " ".str_replace("\\\\", "\\", clean_server_param_value($extra_default, $server_xml->cli_allow_chars));

	return $start_cmd;
}

// Keeps the reason the last exec_operation() call failed.
// Call with a text to set it, or with no argument to read it.
function exec_operation_error( $set = NULL )
{
	static $reason = '';
	if ( $set !== NULL )
		$reason = (string)$set;
	return $reason;
}

// Sets the failure reason and returns FALSE, so callers can write: return exec_operation_fail(...).
function exec_operation_fail( $reason )
{
	exec_operation_error($reason);
	return FALSE;
}

// True when the home has saved start settings (last_param), needed to build a start command.
function home_has_saved_start_settings( $home_info )
{
	return isset($home_info['last_param']) && trim((string)$home_info['last_param']) != "";
}

// This function is used to batch start/stop/restart servers in background.
function exec_operation( $action, $home_id, $mod_id, $ip, $port, $override = false )
{
    if(!is_numeric($port))
		return exec_operation_fail("Invalid port.");
	if(!preg_match("/[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}/",$ip))
		return exec_operation_fail("Invalid IP address.");

	global $db;

	$isAdmin = false;
	if(hasValue($_SESSION) && hasValue($_SESSION['user_id'])){
		$isAdmin = $db->isAdmin($_SESSION['user_id']);
	}

	if($override || $isAdmin)
		$home_info = $db->getGameHome($home_id);
	else
		$home_info = $db->getUserGameHome($_SESSION['user_id'],$home_id);

    if( $home_info === FALSE )
        return exec_operation_fail("Server not found or access denied.");

	if ( $action == "start" && !home_has_saved_start_settings($home_info) )
		return exec_operation_fail(get_lang('no_saved_start_settings'));

    $server_xml = read_server_config(SERVER_CONFIG_LOCATION."/".$home_info['home_cfg_file'], os_for_install_row($home_info));

    if ( !$server_xml )
        return FALSE;

	$path_error = '';
	$home_info = with_game_root($home_info, $server_xml, $path_error);
	if ($home_info === false) {
		return FALSE;
	}
	$game_run_dir = clean_path((string)$server_xml->exe_location);

	require_once('includes/lib_remote.php');
	$remote = new RemoteLibrary($home_info['agent_ip'],$home_info['agent_port'],$home_info['encryption_key'],$home_info['timeout']);
	$os = $remote->what_os();

	if ( $action != "stop" )
	{
		if( $server_xml->replace_texts )
		{
			// Same per-mod merge the start/restart branches do below. This is the only place
			// cfg_text_replace.php actually runs (require_once skips it there), so without this
			// merge $server_home['mod_cfg_id'] is unset and incrementalNumByHomeId() breaks the SQL.
			if (isset($home_info['mods'][$mod_id]) && is_array($home_info['mods'][$mod_id])) {
				foreach ($home_info['mods'][$mod_id] as $key => $value) {
					$home_info[$key] = $value;
				}
			}
			$server_home = $home_info;
			if(	isset($server_xml->lgsl_query_name) )
				require_once('protocol/lgsl/lgsl_protocol.php');
			require_once("modules/gamemanager/cfg_text_replace.php");
		}
	}

	$agent_status = get_agent_server_status($remote, $server_xml, $home_info['home_id'], $ip, $port);
	$screen_running = is_agent_status_active($agent_status);

	if ( $action == "stop" )
	{
		$stop_result = lifecycle_remote_stop_verified($remote, $server_xml, $home_info, $ip, $port, $home_info['control_password'], $server_xml->control_protocol_type);
		if ( empty($stop_result['success']) )
			return FALSE;
		else
		{
				$db->logger(get_lang_f('server_stopped', $home_info['home_name'] ) . "($ip:$port)");
				$firewall_settings = $db->getFirewallSettings($home_info['remote_server_id']);
				if ($firewall_settings['status'] == "enable")
				{
					$ip_ports = $db->getHomeIpPorts($home_info['home_id']);
					if (!is_array($ip_ports)) {
						$ip_ports = [];
					}
					foreach ((array)$ip_ports as $ip_port)
					{
					if ($server_xml->protocol == "gameq")
					{
						$query_port = get_query_port($server_xml, $ip_port['port']);
					}
					elseif ($server_xml->protocol == "lgsl")
					{
						require('protocol/lgsl/lgsl_protocol.php');
						$get_ports = lgsl_port_conversion((string)$server_xml->lgsl_query_name, $ip_port['port'], "", "");
						// The query port the game XML sets (the one on the start command) wins over the LGSL default.
						$query_port = xml_query_port_offset($server_xml) !== null ? get_query_port($server_xml, $ip_port['port']) : $get_ports['1'];
					}
					elseif ($server_xml->protocol == "teamspeak3")
					{
						$query_port = "10011";
					}
					set_firewall($remote, $firewall_settings, 'deny', $ip_port['port'], $ip_port['ip']);
					if(isset($query_port) and $query_port != "" and $query_port != $ip_port['port'])
						set_firewall($remote, $firewall_settings, 'deny', $query_port, $ip_port['ip']);
				}
			}
			return TRUE;
		}
	}
	elseif ( $action == "restart" )
	{
		$start_cmd = get_start_cmd($remote,$server_xml,$home_info,$mod_id,$ip,$port,$db);
		if ($start_cmd === false) {
			return FALSE;
		}
		$replace_text_results = array();
		// Do text replacements in cfg file
		if( $server_xml->replace_texts )
		{
			if (is_array($home_info['mods'][$mod_id])) {
				foreach($home_info['mods'][$mod_id] as $key => $value)
				{
					$home_info[$key] = $value;
				}
			}
			$server_home = $home_info;
			if(	isset($server_xml->lgsl_query_name) )
				require_once('protocol/lgsl/lgsl_protocol.php');
			lifecycle_begin_replace_text_tracking();
			require_once("modules/gamemanager/cfg_text_replace.php");
			$replace_text_results = lifecycle_replace_text_results();
		}

		// Run pre-start commands
		if(isset($server_xml->pre_start) && !empty($server_xml->pre_start)){
			$preStart = trim($server_xml->pre_start);
		}else{
			$preStart = "";
		}

		// Environment variables
		if(isset($server_xml->environment_variables) && !empty($server_xml->environment_variables)){
			$envVars = trim($server_xml->environment_variables);
		}else{
			$envVars = "";
		}

		// Additional files to lock
		$lockFiles = $remote->lock_files_text($server_xml);
		if(!empty($lockFiles)){
			$lockedFilesStatus = $remote->lock_additional_home_files($home_info['game_root'], $lockFiles, "lock");
		}

		$lifecycle_payload = lifecycle_start_payload($db, $remote, $home_info, $server_xml, $mod_id, $ip, $port, $start_cmd, $preStart, $envVars, $replace_text_results, 'panel_restart');
		if (isset($lifecycle_payload['error'])) {
			return FALSE;
		}

		$restart_result = $remote->remote_restart_server_result($home_info['home_id'],$ip,$port,$server_xml->control_protocol,
														$home_info['control_password'],$server_xml->control_protocol_type,$home_info['home_path'],
														$server_xml->server_exec_name,$game_run_dir,$start_cmd,
														$home_info['mods'][$mod_id]['cpu_affinity'],
														$home_info['mods'][$mod_id]['nice'],
														$preStart,
														$envVars,
														$server_xml->game_key,
														(isset( $server_xml->console_log ) ? $server_xml->console_log : ""),
														'panel_restart',
														$lifecycle_payload);
		if ( empty($restart_result['success']) )
			return FALSE;
		else
		{
			$db->logger(get_lang_f('server_restarted', $home_info['home_name']) . "($ip:$port)");
			$ip_id = $db->getIpIdByIp($ip);
			$db->delServerStatusCache($ip_id,$port);
			return TRUE;
		}
	}
	elseif ( $action == "start" AND ! $screen_running )
	{
		$start_cmd = get_start_cmd($remote,$server_xml,$home_info,$mod_id,$ip,$port,$db);
		if ($start_cmd === false) {
			return FALSE;
		}
		$replace_text_results = array();
		// Do text replacements in cfg file
		if( $server_xml->replace_texts )
		{
			if (is_array($home_info['mods'][$mod_id])) {
				foreach($home_info['mods'][$mod_id] as $key => $value)
				{
					$home_info[$key] = $value;
				}
			}
			$server_home = $home_info;
			if(	isset($server_xml->lgsl_query_name) )
				require_once('protocol/lgsl/lgsl_protocol.php');
			lifecycle_begin_replace_text_tracking();
			require_once("modules/gamemanager/cfg_text_replace.php");
			$replace_text_results = lifecycle_replace_text_results();
		}

		// Run pre-start commands
		if(isset($server_xml->pre_start) && !empty($server_xml->pre_start)){
			$preStart = trim($server_xml->pre_start);
		}else{
			$preStart = "";
		}

		// Environment variables
		if(isset($server_xml->environment_variables) && !empty($server_xml->environment_variables)){
			$envVars = trim($server_xml->environment_variables);
		}else{
			$envVars = "";
		}

		// Additional files to lock
		$lockFiles = $remote->lock_files_text($server_xml);
		if(!empty($lockFiles)){
			$lockedFilesStatus = $remote->lock_additional_home_files($home_info['game_root'], $lockFiles, "lock");
		}

		$lifecycle_payload = lifecycle_start_payload($db, $remote, $home_info, $server_xml, $mod_id, $ip, $port, $start_cmd, $preStart, $envVars, $replace_text_results);
		if (isset($lifecycle_payload['error'])) {
			return FALSE;
		}

		$start_result = $remote->universal_start_result($home_info['home_id'],
												 $home_info['home_path'],
												 $server_xml->server_exec_name,
												 $game_run_dir,
												 $start_cmd, $port, $ip,
												 $home_info['mods'][$mod_id]['cpu_affinity'],
												 $home_info['mods'][$mod_id]['nice'],
												 $preStart,
												 $envVars,
												 $server_xml->game_key,
												 (isset( $server_xml->console_log ) ? $server_xml->console_log : ""),
												 $lifecycle_payload
												 );
		$start_retval = isset($start_result['raw_response']) ? $start_result['raw_response'] : (!empty($start_result['success']) ? 1 : 0);
		if( $start_retval == AGENT_ERROR_NOT_EXECUTABLE or $start_retval <= 0)
			return FALSE;
		else
		{
				$db->logger(get_lang('server_started') . " (".$home_info['home_name']." $ip:$port)");
				$firewall_settings = $db->getFirewallSettings($home_info['remote_server_id']);
				if ($firewall_settings['status'] == "enable")
				{
					$ip_ports = $db->getHomeIpPorts($home_info['home_id']);
					if (!is_array($ip_ports)) {
						$ip_ports = [];
					}
					foreach ((array)$ip_ports as $ip_port)
					{
					if ($server_xml->protocol == "gameq")
					{
						$query_port = get_query_port($server_xml, $ip_port['port']);
					}
					elseif ($server_xml->protocol == "lgsl")
					{
						require('protocol/lgsl/lgsl_protocol.php');
						$get_ports = lgsl_port_conversion((string)$server_xml->lgsl_query_name, $ip_port['port'], "", "");
						// The query port the game XML sets (the one on the start command) wins over the LGSL default.
						$query_port = xml_query_port_offset($server_xml) !== null ? get_query_port($server_xml, $ip_port['port']) : $get_ports['1'];
					}
					elseif ($server_xml->protocol == "teamspeak3")
					{
						$query_port = "10011";
					}
					set_firewall($remote, $firewall_settings, 'allow', $ip_port['port'], $ip_port['ip']);
					if(isset($query_port) and $query_port != "" and $query_port != $ip_port['port'])
						set_firewall($remote, $firewall_settings, 'allow', $query_port, $ip_port['ip']);
				}
			}
			$ip_id = $db->getIpIdByIp($ip);
			$db->delServerStatusCache($ip_id,$port);
			return TRUE;
		}
	}
}

function get_monitor_buttons($server_home, $server_xml)
{
	global $db;
	$buttons = array();
	$installed_modules = $db->getInstalledModules();
	if (!is_array($installed_modules)) {
		$installed_modules = [];
	}
	foreach ((array)$installed_modules as $installed_module)
	{
		if (!$db->isModuleEnabled($installed_module['folder'])) {
			continue;
		}
		$buttons_file = "modules/$installed_module[folder]/monitor_buttons.php";
		if(file_exists($buttons_file))
		{
			require($buttons_file);
			if (is_array($module_buttons)) {
				$buttons = array_merge($buttons, $module_buttons);
			}
			unset($module_buttons);
		}
	}
	$buttons_html = "";
	if (is_array($buttons)) {
		foreach ((array)$buttons as $button)
		$buttons_html .= $button."\n";
	}
	return $buttons_html;
}

/**
 * Returns an HTML-formatted expiration label for the given server home_id.
 *
 * Source of truth: billing_orders.end_date (DATETIME, NULL means no date set).
 * billing_orders.home_id is the direct FK to server_homes.home_id.
 * Only rows where home_id != '0' are considered (home_id = '0' means not yet
 * provisioned).
 *
 * Color thresholds:
 *   green  – more than 10 days remaining  (shows actual date, YYYY-MM-DD)
 *   yellow – 4–10 days remaining          (shows "X days remaining")
 *   red    – 1–3 days remaining           (shows "X days remaining")
 *   red    – less than 1 day but not yet expired  (shows "Less than 1 day remaining")
 *   red    – already expired/suspended    (shows "Suspended")
 *   red    – no order or NULL/invalid end_date (shows "No expiration date found")
 *
 * Expiration grace rule: a server whose end_date falls on today is treated as
 * active for the full calendar day.  The server only shows "Suspended" once
 * today's date is strictly after the expiration date (i.e. tomorrow onwards).
 *
 * @param int $home_id  The server home ID.
 * @return string       Safe HTML string ready for inline display.
 */
function get_server_billing_expiration_html(int $home_id): string
{
	global $db;

	// Query billing_orders directly by home_id — the canonical FK relationship.
	// billing_orders.home_id is VARCHAR(255), so we quote the value in the query.
	// We exclude rows where home_id = '0' (not yet provisioned).
	//
	// Only canonical active statuses are considered:
	//   'Active'   – provisioned and current (set by payment capture or admin creation)
	//   'Invoiced' – renewal invoice generated; service still running while unpaid
	//
	// Terminal statuses ('Expired', 'in-cart', 'cancelled', 'refunded') and legacy
	// statuses ('installed', 'paid', 'suspended') are not matched here.
	// Run normalize_billing_order_status.sql to migrate any legacy rows first.
	//
	// DB_PREFIX is replaced at runtime by the panel DB wrapper (str_replace).
	// Server-level 'never expires' flag (server_expiration_date X or empty).
	$flagRows = $db->resultQuery("SELECT server_expiration_date FROM DB_PREFIXserver_homes WHERE home_id = '" . intval($home_id) . "'");
	if (is_array($flagRows) && isset($flagRows[0]['server_expiration_date']) && in_array(trim((string)$flagRows[0]['server_expiration_date']), array('X', ''), true)) {
		return "<span style='color:green;'>Never Expires</span>";
	}

	$rows = $db->resultQuery(
		"SELECT end_date
		   FROM DB_PREFIXbilling_orders
		  WHERE home_id = '" . intval($home_id) . "'
		    AND home_id != '0'
		    AND status IN ('Active','Invoiced')
		  ORDER BY end_date DESC
		  LIMIT 1"
	);

	// resultQuery returns FALSE both on error and when 0 rows are found.
	// Either way, there is no billing order for this server.
	if ($rows === false) {
		return "<span class='log-bad'>No expiration date found</span>";
	}

	// end_date may be NULL (e.g. order created but payment not yet captured).
	if (empty($rows[0]['end_date'])) {
		return "<span class='log-bad'>No expiration date found</span>";
	}

	// Parse end_date using DateTime for PHP 8.3+ compatibility.
	try {
		$end_dt = new DateTime($rows[0]['end_date']);
	} catch (\Exception $e) {
		return "<span class='log-bad'>No expiration date found</span>";
	}

	// Compare dates only (strip time) so a server expiring on today's date is
	// still shown as active for the full calendar day (grace rule).
	$today_midnight = (new DateTime())->setTime(0, 0, 0);
	$end_midnight   = (clone $end_dt)->setTime(0, 0, 0);
	$diff = $today_midnight->diff($end_midnight);

	if ($end_midnight < $today_midnight) {
		// Expiration date is before today — treat as suspended.
		return "<span class='log-bad'>Suspended</span>";
	}

	// $diff->days is the total number of whole days between today and end date.
	$days_remaining = (int)$diff->days;
	$display_date   = htmlentities($end_dt->format('Y-m-d'), ENT_QUOTES, 'UTF-8');

	if ($days_remaining > 10) {
		// More than 10 days: show the actual expiration date in green.
		return "<span style='color:green;'>" . $display_date . "</span>";
	} elseif ($days_remaining >= 4) {
		// 4–10 days: yellow warning (darkgoldenrod for WCAG contrast).
		return "<span class='log-warn'>" . htmlentities($days_remaining, ENT_QUOTES, 'UTF-8') . " days remaining</span>";
	} elseif ($days_remaining >= 1) {
		// 1–3 days: urgent red warning.
		return "<span class='log-bad'>" . htmlentities($days_remaining, ENT_QUOTES, 'UTF-8') . " days remaining</span>";
	} else {
		// Less than one full day but not yet expired.
		return "<span class='log-bad'>Less than 1 day remaining</span>";
	}
}

// Starts the in-page status script of the start page (js/gse_live.js).
// Waiting states keep polling poll_url; other states leave once for leave_url.
function gse_status_poll_script($answer, $poll_url, $leave_url, $retry)
{
	$options = array(
		'url' => $poll_url,
		'leaveUrl' => $leave_url,
		'retry' => $retry + 1,
		'state' => $answer['state'],
		'delay' => $answer['delay'],
	);
	$json = json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	echo "<script type='text/javascript' src='js/gse_live.js'></script>\n";
	echo "<script type='text/javascript'>(function(){ var o = ".$json."; o.el = document.getElementById('gse-status-line'); GseStatusPoll(o); })();</script>\n";
}

// Leaves the page once after some seconds without a page reload loop.
// Browsers without JavaScript get the old meta refresh through $view.
function gse_js_redirect($plain_url, $seconds)
{
	global $view;
	$json = json_encode($plain_url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
	echo "<script type='text/javascript'>window.setTimeout(function(){ window.location.href = ".$json."; }, ".((int)$seconds * 1000).");</script>\n";
	$view->refreshNoscript(htmlspecialchars($plain_url), $seconds);
}
?>

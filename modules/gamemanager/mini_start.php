<?php
require_once(__DIR__ . '/../../includes/game_query_port.php');
require_once(__DIR__ . '/../../includes/path_privacy.php');
if (!function_exists('agent_start_failure_text')) {
function agent_start_failure_text($code)
{
	$code = (int)$code;
	if ($code === -10) return 'The server files could not be found. Please check the server installation.';
	if ($code === -15) return 'The server configuration is invalid. Please contact an administrator.';
	if ($code === -12) return 'The server could not find its game executable. Please contact an administrator to check the server files.';
	if ($code === -18) return 'The launch profile file is missing or not allowed (it must be a file inside the game folder). Pick another profile on the start page.';
	if ($code === -19) return 'The command line sets a parameter that only GSE may set (such as the port) more than once. Remove it from the extra parameters.';
	return 'The server could not be started. An administrator can review the agent log for details.';
}
}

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

$param_access_enabled = preg_match("/p/",$server_home['access_rights']) > 0 ? TRUE : FALSE;
$extra_param_access_enabled = preg_match("/e/",$server_home['access_rights']) > 0 ? TRUE:FALSE;
$last_param = json_decode($server_home['last_param'], True);

$isAdmin = $db->isAdmin($_SESSION['user_id']);

$path_error = '';
$server_home = with_game_root($server_home, $server_xml, $path_error);
if ($server_home === false) {
	print_failure('Invalid game directory for this server: ' . htmlentities($path_error));
	return;
}
$game_run_dir = clean_path((string)$server_xml->exe_location);

if (!function_exists('processParamValue')) {
	function processParamValue(&$param, &$server_xml, $paramKey, $paramValue, &$save_param, &$start_cmd){
		if (0 == strlen($paramValue))
			return false;

		if ($paramKey == $paramValue) // it's a checkbox
		{
			$new_param = $paramKey;
			$save_param[$paramKey] = $paramValue;
		}
		elseif($param->option == "ns" or $param->options == "ns")
		{
			$new_param = $paramKey.clean_server_param_value($paramValue, $server_xml->cli_allow_chars);
			$save_param[$paramKey] = $paramValue;
		}
		elseif($param->option == "q" or $param->options == "q"){
			$new_param = $paramKey . '"' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars) . '"';
			$save_param[$paramKey] = $paramValue;
		}
		elseif($param->option == "s" or $param->options == "s"){
			$new_param = $paramKey . ' ' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars);
			$save_param[$paramKey] = $paramValue;
		}
		else
		{
			$new_param = $paramKey.' "'.clean_server_param_value($paramValue, $server_xml->cli_allow_chars).'"';
			$save_param[$paramKey] = $paramValue;
		}

		if ($param['id'] == NULL || $param['id'] == "")
		{
			$start_cmd .= ' '.$new_param;
		}
		else
		{
			$start_cmd = preg_replace( "/%".$param['id']."%/", $new_param, $start_cmd );
		}
	}
}

if( !isset( $_POST['start_server'] ) )
{
	$server_exec = clean_path($server_home['game_root']."/".$server_xml->exe_location."/".$server_xml->server_exec_name);
	$r = $remote->rfile_exists($server_exec);
	if($r === 0)
	{
		print_failure('The game files could not be found on the server. Please check the server installation.');
		return;
	}
	else if($r === -1)
	{
		print_failure( get_lang("agent_offline") );
		return;
	}
	// If the result is something else than 1 here then there unexpected retval was received.
	else if ($r !== 1 )
	{
		print_failure( get_lang("unexpected_result_libremote") );
		return;
	}

	$ip_info = $db->getHomeIpPorts($server_home['home_id']);

	if ( empty($ip_info) )
	{
		print_failure( get_lang("no_ip_port_pairs_assigned") );
		return;
	}

	echo get_lang_f('select_params_and_start',  get_lang("start_server") );

	echo "<form action='home.php?m=gamemanager&amp;p=game_monitor&amp;home_id-mod_id-ip-port=". $server_home['home_id'] . "-". $server_home['mod_id'] . "-" . $server_home['ip'] . "-" . $server_home['port'] . "' method='post'>\n
		<input type='hidden' name='mod_id' value='$server_home[mod_id]' />\n
		<input type='hidden' name='home_id' value='$server_home[home_id]' />\n
		<input type='hidden' name='remote_server_id' value='".$server_home['remote_server_id']."' />\n
		<table class='start-server'>
		<tr><td class='right'>". get_lang("agent_ip") .
		":</td><td class='left'>".checkDisplayPublicIP($server_home['display_public_ip'], $server_home['ip'])."</td></tr>";

	$max_players = $server_home['max_players'];

	if ( $max_players > 0 )
	{
		echo "<tr><td class='right'>". get_lang("max_players") .
			":</td><td class='left'>";

		$players = array();
		for($i = $max_players; $i > 0; $i--)
		{
			$players["$i"]="$i";
		}

		echo create_drop_box_from_array($players,'max_players',$last_param['players']);

		echo "<span class='info'>(". get_lang("max") .": ".
			$max_players.")</span></td></tr>\n";
	}
	$display_ip = checkDisplayPublicIP($server_home['display_public_ip'],$server_home['ip'] != $server_home['agent_ip'] ? $server_home['ip'] : $server_home['agent_ip']);
	echo "<tr><td class='right'>". get_lang("ip_and_port") .
		":</td><td class='left'>".$display_ip . ":" . $server_home['port']."<input name='ip_port' type='hidden' value='".$server_home['ip'] . ":" . $server_home['port']."'/></td></tr>";


	list($list_type,) = explode(":", $server_xml->map_list);

	$map_array = -5;

	$maps_found = FALSE;

	// use maplist file as primary map location.
	if ( $server_xml->map_list )
	{
		$mapfile = $server_home['game_root']."/".
			preg_replace("/mod/",$server_home['mod_key'],$server_xml->map_list);
		$read_status = $remote->remote_readfile($mapfile,$map_array);

		// If file was found and read successfully then lets seperate the maps.
		if ( $read_status == 1 )
		{
			$map_array = array_filter(preg_split("/\n/",$map_array));
			if(!empty($map_array))
				$maps_found = "FILE";
		}
		// Otherwise we have error situation...
		else
		{
			$map_array = $read_status;
		}
	}

	// If we could not find maps from the maps file lets try directory listing
	// if possible.
	if ( $maps_found === FALSE && $server_xml->maps_location )
	{
		// replace mod with the modname if nessessary.
		$map_path = $server_home['game_root']."/".
			preg_replace("/mod/",$server_home['mod_key'],$server_xml->maps_location);

		// Then we use the directory.
		$map_array = $remote->remote_dirlist($map_path);

		// If it is array then we successfully read maps.
		if ( is_array($map_array) )
		{
			$map_array = cleanFilenames($map_array);
			$maps_found = "DIR";
		}
	}

	$check_ok = TRUE;

	// If there is map list or location defined we should have maps available.
	if ( $server_xml->map_list || $server_xml->maps_location )
	{
		if ( is_array($map_array) )
		{
			echo "<tr><td class='right'>". get_lang("available_maps") .":</td><td class='left'>\n";

			// We remove all lines that start with // because we
			// expect those lines to be comments.
			$comments = preg_grep( "/^\s*\/\//",$map_array );
			$map_array = array_diff( $map_array,$comments );
			sort($map_array);
			echo create_drop_box_from_array($map_array,'map',$last_param['map']);
			echo "</td></tr>";

			echo "<tr><td colspan='2' class='info'>". get_lang("maps_read_from") ." ";
			if ( $maps_found == "DIR" )
			{
				echo get_lang("directory") ." ".clean_path($map_path).".";
			}
			else
			{
				echo  get_lang("file") ." ".clean_path($mapfile).".";
			}
			echo "</td></tr>\n";
		}
		else
		{
			echo "<tr><td colspan='2'>";
			print_failure( get_lang("failed_to_read_maps_error_code") .": $map_array");
			echo "</td></tr>";
			$check_ok = FALSE;
		}
	}

	// Print params if there are any.
	if($server_xml->server_params)
	{
		if (!$param_access_enabled)
			echo "<span class='failure info'>". get_lang("no_parameter_access") ."</span>";

		foreach($server_xml->server_params->param as $param)
		{
			renderParam($param, $last_param, $param_access_enabled, $server_home['home_id']);
		}
		foreach($server_xml->server_params->group as $group)
		{
			echo "<tr><td><table>";
			echo "<tr><th><b>".$group['name']."</b></th></tr>";
			foreach($group->param as $param)
			{
				renderParam($param, $last_param, $param_access_enabled, $server_home['home_id']);
			}
			echo "</table></td></tr>";
		}
	}

	// Start options of this server: the normal executable and the entries of its launch options file (includes/launch_profiles.php).
	require_once('includes/launch_profiles.php');
	$launch_profiles = launch_profiles_check_files($remote, launch_game_dir($server_xml, $server_home), launch_profiles_for_home($db, $remote, $server_xml, $server_home));
	list($launch_selected) = launch_profile_choose($launch_profiles, launch_saved_choice($server_home));
	$launch_choice = $launch_selected === null ? 'standard' : $launch_selected['key'];
	echo "<tr><td class='right'>Start with:</td><td class='left'><select name='launch_profile'>";
	$launch_labels = launch_option_labels($launch_profiles, (string)$server_xml->server_exec_name);
	foreach ($launch_profiles as $profile) {
		echo "<option value='" . htmlentities($profile['key']) . "'" . ($profile['available'] ? '' : ' disabled')
			. ($launch_choice === $profile['key'] ? ' selected' : '') . ">" . htmlentities($launch_labels[$profile['key']]) . "</option>";
	}
	echo "</select></td></tr>\n";

	if (true)
	{
		echo "<tr><td colspan='2'><h3>". get_lang("extra_parameters") ."</h3>";
		if (!$extra_param_access_enabled)
			echo "<span class='failure info'>". get_lang("no_extra_param_access") ."</span>";

		echo "</td></tr>\n";

		//get last used param or get default
		if (array_key_exists('extra', (array)$last_param))
			$extra_default = $last_param['extra'];
		else
			$extra_default = $server_home['extra_params'];

		echo "<tr><td colspan='2'><input name='extra_params' value=\"".str_replace('"', "&quot;", strip_real_escape_string($extra_default))."\" style='width:99%' ";

		if (!$extra_param_access_enabled)
			echo 'disabled';

		echo "/></td></tr>";
		echo "<tr><td colspan='2' class='info'>". get_lang("extra_parameters_info") ."</td></tr>";
		echo "<tr><td colspan='2' class='info'>Set by GSE, not allowed here: " . htmlentities(implode(' ', launch_locked_params($server_xml))) . "</td></tr>";
		list($preview_profile) = launch_profile_choose($launch_profiles, $launch_choice);
		if ($preview_profile !== null && function_exists('get_start_cmd')) {
			launch_apply_template($server_xml, $preview_profile);
			$preview_cmd = get_start_cmd($remote, $server_xml, $server_home, $server_home['mod_id'], $server_home['ip'], $server_home['port'], $db);
			if ($preview_cmd !== false) {
				$preview = launch_command_preview($preview_profile, (string)$server_xml->server_exec_name, launch_merge_args($preview_cmd, $preview_profile));
				echo "<tr><td colspan='2'><h3>Command line</h3><code style='white-space:pre-wrap;word-break:break-all'>" . htmlentities($preview) . "</code>"
					. "<p class='info'>With your saved settings and \"" . htmlentities($preview_profile['name']) . "\". IP and ports are filled in by GSE at start.</p></td></tr>";
			}
		}

	}

	echo "</table>";
	echo  get_lang("start_wait_note");

	if ( $check_ok )
	{
		echo "<div class='submit-start' ><input class='btn btn-success' type='submit' name='start_server' value='".
			 get_lang("start_server") . "&#9654;'' /></div>\n";
	}
	else
	{
		print_failure( get_lang("unable_get_info") );
	}
	echo "</form>";
	return;
}

// Starting the server
elseif($server_home['home_id'] == $_POST['home_id'])
{
	// Maxplayers on POST compares with maxplayers on DB for security reasons (FORM HACKING)
	if( isset( $_POST['max_players'] ) and is_numeric( $_POST['max_players'] ) )
	{
		if ( $_POST['max_players'] <= $server_home['max_players'] )
			$cli_param_data['PLAYERS'] = $_POST['max_players'];
		else
		{
			echo "<p>" . get_lang_f('unsuitable_maxplayers_value_maximum_reachable_number_of_slots_has_been_set') . "</p>";
			$cli_param_data['PLAYERS'] = $server_home['max_players'];
		}
	}

	if ( $server_xml->map_list OR $server_xml->maps_location )
	    $cli_param_data['MAP'] = $_POST['map'];
	else
	    $cli_param_data['MAP'] = "";

	$ip_port = $_POST['ip_port'];
	list($ip, $port) = explode(":", $ip_port);

	if($server_home['ip'] == $ip && $server_home['port'] == $port)
	{
		$cli_param_data['IP'] = $ip;
		$cli_param_data['PORT'] = $server_home['port'];
	}

	If ( !isset($cli_param_data['IP']) OR !isset($cli_param_data['PORT']) )
	{
		echo "<h2>" . get_lang_f('ip_port_pair_not_owned') . "</h2>";
		return;
	}


	$cli_param_data['HOSTNAME'] = $server_home['home_name'];
	$cli_param_data['PID_FILE'] = "game_startup.pid";

	$os = $remote->what_os();

	if( preg_match("/Linux/", $os) )
	{
		// Wine
		if(preg_match("/_win(32|64)?$/", $server_home['game_key']))
		{
			$home_path_wine = $remote->exec("winepath -w ".$server_home['game_root']);
			$home_path_wine = str_replace("\\","\\\\", $home_path_wine);
			$home_path_wine = trim($home_path_wine);
			$cli_param_data['BASE_PATH'] = $home_path_wine;
			$cli_param_data['HOME_PATH'] = $home_path_wine;
			$cli_param_data['SAVE_PATH'] = $home_path_wine;
			$cli_param_data['OUTPUT_PATH'] = $home_path_wine;
			$cli_param_data['USER_PATH'] = $home_path_wine;
		}
		// Linux
		else
		{
			$cli_param_data['BASE_PATH'] = $server_home['game_root'];
			$cli_param_data['HOME_PATH'] = $server_home['game_root'];
			$cli_param_data['SAVE_PATH'] = $server_home['game_root'];
			$cli_param_data['OUTPUT_PATH'] = $server_home['game_root'];
			$cli_param_data['USER_PATH'] = $server_home['game_root'];
		}
	}
	// Windows
	elseif( preg_match("/CYGWIN/", $os) )
	{
		$home_path_win = $remote->exec("cygpath -w ".$server_home['game_root']);
		$home_path_win = str_replace("\\","\\\\", $home_path_win);
		$home_path_win = trim($home_path_win);
		$cli_param_data['BASE_PATH'] = $home_path_win;
		$cli_param_data['HOME_PATH'] = $home_path_win;
		$cli_param_data['SAVE_PATH'] = $home_path_win;
		$cli_param_data['OUTPUT_PATH'] = $home_path_win;
		$cli_param_data['USER_PATH'] = $home_path_win;
	}

	// We do this check because sometimes server does not answer to lgsl check
	// done below and is still running.
	$gate_status = $remote->remote_server_status($server_home['home_id'], $ip, $port, '', '', 180, '');
	$gate_name = (is_array($gate_status) && isset($gate_status['status'])) ? strtoupper((string)$gate_status['status']) : 'UNKNOWN';
	if ( in_array($gate_name, array('ONLINE','RUNNING'), true) )
	{
		echo "<p>".get_lang_f('server_already_running')."<a href=?m=gamemanager&amp;p=stop&amp;home_id=".$server_home['home_id'].
			"&amp;ip=".$ip."&amp;port=".
			$port.">".get_lang_f('already_running_stop_server')."</a></p>";
		return;
	}

	if ($server_xml->protocol == "gameq")
	{
		$query_port = get_query_port ($server_xml, $port);
	}
	elseif ($server_xml->protocol == "lgsl")
	{
		require('protocol/lgsl/lgsl_protocol.php');
		$get_ports = lgsl_port_conversion((string)$server_xml->lgsl_query_name, $port, "", "");
		// The query port the game XML sets (the one on the start command) wins over the LGSL default.
		$query_port = xml_query_port_offset($server_xml) !== null ? get_query_port($server_xml, $port) : $get_ports['1'];
	}
	elseif ($server_xml->protocol == "teamspeak3")
	{
		$query_port = "10011";
	}

	$cli_param_data['QUERY_PORT'] = $query_port;

	// Check if the game is supported by lgsl or not.
	if ( $server_xml->lgsl_query_name )
	{
		//error_reporting(E_ERROR);
		require_once("includes/functions.php");
		$query_port = getQueryPortOverridesForGame((string)$server_xml->lgsl_query_name, $ip, $port, $query_port);

		$data = lgsl_query_live((string)$server_xml->lgsl_query_name, $ip, $port, $query_port, $port, "s");
		//error_reporting(E_ALL);

		if($data['b']['status'] == '1' && strpos((string)$server_xml->lgsl_query_name, 'mohaa') === false) // Skip this check for mohaa since the query ports are random
		{
			print_failure("".get_lang_f('error_server_already_running')." <b>$port</b>.");
			return;
		}
	}

	// Launch profile and locked parameters (includes/launch_profiles.php).
	require_once('includes/launch_profiles.php');
	$launch_choice = isset($_POST['launch_profile']) ? (string)$_POST['launch_profile'] : null;
	$launch = launch_prepare($db, $remote, $server_xml, $server_home, $launch_choice);
	$launch_choice = $launch['profile']['key'] ?? 'standard';   // the saved choice is always a real key
	if ($launch['profile'] === null) {
		print_failure(htmlentities($launch['error']));
		return;
	}
	$launch_locked = launch_locked_params($server_xml);
	$extra_to_check = ($extra_param_access_enabled && isset($_REQUEST['extra_params'])) ? (string)$_REQUEST['extra_params'] : '';
	$locked_used = launch_extra_params_problem($extra_to_check, $launch_locked);
	if ($locked_used !== '') {
		print_failure('The extra parameters cannot set ' . htmlentities($locked_used) . ': GSE sets it for this server. Remove it and start again.');
		return;
	}

	$cli_param_data['GAME_TYPE'] = $server_home['mod_key'];
	$cli_param_data['CONTROL_PASSWORD'] = $server_home['control_password'];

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
				$cli_value = $reserve_port['type'] == "add" ? $server_home['port'] + (string) $reserve_port:
															  $server_home['port'] - (string) $reserve_port;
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

	$save_param = array();

	if(isset($server_xml->server_params->param))
	{
		if($param_access_enabled and isset($_POST['params']))
		{
			foreach($server_xml->server_params->param as $param)
			{
				$paramKey = (string)$param['key'];
				$paramType = (string)$param['type'];
				// Get the last saved value of this param or its default value
				if (array_key_exists($paramKey, (array)$last_param))
					$savedValue = (string)$last_param[$paramKey];

				$lockedByAdmin = (property_exists($param, 'access') and $param->access == "admin" and !$isAdmin);

				// Dependency fields...
				if($paramType == "other_game_server_path" or $paramType == "other_game_server_path_additional")
				{
					$postKey = $paramKey."{DEPENDS:$paramType}";
					if(isset($_POST['params'][$postKey]) and !empty($_POST['params'][$postKey]))
					{
						$dependsSection = strrpos($postKey, "{DEPENDS");
						$realKey = substr($postKey, 0, $dependsSection);
						$dependsSection = substr($postKey, $dependsSection);
						$dependsKey = str_replace("{DEPENDS:", "", $dependsSection);
						$dependsKey = str_replace("}", "", $dependsKey);
						$_POST['params'][$paramKey] = $_POST['params'][$postKey];
						if(!$isAdmin)
						{
							// Users post a token (or an old saved path); only servers they can access are allowed.
							$_POST['params'][$paramKey] = path_privacy_allowed_path($_POST['params'][$paramKey], $db->getHomesFor("user_and_group", $_SESSION['user_id']));
							if($_POST['params'][$paramKey] === '')
								unset($_POST['params'][$paramKey]);
						}
						if(isset($_POST['params'][$paramKey]) and $dependsKey == "other_game_server_path_additional" and isset($_POST['params'][$dependsKey]))
							$_POST['params'][$paramKey] .= ltrim($_POST['params'][$dependsKey],'/');
					}
				}

				if(isset($_POST['params'][$paramKey]))
				{
					$processIt = true;
					$paramValue = $_POST['params'][$paramKey];
					if($lockedByAdmin)
					{
						if(isset($savedValue))
							$paramValue = $savedValue;
						else
							$processIt = false;
					}
					$paramKey = isset($realKey) ? $realKey : $paramKey;
					// Process the param value for the start command and for the save params unless its locked by admin and there's no saved value.
					if($processIt)
						processParamValue($param, $server_xml, $paramKey, $paramValue, $save_param, $start_cmd);
				}
				else// If the parameter wasn't posted (because it may have been disabled due to access param or a sneaky user deleted it to circumvent security)
				{
					if($lockedByAdmin and isset($savedValue))
						processParamValue($param, $server_xml, $paramKey, $savedValue, $save_param, $start_cmd);
				}

				if ($param['id'] != NULL && $param['id'] != "")
					$start_cmd = preg_replace( "/%".$param['id']."%/", '', $start_cmd );

				if(isset($realKey))
					unset($realKey);

				if(isset($savedValue))
					unset($savedValue);
			}
		}
		elseif( !$param_access_enabled )
		{
			foreach($server_xml->server_params->param as $param)
			{
				$paramKey = (string)$param['key'];
				if(isset($last_param[$paramKey]) and strlen((string)$last_param[$paramKey]) != 0)
				{
					$paramValue = (string)$last_param[$paramKey];

					if ($paramKey == $paramValue) // it's a checkbox
					{
						$new_param = $paramKey;
						$save_param[$paramKey] = $paramValue;
					}
					elseif($param->option == "ns" or $param->options == "ns")
					{
						$new_param = $paramKey.clean_server_param_value($paramValue, $server_xml->cli_allow_chars);
						$save_param[$paramKey] = $paramValue;
					}
					elseif($param->option == "q" or $param->options == "q"){
						$new_param = $paramKey . '"' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars) . '"';
						$save_param[$paramKey] = $paramValue;
					}
					elseif($param->option == "s" or $param->options == "s"){
						$new_param = $paramKey . ' ' . clean_server_param_value($paramValue, $server_xml->cli_allow_chars);
						$save_param[$paramKey] = $paramValue;
					}
					else
					{
						$new_param = $paramKey.' "'.clean_server_param_value($paramValue, $server_xml->cli_allow_chars).'"';
						$save_param[$paramKey] = $paramValue;
					}

					if($param['id'] == NULL or $param['id'] == "")
					{
						$start_cmd .= ' '.$new_param;
					}
					else
					{
						$start_cmd = preg_replace( "/%".$param['id']."%/", $new_param, $start_cmd );
					}
				}
				else
				{
					if($param['id'] != NULL and $param['id'] != "")
						$start_cmd = preg_replace( "/%".$param['id']."%/", '', $start_cmd );
				}
			}
		}
	}

	$save_param['map'] = $cli_param_data['MAP'];
	$save_param['players'] = $cli_param_data['PLAYERS'];

	if ( $extra_param_access_enabled )
	{
		if(isset($_REQUEST['extra_params']) and $_REQUEST['extra_params'] != "")
		{
			$start_cmd .= " ".str_replace("\\\\", "\\", clean_server_param_value($_REQUEST['extra_params'], $server_xml->cli_allow_chars));
			$save_param['extra'] = $_REQUEST['extra_params'];
		}
	}
	else
	{
		// If user does not have access to modify extra params then we use
		// the last param or default set by admins.
		$extra = ($last_param !== NULL and array_key_exists('extra', (array)$last_param) and (string)$last_param['extra'] != "") ?
				  $last_param['extra'] : $server_home['extra_params'];

		$start_cmd .= " ".str_replace("\\\\", "\\", clean_server_param_value($extra, $server_xml->cli_allow_chars));
		$save_param['extra'] = $extra;
	}
	$start_cmd = launch_merge_args($start_cmd, $launch['profile']);
	$save_param['launch_profile'] = $launch_choice;
	//Save the param used to the database
	$server_home['last_param'] = json_encode($save_param);
	$db->changeLastParam($server_home['home_id'],$server_home['last_param']);

	echo "<table class='server-starting'>";
	echo "<tr><td class='right'>". get_lang("agent_ip") .
		":</td><td class='left'>".checkDisplayPublicIP($server_home['display_public_ip'], $server_home['ip'])."</td></tr>\n";
	if($isAdmin)
		echo "<tr><td class='right'>". get_lang("game_home") .
			":</td><td class='left'>".$server_home['game_root']."</td></tr>";
	echo "<tr><td class='right'>". get_lang("startup_cpu") .
		":</td><td class='left'>".$server_home['cpu_affinity']."</td></tr>\n";
	echo "<tr><td class='right'>". 'CPU Priority' .
		":</td><td class='left'>".$server_home['nice']."</td></tr>";
	echo "<tr><td class='right'>Start with:</td><td class='left'>" . htmlentities($launch['profile']['name']) . "</td></tr>\n";
	echo "<tr><td class='right'>". 'Startup command' .
		":</td><td colspan='2' style='word-wrap: break-word'>".htmlentities(strip_real_escape_string(launch_command_preview($launch['profile'], (string)$server_xml->server_exec_name, $start_cmd)))."</td></tr>";
	echo "</table>";

	$replace_text_results = array();
	if($server_xml->replace_texts OR $server_xml->custom_fields) {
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
	$preStart = launch_merge_lines($preStart, $launch['profile']['pre_start']);
	$envVars = launch_merge_lines($envVars, $launch['profile']['environment_variables']);

	// Additional files to lock
	$lockFiles = $remote->lock_files_text($server_xml);
	if(!empty($lockFiles)){
		$lockedFilesStatus = $remote->lock_additional_home_files($server_home['game_root'], $lockFiles, "lock");
	}

	$lifecycle_payload = lifecycle_start_payload($db, $remote, $server_home, $server_xml, $server_home['mod_id'], $ip, $port, $start_cmd, $preStart, $envVars, $replace_text_results, '', launch_agent_value($launch['profile']));
	if (isset($lifecycle_payload['error'])) {
		print_failure(htmlentities($lifecycle_payload['error']));
		return;
	}

	$start_result = $remote->universal_start_result($server_home['home_id'],
		$server_home['home_path'],
		$server_xml->server_exec_name,
		$game_run_dir,
		$start_cmd, $port, $ip,
		$server_home['cpu_affinity'],
		$server_home['nice'],
		$preStart,
		$envVars,
		$server_xml->game_key,
		(isset( $server_xml->console_log ) ? $server_xml->console_log : ""),
		$lifecycle_payload,
		launch_agent_value($launch['profile']),
		implode(' ', $launch_locked)
		);
	if (isset($start_result['status']) && $start_result['status'] === 'invalid_port')
	{
		print_failure(htmlentities($start_result['message']));
		return;
	}
	$start_retval = isset($start_result['raw_response']) ? $start_result['raw_response'] : (!empty($start_result['success']) ? 1 : 0);
	$db->logger(  get_lang("server_started")  . " (".$server_home['home_name']." $ip:$port)" );
	if ( $start_retval == AGENT_ERROR_NOT_EXECUTABLE )
	{
		print_failure( get_lang("server_binary_not_executable") );
		return;
	}

	else if ( empty($start_result['success']) )
	{
		if( $start_retval == -14 )
		{
			echo "<p>".get_lang_f('server_already_running')."<a href=?m=gamemanager&amp;p=stop&amp;home_id=".$server_home['home_id'].
				"&amp;ip=".$ip."&amp;port=".
				$port.">".get_lang_f('already_running_stop_server')."</a></p>";
			return;
		}
		else
		{
			print_failure(htmlentities(lifecycle_result_message($start_result, agent_start_failure_text($start_retval))));
			return;
		}
	}

	echo "<h3>". get_lang("starting_server_settings") .":</h3>";


	echo "<table class='list_table'>";
	if (isset($server_xml->lgsl_query_name) || isset($server_xml->gameq_query_name))
	{
		if(isset($server_xml->lgsl_query_name))$query_name = $server_xml->lgsl_query_name;
		else $query_name = $server_xml->gameq_query_name;
	} elseif ($server_xml->protocol == "teamspeak3") {
		$query_name = 'ts3';
	} else $query_name = $server_xml->mods->mod['key'];

	if ( $server_xml->map_list || $server_xml->maps_location )
	{
		$map_lc = preg_replace("/[^a-z0-9_]/", "_", strtolower($cli_param_data['MAP']));
	//----------+ getting the maps image location.
		$maplocation = get_map_path($query_name,$server_xml->mods->mod['key'],$map_lc,$server_home);
		echo "<tr><td rowspan='6' style='width:160px;'><img src='".$maplocation."' /></td><td class='right'>". get_lang("map") .
			":</td><td class='left'>".$cli_param_data['MAP']."</td></tr>";
	}
	else
	{
		$icon_paths = array("images/icons/".$server_xml->mods->mod['key'].".png",
							"images/icons/$query_name.png",
							"protocol/lgsl/other/icon_unknown.gif");  // USE UKNOWN ICON
		$icon_path = get_first_existing_file($icon_paths);
		echo "<tr><td rowspan='6'><img src='".$icon_path."' /></td>";
	}
	if ( isset($cli_param_data['PLAYERS']) )
	{
		echo "<tr><td class='right'>". get_lang("max_players") .
			":</td><td class='left'>".$cli_param_data['PLAYERS']."</td></tr>";
	}
	echo "<tr><td class='right'>". get_lang("server_ip_port") .
		":</td><td class='left'>$ip:$port</td></tr>";
	echo "<tr><td class='right'>". get_lang("game_type") .
		":</td><td class='left'>".$server_xml->mods->mod['key']."</td></tr>";
	echo "</table>";

	print("<p class='note'>". get_lang("starting_server") ."</p>");
	gse_js_redirect("?m=gamemanager&p=start&refresh&home_id=".$server_home['home_id']."&ip=".$ip."&port=".$port."&mod_id=".$server_home['mod_id'], 3);
	return;
}
?>

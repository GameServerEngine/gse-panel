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

require_once dirname(__DIR__, 2) . '/includes/game_installation.php';

/**
 * Checks the installer choice of the creator wizard and the fields that belong to it.
 * Returns '' when valid, otherwise what to fix. Only the chosen installer's fields are required.
 */
function config_games_create_installer_error($installer, $os, $rsync_source, $rsync_protect, array $mods)
{
	if (!in_array($installer, array('', 'steamcmd', 'rsync'), true)) {
		return 'Unknown installer.';
	}
	if ($installer === 'steamcmd') {
		if (empty($mods)) {
			return 'The SteamCMD installer needs at least one mod with its Steam application ID.';
		}
		foreach ($mods as $mod) {
			if (!is_steam_app_id($mod['mod_installer_name'] ?? '')) {
				return 'Mod installer name must be a Steam application ID (a number), not a name.';
			}
		}
	}
	if ($installer === 'rsync') {
		$problem = validate_rsync_source($rsync_source, (strpos($os, 'win') === 0) ? 'windows' : 'linux');
		return $problem !== '' ? $problem : validate_rsync_protect($rsync_protect);
	}
	return '';
}

function exec_module() {
    global $db;
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_SESSION['configuration_csrf']) || !hash_equals($_SESSION['configuration_csrf'], (string)($_POST['configuration_csrf'] ?? ''))) {
        print_failure('Invalid security token. Open the XML creator again.');
        return;
    }
    if (!preg_match('/\A[A-Za-z0-9_-]+\z/', (string)($_POST['key_name'] ?? '')) || !in_array($_POST['os'] ?? '', array('linux', 'win', 'windows'), true) || !preg_match('/\A(?:32|64|x86|x64)?\z/', (string)($_POST['arch'] ?? ''))) {
        print_failure('Invalid game key, operating system or architecture.');
        return;
    }
	@$arch = $_POST['arch'];
	@$os = $_POST['os'];
	@$protocol = $_POST['protocol'];
	@$query_name = $_POST['query_name'];
	@$installer = $_POST['installer'];
	@$control_protocol_type = $_POST['control_protocol_type'];
	@$control_protocol = $_POST['control_protocol'];
	@$query_diff = $_POST['query_diff'];
	@$map_location = $_POST['map_location'];
	@$maplist_file = $_POST['maplist_file'];
	@$max_players_amount = $_POST['max_players_amount'];
	@$exec_path = $_POST['exec_path'];
	@$server_exec_name = $_POST['server_exec_name'];
	@$key_name = $_POST['key_name'];
	@$game_name = $_POST['game_name'];
	@$pid_file_cli = $_POST['pid_file_cli'];
	@$hostname_cli = $_POST['hostname_cli'];
	@$players_cli = $_POST['players_cli'];
	@$map_cli = $_POST['map_cli'];
	@$query_port_cli = $_POST['query_port_cli'];
	@$port_cli = $_POST['port_cli'];
	@$ip_cli = $_POST['ip_cli'];
	@$game_type_cli = $_POST['game_type_cli'];
	@$cli_option = $_POST['cli_option'];
	@$separator = $_POST['separator'];
	@$main_params = $_POST['main_params'];
	$rsync_source = trim((string)($_POST['rsync_source'] ?? ''));
	$rsync_protect = trim((string)($_POST['rsync_protect'] ?? ''));
	$problem = config_games_create_installer_error((string)$installer, (string)$os, $rsync_source, $rsync_protect, (array)($_SESSION['mods'] ?? array()));
	if ($problem !== '') {
		print_failure('Configuration not created: ' . htmlspecialchars($problem, ENT_QUOTES, 'UTF-8'));
		return;
	}
	$template = "
	<game_config>
	<game_key>$key_name"."_"."$os$arch</game_key>
	<game_name>$game_name</game_name>";
	if($protocol != "" )
	{
		$template .= "
	<protocol>$protocol</protocol>
	<".$protocol."_query_name>$query_name</".$protocol."_query_name>";
	}
	if($installer != "" )
	{
		$template .= "<installer>$installer</installer>";
	}
	if($installer == "rsync")
	{
		$template .= "
	<rsync_source>$rsync_source</rsync_source>";
		if($rsync_protect != "")
		{
			$template .= "
	<rsync_protect>".htmlspecialchars(implode("\n", rsync_protect_paths($rsync_protect)), ENT_QUOTES, 'UTF-8')."</rsync_protect>";
		}
	}
	if($query_diff != "" )
	{
		$template .= "
	<query_port type='add'>$query_diff</query_port>";
	}
	$template .= "
	<cli_template>%GAME_TYPE%$separator%IP%$separator%PORT%$separator%QUERY_PORT%$separator%MAP%$separator%PLAYERS%$separator%HOSTNAME%$separator%PID_FILE%</cli_template>
	<cli_params>
	 <cli_param id='GAME_TYPE' cli_string='$game_type_cli' options='$cli_option'/>
	 <cli_param id='IP' cli_string='$ip_cli' options='$cli_option'/>
	 <cli_param id='PORT' cli_string='$port_cli' options='$cli_option'/>
	 <cli_param id='QUERY_PORT' cli_string='$query_port_cli' options='$cli_option'/>
	 <cli_param id='MAP' cli_string='$map_cli' options='$cli_option'/>
	 <cli_param id='PLAYERS' cli_string='$players_cli' options='$cli_option'/>
	 <cli_param id='HOSTNAME' cli_string='$hostname_cli' options='$cli_option'/>
	 <cli_param id='PID_FILE' cli_string='$pid_file_cli' options='$cli_option' />
	</cli_params>";
	if($map_location != "" )
	{
		$template .= "
	<maps_location>$map_location</maps_location>";
	}
	if($maplist_file != "" )
	{
		$template .= "
	<map_list>$maplist_file</map_list>";
	}
	if($exec_path != "" )
	{
		$template .= "
	<exe_location>$exec_path</exe_location>";
	}
	if($max_players_amount != "" )
	{
		$template .= "
	<max_user_amount>$max_players_amount</max_user_amount>";
	}
	if($control_protocol != "" )
	{
		$template .= "
	<control_protocol>$control_protocol</control_protocol>";
	}
	if($control_protocol_type != "" )
	{
		$template .= "
	<control_protocol_type>$control_protocol_type</control_protocol_type>";

	}
	$template .= "
	<mods>";

	if(!isset($_SESSION['mods']))
	{
		// No installer_name here: the game key is not a Steam application ID.
		$_SESSION['mods'][1]['mod_name'] = "none";
		$_SESSION['mods'][1]['mod_key'] = $key_name;
		$_SESSION['mods'][1]['mod_installer_name'] = "";
	}
	$mods = $_SESSION['mods'];
	foreach ((array)$mods as $mod)
	{
		$template .= "
	 <mod key='".$mod['mod_key']."'>
	  <name>".$mod['mod_name']."</name>";
		if(($mod['mod_installer_name'] ?? '') !== "")
		{
			$template .= "
	  <installer_name>".$mod['mod_installer_name']."</installer_name>";
		}
		$template .= "
	 </mod>";
	}
	unset($_SESSION['mods']);
	$template .= "
	</mods>";
	if(isset($_SESSION['params']))
	{
		$template .= "
	<server_params>";
		$params = $_SESSION['params'];
		foreach ((array)$params as $param)
		{
			$template .= "
	 <param key='".$param['param_key']."' type='".$param['param_type']."'>
	  <option>".$param['no_space']."</option>
	  <default>".$param['default']."</default>
	  <caption>".$param['caption']."</caption>
	  <desc>".$param['description']."</desc>
	 </param>";
		}
		unset($_SESSION['params']);
		$template .= "
	</server_params>";
	}
	// The executable is set per OS: the shared settings above, then this game's one OS section.
	$platform = (strpos((string)$os, 'win') === 0) ? 'windows' : 'linux';
	$template .= "
	<os>
	 <$platform>
	  <exe>$server_exec_name</exe>
	 </$platform>
	</os>
	</game_config>
	";
	$myXML = "modules/config_games/server_configs/".$key_name."_".$os.$arch.".xml";
	echo "<b>".$myXML."</b>";
	echo "<xmp>".$template."</xmp>";
	$myXML = "modules/config_games/server_configs/".$key_name."_".$os.$arch.".xml";
	$template = preg_replace("/\r\n?|\n/", "\n", $template);
	$fh = @fopen($myXML, 'x');
	if (!$fh) { print_failure('Configuration already exists or could not be written. Use the configuration editor for existing files.'); return; }
	fwrite($fh, $template);
	fclose($fh);
	require_once __DIR__ . '/configuration_sync.php';
	configuration_recheck($db->getMysqli(), $db->getTablePrefix(), true);
}

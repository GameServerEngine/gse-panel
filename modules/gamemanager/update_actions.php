<?php

if (!function_exists('gamemanager_choose_mod_id')) {
	function gamemanager_choose_mod_id(array $home_info, int $preferred_mod_id = 0): int
	{
		$mods = $home_info['mods'] ?? array();
		if (!is_array($mods) || empty($mods)) {
			return 0;
		}
		if ($preferred_mod_id > 0 && isset($mods[$preferred_mod_id])) {
			return $preferred_mod_id;
		}
		$keys = array_keys($mods);
		return intval(reset($keys));
	}
}

if (!function_exists('gamemanager_agent_os')) {
	/**
	 * The operating system of the destination agent, from the agent itself. When the panel also
	 * has the OS saved for that agent the two must agree. Returns 'linux' or 'windows', or sets
	 * $error and returns '' so the caller stops instead of guessing Linux.
	 */
	function gamemanager_agent_os($remote, array $home_info, &$error = '')
	{
		$error = '';
		$live_os = game_host_platform($remote)['os'];
		if ($live_os === 'unknown') {
			$error = 'The operating system of the agent could not be determined.';
			return '';
		}
		$saved_os = strtolower(trim((string)os_for_install_row($home_info)));
		$saved_os = (strpos($saved_os, 'win') === 0) ? 'windows' : ((strpos($saved_os, 'lin') === 0) ? 'linux' : '');
		if ($saved_os !== '' && $saved_os !== $live_os) {
			$error = "The agent reports {$live_os} but the panel has it saved as {$saved_os}.";
			return '';
		}
		return $live_os;
	}
}

if (!function_exists('gamemanager_server_config_path')) {
	/**
	 * Absolute path of the game XML of a home. SERVER_CONFIG_LOCATION is relative to the panel
	 * root, so provisioning paths that do not run from the panel root (for example billing
	 * capture_order.php) need the absolute form. update_actions.php lives in modules/gamemanager/,
	 * so the panel root is __DIR__ . '/../../'.
	 */
	function gamemanager_server_config_path(array $home_info)
	{
		$xml_cfg_file = $home_info['home_cfg_file'] ?? '';
		$xml_rel = rtrim(SERVER_CONFIG_LOCATION, '/') . '/' . $xml_cfg_file;
		$xml_abs = $xml_rel;
		if (!is_readable($xml_rel)) {
			$panel_root = realpath(__DIR__ . '/../../');
			if ($panel_root !== false) {
				$xml_abs = $panel_root . '/' . ltrim($xml_rel, '/');
			}
		}
		if (function_exists('billing_provision_trace')) {
			billing_provision_trace('gamemanager_trigger_update_install: XML path resolution.', array(
				'home_id'               => intval($home_info['home_id'] ?? 0),
				'home_cfg_file'         => $xml_cfg_file,
				'server_config_location' => SERVER_CONFIG_LOCATION,
				'xml_rel_path'          => $xml_rel,
				'xml_abs_path'          => $xml_abs,
				'cwd'                   => getcwd(),
				'xml_file_exists'       => file_exists($xml_abs),
				'xml_is_readable'       => is_readable($xml_abs),
			));
		}
		return $xml_abs;
	}
}

if (!function_exists('gamemanager_trigger_update_install')) {
	function gamemanager_trigger_update_install($db, array $home_info, int $mod_id, array $options = array()): array
	{
		$home_id = intval($home_info['home_id'] ?? 0);
		$mod_id = gamemanager_choose_mod_id($home_info, $mod_id);
		$resultBase = array(
			'trigger' => 'gamemanager_trigger_update_install',
			'home_id' => $home_id,
			'mod_id' => $mod_id,
			'output' => null,
		);
		if ($home_id <= 0) {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => 'Invalid home_id.');
		}
		if ($mod_id <= 0 || empty($home_info['mods'][$mod_id])) {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => "No mod profile configured for home #{$home_id}.");
		}

		// Order matters: agent first, then its operating system, then the XML for that
		// operating system, then the game directory. Loading the XML without an operating
		// system picks the Linux block of every game that supports both platforms.
		$remote = new RemoteLibrary($home_info['agent_ip'], $home_info['agent_port'], $home_info['encryption_key'], $home_info['timeout']);
		if ($remote->status_chk() === 0) {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => 'Agent is offline.');
		}
		$os_error = '';
		$agent_os = gamemanager_agent_os($remote, $home_info, $os_error);
		if ($agent_os === '') {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => "Cannot install home #{$home_id}: {$os_error}");
		}
		$xml_abs = gamemanager_server_config_path($home_info);
		$server_xml = read_server_config($xml_abs, $agent_os);
		if (!$server_xml) {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => "Could not read server config XML for home #{$home_id} on {$agent_os}. Tried: {$xml_abs}");
		}
		$path_error = '';
		$home_info = with_game_root($home_info, $server_xml, $path_error);
		if ($home_info === false) {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => "Invalid game root for home #{$home_id}: {$path_error}");
		}
		if ($remote->is_screen_running(SCREEN_TYPE_HOME, $home_id) == 1) {
			return $resultBase + array('ok' => false, 'pending' => false, 'message' => 'Server is running and cannot be updated.');
		}

		$log_txt = '';
		$update_active = $remote->get_log(SCREEN_TYPE_UPDATE, $home_id, clean_path($home_info['home_path']), $log_txt);
		if ($update_active == 1) {
			return $resultBase + array('ok' => true, 'started' => true, 'already_running' => true, 'message' => 'Update already in progress.', 'output' => $log_txt);
		}

		$modkey = $home_info['mods'][$mod_id]['mod_key'] ?? '';
		$mod_xml = xml_get_mod($server_xml, $modkey);
		if (!$mod_xml) {
			return $resultBase + array('ok' => false, 'pending' => true, 'message' => "Mod key '{$modkey}' not found in XML.");
		}

		$installer_name = isset($mod_xml->installer_name) ? (string)$mod_xml->installer_name : (string)$modkey;
		$precmd = $home_info['mods'][$mod_id]['precmd'] == ""
			? ($home_info['mods'][$mod_id]['def_precmd'] == "" ? $server_xml->pre_install : $home_info['mods'][$mod_id]['def_precmd'])
			: $home_info['mods'][$mod_id]['precmd'];
		$postcmd = $home_info['mods'][$mod_id]['postcmd'] == ""
			? ($home_info['mods'][$mod_id]['def_postcmd'] == "" ? $server_xml->post_install : $home_info['mods'][$mod_id]['def_postcmd'])
			: $home_info['mods'][$mod_id]['postcmd'];
		$exec_folder_path = clean_path($home_info['game_root'] . "/" . $server_xml->exe_location);
		$exec_path = clean_path($exec_folder_path . "/" . $server_xml->server_exec_name);

		$master_server_home_id = intval($options['master_server_home_id'] ?? 0);
		if ($master_server_home_id > 0) {
			if ($db->getMasterServer($home_info['remote_server_id'], $home_info['home_cfg_id']) != $master_server_home_id) {
				return $resultBase + array('ok' => false, 'pending' => false, 'message' => 'Attempting update from non-master server.');
			}
			if ($master_server_home_id == $home_id) {
				return $resultBase + array('ok' => false, 'pending' => false, 'message' => 'Cannot update from own self.');
			}
			$ms_info = $db->getGameHome($master_server_home_id);
			$ms_path_error = '';
			$ms_info = is_array($ms_info) ? with_game_root($ms_info, $server_xml, $ms_path_error) : false;
			if ($ms_info === false) {
				return $resultBase + array('ok' => false, 'pending' => false, 'message' => 'Invalid master server game root: ' . $ms_path_error);
			}
			$steam_out = $remote->masterServerUpdate($home_id, $home_info['game_root'], $master_server_home_id, $ms_info['game_root'], $exec_folder_path, $exec_path, $precmd, $postcmd);
			if ($steam_out === 0) {
				return $resultBase + array('ok' => false, 'pending' => true, 'message' => 'Failed to start master update.', 'output' => $steam_out);
			}
			return $resultBase + array('ok' => true, 'started' => true, 'message' => 'Update started.', 'output' => $steam_out);
		}

		$use_steamcmd = ((string)$server_xml->installer === "steamcmd");
		if ($use_steamcmd && !empty((string)$installer_name)) {
			$cfg_os = $agent_os;

			$settings = is_array($options['settings'] ?? null) ? $options['settings'] : $db->getSettings();
			if (!empty($mod_xml->installer_login)) {
				$login = (string)$mod_xml->installer_login;
				$pass = '';
			} else {
				$login = (string)($settings['steam_user'] ?? '');
				$pass = (string)($settings['steam_pass'] ?? '');
			}

			$modname = ($installer_name == '90') ? $modkey : '';
			$betaname = isset($mod_xml->betaname) ? (string)$mod_xml->betaname : '';
			$betapwd = isset($mod_xml->betapwd) ? (string)$mod_xml->betapwd : '';
			$arch = isset($mod_xml->steam_bitness) ? (string)$mod_xml->steam_bitness : '';
			$lockFiles = $remote->lock_files_text($server_xml);
			$steam_out = $remote->steam_cmd($home_id, $home_info['game_root'], $installer_name, $modname,
											 $betaname, $betapwd, $login, $pass, $settings['steam_guard'] ?? '',
											 $exec_folder_path, $exec_path, $precmd, $postcmd, $cfg_os, $lockFiles, $arch, "", (string)($options['steam_mode'] ?? ''));
			if ($steam_out === 0) {
				return $resultBase + array('ok' => false, 'pending' => true, 'message' => 'Failed to start SteamCMD update.', 'output' => $steam_out);
			}
			return $resultBase + array('ok' => true, 'started' => true, 'message' => 'Update started.', 'output' => $steam_out);
		}

		// Install scripts expect to run in the game folder, the same as after a SteamCMD
		// install. The agent's exec runs in the agent's own folder, so change folder first.
		$in_game_folder = "cd " . escapeshellarg($home_info['game_root']) . " || exit 1\n";
		$ran_scripts = false;
		if (!empty((string)$precmd)) {
			$remote->exec($in_game_folder . (string)$precmd);
			$ran_scripts = true;
		}
		if (!empty((string)$postcmd)) {
			$remote->exec($in_game_folder . (string)$postcmd);
			$ran_scripts = true;
		}
		return array(
			'trigger' => 'gamemanager_trigger_update_install',
			'ok' => true,
			'started' => $ran_scripts,
			'completed' => !$ran_scripts,
			'message' => $ran_scripts ? 'Script install started.' : 'No installer command was required.',
			'mod_id' => $mod_id,
			'home_id' => $home_id,
			'output' => array(
				'precmd' => (string)$precmd,
				'postcmd' => (string)$postcmd,
			),
		);
	}
}

<?php

require_once(__DIR__ . '/../../includes/steam_branches.php');
require_once dirname(__DIR__, 2) . '/includes/game_installation.php';
require_once dirname(__DIR__, 2) . '/includes/installation_state.php';
require_once dirname(__DIR__, 2) . '/modules/addonsmanager/server_content_mods.php';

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

if (!function_exists('gamemanager_install_log')) {
	/**
	 * One line in the PHP error log, and in the billing trace when billing is loaded.
	 * Never pass scripts, passwords or other secrets here.
	 */
	function gamemanager_install_log($message, array $context = array())
	{
		error_log('gamemanager install: ' . $message . ' ' . json_encode($context));
		if (function_exists('billing_provision_trace')) {
			billing_provision_trace('gamemanager install: ' . $message, $context);
		}
	}
}

if (!function_exists('gamemanager_install_fail')) {
	/**
	 * A failed controller result. $base holds trigger, home_id and mod_id.
	 * $pending is true when trying again later can help (agent offline, agent too old),
	 * false when the game definition or the server state must change first.
	 */
	function gamemanager_install_fail(array $base, $error_code, $message, $pending = true, array $more = array())
	{
		return array_merge($base, $more, array('ok' => false, 'pending' => $pending, 'started' => false, 'completed' => false,
			'message' => $message, 'error_code' => $error_code));
	}
}

if (!function_exists('gamemanager_legacy_install_kind')) {
	/**
	 * The two kinds of XML that still rely on the pre-unification behaviour, or '' for none.
	 * DEPRECATED: removed in Phase 6 once every catalog XML is migrated.
	 *   steam_without_app_id  installer steamcmd, but the mod has no installer_name (the mod key was used)
	 *   script_installer      an installer tag the resolver does not know, installed by pre/post scripts
	 * An empty installer tag with scripts is handled by the resolver itself (installer "legacy").
	 */
	function gamemanager_legacy_install_kind($server_xml, $mod_xml, array $hooks)
	{
		$installer = strtolower(trim((string)$server_xml->installer));
		if ($installer === 'steam' || $installer === 'steamcmd') {
			return trim((string)($mod_xml->installer_name ?? '')) === '' ? 'steam_without_app_id' : '';
		}
		$has_scripts = ($hooks['pre_install'] !== '' || $hooks['post_install'] !== '');
		return ($installer !== '' && $installer !== 'rsync' && $has_scripts) ? 'script_installer' : '';
	}
}

if (!function_exists('gamemanager_install_mode')) {
	/**
	 * The install mode of a request: "install" for the first installation, otherwise "update".
	 */
	function gamemanager_install_mode(array $options)
	{
		return (($options['install_mode'] ?? '') === 'install') ? 'install' : 'update';
	}
}

if (!function_exists('gamemanager_start_steamcmd')) {
	/**
	 * Starts the SteamCMD installer. $ctx holds remote, home_info, mod_xml, mod_key, os, hooks,
	 * exec_folder_path, exec_path, options and base. Behaviour is the same as before the
	 * unified controller; the Steam account and password come from the panel settings.
	 */
	function gamemanager_start_steamcmd($db, array $ctx, $installer_name)
	{
		$mod_xml = $ctx['mod_xml'];
		$options = $ctx['options'];
		$settings = is_array($options['settings'] ?? null) ? $options['settings'] : $db->getSettings();
		if (!empty($mod_xml->installer_login)) {
			$login = (string)$mod_xml->installer_login;
			$pass = '';
		} else {
			$login = (string)($settings['steam_user'] ?? '');
			$pass = (string)($settings['steam_pass'] ?? '');
		}
		$modname = ($installer_name == '90') ? $ctx['mod_key'] : '';
		// The game version saved for this server wins over the one in the game definition.
		$xml_beta = isset($mod_xml->betaname) ? (string)$mod_xml->betaname : '';
		$betaname = steam_branch_selected((array)($ctx['mod_row'] ?? array()), $xml_beta);
		$betapwd = ($betaname === trim($xml_beta) && isset($mod_xml->betapwd)) ? (string)$mod_xml->betapwd : '';
		$arch = isset($mod_xml->steam_bitness) ? (string)$mod_xml->steam_bitness : '';
		$lock_files = $ctx['remote']->lock_files_text($ctx['server_xml']);
		$steam_out = $ctx['remote']->steam_cmd($ctx['base']['home_id'], $ctx['home_info']['game_root'], $installer_name, $modname,
			$betaname, $betapwd, $login, $pass, $settings['steam_guard'] ?? '',
			$ctx['exec_folder_path'], $ctx['exec_path'], $ctx['hooks']['pre_install'], $ctx['hooks']['post_install'],
			$ctx['os'], $lock_files, $arch, "", (string)($options['steam_mode'] ?? ''));
		if ($steam_out === 0) {
			return gamemanager_install_fail($ctx['base'], 'steamcmd_start_failed', 'Failed to start SteamCMD update.', true, array('installer' => 'steamcmd', 'output' => $steam_out));
		}
		return array_merge($ctx['base'], array('ok' => true, 'started' => true, 'message' => 'Update started.', 'output' => $steam_out, 'installer' => 'steamcmd'));
	}
}

if (!function_exists('gamemanager_rsync_failure_text')) {
	/**
	 * Why the agent refused a start request, from its last_rejection record, or a general text.
	 */
	function gamemanager_rsync_failure_text(array $status)
	{
		$rejection = installation_last_rejection($status);
		if ($rejection === '') {
			return 'The agent rejected the rsync installation request.';
		}
		return 'The agent rejected the rsync installation request: ' . $rejection;
	}
}

if (!function_exists('gamemanager_active_installation_result')) {
	/**
	 * The "already running" result for an installation the agent reports as active.
	 */
	function gamemanager_active_installation_result(array $base, array $status, $installer)
	{
		return array_merge($base, installation_result_fields($status), array(
			'ok' => true, 'started' => true, 'already_running' => true, 'installer' => $installer,
			'message' => 'Update already in progress.',
			'output' => (string)($status['record']['log_tail'] ?? ''),
		));
	}
}

if (!function_exists('gamemanager_start_rsync')) {
	/**
	 * Starts the native rsync installation. $definition is the checked definition from
	 * resolve_game_installation_definition(). The agent gets management_home (never the gamefiles
	 * folder) and the repository key. Never falls back to SteamCMD or scripts: every failure is
	 * reported as an rsync failure with its own error code.
	 */
	function gamemanager_start_rsync(array $ctx, array $definition)
	{
		$remote = $ctx['remote'];
		$base = $ctx['base'];
		$home_id = $base['home_id'];
		$capability = $remote->rsync_install_capability();
		if (!$capability['supported']) {
			return gamemanager_install_fail($base, $capability['error_code'], $capability['message'], true, array('installer' => 'rsync'));
		}
		$active = installation_status_for_home($remote, $home_id);
		if ($active['found'] && installation_state_is_active($active['state'])) {
			return gamemanager_active_installation_result($base, $active, 'rsync');
		}
		$outcome = $remote->start_rsync_install_v2($home_id, $ctx['home_info']['management_home'], rsync_source_key($definition['rsync_source']),
			$definition['rsync_source'], $ctx['exec_folder_path'], $ctx['exec_path'], $definition['pre_install'], $definition['post_install'],
			$definition['lock_files'], implode("\n", $definition['rsync_protect']), gamemanager_install_mode($ctx['options']));
		if ($outcome === 'rejected') {
			// Another job may have been started between the check above and this request.
			$status = installation_status_for_home($remote, $home_id);
			if ($status['found'] && installation_state_is_active($status['state'])) {
				return gamemanager_active_installation_result($base, $status, 'rsync');
			}
			return gamemanager_install_fail($base, 'rsync_rejected', gamemanager_rsync_failure_text($status), false, array('installer' => 'rsync'));
		}
		if ($outcome !== 'accepted') {
			return gamemanager_install_fail($base, 'rsync_' . $outcome, 'The rsync installation was not started (' . $outcome . ').', true, array('installer' => 'rsync'));
		}
		// Accepted is not installed: the state is read from the agent and the job keeps running.
		$status = installation_status_for_home($remote, $home_id);
		$fields = $status['found'] ? installation_result_fields($status) : array('installation_id' => '', 'installation_state' => 'pending');
		return array_merge($base, $fields, array('ok' => true, 'started' => true, 'completed' => false, 'installer' => 'rsync',
			'message' => 'Installation started.'));
	}
}

if (!function_exists('gamemanager_run_legacy_scripts')) {
	/**
	 * DEPRECATED legacy install: runs the pre and post install scripts in the game folder.
	 * Install scripts expect to run in the game folder, the same as after a SteamCMD install. The
	 * agent's exec runs in the agent's own folder, so change folder first. The scripts themselves
	 * are never returned or logged.
	 */
	function gamemanager_run_legacy_scripts(array $ctx)
	{
		$remote = $ctx['remote'];
		$in_game_folder = "cd " . escapeshellarg($ctx['home_info']['game_root']) . " || exit 1\n";
		$ran_scripts = false;
		foreach (array('pre_install', 'post_install') as $hook) {
			if ($ctx['hooks'][$hook] !== '') {
				$remote->exec($in_game_folder . $ctx['hooks'][$hook]);
				$ran_scripts = true;
			}
		}
		return array_merge($ctx['base'], array(
			'ok' => true,
			'installer' => 'legacy',
			'started' => $ran_scripts,
			'completed' => !$ran_scripts,
			'message' => $ran_scripts ? 'Script install started.' : 'No installer command was required.',
			'output' => array('pre_install_present' => $ctx['hooks']['pre_install'] !== '', 'post_install_present' => $ctx['hooks']['post_install'] !== ''),
		));
	}
}

if (!function_exists('gamemanager_run_master_update')) {
	/**
	 * Copies the game from the master server of the same game on the same agent.
	 */
	function gamemanager_run_master_update($db, array $ctx, $master_server_home_id)
	{
		$base = $ctx['base'];
		$home_info = $ctx['home_info'];
		if ($db->getMasterServer($home_info['remote_server_id'], $home_info['home_cfg_id']) != $master_server_home_id) {
			return gamemanager_install_fail($base, 'not_master_server', 'Attempting update from non-master server.', false);
		}
		if ($master_server_home_id == $base['home_id']) {
			return gamemanager_install_fail($base, 'master_is_self', 'Cannot update from own self.', false);
		}
		$ms_info = $db->getGameHome($master_server_home_id);
		$ms_path_error = '';
		$ms_info = is_array($ms_info) ? with_game_root($ms_info, $ctx['server_xml'], $ms_path_error) : false;
		if ($ms_info === false) {
			return gamemanager_install_fail($base, 'invalid_master_game_root', 'Invalid master server game root: ' . $ms_path_error, false);
		}
		$steam_out = $ctx['remote']->masterServerUpdate($base['home_id'], $home_info['game_root'], $master_server_home_id, $ms_info['game_root'],
			$ctx['exec_folder_path'], $ctx['exec_path'], $ctx['hooks']['pre_install'], $ctx['hooks']['post_install']);
		if ($steam_out === 0) {
			return gamemanager_install_fail($base, 'master_update_failed', 'Failed to start master update.', true, array('output' => $steam_out));
		}
		return array_merge($base, array('ok' => true, 'started' => true, 'message' => 'Update started.', 'output' => $steam_out, 'installer' => 'master'));
	}
}

if (!function_exists('gamemanager_dispatch_installation')) {
	/**
	 * Chooses the installer from the game XML and starts it. The method is never taken from a
	 * request. Steps: the legacy kinds first (logged as deprecated), then the strict definition.
	 */
	function gamemanager_dispatch_installation($db, array $ctx)
	{
		$base = $ctx['base'];
		$legacy = gamemanager_legacy_install_kind($ctx['server_xml'], $ctx['mod_xml'], $ctx['hooks']);
		if ($legacy !== '') {
			gamemanager_install_log('DEPRECATED legacy installation path used', array('kind' => $legacy, 'home_id' => $base['home_id'], 'game_key' => (string)$ctx['server_xml']->game_key));
			if ($legacy === 'steam_without_app_id') {
				return gamemanager_start_steamcmd($db, $ctx, (string)$ctx['mod_key']);
			}
			return gamemanager_run_legacy_scripts($ctx);
		}
		$resolved = resolve_game_installation_definition($ctx['server_xml'], $ctx['os'], $ctx['mod_key'], '', $ctx['mod_row']);
		if (!$resolved['ok']) {
			return gamemanager_install_fail($base, 'invalid_installation_definition', 'This game cannot be installed: ' . $resolved['error'], false);
		}
		$definition = $resolved['definition'];
		switch ($definition['installer']) {
			case 'steamcmd':
				return gamemanager_start_steamcmd($db, $ctx, $definition['app_id']);
			case 'rsync':
				return gamemanager_start_rsync($ctx, $definition);
			case 'manual':
				return gamemanager_install_fail($base, 'manual_install_required', 'This game has no automatic installer. The game files must be uploaded manually.', false, array('installer' => 'manual'));
			case 'legacy':
				gamemanager_install_log('DEPRECATED legacy installation path used', array('kind' => 'script_only', 'home_id' => $base['home_id'], 'game_key' => $definition['game_key']));
				return gamemanager_run_legacy_scripts($ctx);
		}
		return gamemanager_install_fail($base, 'unsupported_installer', 'The installer of this game is not supported.', false);
	}
}

if (!function_exists('gamemanager_trigger_update_install')) {
	/**
	 * The one install and update controller. Every entry point (game manager, group actions,
	 * reseller, API, billing) calls this and nothing else starts an installation.
	 * $options: master_server_home_id, settings, steam_mode, install_mode ("install" or "update"),
	 * remote (a ready RemoteLibrary; only tests pass it).
	 * Result keys: trigger, home_id, mod_id, ok, pending, started, already_running, completed,
	 * message, output, installer, installation_id, installation_state, error_code.
	 * ok with started is an accepted job, not a finished install.
	 */
	function gamemanager_trigger_update_install($db, array $home_info, int $mod_id, array $options = array()): array
	{
		$home_id = intval($home_info['home_id'] ?? 0);
		$mod_id = gamemanager_choose_mod_id($home_info, $mod_id);
		$base = array(
			'trigger' => 'gamemanager_trigger_update_install',
			'home_id' => $home_id,
			'mod_id' => $mod_id,
			'output' => null,
			'installer' => '',
			'installation_id' => '',
			'installation_state' => '',
			'error_code' => '',
		);
		if ($home_id <= 0) {
			return gamemanager_install_fail($base, 'invalid_home', 'Invalid home_id.');
		}
		if ($mod_id <= 0 || empty($home_info['mods'][$mod_id])) {
			return gamemanager_install_fail($base, 'no_mod_profile', "No mod profile configured for home #{$home_id}.");
		}

		// Order matters: agent first, then its operating system, then the XML for that
		// operating system, then the game directory. Loading the XML without an operating
		// system picks the Linux block of every game that supports both platforms.
		$remote = $options['remote'] ?? new RemoteLibrary($home_info['agent_ip'], $home_info['agent_port'], $home_info['encryption_key'], $home_info['timeout']);
		if ($remote->status_chk() === 0) {
			return gamemanager_install_fail($base, 'agent_offline', 'Agent is offline.');
		}
		$os_error = '';
		$agent_os = gamemanager_agent_os($remote, $home_info, $os_error);
		if ($agent_os === '') {
			return gamemanager_install_fail($base, 'unknown_os', "Cannot install home #{$home_id}: {$os_error}");
		}
		$xml_abs = gamemanager_server_config_path($home_info);
		$server_xml = read_server_config($xml_abs, $agent_os);
		if (!$server_xml) {
			return gamemanager_install_fail($base, 'xml_unreadable', "Could not read server config XML for home #{$home_id} on {$agent_os}. Tried: {$xml_abs}");
		}
		$path_error = '';
		$home_info = with_game_root($home_info, $server_xml, $path_error);
		if ($home_info === false) {
			return gamemanager_install_fail($base, 'invalid_game_root', "Invalid game root for home #{$home_id}: {$path_error}");
		}
		if ($remote->is_screen_running(SCREEN_TYPE_HOME, $home_id) == 1) {
			return gamemanager_install_fail($base, 'server_running', 'Server is running and cannot be updated.', false);
		}

		$log_txt = '';
		$update_active = $remote->get_log(SCREEN_TYPE_UPDATE, $home_id, clean_path($home_info['home_path']), $log_txt);
		if ($update_active == 1) {
			return array_merge($base, array('ok' => true, 'started' => true, 'already_running' => true, 'message' => 'Update already in progress.', 'output' => $log_txt));
		}

		$mod_key = $home_info['mods'][$mod_id]['mod_key'] ?? '';
		$mod_xml = xml_get_mod($server_xml, $mod_key);
		if (!$mod_xml) {
			return gamemanager_install_fail($base, 'mod_not_found', "Mod key '{$mod_key}' not found in XML.");
		}
		$exec_folder_path = clean_path($home_info['game_root'] . "/" . $server_xml->exe_location);
		$ctx = array(
			'remote' => $remote, 'home_info' => $home_info, 'server_xml' => $server_xml, 'mod_xml' => $mod_xml,
			'mod_key' => $mod_key, 'mod_row' => $home_info['mods'][$mod_id], 'os' => $agent_os, 'options' => $options, 'base' => $base,
			// After a SteamCMD, rsync or master-server update, installed mods put back what the update
			// overwrote (scm_mod_game_update_hook; only when the server has mods installed).
			'hooks' => scm_mod_game_update_hook($db, resolve_installation_hooks($server_xml, $home_info['mods'][$mod_id]), $home_info, (string)$server_xml->installer),
			'exec_folder_path' => $exec_folder_path,
			'exec_path' => clean_path($exec_folder_path . "/" . $server_xml->server_exec_name),
		);
		$master_server_home_id = intval($options['master_server_home_id'] ?? 0);
		if ($master_server_home_id > 0) {
			return gamemanager_run_master_update($db, $ctx, $master_server_home_id);
		}
		return gamemanager_dispatch_installation($db, $ctx);
	}
}

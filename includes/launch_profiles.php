<?php
/*
 * Launch profiles: the named ways a game server can start.
 *
 * A profile comes from the game XML (<launch_profiles> inside the OS block) or from Server Content
 * installed on the server. The customer picks one on the start page, or "Automatic": the first
 * profile whose files are in the game folder. The panel builds the command line as before; the
 * profile only changes how it is run:
 *   normal       the game executable with the command line
 *   wrap         the profile's script, then the executable and the command line (run_bepinex.sh)
 *   environment  the normal start after loading the profile's file of environment lines
 *   replace      another executable in the game folder, with the same command line
 * The agent gets the mode and the file as "mode|file" and checks the file again before it starts.
 * Locked parameters (IP, ports and the game's <locked_params>) can never be set in the extra
 * parameters; the agent refuses a command that sets one of them twice.
 */

// Parameters a customer may never set in the extra parameters, on every game.
function launch_default_locked_params()
{
	return array('-ip', '+ip', '-port', '+port', '-queryport', '+queryport', '-query_port', '+query_port');
}

/** One profile as a plain array, from a <profile> element. */
function launch_profile_row(SimpleXMLElement $profile, $source)
{
	$file = trim((string)$profile['file']);
	$requires = array();
	if ($file !== '') {
		$requires[] = $file;
	}
	foreach (preg_split('/[\s,]+/', trim((string)$profile['requires'])) as $required) {
		if ($required !== '' && !in_array($required, $requires, true)) {
			$requires[] = $required;
		}
	}
	$mode = trim((string)$profile['mode']);
	return array(
		'key' => trim((string)$profile['key']),
		'name' => trim((string)$profile['name']),
		'mode' => $mode === '' ? 'normal' : $mode,
		'file' => $file,
		'requires' => $requires,
		'args' => trim((string)$profile['args']),
		'cli_template' => trim((string)$profile->cli_template),
		'pre_start' => trim((string)$profile->pre_start),
		'environment_variables' => trim((string)$profile->environment_variables),
		'source' => $source,
	);
}

/** The game's own start with nothing added. Offered last when the XML has no "standard" profile. */
function launch_standard_profile()
{
	return array('key' => 'standard', 'name' => 'Standard game', 'mode' => 'normal', 'file' => '',
		'requires' => array(), 'args' => '', 'cli_template' => '', 'pre_start' => '',
		'environment_variables' => '', 'source' => 'game');
}

/** Profiles from the game XML (already reduced to one OS by read_server_config), in XML order. */
function launch_profiles_from_xml($server_xml)
{
	$profiles = array();
	if (isset($server_xml->launch_profiles->profile)) {
		foreach ($server_xml->launch_profiles->profile as $profile) {
			$profiles[] = launch_profile_row($profile, 'game');
		}
	}
	return $profiles;
}

/**
 * Profiles that Server Content installed on this server added (mod items with a launch profile).
 * Each is stored as the <profile> XML of the item's OS part, in the install record.
 */
function launch_profiles_from_content($db, $home_id)
{
	if (!function_exists('scm_installed_launch_profiles')) {
		$helper = __DIR__ . '/../modules/addonsmanager/server_content_mods.php';
		if (!is_readable($helper)) {
			return array();
		}
		require_once $helper;
	}
	$profiles = array();
	foreach (scm_installed_launch_profiles($db, (int)$home_id) as $item) {
		$xml = @simplexml_load_string($item['profile_xml']);
		if ($xml !== false && $xml->getName() === 'profile') {
			$profiles[] = launch_profile_row($xml, $item['name']);
		}
	}
	return $profiles;
}

/** Every profile for a server: game XML first, then installed content, then the standard start. */
function launch_profiles_for_home($db, $server_xml, $home_id)
{
	$profiles = array();
	$keys = array();
	foreach (array_merge(launch_profiles_from_xml($server_xml), launch_profiles_from_content($db, $home_id)) as $profile) {
		if ($profile['key'] === '' || isset($keys[$profile['key']])) {
			continue;   // the first profile with a key wins: the game XML before content
		}
		$keys[$profile['key']] = true;
		$profiles[] = $profile;
	}
	if (!isset($keys['standard'])) {
		$profiles[] = launch_standard_profile();
	}
	return $profiles;
}

/** The folder the game runs in, where profile files are looked up: the game folder plus exe_location. */
function launch_game_dir($server_xml, array $home_info)
{
	return clean_path($home_info['game_root'] . '/' . (string)$server_xml->exe_location);
}

/**
 * Marks each profile available or not: every file it needs must be in the folder the game runs in.
 * The agent is asked once per file. A file the agent cannot answer for counts as missing.
 */
function launch_profiles_check_files($remote, $game_root, array $profiles)
{
	$seen = array();
	foreach ($profiles as $index => $profile) {
		$profiles[$index]['available'] = true;
		$profiles[$index]['missing'] = '';
		foreach ($profile['requires'] as $file) {
			if (!isset($seen[$file])) {
				$seen[$file] = $remote->rfile_exists(clean_path($game_root . '/' . $file)) === 1;
			}
			if (!$seen[$file]) {
				$profiles[$index]['available'] = false;
				$profiles[$index]['missing'] = $file;
				break;
			}
		}
	}
	return $profiles;
}

/**
 * The profile to start with. $choice is "auto" (the first available profile) or a profile key.
 * Returns array($profile, '') or array(null, the reason it cannot start).
 */
function launch_profile_choose(array $profiles, $choice)
{
	$choice = trim((string)$choice);
	if ($choice === '' || $choice === 'auto') {
		foreach ($profiles as $profile) {
			if ($profile['available']) {
				return array($profile, '');
			}
		}
		return array(null, 'No launch profile can start: its files are missing from the game folder.');
	}
	foreach ($profiles as $profile) {
		if ($profile['key'] !== $choice) {
			continue;
		}
		if (!$profile['available']) {
			return array(null, 'The launch profile "' . $profile['name'] . '" cannot start: ' . $profile['missing'] . ' was not found in the game folder.');
		}
		return array($profile, '');
	}
	return array(null, 'The chosen launch profile does not exist for this game.');
}

/**
 * Parameters only GSE may set for this game: the default list, the game's <locked_params>, and the
 * parameter names the game XML uses for the IP, the ports and the reserved ports.
 */
function launch_locked_params($server_xml)
{
	$locked = launch_default_locked_params();
	foreach (preg_split('/\s+/', trim((string)$server_xml->locked_params)) as $name) {
		$locked[] = $name;
	}
	if (isset($server_xml->cli_params->cli_param)) {
		foreach ($server_xml->cli_params->cli_param as $cli) {
			if (in_array((string)$cli['id'], array('IP', 'PORT', 'QUERY_PORT'), true)) {
				$locked[] = (string)$cli['cli_string'];
			}
		}
	}
	if (isset($server_xml->reserve_ports->port)) {
		foreach ($server_xml->reserve_ports->port as $reserved) {
			$locked[] = (string)$reserved['cli_string'];
		}
	}
	$names = array();
	foreach ($locked as $name) {
		$name = strtolower(rtrim(trim($name), '='));
		if ($name !== '' && !in_array($name, $names, true)) {
			$names[] = $name;
		}
	}
	return $names;
}

/** The locked parameter the given parameters try to set, or '' when they set none. */
function launch_extra_params_problem($extra, array $locked)
{
	foreach (preg_split('/\s+/', strtolower(trim((string)$extra))) as $word) {
		$word = trim($word, "\"'");
		if ($word === '') {
			continue;
		}
		foreach ($locked as $name) {
			if ($word === $name || strpos($word, $name . '=') === 0) {
				return $name;
			}
		}
	}
	return '';
}

/** A profile with its own command template replaces the game's template before the command is built. */
function launch_apply_template($server_xml, array $profile)
{
	if ($profile['cli_template'] === '') {
		return;
	}
	if (!isset($server_xml->cli_template)) {
		$server_xml->addChild('cli_template');
	}
	dom_import_simplexml($server_xml->cli_template)->textContent = $profile['cli_template'];
}

/** Lines of the game XML followed by the profile's own lines. */
function launch_merge_lines($game_lines, $profile_lines)
{
	$game_lines = trim((string)$game_lines);
	$profile_lines = trim((string)$profile_lines);
	if ($profile_lines === '') {
		return $game_lines;
	}
	return $game_lines === '' ? $profile_lines : $game_lines . "\n" . $profile_lines;
}

/** The profile as the agent reads it: "mode|file". */
function launch_agent_value(array $profile)
{
	return $profile['mode'] . '|' . $profile['file'];
}

/**
 * Everything a start needs from the chosen profile. Called by both start paths (the start page and
 * restarts). Returns array('profile' => ..., 'profiles' => ..., 'error' => '').
 */
function launch_prepare($db, $remote, $server_xml, array $home_info, $choice)
{
	$profiles = launch_profiles_for_home($db, $server_xml, $home_info['home_id']);
	$profiles = launch_profiles_check_files($remote, launch_game_dir($server_xml, $home_info), $profiles);
	list($profile, $error) = launch_profile_choose($profiles, $choice);
	if ($profile !== null) {
		launch_apply_template($server_xml, $profile);
	}
	return array('profile' => $profile, 'profiles' => $profiles, 'error' => $error);
}

/** The launch profile the customer last picked on the start page ("auto" when none). */
function launch_saved_choice(array $home_info)
{
	$last_param = json_decode((string)($home_info['last_param'] ?? ''), true);
	if (is_array($last_param) && isset($last_param['launch_profile'])) {
		return (string)$last_param['launch_profile'];
	}
	return 'auto';
}

/** The extra parameters a restart or scheduled start uses: the saved ones, or the admin default. */
function launch_saved_extra(array $home_info, $mod_id)
{
	$last_param = json_decode((string)($home_info['last_param'] ?? ''), true);
	if (is_array($last_param) && array_key_exists('extra', $last_param) && preg_match('/e/', (string)$home_info['access_rights'])) {
		return (string)$last_param['extra'];
	}
	return (string)($home_info['mods'][$mod_id]['extra_params'] ?? '');
}

/** The command line with the profile's own arguments added at the end. */
function launch_merge_args($start_cmd, array $profile)
{
	return $profile['args'] === '' ? $start_cmd : rtrim($start_cmd) . ' ' . $profile['args'];
}

/** The command as the customer reads it: the wrapper or other executable, then the parameters. */
function launch_command_preview(array $profile, $exe, $start_cmd)
{
	$start_cmd = trim($start_cmd);
	if ($profile['mode'] === 'wrap') {
		return './' . $profile['file'] . ' ' . $exe . ' ' . $start_cmd;
	}
	if ($profile['mode'] === 'replace') {
		return $profile['file'] . ' ' . $start_cmd;
	}
	if ($profile['mode'] === 'environment') {
		return '(environment from ' . $profile['file'] . ') ' . $exe . ' ' . $start_cmd;
	}
	return $exe . ' ' . $start_cmd;
}

/** The command a profile runs, as shown in the "Start with" list: LD_PRELOAD=<value> first when the profile sets it. */
function launch_profile_command(array $profile, $exe)
{
	$command = trim(launch_command_preview($profile, $exe, $profile['args']));
	if (preg_match('/^\s*(?:export\s+)?LD_PRELOAD=(\S+)/m', $profile['environment_variables'], $match)) {
		$command = 'LD_PRELOAD=' . trim($match[1], "\"'") . ' ' . $command;
	}
	return $command;
}

/**
 * The text of each "Start with" option, as array(option value => text), "auto" first. Profiles that
 * would read the same get " (<profile name>)" added; a profile that cannot start gets " (<file> not found)".
 */
function launch_option_labels(array $profiles, $exe)
{
	$commands = array();
	foreach ($profiles as $profile) {
		$commands[$profile['key']] = launch_profile_command($profile, $exe);
	}
	$counts = array_count_values($commands);
	list($automatic) = launch_profile_choose($profiles, 'auto');
	$labels = array('auto' => $automatic === null ? 'Automatic' : 'Automatic: ' . $commands[$automatic['key']]);
	foreach ($profiles as $profile) {
		$label = $commands[$profile['key']];
		if ($counts[$label] > 1) {
			$label .= ' (' . $profile['name'] . ')';
		}
		if (!$profile['available']) {
			$label .= ' (' . $profile['missing'] . ' not found)';
		}
		$labels[$profile['key']] = $label;
	}
	return $labels;
}

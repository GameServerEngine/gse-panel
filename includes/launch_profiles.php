<?php
/*
 * Launch options: the named ways one game server can start.
 *
 * Each server has a file in its management folder (gse_launch_options.xml) with the extra start
 * options, as <profile> elements. The file is the only source: Server Content mods add their entry
 * when installed and remove it when uninstalled, and an admin may add one by hand. The start page
 * lists the normal game executable ("standard") first, then the entries of the file. The saved
 * choice is the key of one of them; "auto", empty or an unknown key means the normal executable.
 * A profile with key "standard" in the file replaces the normal option (its args, pre_start...).
 * The panel builds the command line as before; the profile only changes how it is run:
 *   normal       the game executable with the command line
 *   wrap         the profile's script, then the executable and the command line (run_bepinex.sh)
 *   environment  the normal start after loading the profile's file of environment lines
 *   replace      another executable in the game folder, with the same command line
 * The agent gets the mode and the file as "mode|file" and checks the file again before it starts.
 * Locked parameters (IP, ports and the game's <locked_params>) can never be set in the extra
 * parameters; the agent refuses a command that sets one of them twice.
 */

define('LAUNCH_OPTIONS_FILE', 'gse_launch_options.xml');

// Parameters a customer may never set in the extra parameters, on every game.
function launch_default_locked_params()
{
	return array('-ip', '+ip', '-port', '+port', '-queryport', '+queryport', '-query_port', '+query_port');
}

/** A file inside the game folder: letters, digits, dot, dash, underscore and slashes, never "..". */
function launch_file_is_safe($file)
{
	return (bool)preg_match('#^[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*(/[A-Za-z0-9_\-]+(\.[A-Za-z0-9_\-]+)*)*$#', (string)$file);
}

/**
 * One profile as a plain array, from a <profile> element. Returns null when the element is not
 * valid: the file is read at every start, so nothing in it is trusted.
 */
function launch_profile_row(SimpleXMLElement $profile)
{
	$key = trim((string)$profile['key']);
	$name = trim((string)$profile['name']);
	$mode = trim((string)$profile['mode']);
	$mode = $mode === '' ? 'normal' : $mode;
	$file = trim((string)$profile['file']);
	if (!preg_match('/^[a-z0-9_]{1,32}$/', $key) || $name === '' || !in_array($mode, array('normal', 'wrap', 'environment', 'replace'), true)) {
		return null;
	}
	if (($file !== '' && !launch_file_is_safe($file)) || ($mode !== 'normal' && $file === '')) {
		return null;
	}
	$requires = array();
	if ($file !== '') {
		$requires[] = $file;
	}
	foreach (preg_split('/[\s,]+/', trim((string)$profile['requires'])) as $required) {
		if ($required === '' || in_array($required, $requires, true)) {
			continue;
		}
		if (!launch_file_is_safe($required)) {
			return null;
		}
		$requires[] = $required;
	}
	return array(
		'key' => $key,
		'name' => $name,
		'mode' => $mode,
		'file' => $file,
		'requires' => $requires,
		'args' => trim((string)$profile['args']),
		'cli_template' => trim((string)$profile->cli_template),
		'pre_start' => trim((string)$profile->pre_start),
		'environment_variables' => trim((string)$profile->environment_variables),
	);
}

/** The normal game executable with nothing added. Offered first; a "standard" profile in the file replaces it. */
function launch_standard_profile()
{
	return array('key' => 'standard', 'name' => 'Standard game', 'mode' => 'normal', 'file' => '',
		'requires' => array(), 'args' => '', 'cli_template' => '', 'pre_start' => '',
		'environment_variables' => '');
}

/** The path of a server's launch options file: in the management folder, from the saved home path. */
function launch_options_path(array $home_info)
{
	return rtrim((string)$home_info['home_path'], "/\\") . '/' . LAUNCH_OPTIONS_FILE;
}

/** The <profile> elements of a launch options file's text. Text that is not a launch options file gives none. */
function launch_options_elements($text)
{
	$root = @simplexml_load_string((string)$text, 'SimpleXMLElement', LIBXML_NONET);
	$elements = array();
	if ($root !== false && $root->getName() === 'launch_options') {
		foreach ($root->profile as $profile) {
			$elements[] = $profile;
		}
	}
	return $elements;
}

/** The file's text for these <profile> elements. */
function launch_options_document(array $elements)
{
	$doc = new DOMDocument('1.0', 'UTF-8');
	$doc->formatOutput = true;
	$root = $doc->appendChild($doc->createElement('launch_options'));
	foreach ($elements as $element) {
		$root->appendChild($doc->importNode(dom_import_simplexml($element), true));
	}
	return $doc->saveXML();
}

/** The saved choice is a real start option (not empty, "auto" or "standard"). */
function launch_choice_is_set(array $home_info)
{
	return !in_array(launch_saved_choice($home_info), array('', 'auto', 'standard'), true);
}

/**
 * The entries a server gets when it has no options file yet: the mods installed before the file
 * existed (their profile is in the content record), and for DayZ, DZSALModServer.exe when the game
 * folder has it, because those servers always started it. A DayZ server with saved start settings
 * and no choice keeps starting it, so nothing changes for them.
 */
function launch_options_seed($db, $remote, $server_xml, array &$home_info)
{
	$elements = array();
	if (!function_exists('scm_installed_launch_profiles')) {
		require_once __DIR__ . '/../modules/addonsmanager/server_content_mods.php';
	}
	foreach (scm_installed_launch_profiles($db, (int)$home_info['home_id']) as $item) {
		$xml = @simplexml_load_string((string)$item['profile_xml']);
		if ($xml !== false && $xml->getName() === 'profile') {
			$elements[] = $xml;
		}
	}
	$dzsal = clean_path(launch_game_dir($server_xml, $home_info) . '/DZSALModServer.exe');
	if ((string)$server_xml->game_key === 'dayz' && $remote->rfile_exists($dzsal) === 1) {
		$elements[] = simplexml_load_string('<profile key="dzsal" name="DZSALModServer" mode="replace" file="DZSALModServer.exe"/>');
		$last_param = json_decode((string)($home_info['last_param'] ?? ''), true);
		if (is_array($last_param) && $last_param && !launch_choice_is_set($home_info)) {
			$last_param['launch_profile'] = 'dzsal';
			$home_info['last_param'] = json_encode($last_param);
			$db->changeLastParam($home_info['home_id'], $home_info['last_param']);
		}
	}
	return $elements;
}

/**
 * Every <profile> element of the server's options file. A server without the file gets it made
 * from launch_options_seed() (when that finds something). Returns null when the file exists but
 * cannot be read, so nobody writes over it.
 */
function launch_options_load($db, $remote, $server_xml, array &$home_info)
{
	$path = launch_options_path($home_info);
	$exists = $remote->rfile_exists($path);
	if ($exists === 0) {
		$elements = launch_options_seed($db, $remote, $server_xml, $home_info);
		if ($elements) {
			$remote->remote_writefile($path, launch_options_document($elements));
		}
		return $elements;
	}
	$text = '';
	if ($exists !== 1 || $remote->remote_readfile($path, $text) !== 1) {
		return null;
	}
	return launch_options_elements($text);
}

/**
 * Takes the entries with these keys out of the file and adds these <profile> elements. Used when a
 * mod is installed or uninstalled. Returns true when the file was written.
 */
function launch_options_edit($db, $remote, $server_xml, array &$home_info, array $remove_keys, array $add_elements)
{
	$elements = launch_options_load($db, $remote, $server_xml, $home_info);
	if ($elements === null) {
		return false;
	}
	$kept = array();
	foreach ($elements as $element) {
		if (!in_array((string)$element['key'], $remove_keys, true)) {
			$kept[] = $element;
		}
	}
	return $remote->remote_writefile(launch_options_path($home_info), launch_options_document(array_merge($kept, $add_elements))) === 1;
}

/** Every start option for a server: the normal executable first, then the file's entries (the first one per key wins). */
function launch_profiles_for_home($db, $remote, $server_xml, array &$home_info)
{
	$standard = launch_standard_profile();
	$others = array();
	$keys = array();
	foreach ((array)launch_options_load($db, $remote, $server_xml, $home_info) as $element) {
		$row = launch_profile_row($element);
		if ($row === null || isset($keys[$row['key']])) {
			continue;
		}
		$keys[$row['key']] = true;
		if ($row['key'] === 'standard') {
			$standard = $row;
		} else {
			$others[] = $row;
		}
	}
	array_unshift($others, $standard);
	return $others;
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
 * The profile to start with. $choice is a profile key; "auto", empty or an unknown key means the
 * normal executable (the first profile). Returns array($profile, '') or array(null, the reason it cannot start).
 */
function launch_profile_choose(array $profiles, $choice)
{
	$choice = trim((string)$choice);
	$chosen = $profiles[0];
	foreach ($profiles as $profile) {
		if ($profile['key'] === $choice) {
			$chosen = $profile;
			break;
		}
	}
	if (!$chosen['available']) {
		return array(null, 'The start option "' . $chosen['name'] . '" cannot start: ' . $chosen['missing'] . ' was not found in the game folder.');
	}
	return array($chosen, '');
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
 * Everything a start needs from the chosen profile. Called by every start path. $choice is the key
 * picked on the start page, or null to use the saved one. Returns array('profile' => ..., 'profiles' => ..., 'error' => '').
 */
function launch_prepare($db, $remote, $server_xml, array &$home_info, $choice = null)
{
	$profiles = launch_profiles_for_home($db, $remote, $server_xml, $home_info);
	$profiles = launch_profiles_check_files($remote, launch_game_dir($server_xml, $home_info), $profiles);
	list($profile, $error) = launch_profile_choose($profiles, $choice === null ? launch_saved_choice($home_info) : $choice);
	if ($profile !== null) {
		launch_apply_template($server_xml, $profile);
	}
	return array('profile' => $profile, 'profiles' => $profiles, 'error' => $error);
}

/**
 * The start for every path except the start page (restart, scheduler, API, billing): the saved
 * choice and the saved extra parameters, checked. Adds 'locked' (the parameters only GSE sets, as
 * the agent reads them) to what launch_prepare() returns; 'error' is set when it must not start.
 */
function launch_prepare_saved($db, $remote, $server_xml, array &$home_info, $mod_id)
{
	$launch = launch_prepare($db, $remote, $server_xml, $home_info);
	$locked = launch_locked_params($server_xml);
	$launch['locked'] = implode(' ', $locked);
	$locked_used = launch_extra_params_problem(launch_saved_extra($home_info, $mod_id), $locked);
	if ($launch['profile'] !== null && $locked_used !== '') {
		$launch['profile'] = null;
		$launch['error'] = 'The extra parameters set ' . $locked_used . ', which only GSE may set. Remove it on the start page.';
	}
	return $launch;
}

/** Adds the profile's own arguments, pre-start lines and environment lines to a start. */
function launch_apply_to_start(array $profile, &$start_cmd, &$preStart, &$envVars)
{
	$start_cmd = launch_merge_args($start_cmd, $profile);
	$preStart = launch_merge_lines($preStart, $profile['pre_start']);
	$envVars = launch_merge_lines($envVars, $profile['environment_variables']);
}

/** The start option the customer last picked on the start page ("standard", the normal executable, when none). */
function launch_saved_choice(array $home_info)
{
	$last_param = json_decode((string)($home_info['last_param'] ?? ''), true);
	if (is_array($last_param) && isset($last_param['launch_profile'])) {
		return (string)$last_param['launch_profile'];
	}
	return 'standard';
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
 * The text of each "Start with" option, as array(option value => text). Profiles that would read
 * the same get " (<profile name>)" added; a profile that cannot start gets " (<file> not found)".
 */
function launch_option_labels(array $profiles, $exe)
{
	$commands = array();
	foreach ($profiles as $profile) {
		$commands[$profile['key']] = launch_profile_command($profile, $exe);
	}
	$counts = array_count_values($commands);
	$labels = array();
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

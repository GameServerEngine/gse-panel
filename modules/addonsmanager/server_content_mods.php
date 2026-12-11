<?php
/*
 * Server Content "mod" items: one way to install, set up, update and uninstall any mod.
 *
 * A mod item holds a <mod> definition (schema_mod.xml) with a Linux part and a Windows part. Each part
 * has a source (download, files server or none), steps for before and after install, after every game
 * update, before and after uninstall, files an update must keep, and the launch profile the mod adds
 * to the start page. Older items (download and unpack, scripted installer) are read as a definition
 * too, so they get Update and Uninstall as well.
 *
 * The work runs on the agent: the panel writes a job folder (<server folder>/content/<item id>) with
 * engine/gse_mod.sh, mod.env, keep.txt and the steps, and starts the engine in the background. The
 * engine keeps a list of every file it put in the game folder, a backup of every game file it replaced
 * and a journal of every config edit, so uninstall puts the server back the way it was.
 */

require_once __DIR__ . '/server_content_helpers.php';

define('SCM_MOD_ENGINE', __DIR__ . '/engine/gse_mod.sh');
define('SCM_MOD_SCHEMA', __DIR__ . '/schema_mod.xml');

/** Install methods run by the mod engine. Files server (rsync), config packages and Server Bots keep their own flows. */
function scm_mod_engine_handles($install_method)
{
	return in_array((string)$install_method, array('mod', 'download_zip', 'post_script'), true);
}

/** Problems with a <mod> definition (empty when it is valid). */
function scm_mod_definition_errors($xml_text)
{
	$xml_text = trim((string)$xml_text);
	if ($xml_text === '') {
		return array('The mod definition is empty.');
	}
	$previous = libxml_use_internal_errors(true);
	libxml_clear_errors();
	$dom = new DOMDocument();
	$errors = array();
	if (!$dom->loadXML($xml_text, LIBXML_NONET) || $dom->doctype !== null) {
		$errors[] = 'The mod definition is not valid XML.';
	} elseif (!$dom->schemaValidate(SCM_MOD_SCHEMA)) {
		foreach (libxml_get_errors() as $error) {
			$errors[] = 'Line ' . $error->line . ': ' . trim($error->message);
		}
	}
	libxml_clear_errors();
	libxml_use_internal_errors($previous);
	return $errors;
}

/**
 * The item's definition. A "mod" item has its own XML; an older item is read as the same thing:
 * download and unpack its URL into its path (download_zip), or only run its script (post_script),
 * with its post script as the after-install step, for both systems.
 */
function scm_mod_definition(array $addon_info, $resolved_post_script = '')
{
	$method = (string)($addon_info['install_method'] ?? '');
	if ($method === 'mod') {
		if (scm_mod_definition_errors($addon_info['mod_definition'] ?? '')) {
			return null;
		}
		return simplexml_load_string((string)$addon_info['mod_definition']);
	}
	$doc = new DOMDocument();
	$mod = $doc->appendChild($doc->createElement('mod'));
	foreach (array('linux', 'windows') as $os) {
		$part = $mod->appendChild($doc->createElement($os));
		$source = $part->appendChild($doc->createElement('source'));
		if ($method === 'download_zip' && trim((string)($addon_info['url'] ?? '')) !== '') {
			$source->setAttribute('type', 'download');
			$source->setAttribute('url', trim((string)$addon_info['url']));
			$path = trim((string)($addon_info['path'] ?? ''), " /");
			$source->setAttribute('target', $path === '' ? '.' : $path);
		} else {
			$source->setAttribute('type', 'none');
		}
		if (trim((string)$resolved_post_script) !== '') {
			$steps = $part->appendChild($doc->createElement('after_install'));
			$script = $steps->appendChild($doc->createElement('script'));
			$script->appendChild($doc->createTextNode((string)$resolved_post_script));
		}
	}
	return simplexml_import_dom($doc);
}

/** The part of the definition for the server's system ("linux" or "windows"), or null. */
function scm_mod_os_part($definition, $os)
{
	if (!$definition) {
		return null;
	}
	$os = (stripos((string)$os, 'win') === 0) ? 'windows' : 'linux';
	return isset($definition->$os) ? $definition->$os : null;
}

/** Values admins can use in steps: %GAME_ROOT%, %EXE%, %IP%, %PORT%, %HOME_NAME%, %MANAGEMENT_HOME%. */
function scm_mod_vars(array $home_info, $server_xml)
{
	return array(
		'%GAME_ROOT%' => (string)$home_info['game_root'],
		'%MANAGEMENT_HOME%' => (string)$home_info['home_path'],
		'%EXE%' => (string)$server_xml->server_exec_name,
		'%IP%' => (string)($home_info['ip'] ?? ''),
		'%PORT%' => (string)($home_info['port'] ?? ''),
		'%HOME_NAME%' => (string)($home_info['home_name'] ?? ''),
	);
}

/**
 * One list of steps as engine calls (bash). Admin scripts become their own files in the job folder;
 * $files collects them. Values are quoted, so nothing in a step can break out of its call.
 */
function scm_mod_steps_script($steps, $phase, array $vars, array &$files)
{
	if (!$steps) {
		return '';
	}
	$q = function ($text) use ($vars) {
		return escapeshellarg(strtr((string)$text, $vars));
	};
	$lines = array('# ' . $phase . ', written by the panel from the mod definition');
	$number = 0;
	foreach ($steps->children() as $step) {
		$number++;
		switch ($step->getName()) {
			case 'set_line':
				$lines[] = 'gse_set_line ' . $q($step['file']) . ' ' . $q($step['match']) . ' ' . $q($step['value']);
				break;
			case 'add_line':
				$where = (string)$step['where'] === '' ? 'end' : (string)$step['where'];
				$lines[] = 'gse_add_line ' . $q($step['file']) . ' ' . $q($where) . ' ' . $q($step['match']) . ' ' . $q($step['value']);
				break;
			case 'remove_line':
				$lines[] = 'gse_remove_line ' . $q($step['file']) . ' ' . $q($step['match']);
				break;
			case 'set_property':
				$lines[] = 'gse_set_property ' . $q($step['file']) . ' ' . $q($step['name']) . ' ' . $q($step['value']);
				break;
			case 'set_ini':
				$lines[] = 'gse_set_ini ' . $q($step['file']) . ' ' . $q($step['section']) . ' ' . $q($step['key']) . ' ' . $q($step['value']);
				break;
			case 'chmod':
				$lines[] = 'gse_chmod ' . $q($step['file']) . ' ' . $q($step['mode']);
				break;
			case 'copy':
				$lines[] = 'gse_copy ' . $q($step['from']) . ' ' . $q($step['to']);
				break;
			case 'move':
				$lines[] = 'gse_move ' . $q($step['from']) . ' ' . $q($step['to']);
				break;
			case 'delete':
				$lines[] = 'gse_delete ' . $q($step['path']);
				break;
			case 'script':
				$shell = (string)$step['shell'] === 'cmd' ? 'cmd' : 'bash';
				$name = 'steps/' . $phase . '_' . $number . ($shell === 'cmd' ? '.bat' : '.sh');
				$body = strtr((string)$step, $vars);
				$files[$name] = $shell === 'cmd' ? str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body)) . "\r\n" : $body . "\n";
				$lines[] = 'gse_script ' . $shell . ' "$JOB/' . $name . '"';
				break;
		}
	}
	return implode("\n", $lines) . "\n";
}

/** The files of a job folder for one item on one server: engine, settings, kept files and steps. */
function scm_mod_job_files($part, array $home_info, $server_xml, array $addon_info, $os)
{
	$vars = scm_mod_vars($home_info, $server_xml);
	$source = $part->source;
	$type = isset($source['type']) ? (string)$source['type'] : 'none';
	$env = array(
		'GAME_ROOT' => rtrim((string)$home_info['game_root'], '/'),
		'SOURCE_TYPE' => $type,
		'SOURCE_URL' => strtr((string)($source['url'] ?? ''), $vars),
		'SOURCE_SHA256' => (string)($source['sha256'] ?? ''),
		'SOURCE_SUBFOLDER' => trim((string)($source['subfolder'] ?? ''), '/'),
		'TARGET' => (string)($source['target'] ?? '') === '' ? '.' : trim((string)$source['target'], '/'),
		'REAPPLY_AFTER_GAME_UPDATE' => in_array((string)($source['reapply_after_game_update'] ?? ''), array('true', '1'), true) ? '1' : '0',
		'EXE' => (string)$server_xml->server_exec_name,
		'GSE_OS' => $os,
		'MOD_NAME' => (string)($addon_info['name'] ?? 'mod'),
	);
	$lines = array('# Written by the panel for the mod engine (gse_mod.sh).');
	foreach ($env as $name => $value) {
		$lines[] = $name . '=' . escapeshellarg($value);
	}
	$files = array(
		'gse_mod.sh' => file_get_contents(SCM_MOD_ENGINE),
		'mod.env' => implode("\n", $lines) . "\n",
		'keep.txt' => trim((string)$part->keep_on_update) . "\n",
		'remove.txt' => trim((string)$part->remove_on_uninstall) . "\n",
	);
	foreach (array('before_install', 'after_install', 'after_game_update', 'before_uninstall', 'after_uninstall') as $phase) {
		$files['steps/' . $phase . '.sh'] = scm_mod_steps_script($part->$phase, $phase, $vars, $files);
	}
	return $files;
}

/** The job folder of an item on the agent. */
function scm_mod_job_dir(array $home_info, $addon_id)
{
	return rtrim((string)$home_info['home_path'], '/') . '/content/' . (int)$addon_id;
}

/**
 * Writes the job files on the agent and starts the engine in the background. Returns '' when it
 * started, otherwise the reason. $action is install, update, uninstall or game_update.
 */
function scm_mod_start_job($remote, array $home_info, $addon_id, $action, array $files)
{
	if (!in_array($action, array('install', 'update', 'uninstall', 'game_update'), true)) {
		return 'Unknown action.';
	}
	$dir = scm_mod_job_dir($home_info, $addon_id);
	$state = scm_mod_job_state($remote, $home_info, $addon_id);
	if ($state['status'] === 'running') {
		return 'This item is already being worked on. Wait until it finishes.';
	}
	// Old steps are removed first, so a step taken out of the definition does not run again.
	$remote->exec('rm -f ' . escapeshellarg($dir) . '/steps/* && echo ok');
	foreach ($files as $name => $content) {
		$path = $dir . '/' . $name;
		$command = 'mkdir -p ' . escapeshellarg(dirname($path)) . ' && printf %s ' . escapeshellarg(base64_encode($content))
			. ' | base64 -d > ' . escapeshellarg($path) . ' && echo ok';
		if (strpos((string)$remote->exec($command), 'ok') === false) {
			return 'The agent could not write ' . $name . ' in the server folder.';
		}
	}
	$started = $remote->exec('cd ' . escapeshellarg($dir) . ' && nohup bash gse_mod.sh ' . escapeshellarg($dir) . ' '
		. escapeshellarg($action) . ' </dev/null >/dev/null 2>&1 & echo started');
	return strpos((string)$started, 'started') === false ? 'The agent could not start the mod engine.' : '';
}

/** The job's status (running, installed, uninstalled, failed: ..., or '' when none) and the end of its log. */
function scm_mod_job_state($remote, array $home_info, $addon_id)
{
	$dir = escapeshellarg(scm_mod_job_dir($home_info, $addon_id));
	$out = (string)$remote->exec('cat ' . $dir . '/status; echo @@LOG@@; tail -n 60 ' . $dir . '/log.txt');
	$parts = explode('@@LOG@@', $out, 2);
	return array('status' => trim($parts[0]), 'log' => isset($parts[1]) ? trim($parts[1]) : '');
}

/** The start options a mod part adds, as <profile> elements: its <profile>, and a "standard" one made from its <standard>. */
function scm_mod_launch_elements($part)
{
	$elements = array();
	if (isset($part->profile)) {
		$elements[] = $part->profile;
	}
	if (isset($part->standard)) {
		$args = htmlspecialchars((string)$part->standard['args'], ENT_QUOTES);
		$elements[] = simplexml_load_string('<profile key="standard" name="Standard game" mode="normal" args="' . $args . '"/>');
	}
	return $elements;
}

/**
 * Puts the mod's start options in the server's launch options file (install) or takes them out
 * (uninstall). Returns true when there was nothing to do or the file was written.
 */
function scm_mod_update_launch_options($db, $remote, array $home_info, $server_xml, $part, $installed)
{
	$elements = scm_mod_launch_elements($part);
	if (!$elements) {
		return true;
	}
	require_once __DIR__ . '/../../includes/launch_profiles.php';
	$keys = array();
	foreach ($elements as $element) {
		$keys[] = (string)$element['key'];
	}
	return launch_options_edit($db, $remote, $server_xml, $home_info, $keys, $installed ? $elements : array());
}

/** Launch profiles of mods installed before the launch options file existed (the old content record), used to make that file. */
function scm_installed_launch_profiles($db, $home_id)
{
	if (!$db) {
		return array();
	}
	$rows = $db->resultQuery("SELECT m.launch_profile_xml AS profile_xml, a.name FROM DB_PREFIXserver_content_manifest m"
		. " LEFT JOIN DB_PREFIXaddons a ON a.addon_id = m.addon_id"
		. " WHERE m.home_id=" . (int)$home_id . " AND m.install_state='installed' AND (m.enabled IS NULL OR m.enabled=1)"
		. " AND m.launch_profile_xml IS NOT NULL AND m.launch_profile_xml <> '' ORDER BY m.id");
	return is_array($rows) ? $rows : array();
}

/**
 * The line added to a Steam update's post-install script: after the game update, every installed mod
 * of the server runs its after-game-update work (put back replaced files, redo config edits).
 */
function scm_mod_game_update_hook($db, array $hooks, array $home_info, $installer)
{
	// Script installers decide their kind by whether scripts are set, so they are left as they are.
	if (!in_array(strtolower(trim((string)$installer)), array('steam', 'steamcmd', 'rsync', ''), true)) {
		return $hooks;
	}
	// Only a real panel database knows the installed content (the installer tests pass stand-ins).
	if (!defined('DB_PREFIX') || !is_object($db) || !method_exists($db, 'resultQuery')) {
		return $hooks;
	}
	$with_mods = false;
	foreach (scm_get_manifest_rows($db, (int)$home_info['home_id']) as $row) {
		if (($row['install_state'] ?? '') === 'installed' && scm_mod_engine_handles((string)($row['addon_install_method'] ?? ''))) {
			$with_mods = true;
			break;
		}
	}
	if (!$with_mods) {
		return $hooks;
	}
	$runner = rtrim((string)$home_info['home_path'], '/') . '/content';
	$line = 'for gse_job in ' . escapeshellarg($runner) . '/*/; do [ "$(cat "${gse_job}status" 2>/dev/null)" = installed ] && bash "${gse_job}gse_mod.sh" "$gse_job" game_update; done';
	$hooks['post_install'] = trim((string)$hooks['post_install']) === '' ? $line : rtrim((string)$hooks['post_install']) . "\n" . $line;
	return $hooks;
}

/** The game version (Steam branch) an item needs, or ''. */
function scm_mod_required_game_version($definition)
{
	return $definition ? trim((string)$definition['game_version']) : '';
}

/**
 * The install page of a mod item: starts install, update or uninstall, then shows the engine's log
 * until it finishes and records the result. Called by addons_installer.php.
 */
function scm_mod_installer_page($db, $remote, array $home_info, $server_xml, $addon_id, array $addon_info, $post_script, $state, $user_id, $view, $links)
{
	$os = os_for_install_row($home_info);
	$definition = scm_mod_definition($addon_info, $post_script);
	$part = scm_mod_os_part($definition, $os);
	echo '<h2>' . htmlentities($home_info['home_name']) . ': ' . htmlentities((string)$addon_info['name']) . '</h2>';
	if ($part === null) {
		print_failure('This item has no part for ' . htmlentities($os) . ' servers, or its definition is not valid.');
		echo "<p><a href='" . $links['back'] . "'>" . get_lang('back') . '</a></p>';
		return;
	}
	$action = isset($_REQUEST['mod_action']) ? (string)$_REQUEST['mod_action'] : 'install';
	if (!in_array($action, array('install', 'update', 'uninstall'), true)) {
		$action = 'install';
	}
	if ($state === 'start') {
		// A mod replaces and edits files the running game has open, so every mod action needs it stopped.
		if ($remote->is_screen_running($home_info['home_name'], $home_info['home_id']) === 1) {
			print_failure('Stop the server first: installing, updating or uninstalling a mod changes files the running game uses.');
			echo "<p><a href='" . $links['back'] . "'>" . get_lang('back') . '</a></p>';
			return;
		}
		$needed = scm_mod_required_game_version($definition);
		if ($action !== 'uninstall' && $needed !== '') {
			require_once __DIR__ . '/../../includes/steam_branches.php';
			$mod_id = (int)($_REQUEST['mod_id'] ?? 0);
			$mod_row = isset($home_info['mods'][$mod_id]) ? (array)$home_info['mods'][$mod_id] : array();
			$xml_mod = function_exists('xml_get_mod') && isset($mod_row['mod_key']) ? xml_get_mod($server_xml, $mod_row['mod_key']) : null;
			$current = steam_branch_selected($mod_row, $xml_mod ? (string)$xml_mod->betaname : '');
			if ($current !== $needed) {
				print_failure('This mod needs game version ' . htmlentities($needed) . '. Update the game to that version first (Update, Game version list), then install the mod.');
				echo "<p><a href='" . $links['back'] . "'>" . get_lang('back') . '</a></p>';
				return;
			}
		}
		$history_id = scm_record_install_start($db, $home_info['home_id'], $addon_id, $user_id, (string)($addon_info['url'] ?? ''),
			(string)($addon_info['content_version'] ?? ''), 'mod_' . $action, scm_get_cache_mode($db));
		$_SESSION['scm_history_id_' . $home_info['home_id'] . '_' . $addon_id] = $history_id;
		$error = scm_mod_start_job($remote, $home_info, $addon_id, $action, scm_mod_job_files($part, $home_info, $server_xml, $addon_info, $os));
		if ($error !== '') {
			scm_record_install_done($db, (int)$history_id, 'failed', 1, $error);
			print_failure(htmlentities($error));
			echo "<p><a href='" . $links['back'] . "'>" . get_lang('back') . '</a></p>';
			return;
		}
		$view->refresh($links['refresh'] . '&amp;mod_action=' . $action, 3);
		echo '<p>' . htmlentities(ucfirst($action)) . ' started.</p>';
		return;
	}
	$job = scm_mod_job_state($remote, $home_info, $addon_id);
	echo "<pre style='white-space:pre-wrap;max-height:420px;overflow:auto'>" . htmlentities($job['log']) . '</pre>';
	if ($job['status'] === 'running' || $job['status'] === '') {
		print_success('Working on it...');
		$view->refresh($links['refresh'] . '&amp;mod_action=' . $action, 3);
		return;
	}
	$history_key = 'scm_history_id_' . $home_info['home_id'] . '_' . $addon_id;
	$history_id = (int)($_SESSION[$history_key] ?? 0);
	unset($_SESSION[$history_key]);
	if (strpos($job['status'], 'failed') === 0) {
		if ($history_id > 0) {
			scm_record_install_done($db, $history_id, 'failed', 1, $job['status']);
		}
		scm_log_content_install_action(array('addon_id' => (int)$addon_id, 'addon_name' => (string)$addon_info['name'], 'content_type' => 'mod',
			'home_id' => (int)$home_info['home_id'], 'home_cfg_id' => (int)$home_info['home_cfg_id'], 'action' => 'failed', 'error' => $job['status']));
		print_failure(htmlentities(ucfirst($job['status'])));
	} else {
		$installed = ($job['status'] === 'installed');
		if ($history_id > 0) {
			scm_record_install_done($db, $history_id, $installed ? 'installed' : 'uninstalled', 0);
		}
		scm_upsert_manifest($db, $home_info['home_id'], $addon_id, array(
			'install_method' => (string)$addon_info['install_method'],
			'content_type' => scm_get_addon_type_from_install_method((string)$addon_info['install_method']),
			'content_version' => (string)($addon_info['content_version'] ?? ''),
			'install_state' => $installed ? 'installed' : 'uninstalled',
			'source_url' => (string)($part->source['url'] ?? ''),
			'installed_by' => $user_id,
			'install_path' => clean_path($home_info['game_root'] . '/' . (string)($part->source['target'] ?? '.')),
		));
		if (!scm_mod_update_launch_options($db, $remote, $home_info, $server_xml, $part, $installed)) {
			print_failure('The start options of this mod could not be saved in the server\'s ' . LAUNCH_OPTIONS_FILE . '.');
		}
		scm_log_content_install_action(array('addon_id' => (int)$addon_id, 'addon_name' => (string)$addon_info['name'], 'content_type' => 'mod',
			'home_id' => (int)$home_info['home_id'], 'home_cfg_id' => (int)$home_info['home_cfg_id'], 'action' => 'succeeded'));
		print_success($installed ? (string)$addon_info['name'] . ' is installed.' : (string)$addon_info['name'] . ' was uninstalled.');
		if ($installed && isset($part->profile)) {
			echo '<p>It adds the start option "' . htmlentities((string)$part->profile['name']) . '" to the start page.</p>';
		}
	}
	echo "<p><a href='" . $links['back'] . "'>" . get_lang('back') . '</a></p>';
}

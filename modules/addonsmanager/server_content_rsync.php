<?php
/**
 * Server Content install method "rsync": the content (a mod layer, a plugin set, a tool) is a folder on the
 * files server, installed over the game with the agent's native rsync installer (start_rsync_install_v2).
 *
 * The addon's URL field holds the folder WITHOUT the operating system:
 *     rsync://files.vpn.isaserver.net/repository/mods/<key>/
 *     rsync://files.vpn.isaserver.net/repository/tools/<key>/
 * The panel adds linux/ or windows/ from the home's OS, so one row serves both. The addon's post script (if any)
 * runs on the agent after the copy, with the game files folder as its working directory; that is where an archive
 * kept on the files server is unpacked or a file of the base game is changed. Nothing is deleted by the copy.
 */

require_once(__DIR__ . '/../../includes/installation_state.php');
require_once(__DIR__ . '/server_content_conversion.php');
require_once(__DIR__ . '/server_content_database.php');
require_once(__DIR__ . '/server_content_categories.php');

if (!defined('SCM_RSYNC_CONTENT_PREFIX')) {
	define('SCM_RSYNC_CONTENT_PREFIX', 'rsync://files.vpn.isaserver.net/repository/');
}

/**
 * Splits an addon URL into its repository area (mods or tools) and key, and builds the agent source for an OS.
 * Returns array(area, key, source) or null (with $message set) when the URL is not a folder of the files server.
 */
function scm_rsync_content_parse_source($url, $os, &$message = '')
{
	$url = trim((string)$url);
	if ($url === '') {
		$message = 'Please enter the files server folder (rsync://files.vpn.isaserver.net/repository/mods/<key>/).';
		return null;
	}
	if (preg_match('/[^A-Za-z0-9._\/:-]/', $url)) {
		$message = 'The files server folder has characters that are not allowed.';
		return null;
	}
	if (!preg_match('#^' . preg_quote(SCM_RSYNC_CONTENT_PREFIX, '#') . '(mods|tools)/([A-Za-z0-9][A-Za-z0-9._-]{0,63})/?$#', $url, $m) || strpos($m[2], '..') !== false || substr($m[2], -1) === '.') {
		$message = 'The folder must be rsync://files.vpn.isaserver.net/repository/mods/<key>/ or .../tools/<key>/ (no operating system, the panel adds it).';
		return null;
	}
	if ($os !== 'linux' && $os !== 'windows') {
		$message = 'Unknown operating system.';
		return null;
	}
	$message = '';
	return array('area' => $m[1], 'key' => $m[2], 'source' => SCM_RSYNC_CONTENT_PREFIX . $m[1] . '/' . $m[2] . '/' . $os . '/');
}

/** Lists the folders that really exist on the files server (area "mods" or "tools"); empty when the server cannot be reached. */
function scm_rsync_list_folders($area)
{
	static $cache = array();
	if ($area !== 'mods' && $area !== 'tools') { return array(); }
	if (isset($cache[$area])) { return $cache[$area]; }
	$names = array();
	if (function_exists('exec')) {
		$out = array(); $rc = 1;
		@exec('timeout 8 rsync --list-only ' . escapeshellarg(SCM_RSYNC_CONTENT_PREFIX . $area . '/') . ' 2>/dev/null', $out, $rc);
		if ($rc === 0) {
			foreach ($out as $line) {
				if (preg_match('/^d\S+\s+[\d,]+\s+\S+\s+\S+\s+([A-Za-z0-9][A-Za-z0-9._-]*)$/', $line, $m)) { $names[] = $m[1]; }
			}
		}
	}
	sort($names);
	return $cache[$area] = $names;
}

/** Administrator form check for an rsync content row (the OS is only needed to build the source, so linux is used). */
function scm_validate_rsync_content(array $payload, &$message = '')
{
	$url = isset($payload['url']) ? $payload['url'] : '';
	return scm_rsync_content_parse_source($url, 'linux', $message) !== null;
}

/**
 * Checks that an rsync content item can be installed on this server. Returns '' when it can, otherwise the reason.
 * $parsed gets the source (see scm_rsync_content_parse_source).
 */
function scm_rsync_content_check(array $home_info, array $addon_info, $post_script, &$parsed)
{
	$os = scm_is_windows_home($home_info) ? 'windows' : 'linux';
	$message = '';
	$parsed = scm_rsync_content_parse_source(isset($addon_info['url']) ? $addon_info['url'] : '', $os, $message);
	if ($parsed === null) {
		return $message;
	}
	if ($parsed['area'] === 'tools') {
		return 'Tools install into the server\'s tools folder, which the agent cannot target yet. Nothing was installed.';
	}
	if (trim((string)$addon_info['post_script']) !== '' && trim((string)$post_script) === '') {
		return 'The content post script could not be prepared for this server, so nothing was installed.';
	}
	return '';
}

/**
 * Asks the agent to copy the content over the game. Shared by the Install page and the automatic install of
 * ordered content. Returns '' when the copy was started (the history row is in $history_id), otherwise the reason.
 */
function scm_rsync_content_begin($db, $remote, array $home_info, $home_id, $addon_id, array $addon_info, $post_script, $user_id, &$history_id)
{
	$history_id = 0;
	$parsed = null;
	$message = scm_rsync_content_check($home_info, $addon_info, $post_script, $parsed);
	if ($message !== '') {
		return $message;
	}
	$is_conversion = (isset($addon_info['addon_type']) && $addon_info['addon_type'] === SCM_CONVERSION_TYPE);
	if ($is_conversion && !scm_conversion_precheck($db, $home_info, $addon_id, $addon_info, $message)) {
		return $message;
	}
	$capability = $remote->rsync_install_capability();
	if (!$capability['supported']) {
		return $capability['message'];
	}
	$active = installation_status_for_home($remote, $home_id);
	if ($active['found'] && installation_state_is_active($active['state'])) {
		return 'Another installation is running on this server. Wait for it to finish, then try again.';
	}
	$history_id = scm_record_install_start($db, $home_id, $addon_id, $user_id, $parsed['source'],
		isset($addon_info['content_version']) ? $addon_info['content_version'] : '', 'rsync', scm_get_cache_mode($db));
	$outcome = $remote->start_rsync_install_v2($home_id, $home_info['home_path'], $parsed['key'], $parsed['source'], '', '', '',
		(string)$post_script, '', '', 'update');
	if ($outcome !== 'accepted') {
		scm_record_install_done($db, (int)$history_id, 'failed', 1, 'rsync_' . $outcome);
		return 'The installation was not started (' . $outcome . ').';
	}
	return '';
}

/**
 * The agent says the copy finished: records it (history, content database tables, conversion, manifest).
 * Returns '' when the content is now installed, otherwise the reason.
 */
function scm_rsync_content_complete($db, array $home_info, $home_id, $addon_id, array $addon_info, $history_id, $user_id)
{
	$parsed = null;
	$message = scm_rsync_content_check($home_info, $addon_info, (string)$addon_info['post_script'], $parsed);
	if ($message !== '') {
		return $message;
	}
	if ($history_id > 0) {
		scm_record_install_done($db, (int)$history_id, 'installed', 0);
	}
	if (!scm_database_install($home_id, $addon_info, $message)) {
		return 'The files were copied, but the content database tables could not be installed: ' . $message;
	}
	$is_conversion = (isset($addon_info['addon_type']) && $addon_info['addon_type'] === SCM_CONVERSION_TYPE);
	if ($is_conversion && !scm_conversion_apply($db, $home_info, $addon_info, $message)) {
		return 'The files were copied, but the server could not be moved to the mod configuration: ' . $message;
	}
	scm_upsert_manifest($db, $home_id, $addon_id, array(
		'install_method' => 'rsync',
		'content_type'   => scm_get_addon_type_from_install_method('rsync'),
		'content_version' => isset($addon_info['content_version']) ? $addon_info['content_version'] : '',
		'install_state'  => 'installed',
		'source_url'     => $parsed['source'],
		'installed_by'   => $user_id,
		'install_path'   => $home_info['game_root'],
	));
	scm_log_content_install_action(array('addon_id' => (int)$addon_id, 'addon_name' => isset($addon_info['name']) ? $addon_info['name'] : '',
		'content_type' => 'rsync', 'home_id' => (int)$home_id, 'home_cfg_id' => (int)$home_info['home_cfg_id'], 'action' => 'succeeded'));
	return '';
}

/** The agent says the copy did not finish: records the failure. Returns the text to show. */
function scm_rsync_content_failed($db, array $home_info, $home_id, $addon_id, array $addon_info, $history_id, array $status)
{
	$record = $status['record'];
	$code = (string)($record['error_code'] ?? $status['state']);
	if ($history_id > 0) {
		scm_record_install_done($db, (int)$history_id, 'failed', 1, $code);
	}
	scm_log_content_install_action(array('addon_id' => (int)$addon_id, 'addon_name' => isset($addon_info['name']) ? $addon_info['name'] : '',
		'content_type' => 'rsync', 'home_id' => (int)$home_id, 'home_cfg_id' => (int)$home_info['home_cfg_id'], 'action' => 'failed', 'error' => $code));
	return 'The installation ' . $status['state'] . (!empty($record['error_message']) ? ': ' . $record['error_message'] : '') . '.';
}

/**
 * Starts (state "start") or follows (state "refresh") an rsync content installation and prints the result.
 * Returns true when the page is finished (the caller returns), false when a refresh is scheduled.
 */
function scm_rsync_content_flow($db, $remote, array $home_info, $home_id, $addon_id, array $addon_info, $post_script, $state, $user_id, $view, array $links)
{
	$back = '<p><a href="' . $links['back'] . '">' . get_lang('back') . '</a></p>';
	$history_key = 'scm_history_id_' . $home_id . '_' . $addon_id;
	$parsed = null;
	$message = scm_rsync_content_check($home_info, $addon_info, $post_script, $parsed);
	if ($message !== '') {
		print_failure($message);
		echo $back;
		return true;
	}
	$installation_id = isset($_REQUEST['installation_id']) ? preg_replace('/[^A-Za-z0-9._-]/', '', (string)$_REQUEST['installation_id']) : '';

	if ($state === 'start') {
		$history_id = 0;
		$message = scm_rsync_content_begin($db, $remote, $home_info, $home_id, $addon_id, $addon_info, $post_script, $user_id, $history_id);
		if ($history_id > 0) {
			$_SESSION[$history_key] = $history_id;
		}
		if ($message !== '') {
			print_failure(htmlentities($message));
			echo $back;
			return true;
		}
		$status = installation_status_for_home($remote, $home_id);
		$installation_id = ($status['found'] && isset($status['record']['installation_id'])) ? (string)$status['record']['installation_id'] : '';
	}

	$status = installation_status_for_home($remote, $home_id, $installation_id);
	if (!$status['found']) {
		print_failure($status['error'] !== '' ? $status['error'] : 'The agent has no record of this installation.');
		echo $back;
		return true;
	}
	$record = $status['record'];
	if (installation_state_is_active($status['state'])) {
		$percent = isset($record['progress_percent']) && $record['progress_percent'] !== '' ? (int)$record['progress_percent'] : 0;
		echo '<h2>' . htmlentities($home_info['home_name']) . '</h2>';
		print_success(htmlentities($addon_info['name']) . ': ' . htmlentities($status['state']) . ' ' . $percent . '%');
		$refresh = $links['refresh'] . '&installation_id=' . urlencode($installation_id);
		echo '<p><a href="' . $refresh . '">' . get_lang('refresh') . '</a></p>';
		$view->refresh($refresh, 5);
		return false;
	}
	$history_id = !empty($_SESSION[$history_key]) ? (int)$_SESSION[$history_key] : 0;
	unset($_SESSION[$history_key]);
	if (installation_state_is_completed($status['state'])) {
		$message = scm_rsync_content_complete($db, $home_info, $home_id, $addon_id, $addon_info, $history_id, $user_id);
		if ($message !== '') {
			print_failure(htmlentities($message));
		} else {
			print_success(get_lang('addon_installed_successfully'));
		}
		echo $back;
		return true;
	}
	print_failure(htmlentities(scm_rsync_content_failed($db, $home_info, $home_id, $addon_id, $addon_info, $history_id, $status)));
	echo $back;
	return true;
}

/**
 * The steamclient.so link the old LinuxGSM installs made for the Steam API, now part of the content post script.
 * Safe to run twice; does nothing when no steamclient.so is found.
 */
function scm_rsync_content_steamclient_script()
{
	return <<<'SH'
# steamclient.so for the Steam API (LinuxGSM fix_steamcmd.sh does the same).
for bits in 64 32; do
  lib="$(find . "$HOME/.steam" "$HOME/.local/share/Steam" -maxdepth 4 -path "*linux$bits/steamclient.so" 2> /dev/null | head -n 1)"
  if [ -z "$lib" ]; then lib="$(find "$HOME" -maxdepth 5 -path "*steamcmd/linux$bits/steamclient.so" 2> /dev/null | head -n 1)"; fi
  if [ -n "$lib" ]; then
    mkdir -p "$HOME/.steam/sdk$bits"
    ln -sf "$(readlink -f "$lib")" "$HOME/.steam/sdk$bits/steamclient.so"
  fi
done
SH;
}

/**
 * Post script for the Wasteland missions: makes this mission the one the server runs by replacing the
 * "class Missions" block of the server's server.cfg (cfg/server.cfg for Arma 2 OA, profile/server.cfg for
 * Arma 3). The old file is kept once as server.cfg.pre-wasteland; the old difficulty is kept. Runs in bash on
 * the agent from the game folder. It uses no backslashes so the script survives the content settings round trip.
 */
function scm_wasteland_post_script($template)
{
	$template = preg_replace('/[^A-Za-z0-9._-]/', '', (string)$template);
	$script = <<<'BASH'
T='__TEMPLATE__'
for CFG in cfg/server.cfg profile/server.cfg; do
  [ -f "$CFG" ] || continue
  [ -f "$CFG.pre-wasteland" ] || cp "$CFG" "$CFG.pre-wasteland"
  awk -v t="$T" '
  function out(s) { print s (cr ? sprintf("%c", 13) : "") }
  function blk(   q) { q = sprintf("%c", 34); out("class Missions"); out("{"); out("    class Mission1"); out("    {"); out("        template = " q t q ";"); out("        difficulty = " q diff q ";"); out("    };"); out("};") }
  BEGIN { diff = "regular"; inb = 0; d = 0; did = 0 }
  NR == 1 { cr = ($0 ~ /[^[:print:][:blank:]]$/) }
  { sub(/[^[:print:][:blank:]]$/, "") }
  {
    if (!inb && $0 ~ /^[ ]*class[ ]+Missions/) { inb = 1; d = 0; started = 0 }
    if (inb) {
      if ($0 ~ /difficulty/) { x = $0; sub(/^.*difficulty[ ]*=[ ]*"/, "", x); sub(/".*$/, "", x); if (x != "" && x !~ /difficulty/) diff = x }
      n = gsub(/[{]/, "{"); m = gsub(/[}]/, "}"); d += n - m
      if (n > 0) started = 1
      if (started && d <= 0) { inb = 0; blk(); did = 1 }
      next
    }
    out($0)
  }
  END { if (!did) blk() }' "$CFG" > "$CFG.wl-tmp" && mv "$CFG.wl-tmp" "$CFG"
  echo "Wasteland mission set in $CFG"
done
BASH;
	return str_replace('__TEMPLATE__', $template, $script);
}

/** Content kept on the files server (repository/mods/<key>/<os>/) and the base games it is offered for. */
function scm_rsync_content_catalog()
{
	$steam = scm_rsync_content_steamclient_script();
	$half_life_mods = array(
		array('key' => 'actionhalflife',   'name' => 'Action Half-Life',  'version' => '1.0'),
		array('key' => 'naturalselection', 'name' => 'Natural Selection', 'version' => '3.2'),
		array('key' => 'thespecialists',   'name' => 'The Specialists',   'version' => '3.0'),
		array('key' => 'vampireslayer',    'name' => 'Vampire Slayer',    'version' => '6.0'),
	);
	$packages = array();
	foreach ($half_life_mods as $mod) {
		$packages[] = array(
			'name' => $mod['name'] . ' (mod)',
			'type' => 'total_conversion',
			'game_keys' => array('hldm'),
			'version' => $mod['version'],
			'url' => SCM_RSYNC_CONTENT_PREFIX . 'mods/' . $mod['key'] . '/',
			'description' => 'The ' . $mod['name'] . ' total conversion for the Half-Life server: its files are copied from the files server over the game, and the server then starts as ' . $mod['name'] . '. Uninstalling returns it to Half-Life Deathmatch.',
			'post_script' => $steam,
		);
	}
	$packages[] = array(
		'name' => 'DayZ Epoch (mod)',
		'requires' => array('Arma 2 Combined Operations (content)'),
		'type' => 'total_conversion',
		'game_keys' => array('arma2oa'),
		'version' => '1.0.7.1',
		'url' => SCM_RSYNC_CONTENT_PREFIX . 'mods/epochmod/',
		'description' => 'The DayZ Epoch total conversion for Arma 2 OA: mod files, keys, missions and the HiveExt DLLs are copied from the files server, the panel puts the Epoch tables into the server\'s own database (only when it is still empty), and the server starts as DayZ Epoch. The database settings in cfg/hiveext.ini are filled in at every start.',
		'post_script' => '',
	);
	$packages[] = array(
		'name' => 'DayZ Mod (mod)',
		'requires' => array('Arma 2 Combined Operations (content)'),
		'type' => 'total_conversion',
		'game_keys' => array('arma2oa'),
		'version' => '1.9.0',
		'url' => SCM_RSYNC_CONTENT_PREFIX . 'mods/dayzmod/',
		'description' => 'The DayZ Mod total conversion for Arma 2 OA: mod files, key, mission and the HiveExt DLLs are copied from the files server, the panel puts the DayZ tables into the server\'s own database (only when it is still empty), and the server starts as DayZ Mod. The database settings in cfg/hiveext.ini are filled in at every start.',
		'post_script' => '',
	);
	$packages[] = array(
		'name' => 'Arma 2 Combined Operations (content)',
		'type' => 'plugin',
		'game_keys' => array('arma2oa'),
		'version' => '1.0.0',
		'url' => SCM_RSYNC_CONTENT_PREFIX . 'mods/arma2/',
		'description' => 'The Arma 2 part of Combined Operations (AddOns and keys) laid over Arma 2 Operation Arrowhead, required by DayZ Mod and DayZ Epoch. Needs a licensed Arma 2 copy.',
		'post_script' => '',
	);
	// Wasteland survival missions, one item per map. Built by /srv/rsync/build-wasteland.py on the files server
	// (a plain PBO into MPMissions; the server's mission list still has to name it).
	$a2_wasteland = array(
		array('key' => 'wasteland404-chernarus', 'tpl' => 'Wasteland_United_Chernarus.Chernarus', 'map' => 'Chernarus', 'needs' => array('Arma 2 Combined Operations (content)'), 'note' => ' Chernarus is an Arma 2 map, so Arma 2 Combined Operations content is required.'),
		array('key' => 'wasteland404-takistan',  'tpl' => 'Wasteland_United_takistan.takistan', 'map' => 'Takistan',  'needs' => array(), 'note' => ''),
		array('key' => 'wasteland404-utes',      'tpl' => 'Wasteland_United_Utes.utes', 'map' => 'Utes',      'needs' => array(), 'note' => ''),
		array('key' => 'wasteland404-taviana',   'tpl' => 'Wasteland_United_Taviana.Taviana', 'map' => 'Taviana',   'needs' => array(), 'note' => ' Players and the server also need the Taviana map mod.'),
	);
	foreach ($a2_wasteland as $w) {
		$p = array(
			'name' => 'Wasteland V2 - ' . $w['map'] . ' (mission)',
			'type' => 'plugin',
			'game_keys' => array('arma2oa'),
			'version' => '2.4',
			'url' => SCM_RSYNC_CONTENT_PREFIX . 'mods/' . $w['key'] . '/',
			'description' => '404Wasteland V2 survival sandbox mission for ' . $w['map'] . ' (two teams plus independents, base building, hunger and thirst). The mission file is copied into MPMissions and set as the mission in server.cfg, replacing the current one (the old server.cfg is kept as server.cfg.pre-wasteland).' . $w['note'],
			'post_script' => scm_wasteland_post_script($w['tpl']),
		);
		if ($w['needs']) { $p['requires'] = $w['needs']; }
		$packages[] = $p;
	}
	foreach (array('Altis', 'Stratis', 'Tanoa', 'Malden') as $map) {
		$packages[] = array(
			'name' => 'A3Wasteland - ' . $map . ' (mission)',
			'type' => 'plugin',
			'game_keys' => array('arma3'),
			'version' => '2023-09-24',
			'url' => SCM_RSYNC_CONTENT_PREFIX . 'mods/a3wasteland-' . strtolower($map) . '/',
			'description' => 'A3Wasteland survival sandbox mission for ' . $map . ' (AGPL-3.0, from the A3Wasteland team): the mission file goes into MPMissions, with their A3Wasteland_settings folder and BattlEye filters. Add the mission to the server\'s mission list to play it; the optional extDB persistence database is not included.',
			'post_script' => scm_wasteland_post_script('ArmA3_Wasteland.' . $map),
		);
	}
	return $packages;
}

/** Inserts the catalog above once per base game (never twice, never over an administrator's own row of the same name). */
function scm_seed_rsync_content_catalog($db)
{
	$prefix = DB_PREFIX;
	foreach (scm_rsync_content_catalog() as $package) {
		$keys = array();
		foreach ($package['game_keys'] as $game_key) {
			$keys[] = "'" . $db->realEscapeSingle($game_key) . "'";
		}
		$sql = "INSERT INTO `{$prefix}addons`
			    (`name`,`url`,`path`,`addon_type`,`home_cfg_id`,`post_script`,`group_id`,
			     `install_method`,`content_version`,`requires_stop`,`backup_before_install`,
			     `restart_after_install`,`is_cacheable`,`description`)
			 SELECT '" . $db->realEscapeSingle($package['name']) . "',
			        '" . $db->realEscapeSingle($package['url']) . "',
			        '.',
			        '" . $db->realEscapeSingle(isset($package['type']) ? $package['type'] : 'plugin') . "',
			        ch.home_cfg_id,
			        '" . $db->realEscapeSingle($package['post_script']) . "',
			        0,
			        'rsync',
			        '" . $db->realEscapeSingle($package['version']) . "',
			        1, 0, 0, 0,
			        '" . $db->realEscapeSingle($package['description']) . "'
			   FROM `{$prefix}config_homes` ch
			  WHERE ch.game_key IN (" . implode(',', $keys) . ")
			    AND NOT EXISTS (
			        SELECT 1 FROM `{$prefix}addons` a
			         WHERE a.home_cfg_id = ch.home_cfg_id
			           AND a.name = '" . $db->realEscapeSingle($package['name']) . "'
			    )";
		if (!$db->query($sql)) {
			return false;
		}
		if ($package['post_script'] !== '') {
			// rows seeded earlier have no post script yet; an administrator's own script is never overwritten
			$db->query("UPDATE `{$prefix}addons` SET post_script = '" . $db->realEscapeSingle($package['post_script']) . "', description = '" . $db->realEscapeSingle($package['description']) . "'
			              WHERE name = '" . $db->realEscapeSingle($package['name']) . "' AND install_method = 'rsync' AND (post_script IS NULL OR post_script = '')");
		}
		if (!empty($package['requires'])) {
			// the relation is kept on the row by name; only filled in while still empty, so an administrator's edit is never overwritten
			$db->query("UPDATE `{$prefix}addons` SET requires_addons = '" . $db->realEscapeSingle(implode('|', $package['requires'])) . "'
			              WHERE name = '" . $db->realEscapeSingle($package['name']) . "' AND (requires_addons IS NULL OR requires_addons = '')");
		}
	}
	return true;
}

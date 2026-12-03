<?php
/*
 * Server Content type "Total Conversion".
 *
 * Installing one copies the mod's files from the files server over the game (the same rsync install as other
 * Server Content) and then moves the server onto the mod's own game XML (<base>_mod_<mod>), which carries the
 * mod's launch folder, config paths and replace texts.  The files stay installed, so a server switches between its
 * installed mods (or back to the base game) by changing only the XML: "Switch to this mod" / "Switch back".
 * Uninstall removes the record, switches back when the mod is active, and runs the content row's uninstall script
 * if the administrator wrote one; what an uninstall deletes is decided by that script, by default nothing.
 *
 * Content for a server on a conversion XML is still the base game's content, so other mods can be chosen.
 */

require_once(dirname(__FILE__) . '/../../includes/total_conversion.php');

define('SCM_CONVERSION_TYPE', 'total_conversion');

function scm_conversion_cfg_row($db, $home_cfg_id)
{
	$rows = $db->resultQuery("SELECT home_cfg_id, game_key, game_name FROM `" . DB_PREFIX . "config_homes` WHERE home_cfg_id=" . (int)$home_cfg_id . " LIMIT 1");
	return (is_array($rows) && !empty($rows)) ? $rows[0] : null;
}

function scm_conversion_cfg_row_by_key($db, $game_key)
{
	$rows = $db->resultQuery("SELECT home_cfg_id, game_key, game_name FROM `" . DB_PREFIX . "config_homes` WHERE game_key='" . $db->realEscapeSingle((string)$game_key) . "' LIMIT 1");
	return (is_array($rows) && !empty($rows)) ? $rows[0] : null;
}

/** The game config whose Server Content a server uses: the base game when the server is on a conversion XML. */
function scm_content_cfg_id($db, $home_cfg_id)
{
	$row = scm_conversion_cfg_row($db, $home_cfg_id);
	if ($row === null || !gse_is_conversion_game_key($row['game_key'])) {
		return (int)$home_cfg_id;
	}
	$base = scm_conversion_cfg_row_by_key($db, gse_conversion_base_key($row['game_key']));
	return $base === null ? (int)$home_cfg_id : (int)$base['home_cfg_id'];
}

/** The game config a Total Conversion content item moves a server onto, or null with a message. */
function scm_conversion_target_row($db, array $home_info, array $addon_info, &$message = '')
{
	$message = '';
	$parsed = scm_rsync_content_parse_source(isset($addon_info['url']) ? $addon_info['url'] : '', 'linux', $message);
	if ($parsed === null) {
		return null;
	}
	$base_id = scm_content_cfg_id($db, (int)$home_info['home_cfg_id']);
	$base = scm_conversion_cfg_row($db, $base_id);
	if ($base === null) {
		$message = 'The base game of this server could not be found.';
		return null;
	}
	$key = gse_conversion_game_key($base['game_key'], $parsed['key']);
	$target = scm_conversion_cfg_row_by_key($db, $key);
	if ($target === null) {
		$message = 'The game configuration ' . $key . ' is not imported yet. An administrator must add its XML and run Update Configurations in Game Config.';
		return null;
	}
	$target['base_cfg_id'] = $base_id;
	return $target;
}

/** An install needs the mod's game XML imported (the server is moved onto it afterwards). */
function scm_conversion_precheck($db, array $home_info, $addon_id, array $addon_info, &$message = '')
{
	return scm_conversion_target_row($db, $home_info, $addon_info, $message) !== null;
}

/**
 * Moves a server to another game config of the same family, keeping its slots, parameters and commands.
 * Each server mod entry follows the config mod with the same key, or the first mod of the new config.
 */
function scm_conversion_switch_home($db, $home_id, $to_cfg_id, &$message = '')
{
	$home_id = (int)$home_id;
	$to_cfg_id = (int)$to_cfg_id;
	$message = '';
	$home = $db->resultQuery("SELECT home_cfg_id FROM `" . DB_PREFIX . "server_homes` WHERE home_id=" . $home_id . " LIMIT 1");
	if (!is_array($home) || empty($home)) {
		$message = 'The server was not found.';
		return false;
	}
	$from_cfg_id = (int)$home[0]['home_cfg_id'];
	if ($from_cfg_id === $to_cfg_id) {
		return true;
	}
	$new_mods = $db->resultQuery("SELECT mod_cfg_id, mod_key FROM `" . DB_PREFIX . "config_mods` WHERE home_cfg_id='" . $to_cfg_id . "' ORDER BY mod_cfg_id");
	if (!is_array($new_mods) || empty($new_mods)) {
		$message = 'The new game configuration has no mods defined.';
		return false;
	}
	$old_entries = $db->resultQuery("SELECT gm.mod_id, gm.mod_cfg_id, cm.mod_key FROM `" . DB_PREFIX . "game_mods` gm
		LEFT JOIN `" . DB_PREFIX . "config_mods` cm ON cm.mod_cfg_id = gm.mod_cfg_id WHERE gm.home_id=" . $home_id);
	$old_entries = is_array($old_entries) ? $old_entries : array();
	$moved = array();
	foreach ($old_entries as $entry) {
		$new_id = (int)$new_mods[0]['mod_cfg_id'];
		foreach ($new_mods as $candidate) {
			if ($entry['mod_key'] !== null && $candidate['mod_key'] === $entry['mod_key']) {
				$new_id = (int)$candidate['mod_cfg_id'];
				break;
			}
		}
		if (!$db->query("UPDATE `" . DB_PREFIX . "game_mods` SET mod_cfg_id=" . $new_id . " WHERE mod_id=" . (int)$entry['mod_id'] . " AND home_id=" . $home_id)) {
			$message = 'The server mod could not be updated.';
			scm_conversion_restore_mods($db, $moved, $home_id);
			return false;
		}
		$moved[] = array('mod_id' => (int)$entry['mod_id'], 'mod_cfg_id' => (int)$entry['mod_cfg_id']);
	}
	if (!$db->query("UPDATE `" . DB_PREFIX . "server_homes` SET home_cfg_id=" . $to_cfg_id . " WHERE home_id=" . $home_id)) {
		$message = 'The server game configuration could not be changed.';
		scm_conversion_restore_mods($db, $moved, $home_id);
		return false;
	}
	$db->logger('total_conversion home_id=' . $home_id . ' home_cfg_id ' . $from_cfg_id . ' -> ' . $to_cfg_id);
	return true;
}

function scm_conversion_restore_mods($db, array $moved, $home_id)
{
	foreach ($moved as $entry) {
		$db->query("UPDATE `" . DB_PREFIX . "game_mods` SET mod_cfg_id=" . (int)$entry['mod_cfg_id'] . " WHERE mod_id=" . (int)$entry['mod_id'] . " AND home_id=" . (int)$home_id);
	}
}

/** After the files are copied: puts the server on the conversion config.  Safe to run again. */
function scm_conversion_apply($db, array $home_info, array $addon_info, &$message = '')
{
	$target = scm_conversion_target_row($db, $home_info, $addon_info, $message);
	if ($target === null) {
		return false;
	}
	return scm_conversion_switch_home($db, (int)$home_info['home_id'], (int)$target['home_cfg_id'], $message);
}

/** True when the server currently runs this conversion. */
function scm_conversion_is_active($db, array $home_info, array $addon_info)
{
	$msg = '';
	$target = scm_conversion_target_row($db, $home_info, $addon_info, $msg);
	return $target !== null && (int)$target['home_cfg_id'] === (int)$home_info['home_cfg_id'];
}

/** The installed-content record with its content row, for a conversion on this server, or null. */
function scm_conversion_manifest_row($db, $manifest_id, $home_id)
{
	$rows = $db->resultQuery("SELECT m.id, a.addon_id, a.addon_type, a.name, a.url, a.bot_uninstall_script
		FROM `" . DB_PREFIX . "server_content_manifest` m
		INNER JOIN `" . DB_PREFIX . "addons` a ON a.addon_id = m.addon_id
		WHERE m.id=" . (int)$manifest_id . " AND m.home_id=" . (int)$home_id . " LIMIT 1");
	if (!is_array($rows) || empty($rows) || $rows[0]['addon_type'] !== SCM_CONVERSION_TYPE) {
		return null;
	}
	return $rows[0];
}

/**
 * Buttons of the installed-content table: 'activate' (switch to this installed mod), 'deactivate' (back to the base
 * game, the mod stays installed) and 'uninstall' (remove the record; the content row's uninstall script decides what
 * is deleted).  Switching needs a stopped server.
 */
function scm_conversion_manifest_action($db, $remote, array $home_info, $manifest_id, $action, $user_id, &$message = '')
{
	$home_id = (int)$home_info['home_id'];
	$row = scm_conversion_manifest_row($db, $manifest_id, $home_id);
	if ($row === null) {
		$message = 'Installed content record was not found for this server.';
		return false;
	}
	if (!in_array($action, array('activate', 'deactivate', 'uninstall'), true)) {
		$message = 'Invalid action.';
		return false;
	}
	$active = scm_conversion_is_active($db, $home_info, $row);
	if (($action === 'activate' && !$active) || ($action === 'deactivate' && $active) || ($action === 'uninstall' && $active)) {
		if ((int)$remote->is_screen_running($home_info['home_name'], $home_id) === 1) {
			$message = 'Stop the server before switching its game configuration.';
			return false;
		}
	}
	if ($action === 'activate') {
		if ($active) {
			$message = $row['name'] . ' is already active.';
			return true;
		}
		if (!scm_conversion_apply($db, $home_info, $row, $message)) {
			return false;
		}
		$message = 'The server now starts as ' . $row['name'] . '.';
	}
	else {
		if ($active) {
			if (!scm_conversion_switch_home($db, $home_id, scm_content_cfg_id($db, (int)$home_info['home_cfg_id']), $message)) {
				return false;
			}
		}
		if ($action === 'deactivate') {
			$message = 'The server is back on the base game. ' . $row['name'] . ' stays installed.';
		}
		else {
			$script_error = '';
			if (trim((string)$row['bot_uninstall_script']) !== '' && !scm_server_bot_run_optional_script($remote, $home_info, $row['bot_uninstall_script'], $script_error)) {
				$message = $script_error !== '' ? $script_error : 'The uninstall script failed.';
				return false;
			}
			if (!$db->query("DELETE FROM `" . DB_PREFIX . "server_content_manifest` WHERE id=" . (int)$manifest_id . " AND home_id=" . $home_id)) {
				$message = 'The installed-content record could not be removed.';
				return false;
			}
			$message = $row['name'] . ' was uninstalled.';
		}
	}
	$db->logger('total_conversion_' . $action . ' home_id=' . $home_id . ' manifest_id=' . (int)$manifest_id . ' user_id=' . (int)$user_id);
	return true;
}

/** True when an installed-content record is a Total Conversion. */
function scm_conversion_is_manifest_row($db, $manifest_id, $home_id)
{
	$rows = $db->resultQuery("SELECT a.addon_type FROM `" . DB_PREFIX . "server_content_manifest` m
		INNER JOIN `" . DB_PREFIX . "addons` a ON a.addon_id = m.addon_id
		WHERE m.id=" . (int)$manifest_id . " AND m.home_id=" . (int)$home_id . " LIMIT 1");
	return is_array($rows) && !empty($rows) && $rows[0]['addon_type'] === SCM_CONVERSION_TYPE;
}

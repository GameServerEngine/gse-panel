<script type="text/javascript" src="js/modules/addonsmanager.js"></script>
<?php
/*
 *
 * GSP - Game Server Panel (a heavily customized fork of GSP maintained by WDS)
 *
 * Admin page: Server Content Manager (module: addonsmanager)
 * ─────────────────────────────────────────────────────────────────────────────
 * This page lets admins create, edit, and remove Server Content items.
 *
 * A "Server Content item" is anything that can be pushed to a game server:
 *   1. A zip/file package extracted into the server directory.
 *   2. A downloaded file placed into the server directory.
 *   3. A script-driven installer (post_script only, no download required).
 *   4. A Minecraft server jar / version switcher (future: install_method=minecraft_jar).
 *   5. A DayZ/Epoch/Arma profile copy (future: install_method=profile_copy).
 *   6. A config preset (type=config).
 *   7. A full server profile built from multiple actions (type=profile).
 *
 * DB table: DB_PREFIXaddons (unchanged for backward compatibility).
 * See SERVER_CONTENT_ROADMAP.md for the full migration plan.
 *
 */

// Central category map — defines all valid addon_type values and their labels.
require_once(dirname(__FILE__) . '/server_content_categories.php');
require_once(dirname(__FILE__) . '/server_content_helpers.php');
require_once("modules/config_games/server_config_parser.php");

function exec_module() {


	global $db;

	// Ensure Phase 2 schema is present (idempotent).
	scm_ensure_phase2_schema($db);

	// Build the complete list of allowed content types from the category map.
	// Admins can create items of any registered type; the original three types
	// (plugin, mappack, config) are always included.
	$addon_types       = get_server_content_type_keys();        // all keys
	$addon_type_labels = get_server_content_categories();       // key => label
	$install_methods   = scm_get_install_methods();             // install_method keys => labels

	if (isset($_POST['create_addon']))
	{
		$valid_install_methods = array_keys($install_methods);
		$fields['name']                = isset($_POST['name']) ? trim((string)$_POST['name']) : '';
		$fields['url']                 = isset($_POST['url']) ? trim((string)$_POST['url']) : '';
		$fields['path']                = isset($_POST['path']) ? trim((string)$_POST['path']) : '';
		$fields['addon_type']          = '';
		$posted_games = array();
		if (isset($_POST['home_cfg_ids']) && is_array($_POST['home_cfg_ids'])) {
			foreach ($_POST['home_cfg_ids'] as $g) { $g = (int)$g; if ($g > 0) { $posted_games[$g] = $g; } }
		} elseif (!empty($_POST['home_cfg_id'])) {
			$posted_games[(int)$_POST['home_cfg_id']] = (int)$_POST['home_cfg_id'];
		}
		$posted_games = array_values($posted_games);
		$fields['home_cfg_id']         = $posted_games ? $posted_games[0] : 0;
		$fields['post_script']         = isset($_POST['post_script']) ? trim((string)$_POST['post_script']) : '';
		$fields['group_id']            = isset($_POST['group_id']) ? (int)$_POST['group_id'] : 0;
		$posted_install_method         = isset($_POST['install_method']) ? $_POST['install_method'] : '';
		$fields['install_method']      = in_array($posted_install_method, $valid_install_methods) ? $posted_install_method : 'download_zip';
		$fields['content_version']     = isset($_POST['content_version'])     ? $_POST['content_version']              : '';
		$fields['requires_stop']       = !empty($_POST['requires_stop'])       ? 1 : 0;
		$fields['backup_before_install'] = !empty($_POST['backup_before_install']) ? 1 : 0;
		$fields['restart_after_install'] = !empty($_POST['restart_after_install']) ? 1 : 0;
		$fields['is_cacheable']        = !empty($_POST['is_cacheable'])        ? 1 : 0;
		$fields['description']         = isset($_POST['description'])         ? $_POST['description']                  : '';
		$fields['workshop_item_id']    = '';
		$fields['workshop_app_id']     = '';
		$fields['target_path_template']= '';
		$fields['optional_folder_name']= '';
		$fields['config_edit_rule']    = isset($_POST['config_edit_rule']) ? trim((string)$_POST['config_edit_rule']) : '';
		$fields['launch_param_additions'] = '';
		$fields['bot_working_dir']     = isset($_POST['bot_working_dir']) ? trim((string)$_POST['bot_working_dir']) : '';
		$fields['bot_executable']      = isset($_POST['bot_executable']) ? trim((string)$_POST['bot_executable']) : '';
		$fields['bot_arguments']       = isset($_POST['bot_arguments']) ? trim((string)$_POST['bot_arguments']) : '';
		$fields['bot_install_folder']  = isset($_POST['bot_install_folder']) ? trim((string)$_POST['bot_install_folder']) : '';
		$posted_os_support             = isset($_POST['bot_os_support']) ? trim((string)$_POST['bot_os_support']) : 'any';
		$fields['bot_os_support']      = in_array($posted_os_support, array('any', 'linux', 'windows'), true) ? $posted_os_support : 'any';
		$fields['bot_enable_default']  = !empty($_POST['bot_enable_default']) ? 1 : 0;
		$fields['bot_uninstall_script']= isset($_POST['bot_uninstall_script']) ? trim((string)$_POST['bot_uninstall_script']) : '';
		$fields['checksum_sha256']     = isset($_POST['checksum_sha256']) ? trim((string)$_POST['checksum_sha256']) : '';
		$fields['mod_definition']      = ($fields['install_method'] === 'mod' && isset($_POST['mod_definition'])) ? trim((string)$_POST['mod_definition']) : '';
		$req_names = array();
		if (isset($_POST['requires_addons']) && is_array($_POST['requires_addons'])) {
			foreach ($_POST['requires_addons'] as $req_name) {
				$req_name = trim(str_replace('|', ' ', (string)$req_name));
				if ($req_name !== '' && strcasecmp($req_name, $fields['name']) !== 0) { $req_names[$req_name] = $req_name; }
			}
		}
		$fields['requires_addons']     = implode('|', array_values($req_names));
		$fields['addon_type']          = scm_get_addon_type_from_install_method($fields['install_method']);
		if ($fields['install_method'] === 'server_bot') {
			$fields['post_script'] = '';
			$fields['config_edit_rule'] = '';
			$fields['requires_stop'] = 0;
			$fields['backup_before_install'] = 0;
			$fields['restart_after_install'] = 0;
			$fields['is_cacheable'] = 0;
		}

		if ($fields['name'] === '')
		{
			print_failure(get_lang("fill_the_addon_name"));
		}
		elseif (empty($fields['home_cfg_id']))
		{
			print_failure(get_lang("select_a_game_type"));
		}
		else
		{
			$validation_payload = array(
				'url' => $fields['url'],
				'path' => $fields['path'],
				'workshop_item_id' => $fields['workshop_item_id'],
				'workshop_app_id' => $fields['workshop_app_id'],
				'target_path_template' => $fields['target_path_template'],
				'post_script' => $fields['post_script'],
				'config_edit_rule' => $fields['config_edit_rule'],
				'bot_working_dir' => $fields['bot_working_dir'],
				'bot_executable' => $fields['bot_executable'],
				'bot_arguments' => $fields['bot_arguments'],
				'bot_install_folder' => $fields['bot_install_folder'],
				'bot_os_support' => $fields['bot_os_support'],
				'mod_definition' => $fields['mod_definition'],
			);
			$validation_message = '';
			if (!scm_validate_install_method_payload($fields['install_method'], $validation_payload, $validation_message))
			{
				print_failure($validation_message);
			}
			else
			{
				// One entry is kept per game. Editing updates the entry in place (its id stays the
				// same, so installed-content records keep pointing at it); every other selected game
				// gets its own copy, or an update when an entry with that name already exists for it.
				$edit_id = (isset($_POST['addon_id']) && (int)$_POST['addon_id'] > 0 && isset($_POST['edit'])) ? (int)$_POST['addon_id'] : 0;
				$edit_game = 0;
				$orig_name = $fields['name'];
				if ($edit_id > 0) {
					$er = $db->resultQuery("SELECT home_cfg_id, name FROM DB_PREFIXaddons WHERE addon_id=" . $edit_id);
					if (is_array($er) && isset($er[0])) { $edit_game = (int)$er[0]['home_cfg_id']; $orig_name = (string)$er[0]['name']; }
				}
				$mysqli = $db->getMysqli();
				$tbl = '`' . $db->getTablePrefix() . 'addons`';
				$done = 0;
				foreach ($posted_games as $game_id)
				{
					$row_fields = $fields;
					$row_fields['home_cfg_id'] = $game_id;
					$target = 0;
					if ($edit_id > 0 && $game_id === $edit_game) {
						$target = $edit_id;
					} else {
						$ex = $db->resultQuery("SELECT addon_id FROM DB_PREFIXaddons WHERE home_cfg_id=" . $game_id . " AND name IN ('" . $mysqli->real_escape_string($fields['name']) . "','" . $mysqli->real_escape_string($orig_name) . "') ORDER BY addon_id LIMIT 1");
						if (is_array($ex) && isset($ex[0])) { $target = (int)$ex[0]['addon_id']; }
					}
					if ($target > 0) {
						$sets = array();
						foreach ($row_fields as $col => $val) { $sets[] = '`' . $col . "`='" . $mysqli->real_escape_string((string)$val) . "'"; }
						if ($mysqli->query("UPDATE " . $tbl . " SET " . implode(',', $sets) . " WHERE addon_id=" . $target)) { $done++; }
					} elseif (is_numeric($db->resultInsertId('addons', $row_fields))) {
						$done++;
					}
				}
				// editing: games that were un-ticked no longer get this content
				if ($edit_id > 0 && $done > 0) {
					$keep = implode(',', array_map('intval', $posted_games));
					$mysqli->query("DELETE FROM " . $tbl . " WHERE name IN ('" . $mysqli->real_escape_string($fields['name']) . "','" . $mysqli->real_escape_string($orig_name) . "') AND home_cfg_id NOT IN (" . $keep . ")");
				}
				if ($done > 0) {
					print_success(get_lang_f("addon_has_been_created", $fields['name']) . ' (' . $done . ' game' . ($done == 1 ? '' : 's') . ')');
				}
			}
		}
	}

	echo "<h2>".get_lang('addons_manager')."</h2>";
	$name                  = isset($_POST['name'])                  ? $_POST['name']                  : "";
	$url                   = isset($_POST['url'])                   ? $_POST['url']                   : "";
	$path                  = isset($_POST['path'])                  ? $_POST['path']                  : "";
	$post_script           = isset($_POST['post_script'])           ? $_POST['post_script']           : "";
	$home_cfg_id           = isset($_POST['home_cfg_id'])           ? $_POST['home_cfg_id']           : "";
	$addon_type            = isset($_POST['addon_type'])            ? $_POST['addon_type']            : "";
	$group_id              = isset($_POST['group_id'])              ? $_POST['group_id']              : "";
	$install_method        = isset($_POST['install_method'])        ? $_POST['install_method']        : "download_zip";
	$content_version       = isset($_POST['content_version'])       ? $_POST['content_version']       : "";
	$requires_stop         = isset($_POST['requires_stop'])         ? (int)$_POST['requires_stop']    : 1;
	$backup_before_install = isset($_POST['backup_before_install']) ? (int)$_POST['backup_before_install'] : 1;
	$restart_after_install = isset($_POST['restart_after_install']) ? (int)$_POST['restart_after_install'] : 0;
	$is_cacheable          = isset($_POST['is_cacheable'])          ? (int)$_POST['is_cacheable']     : 0;
	$description           = isset($_POST['description'])           ? $_POST['description']           : "";
	$config_edit_rule      = isset($_POST['config_edit_rule'])      ? $_POST['config_edit_rule']      : "";
	$bot_working_dir       = isset($_POST['bot_working_dir'])       ? $_POST['bot_working_dir']       : "";
	$bot_executable        = isset($_POST['bot_executable'])        ? $_POST['bot_executable']        : "";
	$bot_arguments         = isset($_POST['bot_arguments'])         ? $_POST['bot_arguments']         : "";
	$bot_install_folder    = isset($_POST['bot_install_folder'])    ? $_POST['bot_install_folder']    : "";
	$bot_os_support        = isset($_POST['bot_os_support'])        ? $_POST['bot_os_support']        : "any";
	$bot_enable_default    = isset($_POST['bot_enable_default'])    ? (int)$_POST['bot_enable_default'] : 1;
	$bot_uninstall_script  = isset($_POST['bot_uninstall_script'])  ? $_POST['bot_uninstall_script']  : "";
	$checksum_sha256       = isset($_POST['checksum_sha256'])       ? $_POST['checksum_sha256']       : "";
	$mod_definition        = isset($_POST['mod_definition'])        ? $_POST['mod_definition']        : "";
	$requires_addons       = isset($_POST['requires_addons']) && is_array($_POST['requires_addons']) ? implode('|', $_POST['requires_addons']) : "";

	if (isset($_POST['addon_id']) && (int)$_POST['addon_id'] > 0 && isset($_POST['edit']))
	{
		$addons_rows = $db->resultQuery("SELECT * FROM DB_PREFIXaddons WHERE addon_id=".(int)$_POST['addon_id']);
		if (!is_array($addons_rows)) {
			$addons_rows = [];
		}
		$addon_info            = $addons_rows[0];
		$name                  = isset($addon_info['name'])                  ? $addon_info['name']                  : "";
		$url                   = isset($addon_info['url'])                   ? $addon_info['url']                   : "";
		$path                  = isset($addon_info['path'])                  ? $addon_info['path']                  : "";
		$post_script           = isset($addon_info['post_script'])           ? $addon_info['post_script']           : "";
		$home_cfg_id           = isset($addon_info['home_cfg_id'])           ? $addon_info['home_cfg_id']           : "";
		$addon_type            = scm_normalize_addon_type(isset($addon_info['addon_type']) ? $addon_info['addon_type'] : "", $install_method);
		$group_id              = isset($addon_info['group_id'])              ? $addon_info['group_id']              : "";
		$install_method        = isset($addon_info['install_method'])        ? $addon_info['install_method']        : "download_zip";
		$content_version       = isset($addon_info['content_version'])       ? $addon_info['content_version']       : "";
		$requires_stop         = isset($addon_info['requires_stop'])         ? (int)$addon_info['requires_stop']    : 1;
		$backup_before_install = isset($addon_info['backup_before_install']) ? (int)$addon_info['backup_before_install'] : 1;
		$restart_after_install = isset($addon_info['restart_after_install']) ? (int)$addon_info['restart_after_install'] : 0;
		$is_cacheable          = isset($addon_info['is_cacheable'])          ? (int)$addon_info['is_cacheable']     : 0;
		$description           = isset($addon_info['description'])           ? $addon_info['description']           : "";
		$config_edit_rule      = isset($addon_info['config_edit_rule'])      ? $addon_info['config_edit_rule']      : "";
		$bot_working_dir       = isset($addon_info['bot_working_dir'])       ? $addon_info['bot_working_dir']       : "";
		$bot_executable        = isset($addon_info['bot_executable'])        ? $addon_info['bot_executable']        : "";
		$bot_arguments         = isset($addon_info['bot_arguments'])         ? $addon_info['bot_arguments']         : "";
		$bot_install_folder    = isset($addon_info['bot_install_folder'])    ? $addon_info['bot_install_folder']    : "";
		$bot_os_support        = isset($addon_info['bot_os_support'])        ? $addon_info['bot_os_support']        : "any";
		$bot_enable_default    = isset($addon_info['bot_enable_default'])    ? (int)$addon_info['bot_enable_default'] : 1;
		$bot_uninstall_script  = isset($addon_info['bot_uninstall_script'])  ? $addon_info['bot_uninstall_script']  : "";
		$checksum_sha256       = isset($addon_info['checksum_sha256'])       ? $addon_info['checksum_sha256']       : "";
		$mod_definition        = isset($addon_info['mod_definition'])        ? (string)$addon_info['mod_definition'] : "";
		$requires_addons       = isset($addon_info['requires_addons'])       ? $addon_info['requires_addons']       : "";
	}
	?>
	<form action="" method="post">
		<table class="center">
			<tr>
				<td align="right">
					<b><?php print_lang('addon_name'); ?></b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo $name; ?>" name="name" size="85" title="<?php print_lang('addon_name_info'); ?>" />
				</td>
			</tr>
			<tr id="scm-row-install-method">
				<td align="right">
					<b><?php print_lang('content_type'); ?></b>
				</td>
				<td align="left">
					<select name="install_method" id="scm-install-method">
					<?php
					$install_help = scm_get_install_method_help_text();
					foreach ((array)$install_methods as $method_key => $method_label) {
						$sel = ($method_key == $install_method) ? 'selected="selected"' : '';
						$help = isset($install_help[$method_key]) ? $install_help[$method_key] : '';
						echo '<option value="'.htmlspecialchars($method_key).'" data-help="'.htmlspecialchars($help, ENT_QUOTES, 'UTF-8').'" '.$sel.'>'.htmlspecialchars($method_label).'</option>'."\n";
					}
					?>
					</select>
					<div id="scm-install-method-help" style="color:#666;margin-top:4px;"></div>
				</td>
			</tr>
			<tr id="scm-row-mod-definition">
				<td align="right"><b>Mod definition</b><br><small>Steps per OS: before_install, after_install,<br>after_game_update, before_uninstall, after_uninstall.<br>%GAME_ROOT% %EXE% %IP% %PORT% %HOME_NAME%</small></td>
				<td align="left">
					<select id="scm-mod-library">
						<option value="">-- start from a ready definition --</option>
<?php foreach (glob(__DIR__ . '/mod_library/*.xml') as $lib_file): ?>
						<option value="<?php echo htmlspecialchars((string)file_get_contents($lib_file), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(basename($lib_file, '.xml'), ENT_QUOTES, 'UTF-8'); ?></option>
<?php endforeach; ?>
					</select>
					<button type="button" id="scm-mod-copy-linux">Copy the Linux part to Windows</button>
					<button type="button" id="scm-mod-copy-windows">Copy the Windows part to Linux</button>
					<textarea name="mod_definition" id="scm-mod-definition" style="width:99%;height:320px;font-family:monospace;" spellcheck="false"><?php echo htmlspecialchars((string)$mod_definition, ENT_QUOTES, 'UTF-8'); ?></textarea>
					<span class="info">Checked against modules/addonsmanager/schema_mod.xml when saved. Every game file the mod replaces or edits is backed up, so Uninstall puts the game back; files listed in keep_on_update survive updates.</span>
				</td>
			</tr>
			<tr id="scm-row-rsync-folder">
				<td align="right"><b>Files server folder</b></td>
				<td align="left">
<?php
	require_once(__DIR__ . '/server_content_rsync.php');
	$rsync_options = array();
	foreach (array('mods', 'tools') as $rsync_area) {
		foreach (scm_rsync_list_folders($rsync_area) as $rsync_folder) {
			$rsync_options[SCM_RSYNC_CONTENT_PREFIX . $rsync_area . '/' . $rsync_folder . '/'] = $rsync_area . '/' . $rsync_folder;
		}
	}
	$rsync_current = rtrim((string)$url, '/') . '/';
?>
					<select id="scm-rsync-folder-select">
						<option value="">-- pick a folder from the files server --</option>
<?php foreach ($rsync_options as $rsync_url => $rsync_label): ?>
						<option value="<?php echo htmlspecialchars($rsync_url, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $rsync_url === $rsync_current ? ' selected' : ''; ?>><?php echo htmlspecialchars($rsync_label, ENT_QUOTES, 'UTF-8'); ?></option>
<?php endforeach; ?>
						<option value="__other__">Other (type the path myself)</option>
					</select>
					<br><span class="info"><?php echo empty($rsync_options) ? 'The files server could not be listed, type the path instead.' : 'Folders found on the files server. The panel adds the operating system (linux or windows) itself.'; ?></span>
				</td>
			</tr>
			<tr id="scm-row-url">
				<td align="right">
					<b><?php print_lang('url'); ?></b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo $url; ?>" name="url" size="85" title="<?php print_lang('url_info'); ?>" />
				</td>
			</tr>
			<!-- Destination path — must be relative to the game server home directory.
			     Path traversal (../) is not allowed; the agent enforces this. -->
			<tr id="scm-row-path">
				<td align="right">
					<b id="scm-path-label"><?php print_lang('path'); ?></b>
					</td>
					<td align="left">
					<input type="text" value="<?php echo $path; ?>" name="path" size="85" title="<?php print_lang('path_info'); ?>" />
				</td>
			</tr>
			<tr id="scm-row-post-script">
				<td align="right">
					<b>Post-Install Script / Action</b><br>
					<u><?php print_lang('replacements'); ?></u><br>
					%home_path%<br>
					%home_name%<br>
					%control_password%<br>
					%max_players%<br>
					%ip%<br>
					%port%<br>
					%query_port%<br>
					%incremental%<br>
				</td>
				<td align="left">
					<textarea name="post_script" style="width:99%;height:175px;" title="<?php print_lang('post-script_info'); ?>" ><?php echo strip_real_escape_string($post_script); ?></textarea>
				</td>
			</tr>
			<tr id="scm-row-config-edit-rule">
				<td align="right">
					<b><?php print_lang('config_edit_rule'); ?></b>
				</td>
				<td align="left">
					<textarea name="config_edit_rule" style="width:99%;height:90px;" placeholder="Text/rules to append or apply to the target config."><?php echo htmlspecialchars($config_edit_rule, ENT_QUOTES, 'UTF-8'); ?></textarea>
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Server Bot Install Folder</b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo htmlspecialchars($bot_install_folder, ENT_QUOTES, 'UTF-8'); ?>" name="bot_install_folder" size="85" placeholder="bec, dzsa, ., or {SERVER_ROOT}/bots/name" />
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Server Bot Working Directory</b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo htmlspecialchars($bot_working_dir, ENT_QUOTES, 'UTF-8'); ?>" name="bot_working_dir" size="85" placeholder="/home/gameserver/server/bec or C:\GSE\Servers\server\bec" />
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Server Bot Executable / Command</b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo htmlspecialchars($bot_executable, ENT_QUOTES, 'UTF-8'); ?>" name="bot_executable" size="85" placeholder="bec.exe, ./bot, /usr/bin/python3" />
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Server Bot Arguments</b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo htmlspecialchars($bot_arguments, ENT_QUOTES, 'UTF-8'); ?>" name="bot_arguments" size="85" placeholder="Optional arguments passed by the agent parser" />
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Server Bot OS Support</b>
				</td>
				<td align="left">
					<select name="bot_os_support">
						<option value="any" <?php echo $bot_os_support === 'any' ? 'selected="selected"' : ''; ?>>Any</option>
						<option value="linux" <?php echo $bot_os_support === 'linux' ? 'selected="selected"' : ''; ?>>Linux</option>
						<option value="windows" <?php echo $bot_os_support === 'windows' ? 'selected="selected"' : ''; ?>>Windows</option>
					</select>
					&nbsp;
					<label>
						<input type="checkbox" name="bot_enable_default" value="1" <?php echo $bot_enable_default ? 'checked' : ''; ?> />
						Enable after install
					</label>
				</td>
			</tr>
			<tr>
				<td align="right" style="vertical-align:top;">
					<b>Requires</b>
				</td>
				<td align="left">
<?php
					$req_selected = array_filter(explode('|', (string)$requires_addons), 'strlen');
					$req_choices = array();
					$req_rows = $db->resultQuery("SELECT DISTINCT name FROM DB_PREFIXaddons ORDER BY name");
					if (is_array($req_rows)) { foreach ($req_rows as $req_row) { if ($req_row['name'] !== $name) { $req_choices[$req_row['name']] = true; } } }
					foreach ($req_selected as $req_name) { $req_choices[$req_name] = true; }
?>
					<select name="requires_addons[]" multiple size="5" style="min-width:320px;">
<?php foreach (array_keys($req_choices) as $req_name): ?>
						<option value="<?php echo htmlspecialchars($req_name, ENT_QUOTES, 'UTF-8'); ?>"<?php echo in_array($req_name, $req_selected, true) ? ' selected' : ''; ?>><?php echo htmlspecialchars($req_name, ENT_QUOTES, 'UTF-8'); ?></option>
<?php endforeach; ?>
					</select>
					<br><span class="info">Other content of the same game that must be installed with this one (for example Combined Operations for DayZ). The shop adds it automatically when this item is chosen. Ctrl/Cmd-click to pick several.</span>
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Checksum SHA-256</b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo htmlspecialchars($checksum_sha256, ENT_QUOTES, 'UTF-8'); ?>" name="checksum_sha256" size="85" placeholder="Optional provenance/checksum value" />
				</td>
			</tr>
			<tr class="scm-row-server-bot">
				<td align="right">
					<b>Uninstall Script / Action</b>
				</td>
				<td align="left">
					<textarea name="bot_uninstall_script" style="width:99%;height:80px;" placeholder="Optional admin-defined cleanup. Leave blank for DB-only uninstall."><?php echo htmlspecialchars($bot_uninstall_script, ENT_QUOTES, 'UTF-8'); ?></textarea>
				</td>
			</tr>
			<tr>
				<td align="right">
					<b><?php print_lang('select_game_type'); ?></b>
				</td>
				<td align="left">
<?php
		$game_cfgs = $db->getGameCfgs();
		if (!is_array($game_cfgs)) { $game_cfgs = []; }
		usort($game_cfgs, function($a, $b) { return strcasecmp($a['game_name'], $b['game_name']); });
		$picked_games = array();
		if (isset($_POST['home_cfg_ids']) && is_array($_POST['home_cfg_ids'])) {
			foreach ($_POST['home_cfg_ids'] as $g) { $picked_games[(int)$g] = true; }
		} elseif ($home_cfg_id !== '' && (int)$home_cfg_id > 0) {
			$picked_games[(int)$home_cfg_id] = true;
			if (isset($_POST['edit']) && $name !== '') {
				$same = $db->resultQuery("SELECT home_cfg_id FROM DB_PREFIXaddons WHERE name='" . $db->getMysqli()->real_escape_string($name) . "'");
				if (is_array($same)) { foreach ($same as $sr) { $picked_games[(int)$sr['home_cfg_id']] = true; } }
			}
		}
		?>
				<input type="text" id="scmGameFilter" placeholder="Type to find a game..." style="width:99%;margin-bottom:4px" />
				<select name="home_cfg_ids[]" id="scmGames" multiple="multiple" size="12" style="width:99%">
		<?php
		foreach ($game_cfgs as $row)
		{
			$sel = isset($picked_games[(int)$row['home_cfg_id']]) ? ' selected="selected"' : '';
			echo '<option value="' . (int)$row['home_cfg_id'] . '"' . $sel . '>' . htmlspecialchars($row['game_name']) . ' (' . htmlspecialchars($row['game_key']) . ")</option>\n";
		}
		?>
				</select>
				<div><small>Ctrl/Cmd-click to pick several games. This content is offered only for the games ticked here (for example Arma 2 OA and Arma 3). Un-ticking a game when you edit removes this content from that game. Selected games always stay in the list while you filter.</small>
				<a href="#" onclick="var s=document.getElementById('scmGames');for(var i=0;i<s.options.length;i++){s.options[i].selected=true;}return false;">Select all shown</a></div>
				<script>
				(function(){var s=document.getElementById('scmGames'),f=document.getElementById('scmGameFilter');if(!s||!f)return;var all=Array.prototype.slice.call(s.options);
				f.addEventListener('input',function(){var q=f.value.toLowerCase();while(s.firstChild){s.removeChild(s.firstChild);}
				all.forEach(function(o){if(o.selected||o.text.toLowerCase().indexOf(q)>-1){s.appendChild(o);}});});})();
				</script>
				
				</td>
			</tr>
			<tr>
				<td align="right">
					<b><?php print_lang('show_to_group'); ?></b>
				</td>
				<td align="left">
				<select name='group_id'>
				<option value="0"><?php print_lang('all_groups'); ?></option>
		<?php
		$groups = $db->getGroupList();
		if (!is_array($groups)) {
			$groups = [];
		}
		foreach ((array)$groups as $group)
		{
			$selected = (isset($group_id) AND $group['group_id'] == $group_id) ? 'selected=selected' : '';
			echo "<option value='".$group['group_id']."' $selected>".$group['group_name']."</option>\n";
		}
		?>
				</select>
				</td>
			</tr>
			<tr>
				<td align="right">
					<b>Content Version</b>
				</td>
				<td align="left">
					<input type="text" value="<?php echo htmlspecialchars($content_version, ENT_QUOTES, 'UTF-8'); ?>" name="content_version" size="40" placeholder="e.g. 1.21.1 or 2024-05-01" />
					<small style="color:#666;"> Optional version tag shown in the installed-content list.</small>
				</td>
			</tr>
			<tr>
				<td align="right">
					<b>Description</b>
				</td>
				<td align="left">
					<textarea name="description" style="width:99%;height:60px;" placeholder="Short description shown to users."><?php echo htmlspecialchars($description, ENT_QUOTES, 'UTF-8'); ?></textarea>
				</td>
			</tr>
			<tr>
				<td align="right">
					<b>Behaviour Options</b>
				</td>
				<td align="left">
					<label>
						<input type="checkbox" name="requires_stop" value="1" <?php echo $requires_stop       ? 'checked' : ''; ?> />
						Stop server before installing
					</label>
					&nbsp;&nbsp;
					<label>
						<input type="checkbox" name="backup_before_install" value="1" <?php echo $backup_before_install ? 'checked' : ''; ?> />
						Backup target path before installing
					</label>
					&nbsp;&nbsp;
					<label>
						<input type="checkbox" name="restart_after_install" value="1" <?php echo $restart_after_install ? 'checked' : ''; ?> />
						Restart server after successful install
					</label>
				</td>
			</tr>
			<tr>
				<td align="right">
					<b>Content Reuse</b>
				</td>
				<td align="left">
					<label>
						<input type="checkbox" name="is_cacheable" value="1" <?php echo $is_cacheable ? 'checked' : ''; ?> />
						Mark as cacheable / reusable
					</label>
					<small style="color:#666;">
						Only check this for public, non-sensitive content (maps, mods, jars).
						<strong>Never</strong> check for configs, saves, credentials, or user-edited files.
						Caching only activates when the <em>Server Content Cache Mode</em> panel
						setting (in Panel Settings) is set to something other than <em>Disabled</em>.
					</small>
				</td>
			</tr>
			<tr>
				<td colspan="2" align="center">
				<?php
				if (isset($_POST['addon_id']) && isset($_POST['edit']))
				{
					echo '<input type="hidden" name="addon_id" value="'.$_POST['addon_id'].'" >';
					echo '<input type="hidden" name="edit" value="'.$_POST['edit'].'" >';
					?>
					<button name="create_addon" type="submit">
					<?php print_lang('edit_addon'); ?>
					</button>
				<?php
				}
				else
				{
				?>
					<button name="create_addon" type="submit">
					<?php print_lang('create_addon'); ?>
					</button>
				<?php
				}
				?>
				</td>
			</tr>
		</table>
	</form>
	<br>
	<h2><?php print_lang('addons_db'); ?></h2>
	<table class="center">
		<tr>
			<td align="center">
				<form name="remove" action="" method="get">
				<input name="m" type="hidden" value="addonsmanager"/>
				<input name="p" type="hidden" value="addons_manager"/>
				<b><?php print_lang('game'); ?></b> <select name='home_cfg_id'>
				<option value=''>All games</option>
				<?php
				$filter_games = (array)$game_cfgs;
				usort($filter_games, function($a, $b) { return strcasecmp($a['game_name'], $b['game_name']); });
				foreach ($filter_games as $row)
				{
					$selected = (isset($_GET['home_cfg_id']) AND $row['home_cfg_id'] == $_GET['home_cfg_id']) ? " selected='selected'" : "";
					echo "<option value='" . (int)$row['home_cfg_id'] . "'" . $selected . ">" . htmlspecialchars($row['game_name']) . "</option>\n";
				}
				?>
				</select>
				<b><?php print_lang('type'); ?></b>
				<select name="addon_type">
				<?php
					$option = '';

					foreach ((array)$addon_type_labels as $k => $label) {
						$option .= '<option';

						if (isset($_GET['addon_type']) && $_GET['addon_type'] == $k) {
							$option .= ' selected';
						}

						$option .= ' value="'. htmlspecialchars($k) .'">'.htmlspecialchars($label).'</option>';
					}

					echo $option;
				?>

				</select>
				<b><?php print_lang('group'); ?></b>
				<select name='group_id'>
				<option value="0"><?php print_lang('all_groups'); ?></option>
				<?php
				foreach ((array)$groups as $group)
				{
					$selected = (isset($_GET['group_id']) AND $group['group_id'] == $_GET['group_id']) ? 'selected=selected' : '';
					echo "<option value='".$group['group_id']."' $selected>".$group['group_name']."</option>\n";
				}
				?>
				</select>
				<button name="show" type="submit">
				<?php print_lang('show'); ?>
				</button>
			</td>
		</tr>
		<tr>
			<td>
				<input name="show_game" type="submit" value="<?php print_lang('show_addons_for_selected_game'); ?>"/>
				<input name="show_type" type="submit" value="<?php print_lang('show_addons_for_selected_type'); ?>"/>
				<input name="show_group" type="submit" value="<?php print_lang('show_addons_for_selected_group'); ?>"/>
				<input name="show_all" type="submit" value="<?php print_lang('show_all_addons'); ?>"/>
			</td>
		</tr>
	</form>
	</table>
	<?php
	if (isset($_POST['addon_id']) && (int)$_POST['addon_id'] > 0 && isset($_POST['remove']))
	{
		if (!$db->query("DELETE FROM DB_PREFIXaddons WHERE addon_id=" . (int)$_POST['addon_id']))
			print_lang('can_not_remove_addon');
	}

	$home_cfg_id = !empty($_GET['home_cfg_id']) && (int)$_GET['home_cfg_id'] > 0 ? (int)$_GET['home_cfg_id'] : 0;
	$addon_type  = !empty($_GET['addon_type']) && in_array($_GET['addon_type'], $addon_types) ? $_GET['addon_type'] : "";
	$group_id    = isset($_GET['group_id']) && is_numeric($_GET['group_id']) ? (int)$_GET['group_id'] : 0;

	if ( isset($_GET['show']) )
	{
		$result = $db->resultQuery("SELECT DISTINCT addon_id, name, game_name, url, path, group_id FROM DB_PREFIXaddons NATURAL JOIN DB_PREFIXconfig_homes WHERE addon_type='".$addon_type."' AND home_cfg_id=".$home_cfg_id);
	}
	elseif ( isset($_GET['show_all']) )
	{
		$result = $db->resultQuery("SELECT DISTINCT addon_id, name, game_name, url, path, group_id FROM DB_PREFIXaddons NATURAL JOIN DB_PREFIXconfig_homes");
	}
	elseif ( isset($_GET['show_type']))
	{
		$result = $db->resultQuery("SELECT DISTINCT addon_id, name, game_name, url, path, group_id FROM DB_PREFIXaddons NATURAL JOIN DB_PREFIXconfig_homes WHERE addon_type='".$addon_type."'");
	}
	elseif ( isset($_GET['show_game']))
	{
		$result = $db->resultQuery("SELECT DISTINCT addon_id, name, game_name, url, path, group_id FROM DB_PREFIXaddons NATURAL JOIN DB_PREFIXconfig_homes WHERE home_cfg_id=".$home_cfg_id);
	}
	elseif ( isset($_GET['show_group']))
	{
		$group_id = $group_id == '0' ? $group_id." OR group_id IS NULL" : $group_id;
		$result = $db->resultQuery("SELECT DISTINCT addon_id, name, game_name, url, path, group_id FROM DB_PREFIXaddons NATURAL JOIN DB_PREFIXconfig_homes WHERE group_id=".$group_id);
	}
	if (isset($result) && !is_array($result)) {
		$result = [];
	}
	?>
	<table class="center">
	<?php
	$group_names = array();
	foreach ((array)$groups as $group)
		$group_names[$group['group_id']] = $group['group_name'];

	if (isset($result) and is_array($result) and (is_array($result) ? count((array)$result) : 0) > 0)
	{
		foreach ((array)$result as $row)
		{
		?>
		<tr>
		<form action="" method="post">
		 <td class='left'>
		  <b><?php echo $row['game_name']; ?></b>
		 </td>
		 <td>
		  <?php echo $row['name'];?>
		 </td>
		 <td>
		  <?php echo "[".get_lang('group').": ". (isset($group_names[$row['group_id']])?$group_names[$row['group_id']]:get_lang('all_groups')) ."]";?>
		 </td>
		 <td>
		  <input name="addon_id" type="hidden" value="<?php echo $row['addon_id'];?>"/>
		  <input name="edit" type="submit" value="<?php print_lang('edit_addon'); ?>"/>
		  <input name="remove" type="submit" value="<?php print_lang('remove_addon'); ?>"/>
		 </td>
		</form>
		</tr>
		<?php
		}
	}
	?>
	</table>
	<?php
}
?>

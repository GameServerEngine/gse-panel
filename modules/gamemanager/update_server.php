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

require_once("includes/lib_remote.php");
require_once("modules/config_games/server_config_parser.php");
require_once("modules/gamemanager/update_actions.php");
require_once("includes/installation_state.php");

// The update options shown before a SteamCMD update. Submitting them starts the update.
function update_screen_version_form(array $options, $selected, $home_id, $mod_id)
{
	echo "<form method='get' action=''>";
	foreach (array('m' => 'gamemanager', 'p' => 'update', 'update' => 'update', 'home_id' => $home_id, 'mod_id' => $mod_id) as $name => $value) {
		echo "<input type='hidden' name='" . $name . "' value='" . htmlentities((string)$value, ENT_QUOTES) . "'>";
	}
	// A saved version that Steam does not list was typed by hand, so it goes back in the text box.
	$typed = isset($options[$selected]) ? '' : $selected;
	echo "<p><label>" . get_lang('game_version') . ": <select name='steam_branch'>";
	foreach ($options as $name => $label) {
		echo "<option value='" . htmlentities((string)$name, ENT_QUOTES) . "'" . ((string)$name === $selected ? " selected" : "") . ">" . htmlentities($label) . "</option>";
	}
	echo "</select></label></p>";
	echo "<p><label>" . get_lang('game_version_other') . ": <input type='text' name='steam_branch_other' maxlength='64' value='" . htmlentities($typed, ENT_QUOTES) . "'></label></p>";
	echo "<p><label><input type='checkbox' name='steam_validate' value='1'> " . get_lang('game_version_validate') . "</label></p>";
	echo "<p class='note'>" . get_lang('game_version_warning') . "</p>";
	echo "<p><input type='submit' value='" . get_lang('update_server') . "'></p></form>";
}

// The lines under the heading of the update screen: method, phase, progress and failure reason.
function update_screen_details($state, array $status, $installer)
{
	$record = $status['record'];
	$html = "<p class='note'>" . get_lang('install_method') . ": " . htmlentities(installation_method_label($installer)) . "</p>\n";
	if (!$status['found']) {
		return $html;
	}
	$html .= "<p class='note'>" . get_lang('install_phase') . ": " . htmlentities((string)($record['phase'] ?? '')) . " (" . htmlentities((string)$status['state']) . ")";
	if (($record['progress_percent'] ?? '') !== '') {
		$html .= " &nbsp; " . get_lang('install_progress') . ": " . intval($record['progress_percent']) . "%";
	}
	$html .= "</p>\n";
	if (installation_state_is_failure($status['state']) && ($record['error_message'] ?? '') !== '') {
		$html .= "<p class='note'>" . get_lang('install_failure_reason') . ": " . htmlentities((string)($record['error_code'] ?? '') . ' ' . $record['error_message']) . "</p>\n";
	}
	return $html;
}

// Prints the result line for a finished state. Completed is only ever said for a completed record.
function update_screen_outcome($state)
{
	if ($state === 'completed') {
		print_success(get_lang("update_completed"));
		return;
	}
	$messages = array('failed' => 'install_failed', 'cancelled' => 'install_cancelled', 'interrupted' => 'install_interrupted', 'ended_unverified' => 'install_ended_unverified');
	print_failure(get_lang($messages[$state]));
}

// Cancels the rsync job of the home (installation_cancel), or the old screen update for other installers.
function update_screen_cancel($remote, $home_id, $is_rsync)
{
	if (!$is_rsync) {
		$remote->stop_update($home_id);
		return print_success("Update stopped.");
	}
	$reply = $remote->installation_cancel($home_id);
	if (!empty($reply['success'])) {
		return print_success(get_lang('install_cancel_requested'));
	}
	return print_failure(sprintf(get_lang('install_cancel_failed'), htmlentities((string)($reply['message'] ?? $reply['status'] ?? ''))));
}

function exec_module() {

	global $db;
	global $view;

	$home_id = isset($_REQUEST['home_id']) ? $_REQUEST['home_id'] : "";
	$mod_id = isset($_REQUEST['mod_id']) ? $_REQUEST['mod_id'] : "";

	$isAdmin = $db->isAdmin( $_SESSION['user_id'] );
	if($isAdmin)
		$home_info = $db->getGameHome($home_id);
	else
		$home_info = $db->getUserGameHome($_SESSION['user_id'],$home_id);

	if ( $home_info === FALSE || preg_match("/u/",$home_info['access_rights']) != 1 )
	{
		print_failure( get_lang("no_rights") );
		echo "<table class='center'><tr><td><a href='?m=gamemanager&amp;p=game_monitor&amp;home_id=".$home_info['home_id']."'><< ". get_lang("back") ."</a></td></tr></table>";
		return;
	}

	$home_id = $home_info['home_id'];

	echo "<h2>Updating game server <em>".htmlentities($home_info['home_name'])."</em></h2>";

	$remote = new RemoteLibrary($home_info['agent_ip'],$home_info['agent_port'],$home_info['encryption_key'], $home_info['timeout']);
	$host_stat = $remote->status_chk();
	if( $host_stat === 0 )
	{
		print_failure( get_lang("agent_offline") );
		$view->refresh("?m=gamemanager&amp;p=update&amp;update=".$_GET['update']."&amp;home_id=$home_id&amp;mod_id=$mod_id",5);
		return;
	}

	// The game XML is read for the operating system of the agent, as the controller does.
	$os_error = '';
	$agent_os = gamemanager_agent_os($remote, $home_info, $os_error);
	if ($agent_os === '')
	{
		print_failure(htmlentities($os_error));
		return;
	}
	$server_xml = read_server_config(SERVER_CONFIG_LOCATION."/".$home_info['home_cfg_file'], $agent_os);
	$installer = strtolower(trim((string)$server_xml->installer));
	$is_rsync = ($installer === 'rsync');

	if ( $remote->is_screen_running(SCREEN_TYPE_HOME,$home_id) == 1 )
	{
		print_failure( get_lang("server_running_cant_update") );
		echo create_back_button("gamemanager");
		return;
	}

	$log_txt = '';
	$update_active = $remote->get_log(SCREEN_TYPE_UPDATE,
		// Note exec location should not be added here as the log is in root where steam is executed.
		$home_id,clean_path($home_info['home_path']),
		$log_txt);

	$modkey = $home_info['mods'][$mod_id]['mod_key'];
	$mod_xml = xml_get_mod($server_xml, $modkey);

	if (!$mod_xml)
	{
		print_failure(get_lang_f('mod_key_not_found_from_xml',$modkey));
		return;
	}

	// A Steam game with more than one version asks which one before the update starts.
	if ($_GET['update'] == 'update' && $update_active != 1 && $installer === 'steamcmd' && empty($_REQUEST['master_server_home_id']))
	{
		$options = steam_branch_options(steam_branches_fetch((string)$mod_xml->installer_name), get_lang('game_version_latest'));
		if ($options)
		{
			if (!isset($_GET['steam_branch']))
			{
				$selected = steam_branch_selected($home_info['mods'][$mod_id], isset($mod_xml->betaname) ? (string)$mod_xml->betaname : '');
				update_screen_version_form($options, $selected === '' ? 'public' : $selected, $home_id, $mod_id);
				echo create_back_button("gamemanager");
				return;
			}
			$branch = steam_branch_requested($options, $_GET['steam_branch'], $_GET['steam_branch_other'] ?? '');
			if ($branch === '' || !$db->setGameModSteamBranch($mod_id, $home_id, $branch))
			{
				print_failure(get_lang('game_version_not_saved'));
				echo create_back_button("gamemanager");
				return;
			}
			$home_info['mods'][$mod_id]['steam_branch'] = $branch;
		}
	}

	// Start update. The controller decides the installer from the game XML.
	if ($_GET['update'] == 'update' && $update_active != 1)
	{
		$start_result = gamemanager_trigger_update_install(
			$db,
			$home_info,
			intval($mod_id),
			array(
				'master_server_home_id' => isset($_REQUEST['master_server_home_id']) ? intval($_REQUEST['master_server_home_id']) : 0,
				'settings' => $db->getSettings(),
				'install_mode' => 'update',
				'steam_mode' => empty($_GET['steam_validate']) ? '' : 'validate',
			)
		);
		$mod_id = intval($start_result['mod_id'] ?? $mod_id);
		if (empty($start_result['ok'])) {
			print_failure(!empty($start_result['message']) ? htmlentities($start_result['message']) : get_lang("failed_to_start_steam_update"));
			return;
		}
		if (!empty($start_result['started'])) {
			print_success(get_lang("update_started"));
		} else {
			print_success(get_lang("update_completed"));
			$view->refresh("?m=gamemanager&amp;p=game_monitor&amp;home_id=$home_id", 3);
			return;
		}
	}
	// Refresh update page.
	else
	{
		if(isset($_POST['sgc']))
		{
			// Steam Guard is a SteamCMD feature only.
			$remote->send_steam_guard_code($home_id, $_POST['sgc']);
			return;
		}
		if ( isset( $_POST['stop_update_x'] ) )
		{
			update_screen_cancel($remote, $home_id, $is_rsync);
			$view->refresh("?m=gamemanager&amp;p=update&amp;update=refresh&amp;home_id=$home_id&amp;mod_id=$mod_id", 2);
			return;
		}
		$status = $is_rsync ? installation_status_for_home($remote, $home_id) : array('found' => false, 'state' => '', 'record' => array(), 'error' => '');
		$state = installation_screen_state($status, $update_active == 1);
		echo update_screen_details($state, $status, $installer);
		if ($state === 'running')
		{
			echo "<p class='note'>". get_lang("update_in_progress") ."</p>\n";
			echo "<form method=POST><input type='image' name='stop_update' onsubmit='submit-form();' src='modules/administration/images/remove.gif'>". get_lang($is_rsync ? "install_cancel" : "stop_update") ."</input></form>";
		}
		else
		{
			$view->refresh("{CURRENT_PAGE}", 60);
			update_screen_outcome($state);
			echo "<table class='center'><tr><td><a href='?m=gamemanager&amp;p=game_monitor&amp;home_id=".$home_info['home_id']."'><< ". get_lang("back") ."</a></td></tr></table>";
		}
		if ($status['found'] && isset($status['record']['log_tail']))
			$log_txt = (string)$status['record']['log_tail'];
		if (empty($log_txt))
			$log_txt = get_lang("not_available");

		echo "<pre>".htmlentities($log_txt)."</pre>\n<script type=\"text/javascript\" src=\"js/modules/gamemanager_update.js\"></script>\n<div id='dialog' ></div>\n";
		if(preg_match('/Two-factor code:$/m', $log_txt) and !isset($_GET['get_sgc']))
		{
			$view->refresh("?m=gamemanager&amp;p=update&amp;update=refresh&amp;home_id=$home_id&amp;mod_id=$mod_id&amp;get_sgc=show", 0);
			return;
		}
		if(isset($_GET['get_sgc']) && $_GET['get_sgc'] == 'show')
			return;
		if ( $state !== 'running' )
			return;
	}
	echo "<p><a href=\"?m=gamemanager&amp;p=update&amp;update=refresh&amp;home_id=$home_id&amp;mod_id=$mod_id\">";
	echo get_lang($is_rsync ? "refresh_install_status" : "refresh_steam_status") ."</a></p>";
	$view->refresh("?m=gamemanager&amp;p=update&amp;update=refresh&amp;home_id=$home_id&amp;mod_id=$mod_id",5);
	return;
}
?>

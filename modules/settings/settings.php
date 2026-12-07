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

/*
 * Saves an uploaded panel logo to images/logo.png. PNG only, 2 MB max.
 * Leaves the current logo alone when no file was chosen.
 */
function settings_save_panel_logo()
{
	if (!isset($_FILES['panel_logo']) || $_FILES['panel_logo']['error'] === UPLOAD_ERR_NO_FILE) {
		return;
	}
	$file = $_FILES['panel_logo'];
	if ($file['error'] !== UPLOAD_ERR_OK) {
		echo "<div class='error'>Logo not saved: the upload failed.</div>";
		return;
	}
	if ($file['size'] > 2 * 1024 * 1024) {
		echo "<div class='error'>Logo not saved: the file is larger than 2 MB.</div>";
		return;
	}
	$info = @getimagesize($file['tmp_name']);
	if ($info === false || $info[2] !== IMAGETYPE_PNG) {
		echo "<div class='error'>Logo not saved: the file must be a PNG.</div>";
		return;
	}
	if (!move_uploaded_file($file['tmp_name'], 'images/logo.png')) {
		echo "<div class='error'>Logo not saved: images/logo.png could not be written.</div>";
		return;
	}
	echo "<div class='success'>Logo saved.</div>";
}

/*
 * Logo size as a percentage of the logo's normal size. 100 is the default.
 * Kept between 10 and 300 so the logo cannot vanish or fill the page.
 */
function settings_logo_size($value)
{
	if (!is_numeric($value)) {
		return 100;
	}
	return max(10, min(300, (int)round((float)$value)));
}

function exec_module()
{
	require_once('includes/form_table_class.php');
	require_once('includes/mail_setup.php');
	global $db,$view;
	if (!function_exists('settings_port_block_size')) {
		function settings_port_block_size($value)
		{
			$value = intval($value);
			return ($value >= 1 && $value <= 1000) ? $value : 100;
		}
	}

	$csrf_refused = false;
	$mail_notice = null;
	if ( isset($_POST['send_test_mail']) )
	{
		$mail_notice = panel_csrf_ok()
			? panel_mail_send_test($db, trim((string)($_POST['test_mail_to'] ?? '')))
			: array(false, 'Your session expired. Reload the page and try again.');
	}
	elseif ( isset($_REQUEST['update_settings']) && !panel_csrf_ok() )
	{
		// Settings change only from this page's own form (POST with the session token).
		$csrf_refused = true;
	}
	elseif ( isset($_REQUEST['update_settings']) )
	{
		// The port decides the encryption when it is a standard one: 465 is SSL, 587 is TLS.
		$secure = panel_smtp_secure_for_port($_POST['smtp_port'] ?? '', (string)($_POST['smtp_secure'] ?? ''));
		$ssl = $secure === 'ssl' ? 1 : 0;
		$tls = $secure === 'tls' ? 1 : 0;
		// Secret fields are not printed into the page; left empty, they keep the saved value.
		$saved = (array)$db->getSettings();
		foreach (array('smtp_passw', 'steam_pass', 'recaptcha_secret_key') as $secret_field) {
			if (!isset($_REQUEST[$secret_field]) || $_REQUEST[$secret_field] === '') {
				$_REQUEST[$secret_field] = $saved[$secret_field] ?? '';
			}
		}
		settings_save_panel_logo();
		$settings = array("panel_name" => $_REQUEST['panel_name'],
			"header_code" => $_REQUEST['header_code'],
			"maintenance_mode" => $_REQUEST['maintenance_mode'],
			"maintenance_title" => $_REQUEST['maintenance_title'],
			"maintenance_message" => $_REQUEST['maintenance_message'],
			"panel_language" => $_REQUEST['panel_language'],
			"time_zone" => $_REQUEST['time_zone'],
			"charset" => $_REQUEST['charset'],
			"page_auto_refresh" => $_REQUEST['page_auto_refresh'],
			"smtp_server" => $_REQUEST['smtp_server'],
			"smtp_port" => $_REQUEST['smtp_port'],
			"smtp_login" => $_REQUEST['smtp_login'],
			"smtp_passw" => $_REQUEST['smtp_passw'],
			"smtp_ssl" => $ssl,
			"smtp_tls" => $tls,
			"panel_email_address" => $_REQUEST['panel_email_address'],
			"feed_enable" => $_REQUEST['feed_enable'],
			"feed_url" => $_REQUEST['feed_url'],
			"game_query_enabled" => ($_REQUEST['game_query_enabled'] ?? '0') == '1' ? '1' : '0',
			"query_cache_life" => $_REQUEST['query_cache_life'],
			"query_num_servers_stop" => $_REQUEST['query_num_servers_stop'],
			"steam_user" => $_REQUEST['steam_user'],
			"steam_pass" => $_REQUEST['steam_pass'],
			"steam_guard" => $_REQUEST['steam_guard'],
			"editable_email" => $_REQUEST['editable_email'],
			"old_dashboard_behavior" => $_REQUEST['old_dashboard_behavior'],
			"support_widget_title" => $_REQUEST['support_widget_title'],
			"support_widget_content" => $_REQUEST['support_widget_content'],
			"support_widget_link" => $_REQUEST['support_widget_link'],
			"check_expiry_by" => $_REQUEST['check_expiry_by'],
			"administration_menu" => ($_REQUEST['administration_menu'] ?? 'page') == 'dropdown' ? 'dropdown' : 'page',
			"recaptcha_site_key" => $_REQUEST['recaptcha_site_key'],
			"recaptcha_secret_key" => $_REQUEST['recaptcha_secret_key'],
			"recaptcha_use_login" => $_REQUEST['recaptcha_use_login'],
			"login_attempts_before_banned" => $_REQUEST['login_attempts_before_banned'],
			"custom_github_update_username" => $_REQUEST['custom_github_update_username'],
			"show_server_id_game_monitor" => $_REQUEST['show_server_id_game_monitor'],
			"default_game_server_home_path_prefix" => $_REQUEST['default_game_server_home_path_prefix'],
			"port_block_size" => settings_port_block_size($_REQUEST['port_block_size'] ?? 100),
			"panel_logo_size" => settings_logo_size($_REQUEST['panel_logo_size'] ?? 100),
			"ntfy_base_url" => rtrim(trim((string)($_REQUEST['ntfy_base_url'] ?? '')), '/'),
			"panel_show_site_name" => (int)!empty($_REQUEST['panel_show_site_name']),
			"use_authorized_hosts" => $_REQUEST['use_authorized_hosts'],
			"allow_setting_cpu_affinity" => $_REQUEST['allow_setting_cpu_affinity'],
			"regex_invalid_file_name_chars" => addslashes($_REQUEST['regex_invalid_file_name_chars']),
			"login_ban_time" => $_REQUEST['login_ban_time'],
			"demo_login_user" => trim((string)($_REQUEST['demo_login_user'] ?? '')),
			// Discord Integration
			"discord_invite_url"     => $_REQUEST['discord_invite_url'],
			"discord_webhook_main"   => $_REQUEST['discord_webhook_main'],
			"discord_webhook_admin"  => $_REQUEST['discord_webhook_admin'],
			// Debug
			"debug_level"            => $_REQUEST['debug_level'] ?? '1',
			// Server Content
			"server_content_cache_mode" => $_REQUEST['server_content_cache_mode'] ?? 'disabled',
		);

		$db->setSettings($settings);

		if(array_key_exists("reset_game_server_order", (array)$_REQUEST) && $_REQUEST["reset_game_server_order"] == 1){
			$db->resetGameServerOrder();
		}

		echo "<h2>".get_lang('settings')."</h2>";
		print_success(get_lang('settings_updated'));
		$view->refresh("?m=settings");
		return;
	}

	function formatOffset($offset) {
		$hours = $offset / 3600;
		$remainder = $offset % 3600;
		$sign = $hours > 0 ? '+' : '-';
		$hour = (int) abs($hours);
		$minutes = (int) abs($remainder / 60);

		if ($hour == 0 AND $minutes == 0) {
			$sign = ' ';
		}
		return $sign . str_pad($hour, 2, '0', STR_PAD_LEFT) .':'. str_pad($minutes,2, '0');
	}

	$utc = new DateTimeZone('UTC');
	$dt = new DateTime('now', $utc);

	foreach(DateTimeZone::listIdentifiers() as $tz) {
		$current_tz = new DateTimeZone($tz);
		$offset =  $current_tz->getOffset($dt);
		$transition =  $current_tz->getTransitions($dt->getTimestamp(), $dt->getTimestamp());
		$abbr = $transition[0]['abbr'];
		$zones["$tz"] = $tz . '[' . $abbr . ' ' . formatOffset($offset) . ']';
	}

	$row = $db->getSettings();

	echo "<h2>".get_lang('settings')."</h2>";
	echo "<p><a href='?m=settings&amp;p=security'>Security check</a>: what protects this panel and what still needs doing.</p>";

	if(@$row['use_authorized_hosts']){
		echo "<h4><a href='?m=settings&p=api_hosts'>".get_lang('setup_api_authorized_hosts')."</a></h4>";
	}

	$ft = new FormTable();
	if ($csrf_refused) {
		print_failure('Settings were not saved: your session expired. Please save again.');
	}
	if ($mail_notice !== null) {
		$mail_notice[0] ? print_success(htmlspecialchars($mail_notice[1])) : print_failure(htmlspecialchars($mail_notice[1]));
	}
	$ft->start_form("?m=settings", "post", "autocomplete=\"off\" enctype=\"multipart/form-data\"");
	$ft->add_field_hidden('panel_csrf', panel_csrf_token());
	$ft->start_table();
	$ft->add_field('string','panel_name',@$row['panel_name']);
	$logo_preview = is_file('images/logo.png') ? "<img src='images/logo.png?v=" . filemtime('images/logo.png') . "' style='max-height:64px;background:#222;padding:4px;'>" : '';
	$ft->add_custom_field('panel_logo', "<input type='file' name='panel_logo' id='panel_logo' accept='image/png'> " . $logo_preview);
	$ft->add_field('on_off','panel_show_site_name', $row['panel_show_site_name'] ?? 1);
	$ft->add_field('string','panel_logo_size',settings_logo_size($row['panel_logo_size'] ?? 100), 8, "inputmode='numeric'");
	$ft->add_field('string','ntfy_base_url',@$row['ntfy_base_url'], 50);
	$locale_files = makefilelist("lang/", ".|..|.svn", true, "folders");
	$locale_files = array('' => "-") + $locale_files;
	$ft->add_custom_field('panel_language',
		create_drop_box_from_array($locale_files,"panel_language",@$row['panel_language']));
	$zones = array('' => "-") + $zones;
	$ft->add_custom_field('time_zone',
		create_drop_box_from_array($zones,"time_zone",@$row['time_zone'],false));
	$ft->add_field('string','charset',@$row['charset']);
	$ft->add_field('text','header_code',@$row['header_code'], 38);
	$ft->add_field('on_off','maintenance_mode',@$row['maintenance_mode']);
	$ft->add_field('string','maintenance_title',@$row['maintenance_title']);
	$ft->add_field('text','maintenance_message',@$row['maintenance_message'], 38);
	$ft->add_field('on_off','page_auto_refresh',@$row['page_auto_refresh']);
	$ft->add_field('string','panel_email_address',@$row['panel_email_address']);
	$ft->add_field('string','smtp_server',@$row['smtp_server']);
	$ft->add_field('string','smtp_port',@$row['smtp_port']);
	$ssl = (isset($row['smtp_ssl']) and $row['smtp_ssl'] == 1) ? "checked='checked'" : "";
	$tls = (isset($row['smtp_tls']) and $row['smtp_tls'] == 1) ? "checked='checked'" : "";
	$no = (!isset($row['smtp_ssl']) or $row['smtp_ssl'] == 0 AND !isset($row['smtp_tls']) or ( isset($row['smtp_tls']) and $row['smtp_tls'] == 0)) ? "checked='checked'" : "";
	$ft->add_custom_field('smtp_secure','<input type=radio name=smtp_secure value=0 '.$no.
										'>'.get_lang('no').'&nbsp;&nbsp;<input type=radio name=smtp_secure value=ssl '.$ssl.
										'>SSL&nbsp;&nbsp;<input  type=radio name=smtp_secure value=tls '.$tls.'>TLS');
	$ft->add_field('string','smtp_login',@$row['smtp_login']);
	$ft->add_field('password','smtp_passw','', 50, empty($row['smtp_passw']) ? '' : 'placeholder="saved (leave empty to keep)"');
	$ft->add_field('on_off','feed_enable',@$row['feed_enable']);
	$ft->add_field('string','feed_url',@$row['feed_url']);
		 $query_cache_life = (isset($row['query_cache_life']) and $row['query_cache_life'] != "" )? $row['query_cache_life'] : "30";
	// A missing setting means off, so no migration is needed.
	$ft->add_field('on_off','game_query_enabled',@$row['game_query_enabled'] ?: '0');
	$ft->add_field('string','query_cache_life',$query_cache_life);
	$query_num_servers_stop = (isset($row['query_num_servers_stop']) and $row['query_num_servers_stop'] != "" )? $row['query_num_servers_stop'] : "15";
	$ft->add_field('string','query_num_servers_stop',$query_num_servers_stop);
	$ft->add_field('string','steam_user',@$row['steam_user']);
	$ft->add_field('password','steam_pass','', 50, empty($row['steam_pass']) ? '' : 'placeholder="saved (leave empty to keep)"');
	$ft->add_field('password','steam_guard',@$row['steam_guard']);
		 $mail_setting = isset($row['editable_email']) ? $row['editable_email'] : "1";
	$ft->add_field('on_off','editable_email',$mail_setting);
	$ft->add_field('on_off','old_dashboard_behavior',@$row['old_dashboard_behavior']);
	$ft->add_field('string','support_widget_title',@$row['support_widget_title']);
	$ft->add_field('text','support_widget_content',@$row['support_widget_content'], 38);
	$ft->add_field('string','support_widget_link',@$row['support_widget_link']);
	$ft->add_custom_field('check_expiry_by',
		create_drop_box_from_array(array('once_logged_in' => get_lang('once_logged_in'), 'cron_job' => get_lang('cron_job')),"check_expiry_by",@$row['check_expiry_by'],false));
	// Missing setting means "page", so no migration is needed.
	$ft->add_custom_field('administration_menu',
		create_drop_box_from_array(array('page' => get_lang('administration_menu_page'), 'dropdown' => get_lang('administration_menu_dropdown')),"administration_menu",@$row['administration_menu'] ?: 'page',false));
	$ft->add_field('string','recaptcha_site_key',@$row['recaptcha_site_key']);
	$ft->add_field('password','recaptcha_secret_key','', 50, empty($row['recaptcha_secret_key']) ? '' : 'placeholder="saved (leave empty to keep)"');
	$ft->add_field('on_off','recaptcha_use_login',@$row['recaptcha_use_login']);

	$login_attempts_before_banned = (isset($row['login_attempts_before_banned']) and $row['login_attempts_before_banned'] != "" and is_numeric($row['login_attempts_before_banned']))? $row['login_attempts_before_banned'] : "6";
	$ft->add_field('string','login_attempts_before_banned',$login_attempts_before_banned);
	$ft->add_field('string','login_ban_time', array_key_exists("login_ban_time", (array)$row) && !empty($row["login_ban_time"]) && is_numeric($row["login_ban_time"]) ? $row["login_ban_time"] : '');
	$ft->add_field('string','demo_login_user',@$row['demo_login_user']);

	$ft->add_field('string','custom_github_update_username',@$row['custom_github_update_username']);

	$ft->add_field('on_off','show_server_id_game_monitor',@$row['show_server_id_game_monitor']);

	$ft->add_field('string','default_game_server_home_path_prefix',@$row['default_game_server_home_path_prefix']);
	$ft->add_field('string','port_block_size',settings_port_block_size($row['port_block_size'] ?? 100), 8, "inputmode='numeric'");

	// Use authorized hosts for API - this should be disabled by default since using the KEY alone should be secure enough
	$ft->add_field('on_off','use_authorized_hosts',@$row['use_authorized_hosts']);

	// Allow setting the cpu affinity for game servers
	$ft->add_field('on_off','allow_setting_cpu_affinity',@$row['allow_setting_cpu_affinity']);

	// Add regex setting for file manager
	$ft->add_field('string','regex_invalid_file_name_chars',(@empty($row['regex_invalid_file_name_chars']) ? htmlentities('/[\^\$\*\+\?\(\)\[\{\\\\\\|\]!@#%&=~`,\\\'<>"}\s]/i', ENT_COMPAT | ENT_HTML401 | ENT_QUOTES) : htmlentities(@$row['regex_invalid_file_name_chars'], ENT_COMPAT | ENT_HTML401 | ENT_QUOTES)));

	// Discord Integration
	$ft->add_field('string','discord_invite_url',@$row['discord_invite_url']);
	$ft->add_field('string','discord_webhook_main',@$row['discord_webhook_main']);
	$ft->add_field('string','discord_webhook_admin',@$row['discord_webhook_admin']);

	// Debug level
	$debug_level_options = array(
		'0' => get_lang('debug_off'),
		'1' => get_lang('debug_fatal_only'),
		'2' => get_lang('debug_errors_warnings'),
		'3' => get_lang('debug_all'),
	);
	$ft->add_custom_field('debug_level',
		create_drop_box_from_array($debug_level_options, 'debug_level', @$row['debug_level'] ?? '1', false));

	// Server Content cache mode
	// Controls whether the agent may copy cacheable content from other servers
	// or a shared cache instead of always re-downloading from the source.
	// Default: disabled (safest – no copying of any content between servers).
	// See addonsmanager/SERVER_CONTENT_ROADMAP.md for full description.
	$cache_mode_options = array(
		'disabled'                => 'Disabled (always install from source — default)',
		'search_existing_servers' => 'Search existing servers (copy cacheable content from local game-server folders)',
		'shared_cache'            => 'Shared cache (store and reuse cacheable content in a shared cache folder)',
		'shared_cache_and_search' => 'Shared cache + search existing servers',
	);
	$current_cache_mode = isset($row['server_content_cache_mode']) && array_key_exists($row['server_content_cache_mode'], $cache_mode_options)
		? $row['server_content_cache_mode'] : 'disabled';
	$ft->add_custom_field('server_content_cache_mode',
		create_drop_box_from_array($cache_mode_options, 'server_content_cache_mode', $current_cache_mode, false));

	// Add option to reset game server order to default
	$ft->add_field('checkbox','reset_game_server_order','0');

	$ft->end_table();
	$ft->add_button("submit","update_settings",get_lang('update_settings'));
	$ft->end_form();

	// Test the saved mail settings (save first). A first success also turns on store email verification.
	$last_ok = (int)($row['mail_test_ok_at'] ?? 0);
	echo "<h3>Test email</h3><form method='post' action='?m=settings'>"
		. "<input type='hidden' name='panel_csrf' value='" . htmlspecialchars(panel_csrf_token(), ENT_QUOTES) . "'>"
		. "<input type='email' name='test_mail_to' required size='40' value='" . htmlspecialchars((string)($row['panel_email_address'] ?? ''), ENT_QUOTES) . "'> "
		. "<button type='submit' name='send_test_mail' value='1'>Send test email</button> "
		. ($last_ok > 0 ? "<small>Last successful test: " . date('Y-m-d H:i', $last_ok) . "</small>"
			: (!empty($row['mail_test_error']) ? "<small>Last test failed: " . htmlspecialchars((string)$row['mail_test_error']) . "</small>" : "<small>Mail has not been tested yet.</small>"))
		. "</form>";
}
?>

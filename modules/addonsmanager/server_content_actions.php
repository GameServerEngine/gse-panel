<?php
/*
 *
 * GSP - Server Content scheduler action hooks (addonsmanager)
 *
 */

require_once("includes/lib_remote.php");
require_once("includes/lifecycle_contract_helpers.php");
require_once("modules/config_games/server_config_parser.php");
require_once(dirname(__FILE__) . '/server_content_helpers.php');

function server_content_get_home_info($home_id)
{
	global $db;
	$home_id = (int)$home_id;
	if ($home_id <= 0) {
		return false;
	}
	return $db->getGameHome($home_id);
}

function server_content_collect_manifest_addon_rows($db, $home_id)
{
	$rows = $db->resultQuery(
		"SELECT m.addon_id, m.install_method, m.content_version, m.install_state, a.name, a.url
		   FROM `".DB_PREFIX."server_content_manifest` m
		   LEFT JOIN `".DB_PREFIX."addons` a ON a.addon_id = m.addon_id
		  WHERE m.home_id=".(int)$home_id."
		    AND m.install_state <> 'uninstalled'
		  ORDER BY m.updated_at DESC, m.installed_at DESC"
	);
	return is_array($rows) ? $rows : array();
}

function server_content_create_remote(array $home_info)
{
	return new RemoteLibrary(
		$home_info['agent_ip'],
		$home_info['agent_port'],
		$home_info['encryption_key'],
		$home_info['timeout']
	);
}

function server_content_result($status, $message, array $details = array())
{
	return array(
		'status' => (string)$status,
		'success' => ((string)$status === 'success' || (string)$status === 'no_updates' || (string)$status === 'restart_required'),
		'message' => (string)$message,
		'details' => $details,
	);
}

function server_content_record_installed_content_state(array $home_info, array $state)
{
	$home_path = rtrim(clean_path((string)$home_info['home_path']), '/');
	$file_path = clean_path($home_path . '/server_content/installed_content.json');
	if (!scm_path_is_under_home($home_path, $file_path)) {
		return false;
	}
	$json = json_encode($state);
	if ($json === false) {
		return false;
	}
	$remote = server_content_create_remote($home_info);
	$remote->exec("mkdir -p " . escapeshellarg(dirname($file_path)));
	return ((int)$remote->remote_writefile($file_path, $json) === 1);
}

function server_content_log_action($home_id, $action, $status, $message = '', $details = array())
{
	global $db;
	$payload = array(
		'home_id' => (int)$home_id,
		'action' => (string)$action,
		'status' => (string)$status,
		'message' => (string)$message,
		'details' => $details,
	);
	$db->logger("server_content_action " . json_encode($payload));
	return true;
}

function server_content_build_manifest($home_id, $content_type, $action, $items = array(), $options = array())
{
	$home_info = server_content_get_home_info($home_id);
	if ($home_info === false) {
		return false;
	}
	$home_path = rtrim(clean_path((string)$home_info['home_path']), '/');
	$manifest_dir = clean_path($home_path . '/server_content/manifests');
	$file_stub = preg_replace('/[^a-z0-9_\-]+/i', '_', (string)$content_type . '_' . (string)$action);
	if ($file_stub === '' || $file_stub === null) {
		$file_stub = 'manifest';
	}
	$manifest_path = clean_path($manifest_dir . '/' . $file_stub . '_' . date('Ymd_His') . '_' . mt_rand(1000, 9999) . '.json');
	if (!scm_path_is_under_home($home_path, $manifest_path)) {
		return false;
	}
	$manifest = array(
		'manifest_version' => 1,
		'home_id' => (int)$home_info['home_id'],
		'home_cfg_id' => (int)$home_info['home_cfg_id'],
		'remote_server_id' => (int)$home_info['remote_server_id'],
		'content_type' => (string)$content_type,
		'action' => (string)$action,
		'items' => is_array($items) ? array_values($items) : array(),
		'options' => is_array($options) ? $options : array(),
		'generated_at' => date('Y-m-d H:i:s'),
	);
	$manifest_json = json_encode($manifest);
	if ($manifest_json === false) {
		return false;
	}
	$remote = server_content_create_remote($home_info);
	$remote->exec("mkdir -p " . escapeshellarg($manifest_dir));
	if ((int)$remote->remote_writefile($manifest_path, $manifest_json) !== 1) {
		return false;
	}
	return $manifest_path;
}

function server_content_check_updates($home_id, $options = array())
{
	$options['check_only'] = true;
	return server_content_install_updates($home_id, $options);
}

/**
 * Starts the Install again for one installed add-on: the same agent call the Install page makes
 * (start_rsync_install_v2), so the files are copied over the game again.
 * Returns an empty string when the install was started, otherwise the reason it was not.
 */
function server_content_reinstall_addon($remote, array $home_info, array $row)
{
	if ($row['install_method'] !== 'rsync') {
		return 'only Files Server Content (rsync) can be updated here';
	}
	if (trim((string)$row['post_script']) !== '') {
		return 'it has a post script, update it from the Server Content page';
	}
	$os = scm_is_windows_home($home_info) ? 'windows' : 'linux';
	$message = '';
	$parsed = scm_rsync_content_parse_source($row['url'], $os, $message);
	if ($parsed === null || $parsed['area'] === 'tools') {
		return ($parsed === null) ? $message : 'tools cannot be installed on the server yet';
	}
	$outcome = $remote->start_rsync_install_v2($home_info['home_id'], $home_info['home_path'], $parsed['key'], $parsed['source'], '', '', '', '', '', '', 'update');
	return ($outcome === 'accepted') ? '' : 'the agent did not start it (' . $outcome . ')';
}

function server_content_install_updates($home_id, $options = array())
{
	global $db;
	$home_info = server_content_get_home_info($home_id);
	if ($home_info === false) {
		return server_content_result('failed', 'Invalid server home.');
	}
	scm_ensure_phase2_schema($db);

	$check_only = !empty($options['check_only']);
	$update_action = $check_only ? 'check_updates' : 'update';
	$manifest_rows = server_content_collect_manifest_addon_rows($db, (int)$home_info['home_id']);
	if (empty($manifest_rows)) {
		server_content_record_installed_content_state($home_info, array(
			'home_id' => (int)$home_info['home_id'],
			'last_action' => 'no_updates',
			'last_updated_at' => date('Y-m-d H:i:s'),
		));
		return server_content_result('no_updates', 'No installed server content records were found for this home.', array(
			'home_id' => (int)$home_info['home_id'],
		));
	}
	if ($check_only) {
		return server_content_result('success', 'Server content update check completed.', array('manifest_rows' => count($manifest_rows)));
	}

	$remote = server_content_create_remote($home_info);
	if ($remote->status_chk() !== 1) {
		return server_content_result('failed', 'Agent is offline.', array('remote_server_id' => (int)$home_info['remote_server_id']));
	}
	$started = array();
	$skipped = array();
	foreach ($manifest_rows as $row) {
		$reason = server_content_reinstall_addon($remote, $home_info, $row);
		if ($reason === '') {
			$started[] = (string)$row['name'];
		} else {
			$skipped[(string)$row['name']] = $reason;
		}
	}
	server_content_record_installed_content_state($home_info, array(
		'home_id' => (int)$home_info['home_id'],
		'last_action' => $update_action,
		'last_result' => empty($started) ? 'nothing_started' : 'started',
		'last_updated_at' => date('Y-m-d H:i:s'),
	));
	if (empty($started)) {
		return server_content_result('failed', 'No server content update was started.', array('skipped' => $skipped));
	}
	return server_content_result('success', 'Server content updates were started.', array('started' => $started, 'skipped' => $skipped));
}

function server_content_home_is_running(array $home_info)
{
	$remote = server_content_create_remote($home_info);
	return ($remote->is_screen_running(SCREEN_TYPE_HOME, $home_info['home_id']) == 1);
}

function server_content_install_updates_if_stopped($home_id, $options = array())
{
	$home_info = server_content_get_home_info($home_id);
	if ($home_info === false) {
		return server_content_result('failed', 'Invalid server home.');
	}
	if (server_content_home_is_running($home_info)) {
		return server_content_result('restart_required', 'Server is running; update skipped until server is stopped.', array(
			'home_id' => (int)$home_info['home_id'],
		));
	}
	return server_content_install_updates($home_id, $options);
}

function server_content_install_updates_next_restart($home_id, $options = array())
{
	$home_info = server_content_get_home_info($home_id);
	if ($home_info === false) {
		return server_content_result('failed', 'Invalid server home.');
	}
	$options['queued_for_restart'] = true;
	$manifest_path = server_content_build_manifest($home_info['home_id'], 'server_content', 'install_next_restart', array(), $options);
	if ($manifest_path === false) {
		return server_content_result('failed', 'Failed to queue update manifest for next restart.');
	}
	server_content_record_installed_content_state($home_info, array(
		'home_id' => (int)$home_info['home_id'],
		'last_action' => 'install_next_restart',
		'last_result' => 'queued',
		'queued_manifest' => $manifest_path,
		'last_updated_at' => date('Y-m-d H:i:s'),
	));
	return server_content_result('restart_required', 'Server content updates were queued for next restart.', array(
		'manifest_path' => $manifest_path,
	));
}

function server_content_restart_home($home_id, $options = array())
{
	global $db, $user_info;
	$home_info = server_content_get_home_info($home_id);
	if ($home_info === false) {
		return server_content_result('failed', 'Invalid server home.');
	}
	$server_xml = read_server_config(SERVER_CONFIG_LOCATION . "/" . $home_info['home_cfg_file'], os_for_install_row($home_info));
	if ($server_xml === false) {
		return server_content_result('failed', 'Could not load server XML for restart.');
	}
	$path_error = '';
	$home_info = with_game_root($home_info, $server_xml, $path_error);
	if ($home_info === false) {
		return server_content_result('failed', 'Invalid game directory for restart: ' . $path_error);
	}
	$remote = server_content_create_remote($home_info);
	$host_stat = $remote->status_chk();
	if ($host_stat !== 1) {
		return server_content_result('failed', 'Agent is offline; cannot restart server.');
	}

	$ip_ports = $db->getHomeIpPorts($home_info['home_id']);
	if (!is_array($ip_ports) || !isset($ip_ports[0])) {
		return server_content_result('failed', 'No IP/port mapping found for server restart.');
	}
	$ip = $ip_ports[0]['ip'];
	$port = (int)$ip_ports[0]['port'];

	$mod_id = key($home_info['mods']);
	require_once("includes/launch_profiles.php");
	$launch = launch_prepare_saved($db, $remote, $server_xml, $home_info, $mod_id);
	if ($launch['profile'] === null) {
		return server_content_result('restart_required', 'Update completed but automatic restart failed: ' . $launch['error']);
	}
	$start_cmd = get_start_cmd($user_info, $remote, $server_xml, $home_info, $mod_id, $ip, $port, $db);
	if ($start_cmd === false) {
		return server_content_result('failed', 'Invalid game directory for restart.');
	}
	$preStart = isset($server_xml->pre_start) ? trim((string)$server_xml->pre_start) : "";
	$envVars = isset($server_xml->environment_variables) ? trim((string)$server_xml->environment_variables) : "";
	launch_apply_to_start($launch['profile'], $start_cmd, $preStart, $envVars);
	$replace_text_results = array();

	$delay = isset($options['restart_delay_seconds']) ? (int)$options['restart_delay_seconds'] : 0;
	if ($delay > 0) {
		if ($delay > 300) {
			$delay = 300;
		}
		sleep($delay);
	}
	$restart_reason = (isset($options['triggered_by']) && $options['triggered_by'] === 'scheduler') ? 'scheduled_restart' : 'panel_restart';

	$lifecycle_payload = lifecycle_start_payload($db, $remote, $home_info, $server_xml, $mod_id, $ip, $port, $start_cmd, $preStart, $envVars, $replace_text_results, $restart_reason, launch_agent_value($launch['profile']));
	if (isset($lifecycle_payload['error'])) {
		return server_content_result('restart_required', 'Update completed but automatic restart failed: ' . $lifecycle_payload['error']);
	}

	$restart_result = $remote->remote_restart_server_result(
		$home_info['home_id'],
		$ip,
		$port,
		$server_xml->control_protocol,
		$home_info['control_password'],
		$server_xml->control_protocol_type,
		$home_info['home_path'],
		$server_xml->server_exec_name,
		clean_path((string)$server_xml->exe_location),
		$start_cmd,
		$home_info['mods'][$mod_id]['cpu_affinity'],
		$home_info['mods'][$mod_id]['nice'],
		$preStart,
		$envVars,
		$server_xml->game_key,
		(isset($server_xml->console_log) ? $server_xml->console_log : ""),
		$restart_reason,
		$lifecycle_payload,
		launch_agent_value($launch['profile']),
		$launch['locked']
	);
	$remote_retval = isset($restart_result['raw_response']) ? $restart_result['raw_response'] : (!empty($restart_result['success']) ? 1 : 0);
	if (empty($restart_result['success'])) {
		return server_content_result('restart_required', 'Update completed but automatic restart failed.', array(
			'restart_status' => $remote_retval,
			'restart_result' => $restart_result,
		));
	}
	return server_content_result('success', 'Update completed and server restart was triggered.', array(
		'restart_status' => $remote_retval,
	));
}

function server_content_install_updates_and_restart($home_id, $options = array())
{
	$install_result = server_content_install_updates($home_id, $options);
	if (empty($install_result['success']) || $install_result['status'] === 'failed') {
		return $install_result;
	}
	$restart_result = server_content_restart_home($home_id, $options);
	$install_result['details']['restart'] = $restart_result;
	if ($restart_result['status'] === 'success') {
		$install_result['status'] = 'success';
		$install_result['message'] = 'Server content updates installed and server restart requested.';
		return $install_result;
	}
	$install_result['status'] = 'restart_required';
	$install_result['success'] = true;
	$install_result['message'] = 'Server content updates installed; restart is still required.';
	return $install_result;
}

function server_content_run_scheduled_action($home_id, $action, $options = array())
{
	$home_id = (int)$home_id;
	$action = trim((string)$action);
	if ($home_id <= 0) {
		return server_content_result('failed', 'Invalid server home id.');
	}
	$handlers = array(
		'server_content_check_updates' => 'server_content_check_updates',
		'server_content_install_updates_if_stopped' => 'server_content_install_updates_if_stopped',
		'server_content_install_updates_next_restart' => 'server_content_install_updates_next_restart',
		'server_content_install_updates_now' => 'server_content_install_updates',
		'server_content_install_updates_and_restart' => 'server_content_install_updates_and_restart',
		'server_content_update_all' => 'server_content_install_updates',
		'server_content_notify_updates_only' => 'server_content_check_updates',
		'server_content_backup_before_update' => 'server_content_install_updates',
	);
	if (!isset($handlers[$action]) || !function_exists($handlers[$action])) {
		$result = server_content_result('failed', 'Unsupported scheduled server content action.', array(
			'action' => $action,
		));
		server_content_log_action($home_id, $action, $result['status'], $result['message'], $result['details']);
		return $result;
	}

	if ($action === 'server_content_backup_before_update') {
		$options['backup_before_update'] = true;
	}
	if ($action === 'server_content_install_updates_and_restart') {
		$options['safe_restart'] = true;
	}
	if ($action === 'server_content_notify_updates_only') {
		$options['notify_only'] = true;
		$options['check_only'] = true;
	}

	server_content_log_action($home_id, $action, 'started', 'Scheduled action started.', $options);
	$handler = $handlers[$action];
	$result = $handler($home_id, $options);
	server_content_log_action($home_id, $action, $result['status'], $result['message'], $result['details']);
	return $result;
}

<?php
/*
 * Stopping a game server before work on its files (restore, game switch).
 * No output: callers show their own message.
 */
require_once(dirname(__DIR__, 2) . '/includes/lib_remote.php');
require_once(dirname(__DIR__) . '/config_games/server_config_parser.php');
require_once(__DIR__ . '/home_handling_functions.php');

// Stops the game server if it runs and checks that it stopped. Returns array(ok, message).
function home_maintenance_stop($db, $home_id)
{
	$home_info = $db->getGameHome((int)$home_id);
	if (empty($home_info))
		return array(FALSE, 'The game server was not found.');
	$server_xml = read_server_config(SERVER_CONFIG_LOCATION . '/' . $home_info['home_cfg_file'], os_for_install_row($home_info));
	if (!$server_xml)
		return array(FALSE, 'The game configuration could not be read.');
	$path_error = '';
	$rooted = with_game_root($home_info, $server_xml, $path_error);
	if ($rooted === FALSE)
		return array(FALSE, 'The game folder is not valid. ' . $path_error);

	$ip_ports = $db->getHomeIpPorts($home_info['home_id']);
	if (!is_array($ip_ports) || empty($ip_ports))
		return array(TRUE, 'The game server has no address, so it is not running.');
	$ip = $ip_ports[0]['ip'];
	$port = $ip_ports[0]['port'];

	$remote = new RemoteLibrary($home_info['agent_ip'], $home_info['agent_port'], $home_info['encryption_key'], $home_info['timeout']);
	if ($remote->status_chk() !== 1)
		return array(FALSE, 'The game server machine is offline.');
	$status = get_agent_server_status($remote, $server_xml, $home_info['home_id'], $ip, $port);
	if (!is_agent_status_active($status))
		return array(TRUE, 'The game server was already stopped.');

	$result = lifecycle_remote_stop_verified($remote, $server_xml, $rooted, $ip, $port,
		$rooted['control_password'], $server_xml->control_protocol_type);
	if (empty($result['success']))
		$result = lifecycle_remote_stop_verified($remote, $server_xml, $rooted, $ip, $port,
			$rooted['control_password'], $server_xml->control_protocol_type, TRUE);
	if (empty($result['success']))
		return array(FALSE, 'The game server could not be stopped.');
	$db->logger('Stopped game server for maintenance. HOME ID:' . (int)$home_id);
	return array(TRUE, 'The game server was stopped.');
}

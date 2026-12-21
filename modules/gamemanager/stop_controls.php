<?php
/*
 * Stop is always offered and always sent to the agent (docs/STOP_ALWAYS_AVAILABLE.md).
 *
 * These functions build the control boxes and the state label for one server in the
 * Game Monitor. They only build HTML. Rights are checked by the pages that run the action.
 */

// True when the agent says a process, a session or tracked PIDs of this server are still alive.
function monitor_processes_alive($agent_status)
{
	if (!is_array($agent_status))
		return false;
	foreach (array('process_running', 'session_running') as $key)
	{
		if (!empty($agent_status[$key]))
			return true;
	}
	if (!empty($agent_status['pid']) && (int)$agent_status['pid'] > 0)
		return true;
	foreach (array('port_owners', 'remaining_pids', 'surviving_pids') as $key)
	{
		if (!empty($agent_status[$key]))
			return true;
	}
	return false;
}

// Text for a server that is not online: STOPPED, FAILED, CRASHED or UNKNOWN.
// When processes are still alive the text says so, so the owner knows Stop is needed.
function monitor_offline_label($agent_status)
{
	$state = strtoupper((string)(is_array($agent_status) ? ($agent_status['status'] ?? '') : ''));
	if ($state === '' || $state === 'UNKNOWN')
		$label = 'UNKNOWN';
	elseif ($state === 'FAILED' || $state === 'CRASHED')
		$label = $state;
	else
		$label = 'STOPPED';
	if (monitor_processes_alive($agent_status))
		$label .= ' (processes still running)';
	return $label;
}

// One radio box of the Game Monitor list. The value is "<action>-<home>-<mod>-<ip>-<port>".
function monitor_action_box($action, $server_home, $image, $label)
{
	$home_id = (int)$server_home['home_id'];
	$value = $action . '-' . $home_id . '-' . $server_home['mod_id'] . '-' . $server_home['ip'] . '-' . $server_home['port'];
	$class = 'action-' . $action . $home_id;
	return '<div id="server_icon" class="' . $class . '" ><div>' .
		'<input id="action-' . $action . '" class="' . $class . '" name="action-' . $home_id . '" value="' . htmlentities($value) . '" type="radio">' .
		'<img style="border:0;height:15px;" src="' . check_theme_image($image) . '"/></div><div>&nbsp;' . $label . '</div></div>';
}

// The Stop box. In a failed or stuck state it is marked so it stands out.
function monitor_stop_box($server_home, $prominent)
{
	$box = monitor_action_box('stop', $server_home, 'images/stop.png', get_lang('stop_server'));
	if ($prominent)
		$box = '<div class="stop-prominent" style="font-weight:bold;border:1px solid #d1242f;padding:2px;margin:2px 0;">' . $box . '</div>';
	return $box;
}

// Force Stop is its own action ("force_stop"). The list sends it like Stop.
function monitor_force_stop_box($server_home)
{
	return monitor_action_box('force_stop', $server_home, 'images/stop.png', get_lang('force_stop_server'));
}

// All boxes for one server, for the state the agent reports.
// Stop and Force Stop are in every state. Start only when the game is not online.
// Restart is kept where it was (online, starting) and is also offered when the game failed or processes are alive.
function monitor_control_boxes($server_home, $agent_kind, $agent_status, $update_in_progress)
{
	$alive = monitor_processes_alive($agent_status);
	$state = strtoupper((string)(is_array($agent_status) ? ($agent_status['status'] ?? '') : ''));
	$failed = in_array($state, array('FAILED', 'CRASHED'), true);
	$not_online = $agent_kind !== 'online';
	$html = '';
	if ($not_online)
	{
		if ($agent_kind === 'starting')
			$html .= '';
		elseif ($update_in_progress)
			$html .= '<div id="server_icon" class="action-start' . (int)$server_home['home_id'] . '" >&nbsp;' . get_lang('update_in_progress') . '</div>';
		else
			$html .= monitor_action_box('start', $server_home, 'images/start.png', get_lang('start_server'));
	}
	$html .= monitor_stop_box($server_home, $not_online && ($failed || $alive));
	if (!$not_online || $agent_kind === 'starting' || $failed || $alive)
		$html .= monitor_action_box('restart', $server_home, 'images/restart.png', get_lang('restart_server'));
	$html .= monitor_force_stop_box($server_home);
	return $html;
}

// Link target of the Stop page for the single server view.
function monitor_stop_url($page, $home_id, $mod_id, $ip, $port)
{
	return '?m=gamemanager&amp;p=' . $page . '&amp;home_id=' . (int)$home_id . '&amp;mod_id=' . (int)$mod_id .
		'&amp;ip=' . rawurlencode($ip) . '&amp;port=' . (int)$port;
}

// Force Stop as a small POST form with a confirmation (the stop page reads force=1).
function monitor_force_stop_form($home_id, $mod_id, $ip, $port)
{
	$action = '?m=gamemanager&amp;p=stop';
	return "<form method='post' action='" . $action . "' style='display:inline;' onsubmit=\"return confirm('" .
		htmlspecialchars(addslashes(get_lang('force_stop_confirm')), ENT_QUOTES) . "');\">" .
		"<input type='hidden' name='home_id' value='" . (int)$home_id . "' />" .
		"<input type='hidden' name='mod_id' value='" . (int)$mod_id . "' />" .
		"<input type='hidden' name='ip' value='" . htmlentities($ip, ENT_QUOTES) . "' />" .
		"<input type='hidden' name='port' value='" . (int)$port . "' />" .
		"<input type='hidden' name='force' value='1' />" .
		"<button type='submit'>" . htmlentities(get_lang('force_stop_server')) . "</button></form>";
}

// The single server view: Restart/Stop/Force Stop in every state. Start is on the start page.
function monitor_single_controls($home_id, $mod_id, $ip, $port, $agent_kind, $agent_status)
{
	$cell = "<td style='border:0;text-align:center;background:transparent'>";
	$alive = monitor_processes_alive($agent_status);
	$state = strtoupper((string)(is_array($agent_status) ? ($agent_status['status'] ?? '') : ''));
	$failed = in_array($state, array('FAILED', 'CRASHED'), true);
	$html = "<table class='srvctrl'><tr>";
	if ($agent_kind === 'online' || $agent_kind === 'starting' || $failed || $alive)
	{
		$html .= $cell . "<a href='" . monitor_stop_url('restart', $home_id, $mod_id, $ip, $port) . "'><img src='" . check_theme_image('images/restart.png') .
			"' width='64' border='0' alt='" . get_lang('restart_server') . "' /><br><b>" . get_lang('restart_server') . "</b></a></td>";
	}
	$html .= $cell . "<a href='" . monitor_stop_url('stop', $home_id, $mod_id, $ip, $port) . "'><img src='" . check_theme_image('images/stop.png') .
		"' width='64' border='0' alt='" . get_lang('stop_server') . "' /><br><b>" . get_lang('stop_server') . "</b></a></td>";
	$html .= $cell . monitor_force_stop_form($home_id, $mod_id, $ip, $port) . "</td>";
	return $html . "</tr></table>";
}

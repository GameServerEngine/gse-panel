<?php
/*
 * The tools the assistant can use. A customer's chat is tied to one server (the scope), and every
 * tool checks again that the logged-in customer owns it (admins may use any server). Nothing here
 * changes anything: propose_action returns a link to the panel's own Start / Stop / Restart page and
 * propose_reset returns a button; the customer has to press it (see confirm.php).
 */

require_once(__DIR__ . '/assistant_lib.php');
require_once(__DIR__ . '/assistant_diagnose.php');
require_once(dirname(__DIR__, 2) . '/includes/game_knowledge.php');

if (!defined('ASSISTANT_DIAGNOSE_LOG_LINES')) define('ASSISTANT_DIAGNOSE_LOG_LINES', 40);
if (!defined('ASSISTANT_DIAGNOSE_LOG_CHARS')) define('ASSISTANT_DIAGNOSE_LOG_CHARS', 3500);
if (!defined('ASSISTANT_ALL_SERVERS_MAX')) define('ASSISTANT_ALL_SERVERS_MAX', 60);

// Returns array(home_info, '') when allowed, or array(null, 'reason') when not.
function assistant_open_home($db, $user_id, $home_id)
{
	$home_id = (int)$home_id;
	if ($home_id < 1) {
		return array(null, 'Missing or invalid server id.');
	}
	if ($db->isAdmin($user_id)) {
		$owned = $db->getGameHome($home_id);
	} else {
		$owned = $db->getUserGameHome($user_id, $home_id);
	}
	if (!is_array($owned)) {
		return array(null, 'That server is not on this account.');
	}
	// Ownership is proven; now read the address too.
	$home = $db->getGameHome($home_id, true);
	if (!is_array($home) || empty($home['mods'])) {
		return array(null, 'Server details are not available.');
	}
	return array($home, '');
}

// The servers this person may use, one entry per server (a server can have several IP rows).
// Administrators get every server; everybody else only their own and the ones shared with them.
// Returns array('rows' => at most $max rows, 'more' => true when there are more).
function assistant_accessible_servers($db, $user_id, $max = 0)
{
	$rows = $db->isAdmin($user_id) ? $db->getIpPorts() : $db->getIpPortsForUser($user_id);
	$servers = array();
	foreach ((array)$rows as $row) {
		if (!isset($servers[$row['home_id']])) {
			$servers[$row['home_id']] = $row;
		}
	}
	$servers = array_values($servers);
	return array('rows' => $max > 0 ? array_slice($servers, 0, $max) : $servers, 'more' => $max > 0 && count($servers) > $max);
}

function assistant_tool_list_servers($db, $user_id)
{
	$list = assistant_accessible_servers($db, $user_id);
	$servers = array();
	foreach ($list['rows'] as $row) {
		$servers[] = array(
			'home_id' => (int)$row['home_id'],
			'name' => $row['home_name'],
			'address' => $row['ip'] . ':' . $row['port'],
			'game' => isset($row['game_name']) ? $row['game_name'] : '',
		);
	}
	return array('data' => array('servers' => $servers));
}

// What the agent says about one server, for a server the person was already checked for.
// Returns array('error' => text) when the machine or its configuration cannot be read.
function assistant_server_status_report($home, $panel_root)
{
	require_once($panel_root . '/includes/lib_remote.php');
	require_once($panel_root . '/includes/lifecycle_contract_helpers.php');
	require_once($panel_root . '/modules/config_games/server_config_parser.php');
	require_once($panel_root . '/includes/game_path_helpers.php');

	$server_xml = read_server_config(SERVER_CONFIG_LOCATION . '/' . $home['home_cfg_file'], os_for_install_row($home));
	if ($server_xml === false) {
		return array('error' => 'Server configuration is missing.');
	}
	$remote = new RemoteLibrary($home['agent_ip'], $home['agent_port'], $home['encryption_key'], $home['timeout']);
	if ($remote->status_chk() !== 1) {
		return array('error' => 'The machine this server runs on is not answering.');
	}
	$status = lifecycle_collect_agent_status($remote, $server_xml, $home['home_id'], $home['ip'], $home['port']);
	$report = array();
	foreach (array('status', 'ready', 'process_running', 'game_port_listening', 'query_port_listening', 'last_error') as $field) {
		$report[$field] = isset($status[$field]) ? $status[$field] : '';
	}
	return $report;
}

// ---- game_facts: the documented facts about a game (public, so every scope may read them) ----

if (!defined('ASSISTANT_FACTS_CHARS')) define('ASSISTANT_FACTS_CHARS', 6000); // most JSON characters returned
if (!defined('ASSISTANT_FACTS_ITEMS')) define('ASSISTANT_FACTS_ITEMS', 40);

// A source can be a plain text, a {title, url} entry, or the id of an entry in the facts' own sources list.
function assistant_fact_source_title($source, array $titles)
{
	if (is_array($source)) {
		foreach (array('title', 'name', 'url') as $field) {
			if (!empty($source[$field])) {
				return (string)$source[$field];
			}
		}
		return '';
	}
	return isset($titles[$source]) ? $titles[$source] : (string)$source;
}

function assistant_fact_source_titles(array $facts)
{
	$titles = array();
	foreach (isset($facts['sources']) && is_array($facts['sources']) ? $facts['sources'] : array() as $entry) {
		if (is_array($entry) && isset($entry['id'])) {
			$titles[$entry['id']] = assistant_fact_source_title($entry, array());
		}
	}
	return $titles;
}

// One fact: its own fields, how well it is verified, and the titles of its sources (no links, no ids).
function assistant_fact_item($item, array $titles, array $facts = array())
{
	if (!is_array($item)) {
		return array('text' => mb_substr((string)$item, 0, 400));
	}
	$out = array();
	foreach ($item as $field => $value) {
		if ($field === 'sources') {
			continue;
		}
		$out[$field] = is_string($value) ? mb_substr($value, 0, 400) : $value;
	}
	$out['verified'] = isset($item['verified']) ? $item['verified'] : 'unverified';
	$out['source_titles'] = array();
	$sources = isset($item['src']) && is_array($item['src']) ? $item['src'] : (isset($item['sources']) && is_array($item['sources']) ? $item['sources'] : array());
	$records = gk_source_records($facts);
	foreach ($sources as $source) {
		$record = is_string($source) && isset($records[$source]) && is_array($records[$source]) ? $records[$source] : (is_array($source) ? $source : null);
		if (is_string($source) && isset($records[$source])) {
			$out['source_titles'][] = array('id' => $source, 'version' => (string)($record['version'] ?? ''), 'checked' => (string)($record['checked'] ?? ''));
		} else {
			$out['source_titles'][] = assistant_fact_source_title($source, $titles);
		}
	}
	return $out;
}

// A section is a list of facts, or one fact.
function assistant_fact_items($section)
{
	if (!is_array($section)) {
		return array($section);
	}
	if (isset($section['items']) && is_array($section['items'])) {
		return $section['items'];
	}
	return array_values($section === array_values($section) ? $section : array($section));
}

function assistant_tool_game_facts($db, $user_id, $home_id, $input, $scope_type = 'server')
{
	$section = isset($input['section']) ? (string)$input['section'] : '';
	if (!in_array($section, gk_sections(), true)) {
		return array('data' => array('error' => 'Pick one section: ' . implode(', ', gk_sections()) . '.'));
	}
	$game_key = isset($input['game_key']) ? trim((string)$input['game_key']) : '';
	if ($game_key === '' && $scope_type === 'server' && $home_id > 0) {
		list($home, $problem) = assistant_open_home($db, $user_id, $home_id);
		$game_key = is_array($home) && isset($home['game_key']) ? (string)$home['game_key'] : '';
	}
	if ($game_key === '') {
		return array('data' => array('error' => 'Say which game (game_key). list_servers shows the game of each server.'));
	}
	$facts = gk_get($game_key);
	$data = isset($facts[$section]) ? $facts[$section] : null;
	if ($facts === null || $data === null || $data === array()) {
		return array('data' => array('game_key' => $game_key, 'section' => $section, 'found' => false,
			'note' => 'Not in our documentation. Say so; do not answer from memory as if it were documented.'));
	}
	$titles = assistant_fact_source_titles($facts);
	$items = array();
	$all = assistant_fact_items($data);
	foreach ($all as $item) {
		$items[] = assistant_fact_item($item, $titles, $facts);
	}
	$items = array_slice($items, 0, ASSISTANT_FACTS_ITEMS);
	while (count($items) > 1 && strlen(json_encode($items)) > ASSISTANT_FACTS_CHARS) {
		array_pop($items);
	}
	$out = array('game_key' => $facts['game_key'], 'name' => isset($facts['name']) ? $facts['name'] : '', 'section' => $section,
		'found' => true, 'items' => $items,
		'note' => 'Tell the customer when an item is one_source or unverified. These are facts about the game, not about GSE.');
	if (count($items) < count($all)) {
		$out['omitted'] = count($all) - count($items);
	}
	return array('data' => $out);
}

// ---- kb_search: the knowledge search (assistant_retrieval.php) as a tool ----

function assistant_tool_kb_search($db, $input, $cfg, $scope_type, $http = null)
{
	require_once(__DIR__ . '/assistant_retrieval.php');
	assistant_kb_db($db);
	$query = isset($input['query']) ? trim((string)$input['query']) : '';
	$hits = $query === '' ? array() : assistant_kb_search($query, $cfg, 5, $http, $scope_type === 'admin', $ready);
	if (!$hits) {
		return array('data' => array('found' => false, 'note' => 'Nothing in our documentation matches. Say so; do not answer from memory as if it were documented.'));
	}
	$notes = array();
	foreach ($hits as $hit) {
		$notes[] = array('title' => $hit['title'], 'ref' => $hit['ref'], 'score' => $hit['score'], 'text' => $hit['body']);
	}
	return array('data' => array('found' => true, 'notes' => $notes));
}

function assistant_tool_server_status($db, $user_id, $home_id, $panel_root)
{
	list($home, $why) = assistant_open_home($db, $user_id, $home_id);
	if ($home === null) {
		return array('data' => array('error' => $why));
	}
	return array('data' => assistant_server_status_report($home, $panel_root));
}

// One call for "why is this server not running": agent health, status, what the agent itself knows about the home
// (findings, permissions, ports, log freshness) and the end of the log. Admins and customers get the same facts;
// assistant_diagnose_report() decides how much detail each may see.
function assistant_tool_diagnose_server($db, $user_id, $home_id, $panel_root, $scope_type = 'server')
{
	list($home, $why) = assistant_open_home($db, $user_id, $home_id);
	if ($home === null) {
		return array('data' => array('error' => $why));
	}
	require_once(__DIR__ . '/assistant_admin.php');
	$in = array('home' => $home, 'agent' => assistant_admin_agent_entry($home, 4));
	if (!empty($in['agent']['online'])) {
		$in['status'] = assistant_server_status_report($home, $panel_root);
		$in['diag'] = assistant_diagnose_cached($home);
		list($log, $error, $info) = assistant_read_server_log($db, $user_id, $home, 'recent', $panel_root, ASSISTANT_DIAGNOSE_LOG_LINES, ASSISTANT_DIAGNOSE_LOG_CHARS);
		$in[$error === '' ? 'log_tail' : 'log_error'] = $error === '' ? $log : $error;
	}
	$in['diag'] = isset($in['diag']) ? $in['diag'] : array('state' => 'offline', 'raw' => array());
	return array('data' => assistant_diagnose_report($in, $scope_type));
}

// One row per server the person may use: id, name, game, state and whether its agent answers.
// An agent is asked once however many servers it has.
function assistant_tool_all_servers_status($db, $user_id, $panel_root)
{
	require_once($panel_root . '/includes/lib_remote.php');
	$list = assistant_accessible_servers($db, $user_id, ASSISTANT_ALL_SERVERS_MAX);
	$rows = array();
	$agents = array();
	foreach ($list['rows'] as $row) {
		$agent_id = (int)$row['remote_server_id'];
		if (!isset($agents[$agent_id])) {
			$remote = new RemoteLibrary($row['agent_ip'], $row['agent_port'], $row['encryption_key'], 3);
			$agents[$agent_id] = array('remote' => $remote, 'online' => $remote->status_chk() === 1);
		}
		$state = 'unknown';
		if ($agents[$agent_id]['online']) {
			$running = $agents[$agent_id]['remote']->is_screen_running(SCREEN_TYPE_HOME, (int)$row['home_id']);
			$state = $running === 1 ? 'running' : ($running === 0 ? 'stopped' : 'unknown');
		}
		$rows[] = array('id' => (int)$row['home_id'], 'name' => $row['home_name'], 'game' => isset($row['game_name']) ? $row['game_name'] : '', 'state' => $state, 'agent_online' => $agents[$agent_id]['online']);
	}
	$data = array('servers' => $rows);
	if ($list['more']) {
		$data['note'] = 'Only the first ' . ASSISTANT_ALL_SERVERS_MAX . ' servers are listed.';
	}
	return array('data' => $data);
}

// The server's recent log, filtered, secrets hidden, wrapped as data. Returns array(text, error, info); $error is '' when it worked.
// info says when the log was last written and whether that is older than the last start attempt (then every line is marked [STALE]).
// $home is a server the person was already checked for (assistant_open_home).
function assistant_read_server_log($db, $user_id, $home, $filter, $panel_root, $max_lines = ASSISTANT_LOG_LINES, $max_chars = ASSISTANT_LOG_CHARS)
{
	if (!defined('GET_SERVER_LOG_SKIP_MAIN')) {
		define('GET_SERVER_LOG_SKIP_MAIN', true);
	}
	require_once($panel_root . '/modules/gamemanager/get_server_log.php');
	$mod_id = (int)key($home['mods']);
	$response = get_server_log_response($db, $home['home_id'], $mod_id, $user_id, $panel_root);
	if ($response['status'] !== 200) {
		return array('', 'Could not read the log (code ' . $response['status'] . ').', array());
	}
	// The panel wraps the log in a <pre> block. Take the text back out.
	$text = html_entity_decode(strip_tags($response['body']), ENT_QUOTES, 'UTF-8');
	list($wrapped, $info) = assistant_log_for_model($text, $filter, assistant_diagnose_cached($home), '', $max_lines, $max_chars);
	return array($wrapped, '', $info);
}

function assistant_tool_server_log($db, $user_id, $home_id, $filter, $panel_root)
{
	list($home, $why) = assistant_open_home($db, $user_id, $home_id);
	if ($home === null) {
		return array('data' => array('error' => $why));
	}
	list($log, $error, $info) = assistant_read_server_log($db, $user_id, $home, $filter, $panel_root);
	return array('data' => $error === '' ? array_merge(array('filter' => $filter, 'log' => $log), $info) : array('error' => $error));
}

// Reads the server's state and, only when it looks failed, asks the agent for its findings. Returns the reason a
// Start or Restart button is refused, or '' when it may be offered (see assistant_start_gate).
function assistant_start_gate_for_home($home, $panel_root)
{
	if (!isset($home['agent_ip']) || !isset($home['home_cfg_file'])) {
		return ''; // no agent address to ask (never in a real panel)
	}
	$status = assistant_server_status_report($home, $panel_root);
	$diag = array('state' => 'skipped', 'raw' => array());
	if (assistant_is_failed(assistant_status_texts($status, $diag))) {
		$diag = assistant_diagnose_cached($home);
	}
	return assistant_start_gate(assistant_status_texts($status, $diag), isset($diag['raw']['findings']) ? $diag['raw']['findings'] : array());
}

function assistant_tool_propose_action($db, $user_id, $home_id, $action, $panel_root = '')
{
	if (!in_array($action, array('start', 'stop', 'restart'), true)) {
		return array('data' => array('error' => 'Unknown action.'));
	}
	list($home, $why) = assistant_open_home($db, $user_id, $home_id);
	if ($home === null) {
		return array('data' => array('error' => $why));
	}
	// Start and Restart on a FAILED server only fail again, so the button is refused here, not just discouraged in the prompt.
	if ($action !== 'stop') {
		$blocked = assistant_start_gate_for_home($home, $panel_root);
		if ($blocked !== '') {
			return array('data' => array('error' => $blocked));
		}
	}
	$mod_id = (int)key($home['mods']);
	$url = 'home.php?m=gamemanager&p=' . $action
		. '&home_id=' . (int)$home['home_id'] . '&mod_id=' . $mod_id
		. '&ip=' . rawurlencode($home['ip']) . '&port=' . (int)$home['port'];
	$label = ucfirst($action) . ' ' . $home['home_name'];
	return array(
		'data' => array('ok' => true, 'note' => 'A "' . $label . '" button is shown to the customer. Nothing has happened yet.'),
		'button' => array('label' => $label, 'url' => $url),
	);
}

// Sends one push notification to an ntfy topic. $prefix is put in front of the message (the server's name).
// Returns array('data' => ...). Never throws: a failed notification is reported to the model, not raised.
function assistant_send_ntfy($db, $panel_root, array $user_ids, $input, $prefix)
{
	require_once($panel_root . '/modules/notifications/ntfy_helpers.php');
	$settings = $db->getSettings();
	$base = isset($settings['ntfy_base_url']) ? trim((string)$settings['ntfy_base_url']) : '';
	if ($base === '') {
		return array('data' => array('error' => 'The ntfy server is not set up on this panel (Notifications settings).'));
	}
	if (empty($user_ids)) {
		return array('data' => array('error' => 'Nobody is assigned to receive this notification.'));
	}
	// Header values must be one plain line.
	$title = preg_replace('/[^\x20-\x7E]/', ' ', isset($input['title']) ? (string)$input['title'] : '');
	$title = trim(substr($title, 0, 80));
	$message = trim(substr(isset($input['message']) ? (string)$input['message'] : '', 0, 500));
	if ($message === '') {
		return array('data' => array('error' => 'The message is empty.'));
	}
	$priority = isset($input['priority']) && in_array($input['priority'], array('low', 'default', 'high'), true) ? $input['priority'] : 'default';
	// Kept in each person's Notifications page and pushed to their own ntfy topic. These are not admin issues, so level blue.
	$result = ntfy_notify_users($db, $user_ids, $title === '' ? 'Ask Dave' : $title, $prefix . $message, 'blue', array('speech_balloon'), 'ntfy_send_request', $priority);
	return array('data' => array('ok' => true, 'sent_to_users' => $result['users'], 'pushed_to_phones' => $result['pushed']));
}

// The people are the server's owners, made from the server's id, so the model cannot pick anyone else.
function assistant_tool_notify_server($db, $user_id, $home_id, $input, $panel_root)
{
	list($home, $why) = assistant_open_home($db, $user_id, $home_id);
	if ($home === null) {
		return array('data' => array('error' => $why));
	}
	require_once($panel_root . '/modules/notifications/ntfy_helpers.php');
	return assistant_send_ntfy($db, $panel_root, ntfy_home_owner_ids($db, (int)$home['home_id']), $input, '[' . $home['home_name'] . '] ');
}

// Each administrator gets it on their own topic (there is no admin-wide topic).
function assistant_tool_notify_admins($db, $input, $panel_root)
{
	$ids = array();
	foreach ((array)$db->getAdmins() as $admin) {
		if (isset($admin['user_id'])) {
			$ids[] = (int)$admin['user_id'];
		}
	}
	return assistant_send_ntfy($db, $panel_root, $ids, $input, '');
}

// A customer on the dashboard has no fixed server. Returns array(home_id, null) when the server is known,
// or array(0, result) when the model must ask which server (or the customer has none).
// An id the model sends is checked again by every tool (assistant_open_home), so another user's server is refused there.
function assistant_pick_user_home($db, $user_id, $input)
{
	if (!empty($input['home_id'])) {
		return array((int)$input['home_id'], null);
	}
	$ids = array();
	foreach ((array)$db->getIpPortsForUser($user_id) as $row) {
		$ids[(int)$row['home_id']] = true;
	}
	if (count($ids) === 1) {
		return array((int)key($ids), null);
	}
	if (count($ids) === 0) {
		return array(0, array('data' => array('error' => 'This account has no game servers.')));
	}
	return array(0, array('data' => array(
		'needs_server' => true,
		'error' => 'The customer has several servers. Ask which one (list_servers shows them) before doing anything.',
	)));
}

// $scope is array('type' => 'server', 'home_id' => n), array('type' => 'admin') or array('type' => 'user').
// In a server scope the server id comes from the scope, never from the model.
// In the user scope the model may name a server, but every tool refuses one that is not the customer's.
// $cfg (assistant_config) switches groups of tools off; the allowed list is built from the catalog.
function assistant_run_tool($db, $user_id, $panel_root, $name, $input, $scope, $cfg = null)
{
	$type = isset($scope['type']) ? $scope['type'] : 'server';
	if (!in_array($name, assistant_allowed_tools($type, $cfg), true)) {
		return array('data' => array('error' => 'Unknown tool.'));
	}
	if ($type === 'admin' && !$db->isAdmin($user_id)) {
		return array('data' => array('error' => 'Not allowed.'));
	}
	$home_id = $type === 'server' ? (int)$scope['home_id'] : (isset($input['home_id']) ? (int)$input['home_id'] : 0);
	if ($type === 'user' && assistant_tool_is_per_server($name)) {
		list($home_id, $ask_which) = assistant_pick_user_home($db, $user_id, $input);
		if ($ask_which !== null) {
			return $ask_which;
		}
	}
	$filter = isset($input['filter']) ? (string)$input['filter'] : 'recent';
	$result = assistant_dispatch_tool($db, $user_id, $panel_root, $name, $input, $home_id, $filter, $cfg, $type);
	// In the admin chat a button must say which server it is for (a customer's scope already knows).
	if ($type === 'admin' && $home_id > 0 && isset($result['button']['type']) && $result['button']['type'] === 'reset') {
		$result['button']['home_id'] = $home_id;
	}
	return $result;
}

function assistant_dispatch_tool($db, $user_id, $panel_root, $name, $input, $home_id, $filter, $cfg, $scope_type = 'server')
{
	switch ($name) {
		case 'list_servers':
			return assistant_tool_list_servers($db, $user_id);
		case 'game_facts':
			return assistant_tool_game_facts($db, $user_id, $home_id, $input, $scope_type);
		case 'kb_search':
			return assistant_tool_kb_search($db, $input, $cfg === null ? assistant_config($db->getSettings()) : $cfg, $scope_type);
		case 'all_servers_status':
			return assistant_tool_all_servers_status($db, $user_id, $panel_root);
		case 'diagnose_server':
			return assistant_tool_diagnose_server($db, $user_id, $home_id, $panel_root, $scope_type);
		case 'server_status':
			return assistant_tool_server_status($db, $user_id, $home_id, $panel_root);
		case 'server_log':
			return assistant_tool_server_log($db, $user_id, $home_id, $filter, $panel_root);
		case 'notify_server':
			return assistant_tool_notify_server($db, $user_id, $home_id, $input, $panel_root);
		case 'notify_admins':
			return $db->isAdmin($user_id) ? assistant_tool_notify_admins($db, $input, $panel_root) : array('data' => array('error' => 'Not allowed.'));
		case 'propose_action':
			return assistant_tool_propose_action($db, $user_id, $home_id, isset($input['action']) ? (string)$input['action'] : '', $panel_root);
		case 'database_info':
		case 'ftp_info':
		case 'propose_reset':
			require_once(__DIR__ . '/assistant_manage.php');
			if ($name === 'database_info') {
				return assistant_tool_database_info($db, $user_id, $home_id);
			}
			if ($name === 'ftp_info') {
				return assistant_tool_ftp_info($db, $user_id, $home_id, $panel_root);
			}
			return assistant_tool_propose_reset($db, $user_id, $home_id, isset($input['what']) ? (string)$input['what'] : '', isset($input['db_id']) ? (int)$input['db_id'] : 0);
		case 'list_files':
		case 'read_file':
		case 'db_query':
		case 'propose_file_edit':
			require_once(__DIR__ . '/assistant_files.php');
			if ($name === 'list_files') {
				return assistant_tool_list_files($db, $user_id, $home_id, isset($input['path']) ? (string)$input['path'] : '', $panel_root);
			}
			if ($name === 'read_file') {
				return assistant_tool_read_file($db, $user_id, $home_id, $input, $panel_root);
			}
			if ($name === 'db_query') {
				return assistant_tool_db_query($db, $user_id, $home_id, $input, $panel_root);
			}
			return assistant_tool_propose_file_edit($db, $user_id, $home_id, $input, $panel_root);
		case 'propose_changes':
		case 'db_read':
			require_once(__DIR__ . '/assistant_admin_fix.php');
			if ($name === 'db_read') {
				return assistant_tool_db_read($db, $input);
			}
			return assistant_tool_propose_changes($db, $user_id, $panel_root, $input);
		case 'panel_list':
		case 'panel_read':
		case 'panel_search':
		case 'agent_list':
		case 'agent_read':
		case 'propose_patch':
			require_once(__DIR__ . '/assistant_admin_files.php');
			$cfg = $cfg === null ? assistant_config($db->getSettings()) : $cfg;
			if ($name === 'panel_list') {
				return assistant_tool_panel_list($panel_root, $cfg, $input);
			}
			if ($name === 'panel_read') {
				return assistant_tool_panel_read($panel_root, $cfg, $input);
			}
			if ($name === 'panel_search') {
				return assistant_tool_panel_search($panel_root, $cfg, $input);
			}
			if ($name === 'agent_list') {
				return assistant_tool_agent_list($db, $panel_root, $cfg, $input);
			}
			if ($name === 'agent_read') {
				return assistant_tool_agent_read($db, $panel_root, $cfg, $input);
			}
			return assistant_tool_propose_patch($db, $user_id, $panel_root, $cfg, $input);
		default:
			require_once(__DIR__ . '/assistant_admin.php');
			return assistant_admin_tool($db, $name, $panel_root);
	}
}
?>

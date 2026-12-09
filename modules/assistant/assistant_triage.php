<?php
/*
 * Local triage: a small local model (Ollama) reads each question first and picks a route. The panel then
 *  - refuses an off-topic question itself (route offtopic),
 *  - answers a plain status question from its own status data with a fixed sentence (route status),
 *  - or sends the question to the cloud model with the route as a hint (every other route).
 * If the local server is off, slow or answers nonsense, assistant_triage() says ok=false and the normal cloud flow runs.
 *
 * The method is the one that scored 8/8 on both models: Ollama /api/chat, "format" = a JSON schema with an enum
 * of routes, temperature 0, num_predict 40, the instructions as the system text and the worked examples
 * (triage_examples.json) as earlier user/assistant turns. A server name the model gives is NEVER trusted: it is
 * used only when it matches one of the asker's own servers.
 */

if (!defined('ASSISTANT_TRIAGE_MAX_QUESTION')) define('ASSISTANT_TRIAGE_MAX_QUESTION', 500);

function assistant_triage_routes()
{
	return array('status', 'howto', 'diagnose', 'script', 'player', 'offtopic', 'escalate');
}

function assistant_triage_schema()
{
	return array(
		'type' => 'object',
		'properties' => array('route' => array('type' => 'string', 'enum' => assistant_triage_routes()), 'server' => array('type' => array('string', 'null'))),
		'required' => array('route', 'server'),
	);
}

function assistant_triage_system_text()
{
	return "You are the router for a game server control panel. Pick ONE route.\n"
		. "status: asks if a server is running, online, how many players, uptime.\n"
		. "howto: asks how to do something in the panel (upload, FTP, backup, change settings, install mods).\n"
		. "diagnose: server will not start, crashes, stops, error codes, stuck.\n"
		. "script: errors in mod or script FILES (init.c, .lua, .cfg syntax, plugin code).\n"
		. "player: players cannot connect, get kicked, lag, lose items.\n"
		. "offtopic: not about game servers.\n"
		. "escalate: anything else.\n"
		. "server: the server name if one is named, else null.";
}

// The chat messages: system text, each example as a user turn and an assistant turn, then the question.
function assistant_triage_messages($question)
{
	$file = json_decode((string)@file_get_contents(__DIR__ . '/triage_examples.json'), true);
	$messages = array(array('role' => 'system', 'content' => assistant_triage_system_text()));
	foreach (isset($file['examples']) && is_array($file['examples']) ? $file['examples'] : array() as $example) {
		$messages[] = array('role' => 'user', 'content' => (string)$example['question']);
		$messages[] = array('role' => 'assistant', 'content' => json_encode(array('route' => $example['route'], 'server' => $example['server'])));
	}
	$messages[] = array('role' => 'user', 'content' => mb_substr($question, 0, ASSISTANT_TRIAGE_MAX_QUESTION));
	return $messages;
}

// One HTTP call to Ollama. $body null is a GET. Returns array(http_code, decoded_json_or_null); code 0 = no answer.
function assistant_triage_http($url, $body, $seconds, $connect_seconds = 2)
{
	$ch = curl_init($url);
	$options = array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => max(1, (int)round($seconds * 1000)), CURLOPT_CONNECTTIMEOUT_MS => (int)round($connect_seconds * 1000));
	if ($body !== null) {
		$options[CURLOPT_POST] = true;
		$options[CURLOPT_POSTFIELDS] = json_encode($body);
		$options[CURLOPT_HTTPHEADER] = array('Content-Type: application/json');
	}
	curl_setopt_array($ch, $options);
	$raw = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array($code, is_string($raw) ? json_decode($raw, true) : null);
}

// The base address from the settings, or '' when it is not a plain http(s) address.
function assistant_triage_base_url($cfg)
{
	$url = rtrim(trim((string)$cfg['assistant_local_url']), '/');
	return preg_match('#^https?://[A-Za-z0-9.\-]+(:[0-9]{1,5})?$#', $url) ? $url : '';
}

// Asks one model. Returns array(route, server_name_or_null) or null when the reply is missing or not
// valid JSON with a route from the list and a string-or-null server.
function assistant_triage_ask_model($http, $base, $model, $question, $seconds)
{
	$body = array('model' => $model, 'stream' => false, 'format' => assistant_triage_schema(), 'keep_alive' => -1, // stay loaded (nix6 also sets OLLAMA_KEEP_ALIVE=-1)
		
		'options' => array('temperature' => 0, 'num_predict' => 40), 'messages' => assistant_triage_messages($question));
	list($code, $data) = $http($base . '/api/chat', $body, $seconds);
	if ($code !== 200 || !is_array($data) || !isset($data['message']['content'])) {
		return null;
	}
	$reply = json_decode((string)$data['message']['content'], true);
	if (!is_array($reply) || !isset($reply['route']) || !in_array($reply['route'], assistant_triage_routes(), true)) {
		return null;
	}
	$server = array_key_exists('server', $reply) ? $reply['server'] : null;
	if ($server !== null && !is_string($server)) {
		return null;
	}
	return array($reply['route'], $server);
}

// Turns the server name the model gave into one of the asker's own servers. $servers is a list of
// array('home_id', 'name', optional 'aliases'). A name matches when it equals a server name or alias (any case),
// or when it is at least 3 letters and appears inside exactly one server name. No match: null, never trusted.
function assistant_triage_match_server($name, $servers)
{
	$name = strtolower(trim((string)$name));
	if ($name === '') {
		return null;
	}
	$partial = array();
	foreach ($servers as $server) {
		$names = array_merge(array($server['name']), isset($server['aliases']) ? (array)$server['aliases'] : array());
		foreach ($names as $candidate) {
			$candidate = strtolower(trim((string)$candidate));
			if ($candidate === $name) {
				return (int)$server['home_id'];
			}
			if (strlen($name) >= 3 && $candidate !== '' && strpos($candidate, $name) !== false) {
				$partial[(int)$server['home_id']] = true;
			}
		}
	}
	return count($partial) === 1 ? (int)key($partial) : null;
}

// True when the local Ollama answers /api/version (shown on the admin page).
function assistant_triage_reachable($cfg, $http = null)
{
	$base = assistant_triage_base_url($cfg);
	if ($base === '') {
		return false;
	}
	$http = $http === null ? 'assistant_triage_http' : $http;
	list($code, $data) = $http($base . '/api/version', null, 3);
	return $code === 200 && is_array($data) && isset($data['version']);
}

// Picks the route for one question. $user_servers are the servers the asker may use (array of home_id, name).
// Returns array(route, server_home_id (int or null), model, ms, ok). ok=false: use the cloud flow as if there were no triage.
function assistant_triage($question, $user_servers, $cfg, $http = null)
{
	$start = microtime(true);
	$http = $http === null ? 'assistant_triage_http' : $http;
	$result = array('route' => '', 'server_home_id' => null, 'model' => '', 'ms' => 0, 'ok' => false);
	$base = assistant_triage_base_url($cfg);
	$models = array($cfg['assistant_local_fast_model'], $cfg['assistant_local_model']);
	if ($base === '' || $models[0] === '') {
		return $result;
	}
	$total = (float)$cfg['assistant_local_timeout'];
	foreach ($models as $model) {
		$left = $total - (microtime(true) - $start);
		if ($left <= 0 || $model === '') {
			break;
		}
		$reply = assistant_triage_ask_model($http, $base, $model, $question, $left);
		if ($reply === null) {
			continue; // unusable reply: the bigger model gets a turn
		}
		$home_id = $reply[1] === null ? null : assistant_triage_match_server($reply[1], $user_servers);
		$is_fast = $model === $models[0];
		// Only "escalate" goes to the bigger model. A server name that is not one of the asker's servers is dropped
		// (the bigger model does not know the asker's servers either, so asking it again only costs time).
		$unsure = $reply[0] === 'escalate';
		if ($is_fast && $unsure && $models[1] !== '') {
			continue;
		}
		$result = array('route' => $reply[0], 'server_home_id' => $home_id, 'model' => $model, 'ms' => 0, 'ok' => true);
		break;
	}
	$result['ms'] = (int)round((microtime(true) - $start) * 1000);
	return $result;
}

// ---- what the panel does with the route ------------------------------------------------------------

function assistant_triage_refusal_text()
{
	return 'I can only help with your game servers and this panel. Ask me about a server, its status, files, backups or players.';
}

// The one fixed sentence for a status question. $report is the panel's status data for the server
// (status, optional players), $last_start_at the agent's last start time (0 when unknown).
// Returns null when the status is missing or not one we can word, so the cloud flow answers instead.
function assistant_triage_status_text($name, $report, $last_start_at = 0)
{
	$words = array('RUNNING' => 'running', 'ONLINE' => 'running', 'STOPPED' => 'stopped', 'OFFLINE' => 'stopped',
		'STARTING' => 'starting', 'STOPPING' => 'stopping', 'FAILED' => 'failed');
	$status = isset($report['status']) ? strtoupper(trim((string)$report['status'])) : '';
	if (isset($report['error']) || !isset($words[$status])) {
		return null;
	}
	$text = $status === 'FAILED' ? $name . ' has failed to start.' : $name . ' is ' . $words[$status] . '.';
	if (isset($report['players']) && is_numeric($report['players'])) {
		$text .= ' Players online: ' . (int)$report['players'] . '.';
	}
	if ((int)$last_start_at > 0) {
		$text .= ' Last start: ' . gmdate('Y-m-d H:i', (int)$last_start_at) . ' UTC.';
	}
	return $status === 'FAILED' ? $text . ' Ask me why and I will check it.' : $text;
}

// A line added to the cloud model's instructions so it starts with the right tool. '' when there is no hint.
function assistant_route_hint($route, $home_id = 0, $server_name = '')
{
	$about = '';
	if ((int)$home_id > 0) {
		$about = ' about the server ' . ($server_name === '' ? '' : '"' . $server_name . '" ') . '(id ' . (int)$home_id . ')';
	}
	$starts = array(
		'status' => 'Start with the server status tool.',
		'diagnose' => 'Start with diagnose_server.',
		'script' => 'Start with game_facts (scripting) for the game, then read the file the person mentions.',
		'player' => 'Start with game_facts (players), then read the recent server log.',
		'howto' => 'Answer with short numbered steps; use a tool only if the answer needs this server.',
	);
	if (!isset($starts[$route])) {
		return '';
	}
	return 'A small local model thinks this is a "' . $route . '" question' . $about . '. ' . $starts[$route] . ' It can be wrong: ignore the hint if the question says otherwise.';
}

// The result of a question the panel answered itself: no model tokens, the local model's name in the log.
function assistant_triage_local_result($text, $model, $route, $answered_by)
{
	return array('text' => $text, 'buttons' => array(), 'input_tokens' => 0, 'output_tokens' => 0, 'tools' => array(), 'error' => false,
		'deep' => false, 'no_answer' => false, 'model' => $model, 'effort' => '', 'route' => $route, 'answered_by' => $answered_by);
}

// The servers the triage may name: only the ones this chat may use, as rows of array(home_id, name).
// A server chat has its one server, the product chat none; the dashboard and admin chats use the same list the tools use.
function assistant_triage_servers($db, $user_id, $scope)
{
	if ($scope['type'] === 'product') {
		return array();
	}
	if ($scope['type'] === 'server') {
		list($home, $why) = assistant_open_home($db, $user_id, $scope['home_id']);
		return $home === null ? array() : array(array('home_id' => (int)$home['home_id'], 'name' => (string)$home['home_name']));
	}
	$servers = array();
	foreach (assistant_accessible_servers($db, $user_id)['rows'] as $row) {
		$servers[] = array('home_id' => (int)$row['home_id'], 'name' => (string)$row['home_name']);
	}
	return $servers;
}

// The $status_for function for assistant_triage_front: the panel's own status data for one server the person may use.
function assistant_triage_status_lookup($db, $user_id, $panel_root)
{
	return function ($home_id) use ($db, $user_id, $panel_root) {
		list($home, $why) = assistant_open_home($db, $user_id, $home_id);
		if ($home === null) {
			return null;
		}
		$diag = assistant_diagnose_cached($home);
		$last_start = isset($diag['raw']['status']['last_start_at']) ? assistant_time_value($diag['raw']['status']['last_start_at']) : 0;
		return array(assistant_server_status_report($home, $panel_root), $last_start);
	};
}

// Runs the triage and decides what happens next. $servers: the asker's servers (home_id, name).
// $status_for: function(home_id) returning array(report, last_start_at) or null (a fake in tests).
// Returns array(local_result_or_null, hint) where hint is array(route, home_id, text) for the cloud flow, or null.
function assistant_triage_front($question, $servers, $cfg, $status_for, $http = null)
{
	$triage = assistant_triage($question, $servers, $cfg, $http);
	if (!$triage['ok']) {
		return array(null, null);
	}
	$route = $triage['route'];
	if ($route === 'offtopic') {
		return array(assistant_triage_local_result(assistant_triage_refusal_text(), $triage['model'], $route, 'local_refusal'), null);
	}
	$home_id = $triage['server_home_id'];
	if ($home_id === null && count($servers) === 1) {
		$home_id = (int)$servers[0]['home_id'];
	}
	$name = '';
	foreach ($servers as $server) {
		if ((int)$server['home_id'] === (int)$home_id) {
			$name = (string)$server['name'];
		}
	}
	if ($route === 'status' && $home_id !== null) {
		$found = $status_for((int)$home_id);
		$text = $found === null ? null : assistant_triage_status_text($name, $found[0], $found[1]);
		if ($text !== null) {
			return array(assistant_triage_local_result($text, $triage['model'], $route, 'local_status'), null);
		}
	}
	return array(null, array('route' => $route, 'home_id' => $home_id === null ? 0 : (int)$home_id, 'text' => assistant_route_hint($route, (int)$home_id, $name)));
}

// The triage for one request (see assistant_request_start). Returns array(local_result_or_null, hint_or_null).
// The product chat has no tools and no servers, so it only gets the local refusal, never a hint.
function assistant_triage_for_request($req)
{
	if ($req['cfg']['assistant_local_enabled'] !== '1') {
		return array(null, null);
	}
	$servers = assistant_triage_servers($req['db'], $req['user_id'], $req['scope']);
	list($local, $hint) = assistant_triage_front($req['question'], $servers, $req['cfg'], assistant_triage_status_lookup($req['db'], $req['user_id'], $req['panel_root']));
	return array($local, $req['scope']['type'] === 'product' ? null : $hint);
}
?>

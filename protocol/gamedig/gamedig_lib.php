<?php
/*
 * GameDig as a query tool next to LGSL and GameQ.
 *
 * GameDig is a Node.js library. protocol/gamedig/gamedig.bundle.mjs is GameDig bundled into one file (no npm install on the
 * panel) and query.mjs is the command line wrapper this file runs. It needs the `node` program (version 18 or newer) on the
 * panel host; without it every function here reports "not available" and the other query providers are unaffected.
 *
 *   gamedig_available()                         true when node and the bundle are there
 *   gamedig_type_for_game($game_key, $lgsl, $gameq)   the GameDig type for a game XML, or '' when none fits
 *   gamedig_query($type, $host, $port, $options) one live query, returned in the shape of query_default_result()
 */

if (!function_exists('gamedig_dir')) {
	function gamedig_dir()
	{
		return __DIR__;
	}
}

if (!function_exists('gamedig_node_binary')) {
	/** Path of the node program, or '' when there is none. The GSE_NODE environment variable wins, then the usual places. */
	function gamedig_node_binary()
	{
		$candidates = array();
		$env = getenv('GSE_NODE');
		if ($env) {
			$candidates[] = $env;
		}
		$candidates = array_merge($candidates, array('/usr/bin/node', '/usr/local/bin/node', '/opt/homebrew/bin/node'));
		foreach ($candidates as $path) {
			if (@is_file($path) && @is_executable($path)) {
				return $path;
			}
		}
		return '';
	}
}

if (!function_exists('gamedig_available')) {
	function gamedig_available()
	{
		return gamedig_node_binary() !== '' && is_file(gamedig_dir() . '/gamedig.bundle.mjs') && is_file(gamedig_dir() . '/query.mjs')
			&& function_exists('proc_open');
	}
}

if (!function_exists('gamedig_type_valid')) {
	/** Types are lower-case ids such as cs2 or protocol-valve; nothing else ever reaches the command line. */
	function gamedig_type_valid($type)
	{
		return is_string($type) && (bool)preg_match('/^[a-z0-9][a-z0-9_-]{0,60}$/', $type);
	}
}

if (!function_exists('gamedig_host_valid')) {
	function gamedig_host_valid($host)
	{
		return is_string($host) && $host !== '' && strlen($host) <= 253 && !preg_match('/[^0-9a-z\.\-\[\]\:]/i', $host);
	}
}

if (!function_exists('gamedig_type_for_query_name')) {
	/** The fallback when a game has no entry of its own: its LGSL / GameQ query name says which protocol it speaks. */
	function gamedig_type_for_query_name($name)
	{
		$name = strtolower(trim((string)$name));
		$by_name = array(
			'source' => 'protocol-valve', 'halflife' => 'protocol-valve', 'halflifewon' => 'protocol-valve',
			'minecraft' => 'minecraft', 'minecraftpe' => 'mbe',
			'teamspeak3' => 'teamspeak3', 'ts3' => 'teamspeak3', 'mumble' => 'mumble',
			'quake3' => 'protocol-quake3', 'quakeworld' => '',
		);
		return isset($by_name[$name]) ? $by_name[$name] : '';
	}
}

if (!function_exists('gamedig_type_for_game')) {
	function gamedig_type_for_game($game_key, $lgsl_name = '', $gameq_name = '')
	{
		static $table = null;
		if ($table === null) {
			$table = @include gamedig_dir() . '/gamedig_types.php';
			if (!is_array($table)) {
				$table = array();
			}
		}
		$game_key = (string)$game_key;
		if ($game_key !== '' && isset($table[$game_key])) {
			return $table[$game_key];
		}
		$type = gamedig_type_for_query_name($gameq_name !== '' ? $gameq_name : $lgsl_name);
		if ($type === '' && $gameq_name !== '' && $lgsl_name !== '') {
			$type = gamedig_type_for_query_name($lgsl_name);
		}
		return $type;
	}
}

if (!function_exists('gamedig_run')) {
	/** Run query.mjs with these arguments and return its JSON object (or array('error' => ...)). Never uses a shell. */
	function gamedig_run(array $args, $timeout_seconds = 12)
	{
		if (!gamedig_available()) {
			return array('success' => false, 'online' => false, 'error' => 'GameDig is not available (needs node 18+ on the panel host).');
		}
		$cmd = array_merge(array(gamedig_node_binary(), gamedig_dir() . '/query.mjs'), $args);
		$spec = array(1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
		$proc = @proc_open($cmd, $spec, $pipes, gamedig_dir(), array('PATH' => '/usr/bin:/bin:/usr/local/bin'));
		if (!is_resource($proc)) {
			return array('success' => false, 'online' => false, 'error' => 'Could not start node.');
		}
		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);
		$out = '';
		$deadline = microtime(true) + $timeout_seconds;
		while (true) {
			$out .= (string)stream_get_contents($pipes[1]);
			$status = proc_get_status($proc);
			if (!$status['running']) {
				$out .= (string)stream_get_contents($pipes[1]);
				break;
			}
			if (microtime(true) > $deadline) {
				proc_terminate($proc, 9);
				fclose($pipes[1]);
				fclose($pipes[2]);
				proc_close($proc);
				return array('success' => false, 'online' => false, 'error' => 'GameDig query timed out.');
			}
			if (strlen($out) > 4 * 1024 * 1024) {
				proc_terminate($proc, 9);
				break;
			}
			usleep(20000);
		}
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($proc);
		$json = json_decode(trim($out), true);
		if (!is_array($json)) {
			return array('success' => false, 'online' => false, 'error' => 'GameDig returned no usable answer.');
		}
		return $json;
	}
}

if (!function_exists('gamedig_query')) {
	/**
	 * One live query. $port is the port to ask: the query port when you know it (then the offset GameDig would add is not
	 * applied), otherwise the game port. Options: timeout_ms (default 3000), attempts (1), players (include the player list).
	 * Returns the same keys as query_default_result() in protocol/query.php, with provider 'gamedig'.
	 */
	function gamedig_query($type, $host, $port, $options = array())
	{
		$result = array(
			'success' => false, 'online' => false, 'provider' => 'gamedig', 'protocol' => (string)$type, 'game' => '', 'server_name' => '',
			'map' => '', 'players' => 0, 'max_players' => 0, 'bots' => 0, 'passworded' => false, 'latency_ms' => null,
			'address' => $host . ':' . (int)$port, 'port' => (int)$port, 'query_port' => (int)$port, 'player_list' => array(), 'raw' => array(), 'error' => '',
		);
		if (!gamedig_type_valid($type)) {
			$result['error'] = 'Invalid GameDig type.';
			return $result;
		}
		if (!gamedig_host_valid($host)) {
			$result['error'] = 'Invalid query IP/hostname.';
			return $result;
		}
		$port = (int)$port;
		if ($port < 1 || $port > 65535) {
			$result['error'] = 'Invalid query port.';
			return $result;
		}
		$timeout_ms = isset($options['timeout_ms']) ? max(300, min(15000, (int)$options['timeout_ms'])) : 3000;
		$attempts = isset($options['attempts']) ? max(1, min(3, (int)$options['attempts'])) : 1;
		$args = array('--type', $type, '--host', $host, '--port', (string)$port, '--timeout', (string)$timeout_ms, '--attempts', (string)$attempts, '--given-port-only');
		if (!empty($options['players'])) {
			$args[] = '--players';
		}
		$answer = gamedig_run($args, (int)ceil(($timeout_ms * 2 * $attempts) / 1000) + 4);
		$result['success'] = !empty($answer['success']);
		$result['online'] = !empty($answer['online']);
		$result['error'] = isset($answer['error']) ? (string)$answer['error'] : '';
		if ($result['online']) {
			$result['game'] = (string)$type;
			$result['server_name'] = isset($answer['name']) ? (string)$answer['name'] : '';
			$result['map'] = isset($answer['map']) ? (string)$answer['map'] : '';
			$result['players'] = isset($answer['players']) ? (int)$answer['players'] : 0;
			$result['max_players'] = isset($answer['maxplayers']) ? (int)$answer['maxplayers'] : 0;
			$result['bots'] = isset($answer['bots']) ? (int)$answer['bots'] : 0;
			$result['passworded'] = !empty($answer['password']);
			$result['latency_ms'] = isset($answer['ping']) ? (int)$answer['ping'] : null;
			$result['player_list'] = isset($answer['player_list']) && is_array($answer['player_list']) ? $answer['player_list'] : array();
			$result['raw'] = $answer;
		}
		return $result;
	}
}

<?php
// GameDig tool: the type table is valid against the bundled GameDig, the wrapper refuses bad input, and a live query works
// end to end against a fake Steam (A2S) server on localhost. Needs node 18+; skips (exit 0) when it is missing.
// Run: php includes/tests/gamedig_query_test.php   (no database, no internet)
require_once(__DIR__ . '/../../protocol/gamedig/gamedig_lib.php');
require_once(__DIR__ . '/../../protocol/query.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

if (!gamedig_available()) {
	echo "SKIP node 18+ is not installed\n";
	exit(0);
}

// ---- type table ---------------------------------------------------------------------------------------------------
$table = include(__DIR__ . '/../../protocol/gamedig/gamedig_types.php');
$bad = array();
$list = gamedig_run(array('--list'));
$ids = array();
foreach ($list as $g) {
	$ids[$g['id']] = true;
}
foreach (array_unique(array_values($table)) as $type) {
	if (!isset($ids[$type]) && !(strpos($type, 'protocol-') === 0 && !empty(gamedig_run(array('--has', $type))['supported']))) {
		$bad[] = $type;
	}
}
check('every GameDig type in gamedig_types.php exists in the bundled GameDig' . ($bad ? ' (bad: ' . implode(',', $bad) . ')' : ''), count($table) > 100 && !$bad);
check('mods use the base game type', $table['arma2oa_mod_dayzmod'] === 'a2oa' && $table['arma2oa_mod_epochmod'] === 'a2oa' && $table['cstrike'] === 'counterstrike16' && $table['hldm_mod_vampireslayer'] === 'hld');
check('fallback by LGSL/GameQ name: source and halflife use the Valve protocol, unknown gives nothing',
	gamedig_type_for_game('no_such_game', 'source') === 'protocol-valve' && gamedig_type_for_game('no_such_game', '', 'halflife') === 'protocol-valve' && gamedig_type_for_game('no_such_game', 'nonsense') === '');
// GameDig has no protocol for these games; they are queried through their XML's LGSL / GameQ name instead.
$gamedig_cannot_query = array('quakeworld', 'shoutcast', 'teeworlds', 'ut4');
$active_none = array();
foreach (glob(__DIR__ . '/../../modules/config_games/server_configs/*.xml') as $file) {
	$x = simplexml_load_file($file);
	if ($x && !in_array((string)$x->game_key, $gamedig_cannot_query, true)
		&& gamedig_type_for_game((string)$x->game_key, (string)$x->lgsl_query_name, (string)$x->gameq_query_name) === '') {
		$active_none[] = (string)$x->game_key;
	}
}
sort($active_none);
check('every active game XML has a GameDig type (missing: ' . implode(',', $active_none) . ')', $active_none === array());

// ---- input is refused before node runs ----------------------------------------------------------------------------
check('bad type, host and port are refused', gamedig_query('CS;rm -rf', '127.0.0.1', 27015)['error'] === 'Invalid GameDig type.'
	&& gamedig_query('cs2', '1.2.3.4; id', 27015)['error'] === 'Invalid query IP/hostname.' && gamedig_query('cs2', '127.0.0.1', 70000)['error'] === 'Invalid query port.');
$unknown = gamedig_query('not-a-game', '127.0.0.1', 27015);
check('an unknown GameDig type is reported, not queried', !$unknown['online'] && strpos($unknown['error'], 'unknown GameDig type') !== false);

// ---- live query against a fake A2S server -------------------------------------------------------------------------
$port = 0;
$sock = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
$info = "\xFF\xFF\xFF\xFF" . 'I' . chr(17) . "GSE Test Server\0" . "de_test\0" . "cstrike\0" . "Counter-Strike\0" . pack('v', 10) . chr(3) . chr(24) . chr(1) . 'd' . 'l' . chr(0) . chr(1) . "1.0.0.0\0";
$players = "\xFF\xFF\xFF\xFF" . 'D' . chr(1) . chr(0) . "Alice\0" . pack('l', 5) . pack('f', 12.0);
$pid = pcntl_fork();
if ($pid === 0) {
	$until = microtime(true) + 20;
	while (microtime(true) < $until) {
		$r = array($sock);
		$w = $e = null;
		if (stream_select($r, $w, $e, 0, 200000)) {
			$data = stream_socket_recvfrom($sock, 1500, 0, $peer);
			if (strpos($data, 'Source Engine Query') !== false) {
				stream_socket_sendto($sock, $info, 0, $peer);
			} elseif (strlen($data) >= 5 && $data[4] === 'U') {
				stream_socket_sendto($sock, "\xFF\xFF\xFF\xFF" . 'A' . pack('l', 12345), 0, $peer);
			}
			if (strlen($data) >= 5 && $data[4] === 'U' && strlen($data) >= 9 && substr($data, 5, 4) === pack('l', 12345)) {
				stream_socket_sendto($sock, $players, 0, $peer);
			}
		}
	}
	exit(0);
}
$r = gamedig_query('counterstrike16', '127.0.0.1', $port, array('players' => true, 'timeout_ms' => 2000));
check('live query: online with name, map, players and max players', $r['online'] && $r['server_name'] === 'GSE Test Server' && $r['map'] === 'de_test' && $r['max_players'] === 24 && $r['provider'] === 'gamedig');
$r2 = query_server(array('ip' => '127.0.0.1', 'port' => $port, 'game_key' => 'cstrike'), array('provider' => 'gamedig', 'timeout_ms' => 2000));
check('query_server(provider gamedig) picks the type from game_key and answers in the common shape', $r2['online'] && $r2['server_name'] === 'GSE Test Server' && $r2['provider'] === 'gamedig' && $r2['address'] === '127.0.0.1:' . $port);
$r3 = query_server(array('ip' => '127.0.0.1', 'port' => 9, 'game_key' => 'no_such_game'), array('provider' => 'gamedig'));
check('query_server(provider gamedig) without a type says so', !$r3['online'] && $r3['error'] === 'No GameDig type for this game.');
posix_kill($pid, 9);
pcntl_waitpid($pid, $st);

echo $failures === 0 ? "All passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);

<?php
// Live server status through GameDig, from the command line.
//   php scripts/gamedig_status.php --type counterstrike16 --host 1.2.3.4 --port 27015 [--players] [--timeout 3000]
//   php scripts/gamedig_status.php --game cs2 --host 1.2.3.4 --port 27015     game port; the query port comes from the game XML
//   php scripts/gamedig_status.php --coverage                                   which game XMLs have a GameDig type (active and inactive)
//   php scripts/gamedig_status.php --list                                       every GameDig type
// Prints one JSON object (or a table for --coverage). Exit code 0 online, 1 offline or error, 2 usage.
if (PHP_SAPI !== 'cli') {
	exit(1);
}
require_once __DIR__ . '/../protocol/gamedig/gamedig_lib.php';
require_once __DIR__ . '/../modules/config_games/server_config_parser.php';

$o = getopt('', array('type:', 'game:', 'host:', 'port:', 'players', 'timeout:', 'coverage', 'list'));
function out_json($data, $code)
{
	echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
	exit($code);
}

if (!gamedig_available()) {
	fwrite(STDERR, "GameDig is not available: needs node 18+ and protocol/gamedig/gamedig.bundle.mjs\n");
	exit(2);
}
if (isset($o['list'])) {
	out_json(gamedig_run(array('--list')), 0);
}

$dir = __DIR__ . '/../modules/config_games/server_configs/';
if (isset($o['coverage'])) {
	$rows = array();
	foreach (glob($dir . '*.xml*') as $file) {
		$xml = game_xml_merged_view($file); // query names may be set per OS
		if (!$xml) {
			continue;
		}
		$key = (string)$xml->game_key;
		$type = gamedig_type_for_game($key, (string)$xml->lgsl_query_name, (string)$xml->gameq_query_name);
		$rows[] = array('key' => $key, 'name' => (string)$xml->game_name, 'active' => substr($file, -4) === '.xml' ? 'yes' : 'no', 'type' => $type);
	}
	usort($rows, function ($a, $b) { return strcmp($a['active'] . $a['key'], $b['active'] . $b['key']) * -1; });
	foreach ($rows as $r) {
		printf("%-3s %-34s %-30s %s\n", $r['active'], $r['key'], $r['name'], $r['type'] === '' ? '-- none --' : $r['type']);
	}
	exit(0);
}

$host = isset($o['host']) ? (string)$o['host'] : '';
$port = isset($o['port']) ? (int)$o['port'] : 0;
$type = isset($o['type']) ? (string)$o['type'] : '';
$query_port = $port;
if ($type === '' && isset($o['game'])) {
	$file = $dir . basename((string)$o['game']) . '.xml';
	if (!is_file($file)) {
		$file .= '.inactive';
	}
	$xml = game_xml_merged_view($file);
	if (!$xml) {
		out_json(array('success' => false, 'error' => 'Unknown game key: ' . $o['game']), 2);
	}
	$type = gamedig_type_for_game((string)$xml->game_key, (string)$xml->lgsl_query_name, (string)$xml->gameq_query_name);
	if ($type === '') {
		out_json(array('success' => false, 'error' => 'No GameDig type for ' . $o['game']), 1);
	}
	require_once __DIR__ . '/../includes/game_query_port.php';
	$query_port = get_query_port($xml, $port);
}
if ($type === '' || $host === '' || $port < 1) {
	fwrite(STDERR, "usage: --type <id> | --game <game_key>, with --host <ip> --port <port>\n");
	exit(2);
}
$result = gamedig_query($type, $host, $query_port, array('players' => isset($o['players']), 'timeout_ms' => isset($o['timeout']) ? (int)$o['timeout'] : 3000));
unset($result['raw']);
$result['gamedig_type'] = $type;
out_json($result, $result['online'] ? 0 : 1);

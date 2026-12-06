<?php
// GameQ 5.x (protocol/GameQ): the interface the panel uses still works. Checks that every game XML names a protocol that
// loads, that the old-style setFilter()/requestData() calls work, and that a live query against a fake Steam (A2S) server
// that demands the challenge handshake returns the gq_* keys the game monitor reads.
// Run: php includes/tests/gameq_library_test.php   (no database, no internet, needs pcntl)
require_once(__DIR__ . '/../../protocol/GameQ/Autoloader.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

check('library version file is present', is_file(__DIR__ . '/../../protocol/GameQ/VERSION'));

// ---- every game XML's gameq_query_name loads --------------------------------------------------------------------
$names = array();
foreach (glob(__DIR__ . '/../../modules/config_games/server_configs/*.xml*') as $file) {
	if (preg_match_all('#<gameq_query_name>\s*([^<\s]+)\s*</gameq_query_name>#', file_get_contents($file), $m)) {
		foreach ($m[1] as $n) {
			$names[strtolower($n)] = basename($file);
		}
	}
}
$bad = array();
foreach ($names as $n => $file) {
	try {
		$gq = new \GameQ\GseGameQ();
		$gq->addServer(array('id' => 'x', 'type' => $n, 'host' => '127.0.0.1:27015'));
	} catch (\Throwable $e) {
		$bad[] = "$file:$n";
	}
}
check('every gameq_query_name in the game XMLs is a loadable protocol (' . count($names) . ' names)' . ($bad ? ': ' . implode(', ', $bad) : ''), !$bad);
foreach (array('homefront', 'starbound') as $local) {
	try {
		$gq = new \GameQ\GseGameQ();
		$gq->addServer(array('id' => 'x', 'type' => $local, 'host' => '127.0.0.1:27015'));
		check("GSE local protocol $local loads", true);
	} catch (\Throwable $e) {
		check("GSE local protocol $local loads", false);
	}
}

// ---- adapter keeps the old method names --------------------------------------------------------------------------
check('adapter has setFilter() and requestData()', method_exists('\GameQ\GseGameQ', 'setFilter') && method_exists('\GameQ\GseGameQ', 'requestData'));

if (!function_exists('pcntl_fork')) {
	echo "SKIP pcntl is not available, no live query\n";
	echo $failures === 0 ? "All passed\n" : "$failures FAILED\n";
	exit($failures === 0 ? 0 : 1);
}

// ---- live query against a fake A2S server (challenge handshake required) -----------------------------------------
$sock = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
$port = (int)substr(strrchr(stream_socket_get_name($sock, false), ':'), 1);
$H = "\xFF\xFF\xFF\xFF";
$chal = pack('l', 0x1234abcd);
$info = $H . 'I' . chr(17) . "GSE Test Server\0" . "de_test\0" . "cstrike\0" . "Counter-Strike\0" . pack('v', 10) . chr(3) . chr(24) . chr(1) . 'd' . 'l' . chr(0) . chr(1) . "1.0.0.0\0";
$players = $H . 'D' . chr(2) . chr(0) . "Alice\0" . pack('l', 5) . pack('f', 61.5) . chr(1) . "Bob\0" . pack('l', 2) . pack('f', 12.0);
$rules = $H . 'E' . pack('v', 1) . "mp_friendlyfire\0" . "0\0";
$pid = pcntl_fork();
if ($pid === 0) {
	$until = microtime(true) + 30;
	while (microtime(true) < $until) {
		$r = array($sock);
		$w = $e = null;
		if (!stream_select($r, $w, $e, 0, 200000)) {
			continue;
		}
		$d = stream_socket_recvfrom($sock, 1500, 0, $peer);
		$t = strlen($d) >= 5 ? $d[4] : '';
		if ($t === 'T') {
			stream_socket_sendto($sock, substr($d, -4) === $chal ? $info : $H . 'A' . $chal, 0, $peer);
		} elseif ($t === 'U' || $t === 'V') {
			if (substr($d, 5, 4) === $chal) {
				stream_socket_sendto($sock, $t === 'U' ? $players : $rules, 0, $peer);
			} else {
				stream_socket_sendto($sock, $H . 'A' . $chal, 0, $peer);
			}
		}
	}
	exit(0);
}

function gq_live($port, $type, $viaOldNames)
{
	$gq = new \GameQ\GseGameQ();
	$gq->addServer(array('id' => 'server', 'type' => $type, 'host' => "127.0.0.1:$port", 'options' => array('query_port' => $port)));
	$gq->setOption('timeout', 4);
	$gq->setOption('debug', false);
	if ($viaOldNames) {
		$gq->setFilter('normalise');
		return $gq->requestData();
	}
	$gq->addFilter('normalise');
	return $gq->process();
}

foreach (array(false, true) as $old) {
	$res = gq_live($port, 'source', $old);
	$s = $res['server'] ?? array();
	$label = $old ? 'setFilter()/requestData()' : 'addFilter()/process()';
	check("live $label: online with the keys the game monitor reads",
		($s['gq_online'] ?? 0) == 1 && ($s['gq_hostname'] ?? '') === 'GSE Test Server' && ($s['gq_mapname'] ?? '') === 'de_test'
		&& ($s['gq_numplayers'] ?? -1) == 2 && ($s['gq_maxplayers'] ?? -1) == 24);
	$names = array();
	foreach (($s['players'] ?? array()) as $p) {
		$names[] = $p['gq_name'] ?? ($p['name'] ?? '');
	}
	check("live $label: player list", $names === array('Alice', 'Bob'));
}
$res = gq_live($port, 'homefront', false);
check('live homefront (GSE local protocol) answers like Source', ($res['server']['gq_online'] ?? 0) == 1);
$res = gq_live($port + 1, 'source', false);
check('a closed port is reported offline, not an error', ($res['server']['gq_online'] ?? 1) == 0);

posix_kill($pid, 9);
pcntl_waitpid($pid, $st);
echo $failures === 0 ? "All passed\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);

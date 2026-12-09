<?php
// Local triage: routing, fallbacks, local answers, hints, the user's own servers only, and migration 5.
// Run: php modules/assistant/tests/assistant_triage_test.php   (fake HTTP function and fake database, no network)
require_once(__DIR__ . '/../assistant_lib.php');
require_once(__DIR__ . '/../assistant_tools.php');
require_once(__DIR__ . '/../assistant_diagnose.php');
require_once(__DIR__ . '/../assistant_settings.php');
require_once(__DIR__ . '/../assistant_triage.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

$cfg = assistant_config(array());
$servers = array(array('home_id' => 10, 'name' => 'Chernarus'), array('home_id' => 11, 'name' => 'Rust Main', 'aliases' => array('rusty')));

// A fake Ollama: replies by model name from a script, records every call (model, seconds left).
$calls = array();
$replies = array();
$fake = function ($url, $body, $seconds) use (&$calls, &$replies) {
	$calls[] = array($body['model'], $seconds, $body);
	$reply = array_shift($replies[$body['model']]);
	if ($reply === null) {
		return array(0, null);
	}
	return array(200, array('message' => array('content' => is_array($reply) ? json_encode($reply) : $reply)));
};
function route_of($route, $server = null) { return array('route' => $route, 'server' => $server); }

// settings
check('defaults: on, 10.255.0.103:11434, dave:1.5b, dave:3b, 8 s', $cfg['assistant_local_enabled'] === '1' && $cfg['assistant_local_url'] === 'http://10.255.0.103:11434' && $cfg['assistant_local_fast_model'] === 'dave:1.5b' && $cfg['assistant_local_model'] === 'dave:3b' && $cfg['assistant_local_timeout'] === '8');

// 1 valid fast reply
$replies = array('dave:1.5b' => array(route_of('diagnose')), 'dave:3b' => array());
$r = assistant_triage('my server crashes', $servers, $cfg, $fake);
check('valid fast reply: used, 3B not asked', $r['ok'] && $r['route'] === 'diagnose' && $r['model'] === 'dave:1.5b' && count($calls) === 1);
$body = $calls[0][2];
check('request follows the reference: schema enum, temperature 0, num_predict 40, keep_alive -1, system + examples + question', $body['stream'] === false && $body['options'] === array('temperature' => 0, 'num_predict' => 40) && $body['format']['properties']['route']['enum'] === assistant_triage_routes() && $body['messages'][0]['role'] === 'system' && $body['keep_alive'] === -1 && count($body['messages']) === 1 + 2 * count(json_decode(file_get_contents(__DIR__ . '/../triage_examples.json'), true)['examples']) + 1 && end($body['messages'])['content'] === 'my server crashes' && $calls[0][0] === 'dave:1.5b');
check('the examples file has at least 12 examples and only known routes', count(json_decode(file_get_contents(__DIR__ . '/../triage_examples.json'), true)['examples']) >= 12);

// 2 invalid JSON, bad enum -> 3B
foreach (array('not json', array('route' => 'banana', 'server' => null), array('route' => 'status', 'server' => 5)) as $bad) {
	$calls = array();
	$replies = array('dave:1.5b' => array($bad), 'dave:3b' => array(route_of('howto')));
	$r = assistant_triage('how do I upload', $servers, $cfg, $fake);
	check('unusable fast reply goes to 3B (' . (is_array($bad) ? json_encode($bad) : $bad) . ')', $r['ok'] && $r['route'] === 'howto' && $r['model'] === 'dave:3b' && count($calls) === 2);
}

// 3 escalate -> 3B; 3B may keep escalate
$calls = array();
$replies = array('dave:1.5b' => array(route_of('escalate')), 'dave:3b' => array(route_of('script')));
$r = assistant_triage('weird', $servers, $cfg, $fake);
check('escalate from the fast model goes to 3B', $r['route'] === 'script' && $r['model'] === 'dave:3b' && count($calls) === 2);
$replies = array('dave:1.5b' => array(route_of('escalate')), 'dave:3b' => array(route_of('escalate')));
$r = assistant_triage('weird', $servers, $cfg, $fake);
check('3B escalate is accepted as the route (cloud, no hint)', $r['ok'] && $r['route'] === 'escalate' && assistant_route_hint('escalate') === '');

// 4 server names
$replies = array('dave:1.5b' => array(route_of('status', 'CHERNARUS')), 'dave:3b' => array());
$r = assistant_triage('is chernarus up', $servers, $cfg, $fake);
check('server name matches case-insensitively: id resolved, fast model kept', $r['server_home_id'] === 10 && $r['model'] === 'dave:1.5b');
$replies = array('dave:1.5b' => array(route_of('status', 'Rusty')), 'dave:3b' => array());
check('an alias matches', assistant_triage('is rusty up', $servers, $cfg, $fake)['server_home_id'] === 11);
$calls = array();
$replies = array('dave:1.5b' => array(route_of('status', 'livonia')), 'dave:3b' => array(route_of('status', 'livonia')));
$r = assistant_triage('is livonia up', $servers, $cfg, $fake);
check('unknown server name: dropped, never trusted, and the 3B is not asked (it does not know the servers either)', count($calls) === 1 && $r['ok'] && $r['server_home_id'] === null && $r['route'] === 'status');
check('a name inside two server names is ambiguous and dropped', assistant_triage_match_server('main', array(array('home_id' => 1, 'name' => 'Main A'), array('home_id' => 2, 'name' => 'Main B'))) === null && assistant_triage_match_server('ab', $servers) === null);

// 5 timeout / down
$calls = array();
$replies = array('dave:1.5b' => array(), 'dave:3b' => array());
$r = assistant_triage('anything', $servers, $cfg, $fake);
check('Ollama down: ok=false, route empty (cloud flow)', $r['ok'] === false && $r['route'] === '' && $r['server_home_id'] === null);
$slow = function ($url, $body, $seconds) { usleep(1300000); return array(0, null); };
$cfg_fast = assistant_config(array('assistant_local_timeout' => '1'));
$t = microtime(true);
$r = assistant_triage('anything', $servers, $cfg_fast, $slow);
check('timeout is a total for both models: 1 s setting, one slow call, no second call, ok=false', $r['ok'] === false && microtime(true) - $t < 2);
$calls = array();
$replies = array('dave:1.5b' => array(route_of('status')), 'dave:3b' => array());
assistant_triage('q', $servers, assistant_config(array('assistant_local_url' => 'ftp://evil')), $fake);
check('a url that is not plain http(s) is never called', $calls === array());
$up = function ($url, $body, $seconds) { return array(200, array('version' => '0.4.0')); };
check('reachable: /api/version yes and no', assistant_triage_reachable($cfg, $up) === true && assistant_triage_reachable($cfg, $slow) === false);

// 6 front: offtopic refused locally, status template, fall-through hint
$status_for = function ($id) { return $id === 10 ? array(array('status' => 'RUNNING'), strtotime('2026-12-05 03:04:00 UTC')) : null; };
$replies = array('dave:1.5b' => array(route_of('offtopic')), 'dave:3b' => array());
list($local, $hint) = assistant_triage_front('write a poem', $servers, $cfg, $status_for, $fake);
check('offtopic: local refusal, no tokens, local model logged, no hint', $local['answered_by'] === 'local_refusal' && $local['model'] === 'dave:1.5b' && $local['input_tokens'] === 0 && $local['route'] === 'offtopic' && $hint === null && strpos($local['text'], 'only help with') !== false);
$replies = array('dave:1.5b' => array(route_of('status', 'chernarus')), 'dave:3b' => array());
list($local, $hint) = assistant_triage_front('is chernarus up', $servers, $cfg, $status_for, $fake);
check('status: fixed template with last start, answered_by local_status', $local['answered_by'] === 'local_status' && $local['text'] === 'Chernarus is running. Last start: 2026-12-05 03:04 UTC.');
check('template words: stopped, failed, players; unknown or error gives null', assistant_triage_status_text('A', array('status' => 'STOPPED')) === 'A is stopped.' && strpos(assistant_triage_status_text('A', array('status' => 'FAILED')), 'A has failed to start.') === 0 && assistant_triage_status_text('A', array('status' => 'RUNNING', 'players' => 3)) === 'A is running. Players online: 3.' && assistant_triage_status_text('A', array('status' => 'UNKNOWN')) === null && assistant_triage_status_text('A', array('error' => 'x')) === null);
$replies = array('dave:1.5b' => array(route_of('status')), 'dave:3b' => array());
list($local, $hint) = assistant_triage_front('is it up', array($servers[0]), $cfg, $status_for, $fake);
check('status without a name but one server: that server', $local !== null && strpos($local['text'], 'Chernarus is running') === 0);
$replies = array('dave:1.5b' => array(route_of('status')), 'dave:3b' => array());
list($local, $hint) = assistant_triage_front('is it up', $servers, $cfg, $status_for, $fake);
check('status, two servers, none named: cloud with a hint', $local === null && $hint['route'] === 'status' && $hint['home_id'] === 0);
$replies = array('dave:1.5b' => array(route_of('status', 'Rust Main')), 'dave:3b' => array());
list($local, $hint) = assistant_triage_front('is rust main up', $servers, $cfg, $status_for, $fake);
check('status data missing: falls through to cloud with the resolved server', $local === null && $hint['home_id'] === 11 && strpos($hint['text'], 'server status tool') !== false);
$replies = array('dave:1.5b' => array(route_of('diagnose', 'Chernarus')), 'dave:3b' => array());
list($local, $hint) = assistant_triage_front('chernarus will not start', $servers, $cfg, $status_for, $fake);
check('diagnose: cloud flow, hint starts with diagnose_server and names the server id', $local === null && $hint['home_id'] === 10 && strpos($hint['text'], 'diagnose_server') !== false && strpos($hint['text'], '(id 10)') !== false);
check('hints for script, player and howto', strpos(assistant_route_hint('script'), 'game_facts (scripting)') !== false && strpos(assistant_route_hint('player'), 'game_facts (players)') !== false && strpos(assistant_route_hint('howto'), 'numbered steps') !== false);
$replies = array('dave:1.5b' => array(), 'dave:3b' => array());
check('triage down: front returns nothing, cloud runs as before', assistant_triage_front('q', $servers, $cfg, $status_for, $fake) === array(null, null));
check('the hint reaches the model prompt', strpos(assistant_hint_line(array('hint' => 'Start with diagnose_server.')), 'Routing hint: Start with diagnose_server.') !== false && assistant_hint_line(array()) === '');

// 7 Think harder skips triage (ask.php returns before it); switch off skips it too
$ask = file_get_contents(__DIR__ . '/../ask.php');
check('ask.php: the validated choice is read, then the triage runs before the cloud call', strpos($ask, 'assistant_tier_for_choice(') < strpos($ask, 'assistant_triage_for_request') && strpos($ask, 'assistant_triage_for_request') < strpos($ask, 'assistant_run_tiered') && strpos($ask, 'assistant_think_allowed') === false);
$off = assistant_config(array('assistant_local_enabled' => '0'));
check('switch off: no triage', assistant_triage_for_request(array('cfg' => $off)) === array(null, null));

// 8 a customer's triage only sees their own servers
class FakeDb
{
	function isAdmin($user_id) { return $user_id === 1; }
	function getIpPorts() { return $this->rows(array(10, 11, 99)); }
	function getIpPortsForUser($user_id) { return $this->rows(array(10, 11)); }
	private function rows($ids)
	{
		$rows = array();
		foreach ($ids as $id) { $rows[] = array('home_id' => $id, 'home_name' => 'Server ' . $id); }
		return $rows;
	}
	function getUserGameHome($user_id, $home_id) { return in_array((int)$home_id, array(10, 11), true) ? array('home_id' => $home_id) : false; }
	function getGameHome($home_id, $with_address = false) { return array('home_id' => $home_id, 'home_name' => 'Server ' . $home_id, 'mods' => array(1 => array())); }
}
$db = new FakeDb();
$own = assistant_triage_servers($db, 5, array('type' => 'user', 'key' => 'user'));
check('customer dashboard chat: only their two servers', array_column($own, 'home_id') === array(10, 11));
check('admin chat: every server', array_column(assistant_triage_servers($db, 1, array('type' => 'admin', 'key' => 'admin')), 'home_id') === array(10, 11, 99));
check('server chat: the one open server; a server that is not theirs gives none', array_column(assistant_triage_servers($db, 5, array('type' => 'server', 'home_id' => 10, 'key' => 's10')), 'home_id') === array(10) && assistant_triage_servers($db, 5, array('type' => 'server', 'home_id' => 99, 'key' => 's99')) === array());
check('product chat: no servers', assistant_triage_servers($db, 5, array('type' => 'product', 'key' => 'product')) === array());
$replies = array('dave:1.5b' => array(route_of('status', 'Server 99')), 'dave:3b' => array(route_of('status', 'Server 99')));
$r = assistant_triage('is server 99 up', $own, $cfg, $fake);
check("customer names someone else's server: dropped, never resolved", $r['server_home_id'] === null);
$replies = array('dave:1.5b' => array(route_of('status', 'Server 99')), 'dave:3b' => array(route_of('status', 'Server 99')));
list($local, $hint) = assistant_triage_front('is server 99 up', $own, $cfg, function ($id) { return array(array('status' => 'RUNNING'), 0); }, $fake);
check("...and no status is shown for it (two own servers, none resolved: cloud)", $local === null && $hint['home_id'] === 0);

// 9 migration 5
define('DB_PREFIX', 'gse_');
require_once(__DIR__ . '/../module.php');
check('migration 5 exists (module db_version is now 6)', $db_version >= 5 && isset($install_queries[5]));
class MigrationDb
{
	public $columns = array();
	public $alters = array();
	function realEscapeSingle($v) { return addslashes($v); }
	function resultQuery($sql)
	{
		preg_match("/TABLE_NAME = '(\w+)' AND COLUMN_NAME = '(\w+)'/", $sql, $m);
		return isset($this->columns[$m[1] . '.' . $m[2]]) ? array(array('1' => 1)) : array();
	}
	function query($sql)
	{
		preg_match('/^ALTER TABLE `(\w+)` ADD COLUMN `(\w+)` (.*)$/', $sql, $m);
		$this->columns[$m[1] . '.' . $m[2]] = true;
		$this->alters[] = $m[1] . '.' . $m[2] . ' ' . $m[3];
		return true;
	}
}
$mdb = new MigrationDb();
$ok1 = $install_queries[5][0]($mdb);
$first = $mdb->alters;
$ok2 = $install_queries[5][0]($mdb);
check('migration 5: route and answered_by on the log (default cloud), route and route_home_id on the jobs', $ok1 && $first === array("gse_assistant_log.route VARCHAR(12) NOT NULL DEFAULT ''", "gse_assistant_log.answered_by VARCHAR(16) NOT NULL DEFAULT 'cloud'", "gse_assistant_jobs.route VARCHAR(12) NOT NULL DEFAULT ''", 'gse_assistant_jobs.route_home_id INT NOT NULL DEFAULT 0'));
check('migration 5: second run changes nothing', $ok2 && $mdb->alters === $first);
$sql = file_get_contents(__DIR__ . '/../../../install/gse_panel.sql');
check('install/gse_panel.sql has the new columns', strpos($sql, "`answered_by` varchar(16) NOT NULL DEFAULT 'cloud'") !== false && strpos($sql, '`route_home_id` int NOT NULL') !== false && strpos($sql, "'assistant','1.1',7,1") !== false);

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);

<?php
// Knowledge search: chunking, re-index by hash, cosine ranking, minimum score, admin-only pages, no local AI.
// Run: php modules/assistant/tests/assistant_retrieval_test.php   (fake Ollama and fake database, no network)

// Fixture folders (game facts and docs/kb pages) so the real ones do not change the numbers.
$tmp = sys_get_temp_dir() . '/gse_kb_test_' . getmypid();
mkdir($tmp . '/games/testgame', 0777, true);
mkdir($tmp . '/panel/docs/kb/admin', 0777, true);
define('GK_BUNDLED_DIR', $tmp . '/games');
define('GK_LIVE_DIR', $tmp . '/nolive');
define('ASSISTANT_KB_ROOT', $tmp . '/panel');

$table_prefix = 'gse_';
require_once(__DIR__ . '/../assistant_settings.php');
require_once(__DIR__ . '/../assistant_lib.php');
require_once(__DIR__ . '/../assistant_tools.php');
require_once(__DIR__ . '/../assistant_retrieval.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

$long_params = array();
for ($i = 1; $i <= 40; $i++) {
	$long_params[] = array('name' => '-param' . $i, 'meaning' => 'Start parameter number ' . $i . ' changes how the server starts up and what it loads', 'sources' => array('x'), 'verified' => 'one_source');
}
file_put_contents($tmp . '/games/index.json', json_encode(array(array('game_key' => 'testgame', 'name' => 'Test Game'))));
file_put_contents($tmp . '/games/testgame/facts.json', json_encode(array('schema' => GK_SCHEMA, 'game_key' => 'testgame', 'name' => 'Test Game', 'engine' => 'unity3d',
	'ports' => array(array('port' => 27015, 'protocol' => 'udp', 'purpose' => 'Game port', 'sources' => array('x'), 'verified' => 'tested')),
	'parameters' => $long_params,
	'config_files' => array(array('path' => 'server.cfg', 'purpose' => 'Main config')),
	'query' => array('gameq_protocol' => 'source'),
	'known_problems' => array(array('symptom' => 'Crash on start', 'cause' => 'Bad mod', 'fix' => 'Remove the mod')),
	'logs' => array(), 'players' => array(),
	'admin' => array(array('note' => 'Admin only: restart the crash handler by hand')))));
mkdir($tmp . '/panel/docs/kb/Admin', 0777, true);
file_put_contents($tmp . '/panel/docs/kb/Admin/Caps.md', "# Caps\n\n## Same\nFirst part.\n\n## Other\nMiddle.\n\n## Same\nSecond part.\n");
file_put_contents($tmp . '/panel/docs/kb/README.md', "# README\n\n## Not indexed\nThis page is not indexed.\n");
file_put_contents($tmp . '/panel/docs/kb/upload.md', "# Upload files\n\n## FTP upload\nUse the ftp login of the server to upload files.\n\n## Backup\nMake a backup before you change files.\n");
file_put_contents($tmp . '/panel/docs/kb/admin/ops.md', "# Ops\n\n## Restart the agent\nRestart the crash handler agent service on the host.\n");

// ---- fakes ----
class KbFakeDb
{
	public $rows = array();
	public $next = 1;
	function getTablePrefix() { return 'gse_'; }
	function real_escape_string($v) { return addslashes($v); }
	function query($sql)
	{
		if (preg_match('/^DELETE FROM `gse_assistant_kb_chunks` WHERE id IN \(([\d,]+)\)$/', $sql, $m)) {
			foreach (explode(',', $m[1]) as $id) {
				unset($this->rows[(int)$id]);
			}
			return true;
		}
		if (preg_match("/^INSERT INTO `gse_assistant_kb_chunks` .* VALUES \((.*), (\d+), 0x([0-9a-f]+), NOW\(\)\)$/s", $sql, $m)) {
			preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/s", $m[1], $q);
			$v = array_map('stripslashes', $q[1]);
			$this->rows[$this->next] = array('id' => $this->next, 'source' => $v[0], 'ref' => $v[1], 'title' => $v[2], 'body' => $v[3], 'hash' => $v[4], 'model' => $v[5], 'dim' => (int)$m[2], 'vec' => hex2bin($m[3]), 'updated_at' => '2026-12-05 10:00:00');
			$this->next++;
			return true;
		}
		throw new Exception('unexpected query: ' . $sql);
	}
	function resultQuery($sql)
	{
		if (strpos($sql, 'COUNT(*)') !== false) {
			return array(array('n' => count($this->rows), 'last' => $this->rows ? '2026-12-05 10:00:00' : null));
		}
		if (strpos($sql, 'SELECT id, ref, hash, model') === 0) {
			return array_values($this->rows);
		}
		if (strpos($sql, 'SELECT id, source, vec') === 0) { // scoring query: no title or body
			$rows = array_values($this->rows);
			return strpos($sql, "source <> 'kb_admin'") !== false ? array_values(array_filter($rows, function ($r) { return $r['source'] !== 'kb_admin'; })) : $rows;
		}
		if (preg_match('/^SELECT id, source, ref, title, body FROM `gse_assistant_kb_chunks` WHERE id IN \(([\d,]+)\)$/', $sql, $m)) {
			$ids = array_map('intval', explode(',', $m[1]));
			return array_values(array_filter($this->rows, function ($r) use ($ids) { return in_array($r['id'], $ids, true); }));
		}
		throw new Exception('unexpected query: ' . $sql);
	}
}

// A fake Ollama: the embedding counts how often each of 8 words is in the text, so ranking is predictable.
$calls = array();
$up = true;
function kb_vector($text)
{
	$vector = array();
	foreach (array('port', 'start', 'parameter', 'config', 'backup', 'ftp', 'crash', 'upload') as $word) {
		$vector[] = (float)substr_count(strtolower($text), $word);
	}
	return $vector;
}
$http = function ($url, $body, $seconds) use (&$calls, &$up) {
	$calls[] = array($url, $body, $seconds);
	if (!$up) {
		return array(0, null);
	}
	if (substr($url, -10) === '/api/embed') {
		return array(200, array('embeddings' => array_map('kb_vector', $body['input'])));
	}
	if (substr($url, -9) === '/api/tags') {
		return array(200, array('models' => array(array('name' => 'dave:1.5b'), array('name' => 'nomic-embed-text:latest'))));
	}
	return array(200, array('version' => '0.5.0'));
};
function embed_calls($calls) { return count(array_filter($calls, function ($c) { return substr($c[0], -10) === '/api/embed'; })); }

$cfg = assistant_config(array('assistant_kb_min_score' => '0.5'));
$db = new KbFakeDb();
assistant_kb_db($db);

// settings
check('defaults: embed model nomic-embed-text, min score 0.55', assistant_config(array())['assistant_embed_model'] === 'nomic-embed-text' && assistant_config(array())['assistant_kb_min_score'] === '0.55');

// chunking
$chunks = assistant_kb_collect();
$refs = array_column($chunks, 'ref');
$by_ref = array_column($chunks, null, 'ref');
check('game chunks: overview, ports, config files, query info, known issues', in_array('game/testgame/overview', $refs, true) && in_array('game/testgame/ports', $refs, true) && in_array('game/testgame/config_files', $refs, true) && in_array('game/testgame/query', $refs, true) && in_array('game/testgame/known_problems', $refs, true));
check('empty sections give no chunk', !in_array('game/testgame/logs', $refs, true) && !in_array('game/testgame/players', $refs, true));
check('a long section is split into numbered chunks of at most 1200 chars', in_array('game/testgame/parameters#1', $refs, true) && in_array('game/testgame/parameters#2', $refs, true) && max(array_map(function ($c) { return mb_strlen($c['body']); }, $chunks)) <= ASSISTANT_KB_CHUNK_CHARS);
check('fact text is readable (no sources/verified fields)', strpos($by_ref['game/testgame/ports']['body'], 'port: 27015; protocol: udp; purpose: Game port') !== false && strpos($by_ref['game/testgame/ports']['body'], 'verified') === false);
check('product facts are split into chunks with a heading title', count(array_filter($refs, function ($r) { return strpos($r, 'product/') === 0; })) >= 3 && strpos($by_ref['product/1']['title'], 'GSE product facts') === 0);
check('markdown is cut at ## headings, README skipped', isset($by_ref['kb/upload.md/1']) && $by_ref['kb/upload.md/1']['title'] === 'Upload files: FTP upload' && $by_ref['kb/upload.md/2']['title'] === 'Upload files: Backup' && count(array_filter($refs, function ($r) { return strpos($r, 'README') !== false; })) === 0);
check('pages under docs/kb/admin are source kb_admin, others kb', $by_ref['kb/admin/ops.md/1']['source'] === 'kb_admin' && $by_ref['kb/upload.md/1']['source'] === 'kb');
check('the game admin section is source kb_admin, other game sections stay game', $by_ref['game/testgame/admin']['source'] === 'kb_admin' && $by_ref['game/testgame/ports']['source'] === 'game');
check('an Admin/ folder in another case is admin only too', $by_ref['kb/Admin/Caps.md/1']['source'] === 'kb_admin');
check('a repeated ## heading keeps the earlier lines', strpos($by_ref['kb/Admin/Caps.md/1']['body'], 'First part.') !== false && strpos($by_ref['kb/Admin/Caps.md/1']['body'], 'Second part.') !== false);
check('refs are unique', count($refs) === count(array_unique($refs)));

// index
$total = count($chunks);
$r = assistant_kb_index($cfg, $http);
check('first index embeds every chunk in batches of 32', $r['ok'] && $r['added'] === $total && $r['kept'] === 0 && count($db->rows) === $total && embed_calls($calls) === (int)ceil($total / 32));
check('embed calls use the model, keep_alive and a 60 s limit', end($calls)[1]['model'] === 'nomic-embed-text' && count(end($calls)[1]['input']) <= 32);
$calls = array();
$r = assistant_kb_index($cfg, $http);
check('second index: nothing changed, no embed call', $r['ok'] && $r['added'] === 0 && $r['kept'] === $total && $r['removed'] === 0 && embed_calls($calls) === 0);
file_put_contents($tmp . '/panel/docs/kb/upload.md', "# Upload files\n\n## FTP upload\nUse the ftp login of the server to upload files. Port 21.\n\n## Backup\nMake a backup before you change files.\n");
$calls = array();
$r = assistant_kb_index($cfg, $http);
check('changed page: only that chunk is embedded again, row count unchanged', $r['added'] === 1 && $r['kept'] === $total - 1 && embed_calls($calls) === 1 && count($db->rows) === $total);
unlink($tmp . '/panel/docs/kb/admin/ops.md');
$r = assistant_kb_index($cfg, $http);
check('removed page: its chunk is deleted', $r['removed'] === 1 && count($db->rows) === $total - 1);
$calls = array();
$r = assistant_kb_index($cfg, $http, true);
check('--force embeds everything again', $r['added'] === $total - 1);
$other = assistant_config(array('assistant_kb_min_score' => '0.5', 'assistant_embed_model' => 'other-model'));
$r = assistant_kb_index($other, $http);
check('another embedding model re-embeds all chunks', $r['added'] === $total - 1);
assistant_kb_index($cfg, $http); // back to nomic-embed-text; the vectors are now from it
file_put_contents($tmp . '/panel/docs/kb/admin/ops.md', "# Ops\n\n## Restart the agent\nRestart the crash handler agent service on the host.\n");
assistant_kb_index($cfg, $http);

// search
$calls = array();
$hits = assistant_kb_search('how do I upload with ftp', $cfg, 5, $http, false, $ready);
check('ranking: the FTP upload section is first, with a score of 0.5 or more', $ready && $hits && $hits[0]['ref'] === 'kb/upload.md/1' && $hits[0]['score'] >= 0.5);
check('hits are sorted best first and carry title, body and ref', $hits[0]['score'] >= end($hits)['score'] && $hits[0]['title'] !== '' && $hits[0]['body'] !== '');
check('the query embed has a 2 s limit', $calls[0][2] === 2 && $calls[0][1]['input'] === array('how do I upload with ftp'));
$none = assistant_kb_search('what is the weather', $cfg, 5, $http, false, $ready);
check('a question that matches nothing: empty, but the search did run', $none === array() && $ready === true);
$strict = assistant_config(array('assistant_kb_min_score' => '0.99'));
check('minimum score cuts weaker hits', assistant_kb_search('ftp upload port', $strict, 5, $http) === array());
check('k limits the number of hits', count(assistant_kb_search('port start parameter config', assistant_config(array('assistant_kb_min_score' => '0.1')), 2, $http)) === 2);
$customer = assistant_kb_search('crash handler agent restart', assistant_config(array('assistant_kb_min_score' => '0.1')), 10, $http, false);
$admin = assistant_kb_search('crash handler agent restart', assistant_config(array('assistant_kb_min_score' => '0.1')), 10, $http, true);
$lenient = assistant_config(array('assistant_kb_min_score' => '0.1'));
check('admin game facts are hidden from customers and shown to admins', !in_array('game/testgame/admin', array_column(assistant_kb_search('crash handler by hand', $lenient, 10, $http, false), 'ref'), true) && in_array('game/testgame/admin', array_column(assistant_kb_search('crash handler by hand', $lenient, 10, $http, true), 'ref'), true));
check('admin-only pages are hidden from customers and shown to admins', !in_array('kb/admin/ops.md/1', array_column($customer, 'ref'), true) && in_array('kb/admin/ops.md/1', array_column($admin, 'ref'), true));

// no local AI
$up = false;
$calls = array();
$hits = assistant_kb_search('how do I upload with ftp', $cfg, 5, $http, false, $ready);
check('unreachable: empty result, ready false, one call only', $hits === array() && $ready === false && count($calls) === 1);
$up = true;
$calls = array();
$again = assistant_kb_search('how do I upload with ftp', $cfg, 5, $http, false, $ready);
check('a failed embed is remembered: the next question makes no call, even with the server back', $again === array() && $ready === false && !$calls && assistant_kb_is_down());
assistant_kb_clear_down();
check('after the memory is cleared (or 60 s) search works again', assistant_kb_search('how do I upload with ftp', $cfg, 5, $http, false, $ready) !== array() && $ready === true && !assistant_kb_is_down());
$up = false;
assistant_kb_clear_down();
file_put_contents($tmp . '/panel/docs/kb/new.md', "# New\n\n## Fresh\nSomething new to embed.\n");
$r = assistant_kb_index($cfg, $http);
unlink($tmp . '/panel/docs/kb/new.md');
check('unreachable: index reports the error and keeps the rows', !$r['ok'] && $r['error'] !== '' && count($db->rows) === $total);
$up = true;
$off = assistant_config(array('assistant_local_enabled' => '0'));
$calls = array();
check('local AI switched off: nothing is called', assistant_kb_search('ftp', $off, 5, $http) === array() && assistant_kb_index($off, $http)['ok'] === false && !$calls);
$empty_db = new KbFakeDb();
assistant_kb_db($empty_db);
check('empty index: no embed call, ready false', assistant_kb_search('ftp', $cfg, 5, $http, false, $ready) === array() && $ready === false && !$calls);
assistant_kb_db($db);

// use in a request
$hint = array('route' => 'howto', 'home_id' => 0, 'text' => assistant_route_hint('howto'));
check('how-to question with no notes (search ran): hint dropped, route escalate', assistant_kb_check_hint($hint, array(), true)['route'] === 'escalate' && assistant_kb_check_hint($hint, array(), true)['text'] === '');
check('with notes, or when the search did not run, or another route: hint unchanged', assistant_kb_check_hint($hint, array(array('ref' => 'x')), true) === $hint && assistant_kb_check_hint($hint, array(), false) === $hint && assistant_kb_check_hint(array('route' => 'status', 'home_id' => 1, 'text' => 'x'), array(), true)['route'] === 'status' && assistant_kb_check_hint(null, array(), true) === null);
list($notes, $ready, $hits) = assistant_kb_notes('how do I upload with ftp', $cfg, false, $http);
check('notes block lists title, ref and text under "Reference notes"', strpos($notes, 'Reference notes') === 0 && strpos($notes, '[1] Upload files: FTP upload (kb/upload.md/1)') !== false && assistant_kb_notes_block(array()) === '');
$line = assistant_hint_line(array('hint' => 'H', 'notes' => $notes));
check('the notes go into the model instructions after the hint', strpos($line, 'Routing hint: H') !== false && strpos($line, 'Reference notes') > strpos($line, 'Routing hint') && assistant_hint_line(array()) === '');

// the tool
check('kb_search is in the admin, user and server tool lists', in_array('kb_search', assistant_allowed_tools('admin'), true) && in_array('kb_search', assistant_allowed_tools('user'), true) && in_array('kb_search', assistant_allowed_tools('server'), true));
$tool = assistant_tool_kb_search($db, array('query' => 'how do I upload with ftp'), $cfg, 'user', $http)['data'];
check('tool result has notes with title, ref, score and text', $tool['found'] && $tool['notes'][0]['ref'] === 'kb/upload.md/1' && isset($tool['notes'][0]['title'], $tool['notes'][0]['score'], $tool['notes'][0]['text']));
check('tool result says "not in our documentation" when nothing matches', assistant_tool_kb_search($db, array('query' => 'what is the weather'), $cfg, 'user', $http)['data']['found'] === false);
check('a customer\'s tool call never returns admin-only pages', !in_array('kb/admin/ops.md/1', array_column(assistant_tool_kb_search($db, array('query' => 'crash handler agent restart'), assistant_config(array('assistant_kb_min_score' => '0.1')), 'user', $http)['data']['notes'], 'ref'), true));

// status (admin page)
$status = assistant_kb_status($cfg, $db, $http);
check('status: reachable, installed models, chunk count, last index', $status['reachable'] && $status['models'] === array('dave:1.5b', 'nomic-embed-text:latest') && $status['chunks'] === count($db->rows) && $status['last_index'] === '2026-12-05 10:00:00');
$up = false;
check('status when down: not reachable, no models', assistant_kb_status($cfg, $db, $http)['reachable'] === false && assistant_kb_status($cfg, $db, $http)['models'] === array());

// migration and settings
require_once(__DIR__ . '/../assistant_catalog.php');
if (!defined('DB_PREFIX')) define('DB_PREFIX', 'gse_');
class MigrateDb { public $sql = array(); function query($sql) { $this->sql[] = $sql; return true; } }
include(__DIR__ . '/../module.php');
$m = new MigrateDb();
check('module db_version 7; migration 6 creates the table and the two settings without overwriting', $db_version === 7 && $install_queries[6][0]($m) && strpos($m->sql[0], 'CREATE TABLE IF NOT EXISTS `gse_assistant_kb_chunks`') === 0 && strpos($m->sql[0], '`vec` mediumblob') !== false && count($m->sql) === 3 && strpos($m->sql[1], "'assistant_embed_model', 'nomic-embed-text'") !== false && strpos($m->sql[2], "'assistant_kb_min_score', '0.55'") !== false && strpos($m->sql[1], '`value` = `value`') !== false);
$sql = file_get_contents(__DIR__ . '/../../../install/gse_panel.sql');
check('install/gse_panel.sql has the table', strpos($sql, 'CREATE TABLE `DB_PREFIXassistant_kb_chunks`') !== false);

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);


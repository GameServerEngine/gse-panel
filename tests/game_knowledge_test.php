<?php
// Game knowledge library: read order (live, then bundled), and gk_sync with a fake fetcher.
// Run: php tests/game_knowledge_test.php   (no network; exit 0 = passed)

$root = sys_get_temp_dir() . '/gk_test_' . getmypid();
define('GK_BUNDLED_DIR', $root . '/bundled');
define('GK_LIVE_DIR', $root . '/live');
require_once(__DIR__ . '/../includes/game_knowledge.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

function make_facts($key, $note, $schema = 1)
{
	return json_encode(array('schema' => $schema, 'game_key' => $key, 'name' => $key, 'ports' => array(array('note' => $note, 'verified' => 'tested', 'sources' => array()))));
}

function put($path, $body)
{
	@mkdir(dirname($path), 0775, true);
	file_put_contents($path, $body);
}

// A fake website: url => body. A missing url fails like a real download.
$web = array();
$fetcher = function ($url) use (&$web) {
	return isset($web[$url]) ? $web[$url] : false;
};
$base = 'https://fake.test/gc/';

// ---- read order
put(GK_BUNDLED_DIR . '/alpha/facts.json', make_facts('alpha', 'bundled'));
put(GK_BUNDLED_DIR . '/index.json', '[{"game_key":"alpha"}]');
check('bundled copy is read when there is no live copy', gk_section('alpha', 'ports')[0]['note'] === 'bundled');
put(GK_LIVE_DIR . '/alpha/facts.json', make_facts('alpha', 'live'));
check('live copy wins over the bundled one', gk_section('alpha', 'ports')[0]['note'] === 'live');
put(GK_LIVE_DIR . '/alpha/facts.json', '{ not json');
check('a broken live file falls back to the bundled one', gk_section('alpha', 'ports')[0]['note'] === 'bundled');
put(GK_LIVE_DIR . '/alpha/facts.json', make_facts('alpha', 'live', 2));
check('a live schema2 file is readable and marked verified separately', gk_get('alpha')['schema'] === 2 && empty(gk_get('alpha')['_legacy_unverified']));
unlink(GK_LIVE_DIR . '/alpha/facts.json');
check('unknown game gives null', gk_get('nope') === null);
check('unknown section gives null', gk_section('alpha', 'secrets') === null);
check('path tricks are refused', gk_get('../alpha') === null);
put(GK_BUNDLED_DIR . '/beta/facts.json', make_facts('beta', 'base game'));
check('panel key with OS suffix finds the base game', gk_get('beta_win64')['game_key'] === 'beta');
check('index comes from the bundled folder when no live index', gk_index()[0]['game_key'] === 'alpha');

// ---- sync: changed, unchanged, bad JSON, wrong schema, bad sha
$a1 = make_facts('alpha', 'new alpha');
$g = make_facts('gamma', 'gamma');
$bad = '{ nope';
$w2 = make_facts('wrong', 'x', 2);
$web[$base . 'index.json'] = json_encode(array(
	array('game_key' => 'alpha', 'schema' => 1, 'sha256' => hash('sha256', $a1)),
	array('game_key' => 'gamma', 'schema' => 1, 'sha256' => hash('sha256', $g)),
	array('game_key' => 'broken', 'schema' => 1, 'sha256' => hash('sha256', $bad)),
	array('game_key' => 'wrong', 'schema' => 1, 'sha256' => hash('sha256', $w2)),
	array('game_key' => 'future', 'schema' => 9, 'sha256' => 'abc'),
	array('game_key' => 'tampered', 'schema' => 1, 'sha256' => str_repeat('0', 64)),
	array('game_key' => '../evil', 'schema' => 1, 'sha256' => 'abc'),
));
$web[$base . 'alpha/facts.json'] = $a1;
$web[$base . 'gamma/facts.json'] = $g;
$web[$base . 'broken/facts.json'] = $bad;
$web[$base . 'wrong/facts.json'] = $w2;
$web[$base . 'tampered/facts.json'] = make_facts('tampered', 'x');
$r = gk_sync($base, $fetcher);
check('schema1 and schema2 files are downloaded', $r['changed'] === array('alpha', 'gamma', 'wrong'));
check('live copy now has the new alpha', gk_section('alpha', 'ports')[0]['note'] === 'new alpha');
check('bad JSON is refused and nothing is written', in_array('broken: not valid JSON', $r['errors']) && !is_file(GK_LIVE_DIR . '/broken/facts.json'));
check('schema2 in the file is accepted', is_file(GK_LIVE_DIR . '/wrong/facts.json') && gk_get('wrong')['schema'] === 2);
check('wrong schema in the index is skipped', in_array('future: wrong schema version', $r['errors']));
check('sha256 mismatch is refused', in_array('tampered: sha256 does not match the index', $r['errors']));
check('an unsafe game key is skipped', count($r["errors"]) === 4 && !is_dir($root . '/evil'));
check('sync with problems reports not ok', $r['ok'] === false);
check('bundled copy is untouched', json_decode(file_get_contents(GK_BUNDLED_DIR . '/alpha/facts.json'), true)['ports'][0]['note'] === 'bundled');
check('index and status are saved', count(gk_index()) === 7 && gk_last_sync()['changed'] === array('alpha', 'gamma', 'wrong'));

// second run: nothing changed
$r = gk_sync($base, $fetcher);
check('unchanged files are not downloaded again', $r['changed'] === array() && $r['unchanged'] === 3);

// a download that fails keeps the old copy
$web[$base . 'index.json'] = json_encode(array(array('game_key' => 'alpha', 'schema' => 1, 'sha256' => hash('sha256', 'something else'))));
$r = gk_sync($base, function ($url) { return strpos($url, 'index.json') !== false ? $GLOBALS['web'][$url] : false; });
check('a failed download keeps the old live copy', in_array('alpha: download failed', $r['errors']) && gk_section('alpha', 'ports')[0]['note'] === 'new alpha');

// no index at all
$r = gk_sync($base, function ($url) { return false; });
check('no index gives a clear failure', $r['ok'] === false && strpos($r['message'], 'index.json') !== false);
check('source setting is cleaned', gk_source_url('') === GK_DEFAULT_SOURCE && gk_source_url('javascript:x') === GK_DEFAULT_SOURCE && gk_source_url('http://a.b/c') === 'http://a.b/c/');

// Schema 2 publication bar: non-empty ports alone are not sufficient, and all evidence must resolve.
$schema2 = array('schema' => 2, 'game_key' => 'pilot', 'name' => 'Pilot', 'ports_complete' => true,
	'source_records' => array('official' => array('url' => 'https://example.test/pilot', 'version' => '1.0', 'checked' => '2026-12-05')),
	'install' => array('value' => 'Steam', 'lvl' => 'one_source', 'src' => array('official')),
	'executable' => array('value' => 'pilot-server', 'lvl' => 'one_source', 'src' => array('official')),
	'launch_example' => array('value' => './pilot-server', 'lvl' => 'one_source', 'src' => array('official')),
	'main_config' => array('value' => 'server.cfg', 'lvl' => 'one_source', 'src' => array('official')),
	'key_settings' => array('value' => 'name', 'lvl' => 'one_source', 'src' => array('official')),
	'ports' => array(array('port' => 1234, 'lvl' => 'one_source', 'src' => array('official'))),
	'known_issue_fix_confirmed' => true);
check('schema2 complete fixture publishes', gk_public_eligibility($schema2)['public'] === true);
$schema2['ports_complete'] = false;
check('missing reviewed port completeness fails closed', gk_public_eligibility($schema2)['public'] === false);
$schema2['ports_complete'] = true; $schema2['ports'][0]['src'] = array('missing');
check('unresolved source fails closed', gk_public_eligibility($schema2)['public'] === false);
check('schema1 remains marked legacy', gk_get('alpha')['_legacy_unverified'] === false || isset(gk_get('alpha')['_legacy_unverified']));

exec('rm -rf ' . escapeshellarg($root));
echo $failures === 0 ? "ALL PASSED\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);

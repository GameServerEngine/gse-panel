<?php
// Local AI admin: catalog validation, name validation, remove refused when assigned, role save, pull progress parsing,
// update recreates the dave models. Fake Ollama, no network.
// Run: php modules/assistant/tests/assistant_models_test.php

$table_prefix = 'gse_';
require_once(__DIR__ . '/../assistant_settings.php');
require_once(__DIR__ . '/../assistant_models.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

// ---- catalog
list($catalog, $problems) = assistant_models_catalog();
check('packaged catalog has no problems', $problems === array());
$must = array('qwen2.5:1.5b', 'qwen3:1.7b', 'qwen3:4b', 'llama3.2:3b', 'qwen2.5:3b', 'phi4-mini', 'nomic-embed-text');
check('catalog lists the required models', count(array_diff($must, array_keys($catalog))) === 0);
check('licences: llama check, qwen2.5:3b false, phi4 MIT, nomic embed recommended',
	$catalog['llama3.2:3b']['commercial_use'] === 'check' && $catalog['qwen2.5:3b']['commercial_use'] === false && $catalog['phi4-mini']['license'] === 'MIT'
	&& $catalog['nomic-embed-text']['role'] === 'embed' && $catalog['nomic-embed-text']['recommended'] && $catalog['qwen2.5:1.5b']['recommended']);
check('1.5b note records the measured 5-7 s as not a promise', strpos($catalog['qwen2.5:1.5b']['notes'], '5-7 s') !== false && strpos($catalog['qwen2.5:1.5b']['notes'], 'not a promise') !== false);

$tmp = sys_get_temp_dir() . '/gse_models_test_' . getmypid();
mkdir($tmp);
$good = array('name' => 'a:b', 'role' => 'answer', 'size_mb' => 1, 'ram_mb' => 1, 'license' => 'MIT', 'commercial_use' => true, 'notes' => 'n', 'recommended' => false);
file_put_contents($tmp . '/c.json', json_encode(array('models' => array(
	$good,
	array_merge($good, array('name' => 'bad;rm -rf')),
	array_merge($good, array('name' => 'c:d', 'role' => 'boss')),
	array_merge($good, array('name' => 'e:f', 'commercial_use' => 'maybe')),
	array_merge($good, array('name' => 'g:h', 'size_mb' => '5')),
	$good,
))));
list($entries, $problems) = assistant_models_catalog($tmp . '/c.json');
check('bad entries are reported and left out; duplicate is reported', array_keys($entries) === array('a:b') && count($problems) === 5);
list($entries, $problems) = assistant_models_catalog($tmp . '/missing.json');
check('missing catalog gives a problem and no entries', $entries === array() && count($problems) === 1);

// ---- names
foreach (array('qwen2.5:1.5b', 'phi4-mini', 'hf.co/user', 'library/name:7b-q4_K_M', 'nomic-embed-text') as $ok) {
	check('tag ok: ' . $ok, assistant_models_tag_ok($ok));
}
foreach (array('', 'a b', 'a;b', 'a$(id)', 'a`id`', 'a|b', 'a&b', "a\nb", '../x', 'a/../b', 'A:b', '-x', ':tag', 'a:', 'x"y', "x'y", str_repeat('a', 81), 'a/b/c') as $bad) {
	check('tag rejected: ' . json_encode($bad), !assistant_models_tag_ok($bad));
}
check('catalog name is allowed without custom', assistant_models_name_ok('qwen3:4b', $catalog, false));
check('unknown valid tag needs custom', !assistant_models_name_ok('mymodel:1b', $catalog, false) && assistant_models_name_ok('mymodel:1b', $catalog, true));
check('shell-ish name rejected even with custom', !assistant_models_name_ok('x;reboot', $catalog, true) && !assistant_models_name_ok('$(id)', $catalog, true));

// ---- licence acknowledgement
check('ack: true needs none; false, check and custom need it',
	!assistant_models_needs_ack('qwen3:4b', $catalog) && assistant_models_needs_ack('qwen2.5:3b', $catalog)
	&& assistant_models_needs_ack('llama3.2:3b', $catalog) && assistant_models_needs_ack('mymodel:1b', $catalog));

// ---- pull progress
$p = assistant_models_parse_pull_line('{"status":"pulling manifest"}');
check('pull: manifest line', $p['status'] === 'pulling manifest' && $p['percent'] === 0 && !$p['done'] && $p['error'] === '');
$p = assistant_models_parse_pull_line('{"status":"pulling abc","digest":"sha256:abc","total":1000,"completed":250}', $p);
check('pull: 25 percent', $p['percent'] === 25 && $p['status'] === 'pulling abc');
$p = assistant_models_parse_pull_line('not json', $p);
check('pull: junk line keeps progress', $p['percent'] === 25);
$p = assistant_models_parse_pull_line('{"status":"verifying sha256 digest"}', $p);
check('pull: status line keeps percent', $p['percent'] === 25 && $p['status'] === 'verifying sha256 digest');
$p = assistant_models_parse_pull_line('{"status":"success"}', $p);
check('pull: success is done at 100', $p['done'] && $p['percent'] === 100);
$e = assistant_models_parse_pull_line('{"error":"pull model manifest: file does not exist"}');
check('pull: error line', strpos($e['error'], 'does not exist') !== false && !$e['done']);
$o = assistant_models_parse_pull_line('{"status":"x","total":10,"completed":99}');
check('pull: percent capped at 100', $o['percent'] === 100);

// ---- run_pull and work with a fake stream
$job_file = $tmp . '/job.json';
$calls = array();
$http = function ($url, $body, $seconds) use (&$calls) {
	$calls[] = array($url, $body);
	if (substr($url, -9) === '/api/tags') {
		return array(200, array('models' => array(array('name' => 'qwen2.5:1.5b:latest'), array('name' => 'qwen2.5:1.5b'), array('name' => 'nomic-embed-text:latest'))));
	}
	if (substr($url, -11) === '/api/version') {
		return array(200, array('version' => '0.9.0'));
	}
	return array(200, array('status' => 'success'));
};
$stream = function ($url, $body, $on_line) {
	foreach (array('{"status":"pulling manifest"}', '{"status":"pulling x","total":200,"completed":100}', '{"status":"success"}') as $line) {
		$on_line($line);
	}
};
assistant_models_work('update', 'qwen2.5:1.5b', 'http://127.0.0.1:11434', $http, $stream, $job_file);
$job = assistant_models_job_read($job_file);
check('work: finished ok at 100', $job['finished'] === true && $job['ok'] === true && $job['percent'] === 100);
$created = array_values(array_filter($calls, function ($c) { return substr($c[0], -11) === '/api/create'; }));
check('update recreates dave:1.5b from the Modelfile (from, parameters, system), not dave:3b (no qwen2.5:3b)',
	count($created) === 1 && $created[0][1]['model'] === 'dave:1.5b' && $created[0][1]['from'] === 'qwen2.5:1.5b'
	&& $created[0][1]['parameters']['num_ctx'] === 4096 && $created[0][1]['parameters']['temperature'] === 0.1 && strpos($created[0][1]['system'], 'triage') !== false);
$calls = array();
assistant_models_work('install', 'qwen3:4b', 'http://127.0.0.1:11434', $http, $stream, $job_file);
check('install does not recreate dave models', count($calls) === 0);
$bad_stream = function ($url, $body, $on_line) {
	$on_line('{"error":"pull model manifest: file does not exist"}');
};
assistant_models_work('install', 'nope:1b', 'http://127.0.0.1:11434', $http, $bad_stream, $job_file);
$job = assistant_models_job_read($job_file);
check('work: pull error is recorded as failed', $job['finished'] && $job['ok'] === false && strpos($job['error'], 'does not exist') !== false);
$silent = function ($url, $body, $on_line) {
};
assistant_models_work('install', 'qwen3:4b', 'http://127.0.0.1:11434', $http, $silent, $job_file);
check('work: no answer from Ollama is a failure', assistant_models_job_read($job_file)['ok'] === false);
check('job running: fresh unfinished yes, finished no, stale no',
	assistant_models_job_running(array('updated' => time())) && !assistant_models_job_running(array('updated' => time(), 'finished' => true)) && !assistant_models_job_running(array('updated' => time() - 900)));

// ---- remove refused when assigned
$cfg = assistant_config(array('assistant_local_fast_model' => 'dave:1.5b', 'assistant_local_model' => '', 'assistant_embed_model' => 'nomic-embed-text'));
$dave = assistant_models_dave();
check('dave models are read from the packaged Modelfiles', isset($dave['dave:1.5b']) && isset($dave['dave:3b']) && $dave['dave:3b']['from'] === 'qwen2.5:3b');
check('remove refused: model in a role', assistant_models_remove_refusal('dave:1.5b', $cfg, $dave) !== '' && assistant_models_remove_refusal('nomic-embed-text', $cfg, $dave) !== '');
check('remove refused: :latest spelling of an assigned model', assistant_models_remove_refusal('nomic-embed-text:latest', $cfg, $dave) !== '');
check('remove refused: base of an assigned dave model', assistant_models_remove_refusal('qwen2.5:1.5b', $cfg, $dave) !== '');
check('remove allowed: unassigned model', assistant_models_remove_refusal('qwen3:4b', $cfg, $dave) === '' && assistant_models_remove_refusal('qwen2.5:3b', $cfg, $dave) === '');
check('remove refused: bad name', assistant_models_remove_refusal('x;y', $cfg, $dave) !== '');
$sent = null;
list($ok, $text) = assistant_models_delete('http://h:1', 'qwen3:4b', function ($url, $body, $s) use (&$sent) { $sent = array($url, $body); return array(200, null); });
check('delete sends the model name as JSON to /api/delete', $ok && $sent[0] === 'http://h:1/api/delete' && $sent[1] === array('model' => 'qwen3:4b'));

// ---- role save
$installed = array('dave:1.5b', 'qwen3:4b', 'nomic-embed-text:latest');
list($settings, $error) = assistant_models_roles_from_post(array('role_router' => 'dave:1.5b', 'role_answer' => 'qwen3:4b', 'role_embed' => 'nomic-embed-text:latest'), $installed);
check('roles saved to the existing settings', $error === '' && $settings === array('assistant_local_fast_model' => 'dave:1.5b', 'assistant_local_model' => 'qwen3:4b', 'assistant_embed_model' => 'nomic-embed-text:latest'));
list($settings, $error) = assistant_models_roles_from_post(array('role_router' => 'dave:1.5b', 'role_answer' => '', 'role_embed' => 'nomic-embed-text:latest'), $installed);
check('answer role may be empty', $error === '' && $settings['assistant_local_model'] === '');
list($settings, $error) = assistant_models_roles_from_post(array('role_router' => 'ghost:1b', 'role_answer' => '', 'role_embed' => 'nomic-embed-text:latest'), $installed);
check('a model that is not installed is refused', $error !== '' && $settings === array());
list($settings, $error) = assistant_models_roles_from_post(array('role_router' => 'dave:1.5b', 'role_answer' => ''), $installed);
check('a missing embed role is refused', $error !== '');

// ---- state and test
$state = assistant_models_state('http://h:1', function ($url, $body, $s) {
	if (substr($url, -12) === '/api/version') {
		return array(200, array('version' => '0.9.1'));
	}
	if (substr($url, -9) === '/api/tags') {
		return array(200, array('models' => array(array('name' => 'dave:1.5b', 'size' => 986 * 1048576, 'modified_at' => '2026-12-05T10:11:12.5Z', 'digest' => 'abcdef0123456789abcdef'))));
	}
	return array(200, array('models' => array(array('name' => 'dave:1.5b'))));
});
check('state: version, installed with short digest, loaded', $state['reachable'] && $state['version'] === '0.9.1' && $state['installed'][0]['digest'] === 'abcdef012345'
	&& $state['installed'][0]['size_mb'] === 986 && $state['loaded'] === array('dave:1.5b'));
$down = assistant_models_state('http://h:1', function ($url, $body, $s) { return array(0, null); });
check('state: unreachable', !$down['reachable'] && $down['installed'] === array());
check('host numbers only for a local address', assistant_models_host('http://10.0.0.5:11434') === null && is_array(assistant_models_host('http://127.0.0.1:11434')));
list($ok, $text) = assistant_models_test('http://h:1', 'x:1b', 'chat', function ($url, $body, $s) { return array(200, array('message' => array('content' => 'OK'))); });
check('test chat shows latency', $ok && preg_match('/ in \d+ ms/', $text));
list($ok, $text) = assistant_models_test('http://h:1', 'nomic-embed-text', 'embed', function ($url, $body, $s) { return array(200, array('embeddings' => array(array(0.1, 0.2)))); });
check('test embed shows the vector size', $ok && strpos($text, '2 numbers') !== false);
list($ok, $text) = assistant_models_test('http://h:1', 'x:1b', 'chat', function ($url, $body, $s) { return array(500, null); });
check('test failure is reported', !$ok);

array_map('unlink', glob($tmp . '/*'));
rmdir($tmp);
echo $failures === 0 ? "\nAll passed\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
?>

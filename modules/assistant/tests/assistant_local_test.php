<?php
// The local investigator: rules with full and with missing evidence, stale logs, knowledge answers with a fake local
// model, scope, the escalation package (redaction, size), the modes, the job package and migration 7.
// Run: php modules/assistant/tests/assistant_local_test.php   (no database, no agent, no network)
$table_prefix = 'gse_';
require_once(__DIR__ . '/../assistant_lib.php');
require_once(__DIR__ . '/../assistant_tools.php');
require_once(__DIR__ . '/../assistant_settings.php');
require_once(__DIR__ . '/../assistant_triage.php');
require_once(__DIR__ . '/../assistant_local.php');
require_once(__DIR__ . '/../assistant_usage.php');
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

$cfg = assistant_config(array());
$game = '/home/gameserver/gse/gameserver/9/gamefiles';

function base_raw()
{
	global $game;
	return array('contract' => 1, 'os' => 'linux', 'agent_version' => '1.13.0', 'home_id' => 9, 'home_path' => '/home/gameserver/gse/gameserver/9', 'game_path' => $game,
		'status' => array('state' => 'RUNNING', 'reason' => '', 'desired' => 'RUNNING', 'restarts' => 0, 'last_start_at' => '2026-12-04 08:00:00', 'last_exit_code' => 0),
		'logs' => array(array('name' => 'console.log', 'mtime' => '2026-12-04 19:00:00', 'size' => 10, 'stale' => false)),
		'agent_log' => array(), 'permissions' => array(),
		'ports' => array(array('port' => 27015, 'proto' => 'udp', 'listening' => true, 'owner_pid' => 2201, 'owner_name' => 'cs2', 'owned_by_home' => true)),
		'processes' => array('game_alive' => true, 'pids' => array(2201)),
		'memory' => array('total_mb' => 32000, 'free_mb' => 20000), 'disk' => array('total_mb' => 500000, 'free_mb' => 300000), 'events' => array(), 'findings' => array());
}

$calls = array();
// Fake world. $o: raw, diag_state, status (panel report or array('error')), log_text, log_error, hits, llm (callable or null), facts.
function make_deps(array $o)
{
	global $calls;
	$calls = array();
	$raw = isset($o['raw']) ? $o['raw'] : base_raw();
	$state = isset($o['diag_state']) ? $o['diag_state'] : 'ok';
	$diag = array('state' => $state, 'raw' => $state === 'ok' ? $raw : array(), 'agent' => array('id' => 3, 'name' => 'Dallas', 'os' => 'linux', 'online' => true));
	if (isset($o['agent_error'])) {
		$diag['error'] = $o['agent_error'];
	}
	return array(
		'server' => function ($id) use (&$calls) { $calls[] = 'server:' . $id; return array('name' => 'Texas CS2', 'game_key' => 'cs2', 'os' => 'linux', 'agent_version' => '1.13.0'); },
		'status' => function ($id) use ($o) { return isset($o['status']) ? $o['status'] : array('status' => 'RUNNING', 'last_error' => ''); },
		'diagnose' => function ($id) use ($diag) { return $diag; },
		'log' => function ($id) use ($o, $diag) {
			if (isset($o['log_error'])) {
				return array('', $o['log_error'], array());
			}
			list($wrapped, $info) = assistant_log_for_model(isset($o['log_text']) ? $o['log_text'] : 'Server tick 64', 'recent', $diag, '', 40, 3500);
			return array($wrapped, '', $info);
		},
		'facts' => function ($id, $key) { return 'cs2 known problems: none'; },
		'kb_search' => function ($q) use ($o) { return isset($o['hits']) ? $o['hits'] : array(); },
		'llm' => isset($o['llm']) ? $o['llm'] : function ($s, $u, $schema) { return null; },
	);
}

$servers = array(array('home_id' => 9, 'name' => 'Texas CS2'), array('home_id' => 12, 'name' => 'Rust Main'));
$admin_scope = array('type' => 'admin', 'servers' => $servers);
$server_scope = array('type' => 'server', 'home_id' => 9, 'servers' => array($servers[0]));
$diag_triage = array('route' => 'diagnose', 'server_home_id' => 9);

function with_finding($code, $fix = '', array $extra = array())
{
	$raw = base_raw();
	$raw['findings'] = array(array('severity' => 'red', 'code' => $code, 'text' => 'text of ' . $code, 'evidence' => 'evidence of ' . $code, 'fix' => $fix));
	return array_replace_recursive($raw, $extra);
}

// ---- every rule fires with full evidence, for the customer and the administrator -------------------------
$cases = array(
	array('exec_blocked', 'perm_exec_blocked', 'reset_acl:srcds_run', array(), 'srcds_run'),
	array('read_blocked', 'perm_read_blocked', 'reset_acl:cfg', array(), 'read'),
	array('wrong_owner', 'perm_wrong_owner', 'chown:cfg/server.cfg', array(), 'account'),
	array('no_exec_bit', 'perm_no_exec_bit', 'chmod_x:srcds_run', array(), 'srcds_run'),
	array('immutable_unlisted', 'perm_immutable_unlisted', '', array(), 'file'),
	array('noexec_mount', 'perm_noexec_mount', '', array(), 'Texas CS2'),
	array('port_taken', 'port_taken', 'kill_pid:4412', array('ports' => array(array('port' => 27015, 'proto' => 'udp', 'listening' => true, 'owner_pid' => 4412, 'owner_name' => 'srcds_old', 'owned_by_home' => false))), '27015'),
	array('low_memory', 'low_memory', '', array('memory' => array('total_mb' => 4000, 'free_mb' => 120)), '120 MB'),
	array('low_disk', 'low_disk', '', array('disk' => array('total_mb' => 5000, 'free_mb' => 90)), '90 MB'),
);
foreach ($cases as $case) {
	list($code, $rule, $fix, $extra, $needle) = $case;
	foreach (array('admin' => $admin_scope, 'customer' => $server_scope) as $who => $scope) {
		$raw = with_finding($code, $fix, $extra);
		$res = assistant_local_investigate('why does it not start', $diag_triage, $scope, $cfg, make_deps(array('raw' => $raw)));
		check("rule $rule fires for the $who with full evidence", isset($res['answered_by']) && $res['answered_by'] === 'rules' && in_array($rule, $res['evidence']['rules'], true) && stripos($res['text'], $needle) !== false);
	}
}
// start_failed and stale_log are symptoms: they fire next to a cause, and alone they escalate (what, not why)
foreach (array('start_failed' => array(array('status' => array('state' => 'FAILED', 'last_exit_code' => 5)), 'exit code 5'), 'stale_log' => array(array(), 'older than the last start')) as $code => $def) {
	foreach (array('admin' => $admin_scope, 'customer' => $server_scope) as $who => $scope) {
		$alone = assistant_local_investigate('why', $diag_triage, $scope, $cfg, make_deps(array('raw' => with_finding($code, '', $def[0]))));
		check("symptom $code alone escalates for the $who (symptom_without_cause)", !empty($alone['escalate']) && $alone['reason'] === 'symptom_without_cause' && strpos(implode(' ', $alone['package']['rules_tried']), 'only symptoms found') !== false);
		$raw = with_finding($code, '', $def[0]);
		$raw['findings'][] = array('severity' => 'yellow', 'code' => 'low_memory', 'text' => 'x', 'evidence' => 'y', 'fix' => '');
		$raw['memory'] = array('total_mb' => 4000, 'free_mb' => 120);
		$both = assistant_local_investigate('why', $diag_triage, $scope, $cfg, make_deps(array('raw' => $raw)));
		check("rule $code fires for the $who next to a cause, after it", isset($both['answered_by']) && $both['evidence']['rules'] === array('low_memory', $code) && stripos($both['text'], $def[1]) !== false);
	}
}
// agent offline and agent error
$res = assistant_local_investigate('why', $diag_triage, $server_scope, $cfg, make_deps(array('diag_state' => 'offline')));
check('rule agent_offline fires', isset($res['answered_by']) && $res['evidence']['rules'] === array('agent_offline') && strpos($res['text'], 'not answering') !== false);
$res = assistant_local_investigate('why', $diag_triage, $admin_scope, $cfg, make_deps(array('diag_state' => 'agent_error', 'agent_error' => 'unknown home')));
check('rule agent_error fires and the administrator sees the agent error', isset($res['answered_by']) && $res['evidence']['rules'] === array('agent_error') && strpos($res['text'], 'unknown home') !== false);
$res = assistant_local_investigate('why', $diag_triage, $server_scope, $cfg, make_deps(array('diag_state' => 'agent_error', 'agent_error' => 'unknown home')));
check('agent_error: the customer does not see the agent error text', isset($res['answered_by']) && strpos($res['text'], 'unknown home') === false);

// ---- healthy ------------------------------------------------------------------------------------------
$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, $cfg, make_deps(array()));
check('healthy: says it looks healthy with the evidence and asks what they see', isset($res['answered_by']) && $res['evidence']['rules'] === array('healthy') && strpos($res['text'], 'looks healthy') !== false && strpos($res['text'], '27015') !== false && strpos($res['text'], 'What exactly') !== false);

// ---- missing evidence: the rule does NOT fire ----------------------------------------------------------
$missing = array(
	'port_taken without the port list' => array(with_finding('port_taken', 'kill_pid:1'), function ($raw) { $raw['ports'] = array(); return $raw; }),
	'low_memory without memory numbers' => array(with_finding('low_memory'), function ($raw) { unset($raw['memory']); return $raw; }),
	'low_disk without disk numbers' => array(with_finding('low_disk'), function ($raw) { unset($raw['disk']); return $raw; }),
	'start_failed without an exit code' => array(with_finding('start_failed'), function ($raw) { unset($raw['status']['last_exit_code']); return $raw; }),
	'exec_blocked without a findings list' => array(with_finding('exec_blocked'), function ($raw) { unset($raw['findings']); return $raw; }),
);
foreach ($missing as $name => $def) {
	$raw = $def[1]($def[0]);
	$res = assistant_local_investigate('why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw)));
	check("missing evidence: $name does not answer locally", !empty($res['escalate']));
}
$raw = with_finding('port_taken', 'kill_pid:1');
$raw['ports'] = array();
$res = assistant_local_investigate('why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw)));
check('missing evidence: rules_tried names the missing piece', !empty($res['escalate']) && strpos(implode(' ', $res['package']['rules_tried']), 'port_taken: missing evidence (ports)') !== false);
// unavailable diagnostics are never "passed"
foreach (array('old', 'no_panel_support') as $state) {
	$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, $cfg, make_deps(array('diag_state' => $state)));
	check("diagnostics '$state': escalates, never healthy", !empty($res['escalate']) && $res['reason'] === 'diagnostics_unavailable:' . $state && strpos(implode(' ', $res['package']['unavailable']), 'agent diagnostics') !== false);
}
$res = assistant_local_investigate('why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => with_finding('weird_new_code'))));
check('a red finding with no rule escalates', !empty($res['escalate']) && strpos($res['reason'], 'weird_new_code') !== false);
$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, $cfg, make_deps(array('log_error' => 'Could not read the log (code 500).')));
check('healthy needs a readable log: no log, no healthy', !empty($res['escalate']));

// ---- stale logs ------------------------------------------------------------------------------------------
$raw = base_raw();
$raw['logs'] = array(array('name' => 'console.log', 'mtime' => '2026-12-03 04:25:40', 'size' => 10, 'stale' => false));
$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, $cfg, make_deps(array('raw' => $raw, 'log_text' => 'Could not bind to port 27015')));
check('stale log (older than the last start) never makes a server healthy', !empty($res['escalate']) && $res['package']['log']['stale'] === true);
check('stale log: its lines are marked [STALE] in the package', strpos(implode("\n", $res['package']['log']['lines']), '[STALE]') === 0);
check('stale log: listed as unavailable current evidence', strpos(implode(' ', $res['package']['unavailable']), 'older than the last start') !== false);

// ---- log freshness needs a known last start; healthy needs no findings at all ------------------------------------
$raw = base_raw();
unset($raw['status']['last_start_at']);
$ev = assistant_local_gather(array('home_id' => 9, 'name' => 'Texas CS2'), make_deps(array('raw' => $raw)), 'ok?', false);
check('unknown last start: log freshness is unavailable', empty($ev['have']['log_fresh']) && strpos(implode(' ', $ev['unavailable']), 'last start is unknown') !== false);
$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, $cfg, make_deps(array('raw' => $raw)));
check('unknown last start: the healthy rule cannot fire', !empty($res['escalate']));
$raw = base_raw();
$raw['findings'] = array(array('severity' => 'yellow', 'code' => 'weird_note', 'text' => 'a note', 'evidence' => 'e', 'fix' => ''));
$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, $cfg, make_deps(array('raw' => $raw)));
check('healthy needs NO findings, not even a non-red one', !isset($res['answered_by']) || $res['evidence']['rules'] !== array('healthy'));

// ---- the shared deadline -------------------------------------------------------------------------------------------
$log_calls = 0;
$deps = make_deps(array());
$deps['diagnose'] = function ($id) use (&$log_calls) { $log_calls += 100; return array('state' => 'ok', 'raw' => base_raw()); };
$deps['log'] = function ($id) use (&$log_calls) { $log_calls += 1; return array('', 'x', array()); };
$deps['status'] = function ($id) { return array('error' => 'The machine this server runs on is not answering.'); };
$ev = assistant_local_gather(array('home_id' => 9, 'name' => 'Texas CS2'), $deps, 'ok?', false, microtime(true) + 60);
check('status says the agent is not answering: diagnose and log are not called', $log_calls === 0 && strpos(implode(' | ', $ev['unavailable']), 'agent diagnostics (the agent is not answering)') !== false && strpos(implode(' | ', $ev['unavailable']), 'log (the agent is not answering)') !== false);
$log_calls = 0;
$deps['status'] = function ($id) { return array('status' => 'RUNNING', 'last_error' => ''); };
$ev = assistant_local_gather(array('home_id' => 9, 'name' => 'Texas CS2'), $deps, 'ok?', false, microtime(true) - 1);
check('over the deadline: nothing more is read, each piece is recorded unavailable', $log_calls === 0 && strpos(implode(' | ', $ev['unavailable']), 'not gathered in time') !== false && empty($ev['have']['log']));
$res = assistant_local_investigate('is it ok?', $diag_triage, $server_scope, array('assistant_local_deadline' => '1') + $cfg, array('status' => $deps['status'], 'server' => $deps['server'], 'diagnose' => function ($id) { usleep(1300000); return array('state' => 'ok', 'raw' => base_raw()); }, 'log' => $deps['log']));
check('a slow read uses up the shared deadline: later reads skipped and the question escalates', !empty($res['escalate']) && strpos(implode(' | ', $res['package']['unavailable']), 'log (not gathered in time)') !== false);
check('deadline setting: default 4 seconds, 1 to 30', assistant_config(array())['assistant_local_deadline'] === '4' && isset(assistant_setting_defs()['assistant_local_deadline']));

// ---- customer versus administrator wording ---------------------------------------------------------------------
$raw = with_finding('port_taken', 'kill_pid:4412', array('ports' => array(array('port' => 27015, 'proto' => 'udp', 'listening' => true, 'owner_pid' => 4412, 'owner_name' => 'srcds_old', 'owned_by_home' => false))));
$customer = assistant_local_investigate('why', $diag_triage, $server_scope, $cfg, make_deps(array('raw' => $raw)));
$admin = assistant_local_investigate('why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw)));
check('customer text hides the process name, pid and agent detail', strpos($customer['text'], 'srcds_old') === false && strpos($customer['text'], '4412') === false && strpos($customer['text'], 'Dallas') === false && strpos($customer['text'], 'support') !== false);
check('admin text has the owner, the pid and the one-line fix', strpos($admin['text'], 'srcds_old') !== false && strpos($admin['text'], 'pid 4412') !== false && strpos($admin['text'], 'kill 4412') !== false);
$raw = with_finding('exec_blocked', 'reset_acl:srcds_run');
$raw['findings'][0]['evidence'] = 'DENY GSE\\gameserver S-1-5-21-1-2-3-1004';
$c = assistant_local_investigate('why', $diag_triage, $server_scope, $cfg, make_deps(array('raw' => $raw)));
check('customer never sees the evidence line or the account', strpos($c['text'], 'DENY') === false && strpos($c['text'], 'S-1-5') === false);
$leak = false;
foreach (assistant_local_rules() as $rule) {
	foreach (array('owner', 'pid', 'evidence', 'fix_line', 'agent_error', 'finding_text') as $secret) {
		$parts = array_merge(array($rule['customer_text']), (array)$rule['fix']['customer'], (array)$rule['verification']['customer']);
		foreach ($parts as $part) {
			$leak = $leak || strpos($part, '{' . $secret) !== false;
		}
	}
}
check('no rule uses an administrator-only placeholder in a customer text', !$leak);
check('every rule has the required fields and covers the finding codes', count(assistant_local_rules()) === 14 && count(array_filter(assistant_local_rules(), function ($r) { return isset($r['rule_id'], $r['required_evidence'], $r['severity'], $r['customer_text'], $r['admin_text'], $r['fix'], $r['verification'], $r['source']); })) === 14);

// ---- scope: another account's server is ignored ----------------------------------------------------------------
$mine = array(array('home_id' => 9, 'name' => 'Texas CS2'), array('home_id' => 12, 'name' => 'Rust Main'));
$res = assistant_local_investigate('why is Dallas 99 down', array('route' => 'diagnose', 'server_home_id' => 99), array('type' => 'user', 'servers' => $mine), $cfg, make_deps(array()));
check('a server that is not the asker\'s is ignored (never read)', !empty($res['escalate']) && $res['reason'] === 'server_not_identified' && !in_array('server:99', $calls, true) && $calls === array());
$res = assistant_local_investigate('why', array('route' => 'diagnose', 'server_home_id' => 99), array('type' => 'user', 'servers' => array($mine[0])), $cfg, make_deps(array()));
check('with one own server, a foreign id falls back to the own server only', isset($res['answered_by']) && in_array('server:9', $calls, true) && !in_array('server:99', $calls, true));
$res = assistant_local_investigate('why', array('route' => 'diagnose', 'server_home_id' => 12), array('type' => 'server', 'home_id' => 9, 'servers' => array($mine[0])), $cfg, make_deps(array()));
check('a server chat cannot be pointed at another server by the triage', in_array('server:9', $calls, true) && !in_array('server:12', $calls, true));

// ---- knowledge answers with a fake local model -----------------------------------------------------------------
$hit = array('source' => 'kb', 'ref' => 'kb/ftp.md#1', 'title' => 'FTP', 'body' => 'Open Files, choose FTP and use the host and port shown there.', 'score' => 0.82);
$howto = array('route' => 'howto', 'server_home_id' => null);
$prompts = array();
$good = function ($s, $u, $schema) use (&$prompts) { $prompts[] = array($s, $u, $schema); return json_encode(array('answer' => 'Open Files, then FTP, and use the host and port shown.')); };
$res = assistant_local_investigate('how do I use ftp', $howto, $server_scope, $cfg, make_deps(array('hits' => array($hit), 'llm' => $good)));
check('kb high score: local model answers from the snippets', isset($res['answered_by']) && $res['answered_by'] === 'local_llm' && strpos($res['text'], 'FTP') !== false && $res['evidence']['kb'] === array('kb/ftp.md#1'));
check('kb high score: the prompt holds only the snippet text and the question; the schema asks for {answer}', strpos($prompts[0][1], 'host and port shown there') !== false && strpos($prompts[0][1], 'how do I use ftp') !== false && isset($prompts[0][2]['properties']['answer']));
$low = $hit;
$low['score'] = 0.61;
$res = assistant_local_investigate('how do I use ftp', $howto, $server_scope, $cfg, make_deps(array('hits' => array($low), 'llm' => $good)));
check('kb low score: escalates with the hits in the package', !empty($res['escalate']) && $res['reason'] === 'kb_low_score:0.61' && $res['package']['kb'][0]['ref'] === 'kb/ftp.md#1');
$res = assistant_local_investigate('how do I use ftp', $howto, $server_scope, $cfg, make_deps(array('hits' => array())));
check('kb no hits: escalates', !empty($res['escalate']) && $res['reason'] === 'kb_no_hits');
$strict = $cfg;
$strict['assistant_kb_answer_score'] = '0.90';
$res = assistant_local_investigate('how do I use ftp', $howto, $server_scope, $strict, make_deps(array('hits' => array($hit), 'llm' => $good)));
check('the answer score is a setting (0.90 escalates a 0.82 hit); default is 0.70', !empty($res['escalate']) && $cfg['assistant_kb_answer_score'] === '0.7');
// A slow, failing or unusable local model never escalates a question whose notes scored above the threshold: the notes answer.
function is_notes_answer($res, $title)
{
	return isset($res['answered_by']) && $res['answered_by'] === 'kb_notes' && strpos($res['text'], 'From our game notes:') === 0 && strpos($res['text'], $title) !== false;
}
$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($hit), 'llm' => function () { return null; })));
check('llm timeout (null): answers with the notes, no escalation', is_notes_answer($res, 'FTP') && strpos($res['text'], 'host and port shown there') !== false && empty($res['escalate']));
$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($hit), 'llm' => function () { throw new RuntimeException('timeout'); })));
check('llm throws: answers with the notes', is_notes_answer($res, 'FTP'));
$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($hit), 'llm' => function () { return 'not json'; })));
check('llm sends garbage: answers with the notes', is_notes_answer($res, 'FTP'));
foreach (array('empty' => '', 'too long' => str_repeat('x ', 800), 'other server id' => 'On server 77 press Start.', 'other server name' => 'On server "Secret Box" press Start.') as $name => $answer) {
	$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($hit), 'llm' => function () use ($answer) { return json_encode(array('answer' => $answer)); })));
	check("llm answer rejected ($name): answers with the notes, rejected text not shown", is_notes_answer($res, 'FTP') && strpos($res['text'], 'Secret Box') === false && strpos($res['text'], 'server 77') === false);
}
$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($low), 'llm' => function () { return null; })));
check('notes below the threshold still escalate (even when the model fails)', !empty($res['escalate']) && $res['reason'] === 'kb_low_score:0.61');

// the notes answer: the top two notes only, cleaned (list dashes and tags removed), with their titles
$n1 = array('source' => 'game', 'ref' => 'g/a', 'title' => 'CS2 ports', 'body' => "- port: 27015; meaning: game port [one_source]\n- port: 27020; meaning: tv port", 'score' => 0.9);
$n2 = array('source' => 'game', 'ref' => 'g/b', 'title' => 'CS2 config', 'body' => 'server.cfg holds the settings.', 'score' => 0.8);
$n3 = array('source' => 'game', 'ref' => 'g/c', 'title' => 'CS2 logs', 'body' => 'console.log is the log.', 'score' => 0.75);
$res = assistant_local_investigate('cs2 ports', $howto, $server_scope, $cfg, make_deps(array('hits' => array($n3, $n1, $n2), 'llm' => function () { return null; })));
check('notes answer: top two by score with titles, third left out', is_notes_answer($res, 'CS2 ports') && strpos($res['text'], 'CS2 config') !== false && strpos($res['text'], 'CS2 logs') === false);
check('notes answer: cleaned (no list dash, no tag)', strpos($res['text'], '- port') === false && strpos($res['text'], '[one_source]') === false && strpos($res['text'], 'port: 27015; meaning: game port') !== false);

// a single-source caveat, on the model's answer and on the notes answer
$caveat = 'Note: some of this comes from a single source and is not yet verified on our servers.';
$ports_ok = function () { return json_encode(array('answer' => 'The game port is 27015.')); };
$res = assistant_local_investigate('cs2 ports', $howto, $server_scope, $cfg, make_deps(array('hits' => array($n1), 'llm' => $ports_ok)));
check('one_source hit: the model answer ends with the caveat', $res['answered_by'] === 'local_llm' && substr($res['text'], -strlen($caveat)) === $caveat);
$res = assistant_local_investigate('cs2 ports', $howto, $server_scope, $cfg, make_deps(array('hits' => array($n1), 'llm' => function () { return null; })));
check('one_source hit: the notes answer ends with the caveat', $res['answered_by'] === 'kb_notes' && substr($res['text'], -strlen($caveat)) === $caveat);
$unv = $n2;
$unv['body'] = 'server.cfg holds the settings. [unverified]';
$res = assistant_local_investigate('cs2 config', $howto, $server_scope, $cfg, make_deps(array('hits' => array($unv), 'llm' => $ports_ok)));
check('unverified hit also gets the caveat', substr($res['text'], -strlen($caveat)) === $caveat);
$res = assistant_local_investigate('cs2 config', $howto, $server_scope, $cfg, make_deps(array('hits' => array($n2), 'llm' => $ports_ok)));
check('a verified hit gets no caveat', strpos($res['text'], 'Note:') === false);
// the caveat covers only the notes actually shown: a weak third hit is not shown in the notes answer
$weak3 = $n3;
$weak3['body'] = 'console.log is the log. [one_source]';
$res = assistant_local_investigate('cs2', $howto, $server_scope, $cfg, make_deps(array('hits' => array($n1b = array_merge($n2, array('score' => 0.9)), $n2, $weak3), 'llm' => function () { return null; })));
check('notes answer: no caveat for a weak note that is not shown', strpos($res['text'], 'Note:') === false);
check('knowledge facts keep the verified marker in the chunk text', strpos(assistant_kb_item_line(array('name' => 'p', 'verified' => 'one_source', 'sources' => array('x'))), '[one_source]') !== false && strpos(assistant_kb_item_line(array('name' => 'p', 'verified' => 'tested')), '[') === false);

// top 3 above the threshold, each trimmed to about 600 characters at a line boundary
$long_body = '';
for ($i = 1; $i <= 40; $i++) {
	$long_body .= "line $i of the long note with some filler words\n";
}
$mk = function ($n, $score) use ($long_body) { return array('source' => 'kb', 'ref' => "kb/long.md#$n", 'title' => "Long $n", 'body' => $long_body, 'score' => $score); };
$sent = array();
$spy = function ($s, $u, $schema, $seconds = null) use (&$sent) { $sent = array($u, $seconds); return json_encode(array('answer' => 'Short answer.')); };
$res = assistant_local_investigate('long', $howto, $server_scope, $cfg, make_deps(array('hits' => array($mk(1, 0.95), $mk(2, 0.9), $mk(3, 0.85), $mk(4, 0.8), $mk(5, 0.75), $mk(6, 0.5)), 'llm' => $spy)));
check('top 3 notes only go to the model', strpos($sent[0], '[3] Long 3') !== false && strpos($sent[0], '[4]') === false && $res['evidence']['kb'] === array('kb/long.md#1', 'kb/long.md#2', 'kb/long.md#3'));
$one = explode("\n[2] ", $sent[0])[0];
check('each note is cut to 600 characters at a line boundary', mb_strlen($one) < 700 && substr_count($one, 'line ') >= 8 && preg_match('/of the long note with some filler words\s*$/', $one) === 1);
$res = assistant_local_investigate('long', $howto, $server_scope, $cfg, make_deps(array('hits' => array($mk(1, 0.95), $mk(2, 0.5), $mk(3, 0.4)), 'llm' => $spy)));
check('notes under the answer threshold are not sent', strpos($sent[0], '[2]') === false && $res['evidence']['kb'] === array('kb/long.md#1'));
check('trim: a short note stays whole; a long line without breaks is cut at the limit', assistant_local_trim_note('short') === 'short' && mb_strlen(assistant_local_trim_note(str_repeat('x', 900))) === 600);

// the time budget: setting assistant_local_answer_timeout (default 8) is handed to the model call
$res = assistant_local_investigate('long', $howto, $server_scope, $cfg, make_deps(array('hits' => array($mk(1, 0.95)), 'llm' => $spy)));
check('the local answer budget defaults to 8 seconds', $sent[1] === 8.0 && $cfg['assistant_local_answer_timeout'] === '8' && isset(assistant_setting_defs()['assistant_local_answer_timeout']));
$res = assistant_local_investigate('long', $howto, $server_scope, array('assistant_local_answer_timeout' => '3') + $cfg, make_deps(array('hits' => array($mk(1, 0.95)), 'llm' => $spy)));
check('the answer budget is a setting', $sent[1] === 3.0);
$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($hit), 'llm' => function () { return json_encode(array('answer' => 'On server 9 and "Texas CS2" press Start.')); })));
check('an answer about the asker\'s own server is accepted', isset($res['answered_by']));
$admin_hit = $hit;
$admin_hit['source'] = 'kb_admin';
$res = assistant_local_investigate('how', $howto, $server_scope, $cfg, make_deps(array('hits' => array($admin_hit), 'llm' => $good)));
check('customer never gets a kb_admin hit (not answered from it, not in the package)', !empty($res['escalate']) && $res['reason'] === 'kb_no_hits' && $res['package']['kb'] === array());
$res = assistant_local_investigate('how', $howto, $admin_scope, $cfg, make_deps(array('hits' => array($admin_hit), 'llm' => $good)));
check('administrator may use a kb_admin hit', isset($res['answered_by']) && $res['answered_by'] === 'local_llm');
check('the knowledge prompt tells the model to use only the snippets', strpos(assistant_local_knowledge_prompts('q', array($hit))[0], 'ONLY') !== false);

// ---- the package: redaction and size ------------------------------------------------------------------------------
$secrets = "rcon_password hunter2\nsv_password=opensesame\nftp password: ftpsecret\napi_token=abc123def456ghi789\nconnect ftp://bob:s3cr3t@host/x\nsk-ant-api03-ABCDEFGHIJKLMNOP12345\nnormal line";
$raw = with_finding('exec_blocked', 'reset_acl:srcds_run');
$raw['findings'][0]['evidence'] = 'rcon_password=hunter2';
$res = assistant_local_investigate('my rcon_password=hunter2 and token=zzz999 fail, why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw, 'diag_state' => 'ok', 'log_text' => $secrets, 'status' => array('error' => 'x'), 'llm' => null)));
// force an escalation that carries the log: a stale log
$raw2 = base_raw();
$raw2['logs'] = array(array('name' => 'console.log', 'mtime' => '2026-12-03 04:25:40', 'size' => 10, 'stale' => false));
$res = assistant_local_investigate('my rcon_password=hunter2 and token=zzz999 fail, why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw2, 'log_text' => $secrets)));
$text = assistant_local_package_text($res['package']);
check('package: secrets are redacted everywhere', !empty($res['escalate']) && !preg_match('/hunter2|opensesame|ftpsecret|abc123def456|s3cr3t|ABCDEFGHIJKLMNOP|zzz999/', $text) && strpos($text, 'normal line') !== false);
check('package starts with the evidence heading and is valid JSON', strpos($text, "Pre-gathered evidence (do not re-fetch unless needed):\n{") === 0 && is_array(json_decode(substr($text, strpos($text, "\n") + 1), true)));
check('package has the server, state, game, versions and the escalation reason', $res['package']['server']['name'] === 'Texas CS2' && $res['package']['server']['game_key'] === 'cs2' && $res['package']['server']['agent_version'] === '1.13.0' && $res['package']['server']['panel_version'] === trim(file_get_contents(__DIR__ . '/../../../VERSION')) && isset($res['package']['state']['agent']) && $res['package']['escalation_reason'] === $res['reason']);
$big = array();
for ($i = 0; $i < 60; $i++) {
	$big[] = array('source' => 'kb', 'ref' => 'r' . $i, 'title' => str_repeat('T', 100), 'body' => str_repeat('long body text ', 200), 'score' => 0.5);
}
$raw3 = base_raw();
for ($i = 0; $i < 20; $i++) {
	$raw3['findings'][] = array('severity' => 'red', 'code' => 'weird_' . $i, 'text' => str_repeat('detail ', 100), 'evidence' => str_repeat('proof ', 100), 'fix' => '');
}
$res = assistant_local_investigate(str_repeat('very long question ', 100), $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw3, 'hits' => $big, 'log_text' => str_repeat("a log line that is quite long and goes on and on and on\n", 200))));
check('package: size is capped at about 6 KB', !empty($res['escalate']) && strlen(json_encode($res['package'])) <= ASSISTANT_LOCAL_PACKAGE_MAX && strlen(json_encode($res['package'])) > 800);
$raw4 = with_finding('port_taken', 'kill_pid:4412', array('ports' => array(array('port' => 27015, 'proto' => 'udp', 'listening' => true, 'owner_pid' => 4412, 'owner_name' => 'othercustomer_srv', 'owned_by_home' => false))));
$raw4['findings'][] = array('severity' => 'red', 'code' => 'weird', 'text' => 'x', 'evidence' => 'owner othercustomer_srv', 'fix' => '');
$res = assistant_local_investigate('why', $diag_triage, $server_scope, $cfg, make_deps(array('raw' => $raw4)));
$cust_pkg = json_encode($res['package']);
$res_admin = assistant_local_investigate('why', $diag_triage, $admin_scope, $cfg, make_deps(array('raw' => $raw4)));
check('package for a customer has no other account\'s process, pid or agent detail; the administrator\'s has', !empty($res['escalate']) && strpos($cust_pkg, 'othercustomer_srv') === false && strpos($cust_pkg, '4412') === false && strpos(json_encode($res_admin['package']), 'othercustomer_srv') !== false);
$cut = assistant_local_package_fit(array('question' => 'q', 'asker' => array(), 'kb' => array(), 'rules_tried' => array_fill(0, 1, str_repeat('z', 8000)), 'escalation_reason' => 'r'));
check('package fit: an oversized package is cut to the core', strlen(json_encode($cut)) <= ASSISTANT_LOCAL_PACKAGE_MAX);
check('the redactor hides secret-named keys but keeps game_key', assistant_local_redact_deep(array('ftp_password' => 'abc', 'game_key' => 'cs2', 'x' => 'password=abc'))['ftp_password'] === '[hidden]' && assistant_local_redact_deep(array('game_key' => 'cs2'))['game_key'] === 'cs2' && assistant_local_redact_deep(array('x' => 'password=abc'))['x'] === 'password=[hidden]');

// ---- escalation line, modes ------------------------------------------------------------------------------------------
$line = assistant_local_escalation_line('abc');
check('escalation lines are short and stable per question', in_array($line, assistant_local_escalation_lines(), true) && assistant_local_escalation_line('abc') === $line && max(array_map('strlen', assistant_local_escalation_lines())) < 70);
check('mode setting: default on; shadow and off accepted; junk means on', assistant_local_mode($cfg) === 'on' && assistant_local_mode(array('assistant_local_mode' => 'shadow')) === 'shadow' && assistant_local_mode(array('assistant_local_mode' => 'off')) === 'off' && assistant_local_mode(array('assistant_local_mode' => 'zzz')) === 'on' && assistant_clean_value(assistant_setting_defs()['assistant_local_mode'], 'bogus') === 'on');
$answered = array('answered_by' => 'rules', 'text' => 't', 'evidence' => array());
$escalated = array('escalate' => true, 'reason' => 'r', 'package' => array());
check('on: an answer is shown, an escalation escalates (not in the product chat)', assistant_local_decide('on', $answered, 'server') === 'answer' && assistant_local_decide('on', $escalated, 'server') === 'escalate' && assistant_local_decide('on', $escalated, 'product') === 'continue');
check('shadow: logs only, the cloud model still answers', assistant_local_decide('shadow', $answered, 'server') === 'shadow' && assistant_local_decide('shadow', $escalated, 'admin') === 'shadow');
check('off (or no result): the old flow, nothing changes', assistant_local_decide('off', $answered, 'server') === 'continue' && assistant_local_decide('on', null, 'server') === 'continue');
$ask = file_get_contents(__DIR__ . '/../ask.php');
check('ask.php never calls the investigator when the mode is off, and needs the local switch on', strpos($ask, "\$mode !== 'off' && \$cfg['assistant_local_enabled'] === '1'") !== false);

// ---- the cloud side: package in the first user message, fewer steps ---------------------------------------------------
$seen = array();
$api = function ($key, $body) use (&$seen) { $seen[] = $body; return array(200, array('content' => array(array('type' => 'text', 'text' => 'done')), 'stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 1, 'output_tokens' => 1))); };
assistant_ask('k', 'm', '', array(), 'why does it fail', function () { return array('data' => array()); }, 'server', $api, array('package' => assistant_local_package_text($res['package'])));
$first = $seen[0]['messages'][count($seen[0]['messages']) - 1]['content'];
check('the cloud model\'s first user message starts with the evidence and ends with the question', strpos($first, 'Pre-gathered evidence (do not re-fetch unless needed):') === 0 && substr($first, -strlen('Question: why does it fail')) === 'Question: why does it fail');
assistant_ask('k', 'm', '', array(), 'plain', function () { return array('data' => array()); }, 'server', $api, array());
check('without a package the question is sent as before', $seen[1]['messages'][count($seen[1]['messages']) - 1]['content'] === 'plain');
check('the cloud step budget with a package is lower than the default deeper check', ASSISTANT_LOCAL_PACKAGE_STEPS < (int)$cfg['assistant_deep_max_steps']);
$jobs = file_get_contents(__DIR__ . '/../assistant_jobs.php');
check('job_run lowers the steps when a package is present', strpos($jobs, "min(\$opts['max_steps'], ASSISTANT_LOCAL_PACKAGE_STEPS)") !== false);

// ---- migration 7 and the log column -------------------------------------------------------------------------------------
define('DB_PREFIX', 'gse_');
class Mig7Db
{
	public $columns = array();
	public $sql = array();
	function realEscapeSingle($v) { return addslashes($v); }
	function resultQuery($sql) { preg_match("/TABLE_NAME = '(\w+)' AND COLUMN_NAME = '(\w+)'/", $sql, $m); return isset($this->columns[$m[1] . '.' . $m[2]]) ? array(array('1' => 1)) : array(); }
	function query($sql)
	{
		if (preg_match('/^ALTER TABLE `(\w+)` ADD COLUMN `(\w+)` (.*)$/', $sql, $m)) {
			$this->columns[$m[1] . '.' . $m[2]] = true;
		}
		$this->sql[] = $sql;
		return true;
	}
}
include(__DIR__ . '/../module.php');
$m = new Mig7Db();
$ok1 = $install_queries[7][0]($m);
$n = count($m->sql);
$ok2 = $install_queries[7][0]($m);
check('migration 7: escalation_reason on the log, package on the jobs, two settings kept if set', $ok1 && $db_version === 8 && isset($m->columns['gse_assistant_log.escalation_reason'], $m->columns['gse_assistant_jobs.package']) && count(array_filter($m->sql, function ($s) { return strpos($s, 'ON DUPLICATE KEY UPDATE `value` = `value`') !== false; })) === 4);
check('migration 7: safe to run twice (no second ALTER)', $ok2 && count(array_filter($m->sql, function ($s) { return strpos($s, 'ALTER TABLE') === 0; })) === 2);
$sql = file_get_contents(__DIR__ . '/../../../install/gse_panel.sql');
check('install/gse_panel.sql has escalation_reason, package and version 7', strpos($sql, '`escalation_reason` varchar(80)') !== false && strpos($sql, '`package` mediumtext') !== false && strpos($sql, "'assistant','1.1',7,1") !== false);
class RecDb
{
	public $sql = array();
	function real_escape_string($s) { return addslashes($s); }
	function query($sql) { $this->sql[] = $sql; return true; }
}
$rec = new RecDb();
assistant_record($rec, 1, 'q', assistant_triage_local_result('line', '', 'diagnose', 'escalated') + array('escalation_reason' => 'kb_low_score:0.61'), 's9', 9);
$log_sql = end($rec->sql);
check('the log row keeps answered_by and the escalation reason', strpos($log_sql, 'answered_by, tier, effort_level, provider, provider_note, escalation_reason)') !== false && strpos($log_sql, "'escalated', '', '', '', '', 'kb_low_score:0.61')") !== false);
$rec = new RecDb();
assistant_record($rec, 1, 'q', assistant_triage_local_result('t', '', 'diagnose', 'rules'), 's9', 9);
check('a normal log row has no escalation column (old statement unchanged)', strpos(end($rec->sql), 'escalation_reason') === false && strpos(end($rec->sql), "'diagnose', 'rules', '', '', '', '')") !== false);

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
?>

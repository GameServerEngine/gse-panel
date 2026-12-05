<?php
// Checks for the deep diagnosis: customer redaction, the stale-log rule, the Start/Restart gate,
// the old-agent fallback, Windows agent paths and the prompt rules. No database, no network.
// Run: php modules/assistant/tests/assistant_diagnose_test.php
require_once(__DIR__ . '/../assistant_admin_files.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

// Server 52 as the agent reported it: deny entries on the game programs, a log from the day before.
$game = 'C:\\GSE\\Agent\\home\\gameserver\\52\\gamefiles';
$raw = array(
	'contract' => 1, 'os' => 'windows', 'home_id' => 52, 'home_path' => 'C:\\GSE\\Agent\\home\\gameserver\\52', 'game_path' => $game,
	'status' => array('state' => 'FAILED', 'reason' => 'Failed to Start: max restarts reached', 'desired' => 'RUNNING', 'restarts' => 2, 'last_start_at' => '2026-12-04 18:59:34', 'last_exit_code' => 5),
	'logs' => array(array('name' => 'DZSALModServer.log', 'mtime' => '2026-12-03 04:25:40', 'size' => 251, 'stale' => false), array('name' => 'script.log', 'mtime' => '2026-12-04 19:00:00', 'size' => 10, 'stale' => false)),
	'agent_log' => array('18:59:32 launching DZSALModServer.exe'),
	'permissions' => array(array('path' => $game . '\\DayZServer_x64.exe', 'problem' => 'exec_blocked', 'detail' => 'DENY GSE\\gameserver S-1-5-21-1-2-3-1004')),
	'ports' => array(array('port' => 2302, 'proto' => 'udp', 'listening' => true, 'owner_pid' => 4412, 'owner_name' => 'other.exe', 'owned_by_home' => false)),
	'processes' => array('game_alive' => false, 'pids' => array(4412)),
	'findings' => array(
		array('severity' => 'red', 'code' => 'exec_blocked', 'text' => 'DENY S-1-5-21-1-2-3-1004', 'evidence' => 'DENY GSE\\gameserver', 'fix' => 'reset_acl:DayZServer_x64.exe'),
		array('severity' => 'red', 'code' => 'port_taken', 'text' => 'port used by other.exe pid 4412', 'evidence' => 'pid 4412', 'fix' => 'kill_pid:4412'),
	),
);
$in = array(
	'home' => array('home_id' => 52, 'home_name' => 'Nasdara'),
	'agent' => array('id' => 7, 'name' => 'Kansas City', 'os' => 'windows', 'online' => true, 'agent_version' => '{"version":"1.13.0","build":"x"}'),
	'status' => array('status' => 'FAILED', 'last_error' => 'Failed to Start: max restarts reached'),
	'diag' => array('state' => 'ok', 'raw' => $raw),
);

// ---- the administrator gets everything --------------------------------------------------------
$admin = json_encode(assistant_diagnose_report($in, 'admin'), JSON_UNESCAPED_SLASHES);
check('admin: agent id, name and a clean version', strpos($admin, '"id":7') !== false && strpos($admin, '"agent_version":"1.13.0"') !== false);
check('admin: home and game path', strpos($admin, 'C:\\\\GSE\\\\Agent\\\\home\\\\gameserver\\\\52\\\\gamefiles') !== false);
check('admin: exit code with its meaning', strpos($admin, '"last_exit_code":5') !== false && strpos($admin, 'access is denied') !== false);
check('admin: one-line icacls fix with agent id', strpos($admin, 'On agent 7 (Kansas City): icacls \\"C:\\\\GSE\\\\Agent\\\\home\\\\gameserver\\\\52\\\\gamefiles\\\\DayZServer_x64.exe\\" /reset') !== false);
check('admin: kill line for the process', strpos($admin, 'taskkill /PID 4412 /F') !== false);
check('admin: stale log flagged with its age', strpos($admin, '"stale":true') !== false && strpos($admin, 'BEFORE the last start attempt') !== false);
check('admin: a fresh log is not flagged', preg_match('/"name":"script.log"[^}]*"stale":false/', $admin) === 1);

// ---- a customer gets plain sentences, no paths, no ACL text, no process ids ----------------------
$customer = json_encode(assistant_diagnose_report($in, 'server'), JSON_UNESCAPED_SLASHES);
foreach (array('C:\\\\GSE', 'C:/GSE', 'S-1-5', 'DENY', 'icacls', '4412', 'other.exe', 'Kansas City', 'gameserver', '18:59:32', '"id":7') as $secret) {
	check('customer does not see: ' . $secret, strpos($customer, $secret) === false);
}
check('customer: relative file name', strpos($customer, '"where":"DayZServer_x64.exe"') !== false);
check('customer: permission problem says ask support', strpos($customer, 'Ask support') !== false);
check('customer: port number but not the owner', strpos($customer, '"port":2302') !== false);
check('customer: same findings (codes)', strpos($customer, 'exec_blocked') !== false && strpos($customer, 'port_taken') !== false);
check('customer: kill_pid hint is not shown as a place', strpos($customer, '"where":"4412"') === false);
check('relative path drops an unknown absolute path', assistant_relative_path('D:\\Other\\x.exe', array($game)) === '' && assistant_relative_path($game . '\\@COT\\a.pbo', array($game)) === '@COT/a.pbo');
$bad = $raw;
$bad['findings'] = array(array('severity' => 'red', 'code' => 'exec_blocked', 'text' => '', 'evidence' => '', 'fix' => 'reset_acl:x" & del *'));
check('admin: an unsafe path never becomes a command', assistant_admin_fix_lines($bad, $in['agent']) === array());
$linux = array('os' => 'linux', 'game_path' => '/home/gameserver/gse/gameserver/9/gamefiles', 'home_path' => '/home/gameserver/gse/gameserver/9', 'findings' => array(array('code' => 'no_exec_bit', 'fix' => 'chmod_x:srcds_run')));
$lines = assistant_admin_fix_lines($linux, array('id' => 3, 'name' => 'Dallas'));
check('admin: Linux chmod line', isset($lines[0]['run']) && $lines[0]['run'] === 'On agent 3 (Dallas): chmod +x "/home/gameserver/gse/gameserver/9/gamefiles/srcds_run"');

// ---- stale logs ---------------------------------------------------------------------------------
$diag = $in['diag'];
list($modified, $stale, $note) = assistant_log_stale_info($diag, 'DZSALModServer.log');
check('stale: an old log is stale with its time', $stale && $modified === '2026-12-03 04:25' && strpos($note, 'STALE') === 0);
list(, $stale) = assistant_log_stale_info($diag, 'script.log');
check('stale: a log written after the last start is not stale', $stale === false);
list(, $stale) = assistant_log_stale_info($diag, '');
check('stale: the main log is stale only when every log is stale', $stale === false);
list($text, $info) = assistant_log_for_model("one\ntwo", 'recent', $diag, 'DZSALModServer.log', 60, 6000);
check('stale: every line is marked and the file time is added', substr_count($text, '[STALE]') === 2 && $info['stale'] === true && $info['log_modified'] === '2026-12-03 04:25');
list($text, $info) = assistant_log_for_model("one\ntwo", 'recent', $diag, 'script.log', 60, 6000);
check('stale: a fresh log is left alone', strpos($text, '[STALE]') === false && $info['stale'] === false);
$rows = assistant_log_freshness(array(array('name' => 'a.log', 'mtime' => 1000), array('name' => 'b.log', 'mtime' => '2026-12-04 10:00:00', 'stale' => true)), 2000);
check('stale: the agent stale flag is kept, times may be numbers', $rows[0]['stale'] === true && $rows[1]['stale'] === true);

// ---- the Start / Restart gate -------------------------------------------------------------------
$texts = assistant_status_texts($in['status'], $in['diag']);
check('gate: FAILED with findings refuses Start', assistant_start_gate($texts, $raw['findings']) !== '' && strpos(assistant_start_gate($texts, $raw['findings']), 'exec_blocked') !== false);
check('gate: "max restarts reached" alone also refuses', assistant_start_gate(array('', 'Failed to Start: max restarts reached'), array()) !== '');
check('gate: no findings known still refuses a FAILED server', assistant_start_gate(array('FAILED'), array()) !== '');
check('gate: a finding that says start fixes it allows it', assistant_start_gate(array('FAILED'), array(array('code' => 'x', 'fix' => 'start'))) === '');
check('gate: a running server may be restarted', assistant_start_gate(array('RUNNING', ''), array()) === '');
check('gate: a stopped server may be started', assistant_start_gate(array('STOPPED', ''), array()) === '');

// ---- old agent, offline agent -------------------------------------------------------------------
check('old agent: no answer is "old"', assistant_diagnose_accept(null)['state'] === 'old');
check('old agent: another contract is "old"', assistant_diagnose_accept(array('contract' => 2))['state'] === 'old');
check('new agent: contract 1 is used', assistant_diagnose_accept($raw)['state'] === 'ok');
$GLOBALS['assistant_diagnose_fetcher'] = function ($home) {
	return array('state' => 'old', 'raw' => array());
};
check('fetcher is used when set (tests)', assistant_diagnose_cached(array('home_id' => 1))['state'] === 'old');
$GLOBALS['assistant_diagnose_fetcher'] = null;
check('no agent address: offline, never a guess', assistant_diagnose_fetch(array('home_id' => 1))['state'] === 'offline');
$old = $in;
$old['diag'] = array('state' => 'old', 'raw' => array());
foreach (array('admin', 'server') as $scope) {
	$text = json_encode(assistant_diagnose_report($old, $scope));
	check($scope . ' with an old agent: says deep diagnosis is not available, no findings', strpos($text, 'too old') !== false && strpos($text, '"findings"') === false && strpos($text, 'not_checked') !== false);
}
list(, $stale, $note) = assistant_log_stale_info(array('state' => 'old', 'raw' => array()), '');
check('old agent: log age is "unknown", not guessed', $stale === false && strpos($note, 'unknown') !== false);
$offline = $in;
$offline['agent']['online'] = false;
check('offline machine: summary, no status', strpos(json_encode(assistant_diagnose_report($offline, 'admin')), 'not answering') !== false);

// ---- Windows agent paths for agent_list / agent_read -------------------------------------------------
list($p, $why) = assistant_agent_path(null, 'C:/GSE/Agent/home/gameserver/52', 'windows');
check('windows agent: drive path accepted', $p === 'C:/GSE/Agent/home/gameserver/52');
list($p, $why) = assistant_agent_path(null, 'C:\\GSE\\Agent\\home\\gameserver\\52\\status', 'windows');
check('windows agent: backslashes become slashes', $p === 'C:/GSE/Agent/home/gameserver/52/status');
list($p, $why) = assistant_agent_path(null, 'C:/GSE/../Windows', 'windows');
check('windows agent: .. refused', $p === null);
list($p, $why) = assistant_agent_path(null, 'C:/GSE/Agent', 'linux');
check('linux agent: drive path refused', $p === null);
list($p, $why) = assistant_agent_path(null, '/home/gameserver/gse', 'windows');
check('windows agent: a / path still works', $p === '/home/gameserver/gse');
list($p, $why) = assistant_agent_path(null, 'relative/path', 'windows');
check('windows agent: relative path refused', $p === null);
$text = '';
foreach (assistant_tool_definitions('admin') as $tool) {
	if ($tool['name'] === 'agent_list') {
		$text = $tool['description'];
	}
}
check('agent_list says how Windows paths look', strpos($text, 'C:/GSE/Agent/home') !== false);

// ---- prompts --------------------------------------------------------------------------------------
foreach (array('admin', 'server', 'user') as $scope) {
	$prompt = assistant_system_prompt($scope);
	check($scope . ' prompt: diagnose_server first', strpos($prompt, 'Call diagnose_server FIRST') !== false);
	check($scope . ' prompt: no stale log as a cause', strpos($prompt, 'older than the last start attempt') !== false);
	check($scope . ' prompt: no Start on FAILED', strpos($prompt, 'do NOT offer a Start or Restart button') !== false);
	check($scope . ' prompt: unknown is an answer, say what was not checked', strpos($prompt, 'valid answer') !== false && strpos($prompt, 'not checked') !== false);
	check($scope . ' quick prompt: says it is checking, never proposes Start', strpos(assistant_quick_system_prompt($scope), 'diagnosis question') !== false && strpos(assistant_quick_system_prompt($scope), 'Never suggest Start or Restart') !== false);
}
check('admin prompt: one-line fix from fix_lines', strpos(assistant_system_prompt('admin'), 'fix_lines') !== false);
check('customer prompt: ask support for permission problems', strpos(assistant_system_prompt('server'), 'ask support') !== false);

// ---- small helpers ------------------------------------------------------------------------------
check('version: plain text', assistant_clean_agent_version('1.13.0') === '1.13.0');
check('version: JSON text', assistant_clean_agent_version('{"version":"1.13.0","build":"x"}') === '1.13.0');
check('version: struct', assistant_clean_agent_version(array('agent_version' => '2.0')) === '2.0');
check('version: nothing', assistant_clean_agent_version('') === 'unknown');
check('exit code 5 on Windows', strpos(assistant_exit_code_meaning(5, 'windows'), 'denied') !== false);
check('exit code 137 on Linux', strpos(assistant_exit_code_meaning(137, 'linux'), 'memory') !== false);
check('duration words', assistant_duration_text(1) === '1 second' && assistant_duration_text(3 * 3600) === '3 hours' && assistant_duration_text(3 * 86400) === '3 days');

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
?>

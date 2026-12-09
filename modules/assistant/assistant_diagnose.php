<?php
/*
 * Deep diagnosis for the assistant: what the agent knows about one home (the agent RPC diagnose_home,
 * contract 1), turned into the report the model sees.
 *
 * Why: on a server that would not start, the assistant blamed an old log line and offered Start, while the real
 * cause (Windows refused to run the game programs) was only known to the agent. The model was fine; it was
 * missing the evidence. Everything here is plain functions with no database, so tests can run them offline.
 *
 * Two audiences get the same findings: an administrator gets everything (paths, agent id, one-line fixes),
 * a customer gets plain sentences with relative names and a "who to ask" line.
 */

if (!defined('ASSISTANT_DIAGNOSE_CONTRACT')) define('ASSISTANT_DIAGNOSE_CONTRACT', 1);
if (!defined('ASSISTANT_DIAGNOSE_LIST_MAX'))  define('ASSISTANT_DIAGNOSE_LIST_MAX', 20);  // longest list of findings, logs, permissions, ports
if (!defined('ASSISTANT_DIAGNOSE_AGENT_LOG')) define('ASSISTANT_DIAGNOSE_AGENT_LOG', 30); // agent log lines given to an administrator

// ---- small helpers ------------------------------------------------------------------------------------

// The agent's version as plain text. Some agents answer with JSON text or a struct instead of "1.13.0".
function assistant_clean_agent_version($version)
{
	if (is_string($version)) {
		$decoded = json_decode($version, true);
		$version = is_array($decoded) ? $decoded : trim($version);
	}
	if (is_array($version)) {
		foreach (array('version', 'agent_version') as $key) {
			if (isset($version[$key]) && is_scalar($version[$key])) {
				return trim((string)$version[$key]);
			}
		}
		return 'unknown';
	}
	return is_scalar($version) && (string)$version !== '' ? (string)$version : 'unknown';
}

// A time as a Unix number. The agent may send a Unix time or a text like "2026-12-04 18:59:34". Returns 0 when unknown.
function assistant_time_value($value)
{
	if (is_int($value) || (is_string($value) && ctype_digit($value))) {
		return (int)$value;
	}
	$time = is_string($value) ? strtotime($value) : false;
	return $time === false ? 0 : (int)$time;
}

// "38 hours", "5 minutes": a length of time in the biggest sensible unit.
function assistant_duration_text($seconds)
{
	$seconds = abs((int)$seconds);
	$units = array(array(172800, 86400, 'day'), array(7200, 3600, 'hour'), array(120, 60, 'minute'));
	foreach ($units as $unit) {
		if ($seconds >= $unit[0]) {
			return floor($seconds / $unit[1]) . ' ' . $unit[2] . 's';
		}
	}
	return $seconds . ($seconds === 1 ? ' second' : ' seconds');
}

// What a launcher exit code means. Windows and Linux use different numbers.
function assistant_exit_code_meaning($code, $os)
{
	$windows = array(1 => 'general error', 2 => 'file not found', 3 => 'path not found', 5 => 'access is denied (Windows refused to run the program)', 126 => 'program could not be run');
	$linux = array(1 => 'general error', 2 => 'file not found', 126 => 'file is not executable', 127 => 'command not found', 137 => 'killed (often out of memory)', 139 => 'crashed (segmentation fault)');
	$table = strtolower((string)$os) === 'windows' ? $windows : $linux;
	$code = (int)$code;
	return $code === 0 ? 'ok' : (isset($table[$code]) ? $table[$code] : 'exit code ' . $code);
}

function assistant_list_cap($list)
{
	return array_slice(is_array($list) ? array_values($list) : array(), 0, ASSISTANT_DIAGNOSE_LIST_MAX);
}

// ---- asking the agent ---------------------------------------------------------------------------------

// Tests put their own function here so no agent is needed. null = ask the real agent.
$GLOBALS['assistant_diagnose_fetcher'] = null;

// The agent's report for a home. Returns array('state' => ok|old|offline|no_panel_support, 'raw' => report or array()).
// "old" = the agent is online but does not answer diagnose_home (too old, a fault, or a timeout): never guess then.
function assistant_diagnose_fetch($home)
{
	if (is_callable($GLOBALS['assistant_diagnose_fetcher'])) {
		return call_user_func($GLOBALS['assistant_diagnose_fetcher'], $home);
	}
	if (!isset($home['agent_ip'])) {
		return array('state' => 'offline', 'raw' => array());
	}
	require_once(dirname(__DIR__, 2) . '/includes/lib_remote.php');
	$remote = new RemoteLibrary($home['agent_ip'], $home['agent_port'], $home['encryption_key'], 12);
	if ($remote->status_chk() !== 1) {
		return array('state' => 'offline', 'raw' => array());
	}
	if (!method_exists($remote, 'diagnose_home')) {
		return array('state' => 'no_panel_support', 'raw' => array());
	}
	$raw = $remote->diagnose_home((int)$home['home_id']);
	return assistant_diagnose_accept($raw);
}

// Checks what came back. Only a report of the contract we know is used.
function assistant_diagnose_accept($raw)
{
	if (!is_array($raw) || !isset($raw['contract']) || (int)$raw['contract'] !== ASSISTANT_DIAGNOSE_CONTRACT) {
		return array('state' => 'old', 'raw' => array());
	}
	// The agent answered but could not report on this home (unknown or bad id).
	if (isset($raw['error'])) {
		return array('state' => 'agent_error', 'raw' => array(), 'error' => (string)$raw['error']);
	}
	return array('state' => 'ok', 'raw' => $raw);
}

// One request asks the agent once however many tools need the report.
function assistant_diagnose_cached($home)
{
	static $cache = array();
	$id = (int)$home['home_id'];
	if (!isset($cache[$id]) || is_callable($GLOBALS['assistant_diagnose_fetcher'])) {
		$cache[$id] = assistant_diagnose_fetch($home);
	}
	return $cache[$id];
}

// Why there is no deep report, in words for the model. '' when there is one.
function assistant_diagnose_missing_text($state)
{
	$texts = array(
		'old' => 'Deep diagnosis is not available: the agent on this machine is too old to answer it (or did not answer in time). Say so. Do not guess a cause.',
		'offline' => 'Deep diagnosis is not available: the machine is not answering.',
		'agent_error' => 'Deep diagnosis is not available: the agent answered but could not report on this server. Say so. Do not guess a cause.',
		'no_panel_support' => 'Deep diagnosis is not available: this panel version cannot ask the agent for it yet.',
	);
	return isset($texts[$state]) ? $texts[$state] : '';
}

// ---- failed server and the Start button ---------------------------------------------------------------

// True when the server is FAILED or ran out of restarts. $texts are the state and reason words we know about.
function assistant_is_failed(array $texts)
{
	foreach ($texts as $text) {
		if (strtoupper(trim((string)$text)) === 'FAILED' || stripos((string)$text, 'max restarts') !== false) {
			return true;
		}
	}
	return false;
}

// The words that say what state a server is in: the panel's status and last error, and the agent's own state.
function assistant_status_texts($panel_status, $diag)
{
	$texts = array(isset($panel_status['status']) ? $panel_status['status'] : '', isset($panel_status['last_error']) ? $panel_status['last_error'] : '');
	if (isset($diag['raw']['status']['state'])) {
		$texts[] = $diag['raw']['status']['state'];
	}
	if (isset($diag['raw']['status']['reason'])) {
		$texts[] = $diag['raw']['status']['reason'];
	}
	return $texts;
}

// A Start or Restart button on a failed server does the same thing again and fails the same way.
// Returns '' when the button may be offered, or the reason it may not.
// The one exception: a finding whose fix hint is "start" says a start will fix it.
function assistant_start_gate(array $status_texts, array $findings)
{
	if (!assistant_is_failed($status_texts)) {
		return '';
	}
	foreach ($findings as $finding) {
		if (isset($finding['fix']) && in_array(strtolower(trim((string)$finding['fix'])), array('start', 'restart'), true)) {
			return '';
		}
	}
	$codes = array();
	foreach ($findings as $finding) {
		if (isset($finding['severity']) && $finding['severity'] === 'red' && isset($finding['code'])) {
			$codes[] = (string)$finding['code'];
		}
	}
	return 'No Start or Restart button: this server is FAILED (it already tried to start and gave up), so pressing Start would fail the same way.'
		. ($codes ? ' The agent found: ' . implode(', ', $codes) . '.' : ' No cause is known yet (deep diagnosis found nothing or was not available).')
		. ' Explain the finding first and say what must be fixed before a start can work.';
}

// ---- log freshness ------------------------------------------------------------------------------------

// Every log with its time, whether it is older than the last start attempt, and by how much.
function assistant_log_freshness($logs, $last_start_at)
{
	$start = assistant_time_value($last_start_at);
	$rows = array();
	foreach (assistant_list_cap($logs) as $log) {
		$mtime = isset($log['mtime']) ? assistant_time_value($log['mtime']) : 0;
		$stale = !empty($log['stale']) || ($start > 0 && $mtime > 0 && $mtime < $start);
		$row = array('name' => isset($log['name']) ? (string)$log['name'] : '', 'modified' => $mtime > 0 ? date('Y-m-d H:i', $mtime) : 'unknown', 'stale' => $stale);
		if ($start > 0 && $mtime > 0) {
			$row['age_vs_last_start'] = assistant_duration_text($start - $mtime) . ($mtime < $start ? ' BEFORE' : ' after') . ' the last start attempt';
		}
		$rows[] = $row;
	}
	return $rows;
}

// The stale rule for a file the assistant reads: a log written before the last start attempt cannot explain it.
// $name is the file's name, or '' for the server's main log (then the log is stale only when EVERY log is stale).
// Returns array(modified text, stale bool, note). modified text is '' when the time is not known.
function assistant_log_stale_info($diag, $name = '')
{
	if ($diag['state'] !== 'ok') {
		return array('', false, 'File time unknown (' . assistant_diagnose_missing_text($diag['state']) . ')');
	}
	$last_start = isset($diag['raw']['status']['last_start_at']) ? $diag['raw']['status']['last_start_at'] : 0;
	$rows = assistant_log_freshness(isset($diag['raw']['logs']) ? $diag['raw']['logs'] : array(), $last_start);
	$picked = array();
	foreach ($rows as $row) {
		if ($name === '' || strcasecmp(basename(str_replace('\\', '/', $row['name'])), basename(str_replace('\\', '/', $name))) === 0) {
			$picked[] = $row;
		}
	}
	if (!$picked) {
		return array('', false, 'File time unknown (the agent did not list this file).');
	}
	$stale = true;
	foreach ($picked as $row) {
		$stale = $stale && $row['stale'];
	}
	// The newest time of the picked logs.
	$modified = '';
	foreach ($picked as $row) {
		if ($row['modified'] !== 'unknown') {
			$modified = max($modified, $row['modified']);
		}
	}
	$note = $stale ? 'STALE: this log was last written before the last start attempt, so it says nothing about why the start failed. Do not use it as the cause.' : '';
	return array($modified, $stale, $note);
}

// Log text -> what the model sees: filtered, marked [STALE] when the log is older than the last start attempt,
// secrets hidden, wrapped as data. $name is the file's name, or '' for the server's main log.
// Returns array(wrapped text, info) where info has log_modified, stale and maybe a note (see assistant_log_info).
function assistant_log_for_model($text, $filter, $diag, $name, $max_lines, $max_chars)
{
	require_once(__DIR__ . '/assistant_diff.php');
	$lines = assistant_filter_log($text, $filter, $max_lines, $max_chars);
	list($modified, $stale, $note) = assistant_log_stale_info($diag, $name);
	if ($stale) {
		$lines = assistant_mark_stale_lines($lines);
	}
	return array(assistant_wrap('log_data', assistant_redact($lines)), assistant_log_info($modified, $stale, $note));
}

// The fields added to a log or file result so the model sees how old it is.
function assistant_log_info($modified, $stale, $note)
{
	$info = array('log_modified' => $modified === '' ? 'unknown' : $modified, 'stale' => $stale);
	if ($note !== '') {
		$info['note'] = $note;
	}
	return $info;
}

// Puts [STALE] in front of every line. Lines of a stale log must never look like current evidence.
function assistant_mark_stale_lines($text)
{
	$lines = preg_split('/\r\n|\r|\n/', (string)$text);
	foreach ($lines as $i => $line) {
		$lines[$i] = '[STALE] ' . $line;
	}
	return implode("\n", $lines);
}

// ---- what a customer may see --------------------------------------------------------------------------

// A path inside the game folder, as a relative name. Anything that is not a plain name is dropped (returns '').
function assistant_relative_path($path, array $roots)
{
	$path = str_replace('\\', '/', trim((string)$path));
	$inside_root = false;
	foreach ($roots as $root) {
		$root = rtrim(str_replace('\\', '/', (string)$root), '/');
		if ($root !== '' && stripos($path, $root . '/') === 0) {
			$path = substr($path, strlen($root) + 1);
			$inside_root = true;
		}
	}
	// An absolute path (/opt/x, //server/share) that is not inside a known folder is not shown at all.
	if (!$inside_root && substr($path, 0, 1) === '/') {
		return '';
	}
	if (preg_match('#^[A-Za-z]:#', $path) || strpos($path, '..') !== false || !preg_match('#^[A-Za-z0-9 _.@()+/\-]*$#', $path)) {
		return '';
	}
	return $path;
}

// The part after "reset_acl:", "chmod_x:" or "chown:" in a fix hint. Returns array(action, argument).
function assistant_fix_parts($fix)
{
	$parts = explode(':', trim((string)$fix), 2);
	return array(strtolower($parts[0]), isset($parts[1]) ? $parts[1] : '');
}

// Plain sentences for the customer, written here (the agent's own text can hold ACL and account detail).
function assistant_customer_texts()
{
	$support = 'Ask support: this needs a fix on the machine that you cannot make from the panel. Pressing Start again will not help.';
	return array(
		'exec_blocked' => array('The game program is not allowed to run.', $support),
		'read_blocked' => array('The game is not allowed to read a file or folder it needs.', $support),
		'wrong_owner' => array('A file belongs to the wrong account, so the game cannot use it.', $support),
		'no_exec_bit' => array('A game program is not marked as runnable.', $support),
		'immutable_unlisted' => array('A file is locked against changes and the game cannot update it.', $support),
		'noexec_mount' => array('The disk this server is on does not allow programs to run.', $support),
		'port_taken' => array('A port this server needs is already in use by another program.', 'Ask support: they can free the port or give the server another one.'),
		'low_memory' => array('The machine is short of memory.', 'Stop other servers of yours that you do not need, or ask support.'),
		'low_disk' => array('The disk is almost full.', 'Delete old backups, logs or unused mods in the file manager, or ask support to add space.'),
		'stale_log' => array('A log you may be looking at is older than the last start, so it does not describe it.', 'Ignore that log.'),
		'start_failed' => array('The last start failed.', 'Do not keep pressing Start. Ask support unless another finding says what to change.'),
	);
}

function assistant_customer_findings(array $raw)
{
	$texts = assistant_customer_texts();
	$roots = array(isset($raw['game_path']) ? $raw['game_path'] : '', isset($raw['home_path']) ? $raw['home_path'] : '');
	$out = array();
	foreach (assistant_list_cap(isset($raw['findings']) ? $raw['findings'] : array()) as $finding) {
		$code = isset($finding['code']) ? (string)$finding['code'] : '';
		$pair = isset($texts[$code]) ? $texts[$code] : array('Something is wrong with this server.', 'Ask support and quote this message.');
		list($action, $argument) = assistant_fix_parts(isset($finding['fix']) ? $finding['fix'] : '');
		$entry = array('severity' => isset($finding['severity']) ? (string)$finding['severity'] : 'info', 'code' => $code, 'what' => $pair[0], 'what_to_do' => $pair[1]);
		// Only a path hint is shown. kill_pid names a process of someone else, which a customer never sees.
		$where = in_array($action, array('reset_acl', 'chmod_x', 'chown'), true) ? assistant_relative_path($argument, $roots) : '';
		if ($where !== '') {
			$entry['where'] = $where;
		}
		$out[] = $entry;
	}
	return $out;
}

// Ports that are in use by something else: the port number only, never who owns it.
function assistant_customer_ports(array $raw)
{
	$out = array();
	foreach (assistant_list_cap(isset($raw['ports']) ? $raw['ports'] : array()) as $port) {
		if (!empty($port['listening']) && empty($port['owned_by_home'])) {
			$out[] = array('port' => (int)$port['port'], 'proto' => isset($port['proto']) ? (string)$port['proto'] : '');
		}
	}
	return $out;
}

// ---- what an administrator gets: the one-line fix -----------------------------------------------------

// The account the game runs as, from the home folder: .../home/<account>/<id> (Windows: C:/GSE/Agent/home/<account>/<id>).
function assistant_home_account($home_path)
{
	if (preg_match('#/home/([^/]+)/#', str_replace('\\', '/', (string)$home_path) . '/', $m)) {
		return $m[1];
	}
	return '<game account>';
}

// A path from the agent is put into a command the administrator may paste, so only plain names are allowed.
function assistant_safe_name($name)
{
	return $name !== '' && strpos($name, '..') === false && (bool)preg_match('#^[A-Za-z0-9 _.@()+/\\\\\-]+$#', $name);
}

// Exact one-line fixes for the findings, from the finding, the agent id and the game folder.
// None of the fix hints has a direct tool today (the only tools that change an agent are propose_changes and propose_action,
// which need a button press), so the line is given for the administrator to run on that machine.
function assistant_admin_fix_lines(array $raw, array $agent)
{
	$os = strtolower(isset($raw['os']) ? (string)$raw['os'] : (isset($agent['os']) ? (string)$agent['os'] : ''));
	$windows = $os === 'windows';
	$game = isset($raw['game_path']) ? rtrim((string)$raw['game_path'], '/\\') : '';
	$where = 'On agent ' . (isset($agent['id']) ? (int)$agent['id'] : '?') . (empty($agent['name']) ? '' : ' (' . $agent['name'] . ')') . ': ';
	$lines = array();
	foreach (assistant_list_cap(isset($raw['findings']) ? $raw['findings'] : array()) as $finding) {
		list($action, $argument) = assistant_fix_parts(isset($finding['fix']) ? $finding['fix'] : '');
		$code = isset($finding['code']) ? (string)$finding['code'] : '';
		$command = '';
		if ($action === 'kill_pid' && ctype_digit($argument)) {
			$command = $windows ? 'taskkill /PID ' . $argument . ' /F' : 'kill ' . $argument;
		} elseif (in_array($action, array('reset_acl', 'chmod_x', 'chown'), true) && $game !== '' && assistant_safe_name($argument)) {
			$full = $windows ? $game . '\\' . str_replace('/', '\\', $argument) : $game . '/' . str_replace('\\', '/', $argument);
			$is_file = strpos(basename(str_replace('\\', '/', $argument)), '.') !== false;
			if ($action === 'reset_acl' && $windows) {
				$command = 'icacls "' . $full . '" /reset' . ($is_file ? '' : ' /T');
			} elseif ($action === 'chmod_x' && !$windows) {
				$command = 'chmod +x "' . $full . '"';
			} elseif ($action === 'chown' && !$windows) {
				$command = 'chown ' . ($is_file ? '' : '-R ') . assistant_home_account(isset($raw['home_path']) ? $raw['home_path'] : '') . ': "' . $full . '"';
			}
		}
		if ($command !== '') {
			$lines[] = array('code' => $code, 'run' => $where . $command);
		}
	}
	return $lines;
}

// ---- the report for the model -------------------------------------------------------------------------

// Builds what diagnose_server returns. Everything is already read; this only shapes it.
// $in: home (row), agent (assistant_admin_agent_entry), status (panel status report, or array with 'error'),
// diag (array(state, raw)), log_tail or log_error.
function assistant_diagnose_report(array $in, $scope_type)
{
	$admin = $scope_type === 'admin';
	$diag = $in['diag'];
	$raw = $diag['raw'];
	$home = $in['home'];
	$report = array('server' => array('home_id' => (int)$home['home_id'], 'name' => $home['home_name']));
	if (isset($home['billing_status'])) {
		$report['server']['billing_status'] = $home['billing_status'];
	}
	$agent = $in['agent'];
	if ($admin) {
		$report['agent'] = array('id' => $agent['id'], 'name' => $agent['name'], 'os' => $agent['os'], 'online' => !empty($agent['online']), 'agent_version' => isset($agent['agent_version']) ? assistant_clean_agent_version($agent['agent_version']) : 'unknown');
	} else {
		$report['agent'] = array('online' => !empty($agent['online']));
	}
	if (empty($agent['online'])) {
		$report['summary'] = 'The machine this server runs on is not answering, so status and log could not be read.';
		return $report;
	}
	$report['status'] = $in['status'];
	if ($diag['state'] !== 'ok') {
		$report['deep_diagnosis'] = assistant_diagnose_missing_text($diag['state']);
		$report['not_checked'] = 'Permissions, port owners, memory, disk and the agent log were not checked.';
	} else {
		$report += assistant_diagnose_body($in, $scope_type);
	}
	if (isset($in['log_tail'])) {
		$report['log_tail'] = $in['log_tail'];
	} elseif (isset($in['log_error'])) {
		$report['log_error'] = $in['log_error'];
	}
	return $report;
}

function assistant_diagnose_body(array $in, $scope_type)
{
	$admin = $scope_type === 'admin';
	$raw = $in['diag']['raw'];
	$state = isset($raw['status']) && is_array($raw['status']) ? $raw['status'] : array();
	$os = isset($raw['os']) ? (string)$raw['os'] : '';
	$agent_state = array(
		'state' => isset($state['state']) ? $state['state'] : '', 'reason' => isset($state['reason']) ? $state['reason'] : '',
		'desired' => isset($state['desired']) ? $state['desired'] : '', 'restarts' => isset($state['restarts']) ? $state['restarts'] : '',
		'last_start_at' => isset($state['last_start_at']) ? $state['last_start_at'] : '',
	);
	if (isset($state['last_exit_code'])) {
		$agent_state['last_exit_code'] = $state['last_exit_code'];
		$agent_state['last_exit_code_meaning'] = assistant_exit_code_meaning($state['last_exit_code'], $os);
	}
	$body = array('agent_state' => $agent_state);
	$last_start = isset($state['last_start_at']) ? $state['last_start_at'] : 0;
	$freshness = assistant_log_freshness(isset($raw['logs']) ? $raw['logs'] : array(), $last_start);
	if (!$admin) {
		foreach ($freshness as $i => $row) {
			$freshness[$i]['name'] = assistant_relative_path($row['name'], array(isset($raw['game_path']) ? $raw['game_path'] : '', isset($raw['home_path']) ? $raw['home_path'] : '')) ?: basename(str_replace('\\', '/', $row['name']));
		}
		$body['findings'] = assistant_customer_findings($raw);
		$body['ports_in_use_by_others'] = assistant_customer_ports($raw);
		$body['log_freshness'] = $freshness;
		return $body;
	}
	$body['home_path'] = isset($raw['home_path']) ? $raw['home_path'] : '';
	$body['game_path'] = isset($raw['game_path']) ? $raw['game_path'] : '';
	$body['findings'] = assistant_list_cap(isset($raw['findings']) ? $raw['findings'] : array());
	$body['fix_lines'] = assistant_admin_fix_lines($raw, $in['agent']);
	$body['log_freshness'] = $freshness;
	foreach (array('permissions', 'ports') as $key) {
		$body[$key] = assistant_list_cap(isset($raw[$key]) ? $raw[$key] : array());
	}
	foreach (array('processes', 'memory', 'disk') as $key) {
		$body[$key] = isset($raw[$key]) ? $raw[$key] : array();
	}
	$body['events'] = assistant_list_cap(isset($raw['events']) ? $raw['events'] : array());
	$lines = isset($raw['agent_log']) && is_array($raw['agent_log']) ? array_slice($raw['agent_log'], -ASSISTANT_DIAGNOSE_AGENT_LOG) : array();
	if ($lines) {
		require_once(__DIR__ . '/assistant_diff.php');
		$body['agent_log'] = assistant_wrap('log_data', assistant_redact(implode("\n", $lines)));
	}
	return $body;
}
?>

<?php
/*
 * The local investigator: answers an Ask AI question from evidence the panel gathers itself, or says why it cannot
 * and hands the cloud model a compact evidence package (so the cloud run is cheaper and better).
 *
 * The decision "answer here or escalate" is plain code, never the local model's own flag (measured on core: the small
 * models write good grounded text but over-escalate and sometimes answer what they should not).
 *   - Server questions: one read-only pass (status, agent findings, log, game facts, knowledge hits), then the JSON
 *     rules in rules/*.json. A rule answers only when ALL of its required evidence is present; a diagnostic that could
 *     not be read is recorded as unavailable, never as passed; a log older than the last start is never current evidence.
 *   - Knowledge questions: the best knowledge hit must score at least assistant_kb_answer_score; the local model then
 *     only phrases an answer from those snippets, and the answer is checked before it is used.
 *
 * Everything outside the production wiring at the bottom is plain functions over injected callables ($deps), so tests
 * run with no agent, no database and no Ollama:
 *   server($home_id)            array(name, game_key, os, agent_version) or null
 *   status($home_id)            the panel's status report (assistant_server_status_report) or array('error' => ...)
 *   diagnose($home_id)          array('state' => ok|old|offline|agent_error|no_panel_support, 'raw' => report, 'agent' => entry|null)
 *   log($home_id)               array(text, error, info) like assistant_read_server_log
 *   facts($home_id, $game_key)  short text about the game, or ''
 *   kb_search($question)        hits: array(source, ref, title, body, score)
 *   llm($system, $user, $schema, $seconds) the model's JSON text, or null on failure / timeout
 * Production wires the same scoped tool functions the cloud model uses, so a customer reaches only their own servers.
 */

require_once(__DIR__ . '/assistant_diagnose.php');
require_once(__DIR__ . '/assistant_diff.php');

if (!defined('ASSISTANT_LOCAL_PACKAGE_MAX')) define('ASSISTANT_LOCAL_PACKAGE_MAX', 6144);
if (!defined('ASSISTANT_LOCAL_ANSWER_MAX')) define('ASSISTANT_LOCAL_ANSWER_MAX', 1500);
if (!defined('ASSISTANT_LOCAL_PACKAGE_STEPS')) define('ASSISTANT_LOCAL_PACKAGE_STEPS', 4); // cloud tool steps when a package is present
if (!defined('ASSISTANT_LOCAL_LOG_LINES')) define('ASSISTANT_LOCAL_LOG_LINES', 12);

// ---- settings and small helpers -----------------------------------------------------------------------

// on (default) | shadow (compute and log, still answer from the cloud) | off (the old flow).
function assistant_local_mode($cfg)
{
	$mode = isset($cfg['assistant_local_mode']) ? (string)$cfg['assistant_local_mode'] : 'on';
	return in_array($mode, array('on', 'shadow', 'off'), true) ? $mode : 'on';
}

// What ask.php does with the investigator's result: 'continue' (the old flow), 'shadow' (log only, the cloud still answers),
// 'answer' (reply now, answered locally) or 'escalate' (say so, then the deeper check with the evidence package).
// The product chat has no deeper check, so an escalation there simply continues.
function assistant_local_decide($mode, $found, $scope_type)
{
	if ($mode === 'off' || $found === null) {
		return 'continue';
	}
	if ($mode === 'shadow') {
		return 'shadow';
	}
	if (isset($found['answered_by'])) {
		return 'answer';
	}
	return $scope_type === 'product' ? 'continue' : 'escalate';
}

function assistant_local_escalation_lines()
{
	return array('Escalating to the brainworks...', 'Calling in the big brain...', 'This one needs the heavy thinkers, passing it up...', 'Handing this to the big model with my notes...');
}

function assistant_local_escalation_line($question)
{
	$lines = assistant_local_escalation_lines();
	return $lines[crc32((string)$question) % count($lines)];
}

// Secrets out of a text that is going to a model: everything assistant_redact hides, plus credentials in URLs,
// API-key shaped words and private key blocks.
function assistant_local_redact($text)
{
	$text = assistant_redact($text);
	$text = preg_replace('#(://[^/\s:@]+:)[^@\s/]+@#', '$1[hidden]@', $text);
	$text = preg_replace('/\b(?:sk|pk|ghp|gho|xox[bp])[-_][A-Za-z0-9_\-]{12,}/', '[hidden]', $text);
	$text = preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s', '[hidden]', $text);
	$text = preg_replace('/\b(bearer\s+)[A-Za-z0-9._\-]{16,}/i', '$1[hidden]', $text);
	return $text === null ? '(unreadable)' : $text;
}

// Redacts every string in a structure and hides the value of any key that names a secret.
function assistant_local_redact_deep($value, $key = '')
{
	if (is_array($value)) {
		foreach ($value as $k => $v) {
			$value[$k] = assistant_local_redact_deep($v, is_string($k) ? $k : '');
		}
		return $value;
	}
	if ($key !== '' && is_scalar($value) && $value !== '' && $key !== 'game_key' && preg_match('/pass|pwd|rcon|secret|token|key|license|salt|hash/i', $key)) {
		return '[hidden]';
	}
	return is_string($value) ? assistant_local_redact($value) : $value;
}

function assistant_local_rules()
{
	static $rules = null;
	if ($rules === null) {
		$rules = array();
		$files = glob(__DIR__ . '/rules/*.json');
		sort($files);
		foreach ($files as $file) {
			$data = json_decode((string)@file_get_contents($file), true);
			foreach (isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : array() as $rule) {
				if (isset($rule['rule_id'])) {
					$rules[] = $rule;
				}
			}
		}
	}
	return $rules;
}

function assistant_local_call($deps, $name)
{
	$args = array_slice(func_get_args(), 2);
	if (!isset($deps[$name]) || !is_callable($deps[$name])) {
		return null;
	}
	try {
		return call_user_func_array($deps[$name], $args);
	} catch (Throwable $e) {
		return null;
	}
}

// ---- gathering the evidence ---------------------------------------------------------------------------

// One read-only pass over one server. Returns the evidence array; 'have' says which pieces were really read and
// 'unavailable' lists the ones that were not (never treated as "checked and fine").
// $deadline is one shared time limit (a microtime) for the whole pass: a read that would start after it is recorded as
// unavailable. When the status read says the machine is not answering, diagnose and log are skipped (they would only wait).
function assistant_local_gather($server, $deps, $question, $admin, $deadline = null)
{
	$late = function () use ($deadline) {
		return $deadline !== null && microtime(true) >= $deadline;
	};
	$home_id = (int)$server['home_id'];
	$info = assistant_local_call($deps, 'server', $home_id);
	$info = is_array($info) ? $info : array();
	$ev = array(
		'server' => array('home_id' => $home_id, 'name' => isset($info['name']) ? (string)$info['name'] : (string)$server['name'],
			'game_key' => isset($info['game_key']) ? (string)$info['game_key'] : '', 'os' => isset($info['os']) ? (string)$info['os'] : '',
			'agent_version' => isset($info['agent_version']) ? assistant_clean_agent_version($info['agent_version']) : '', 'panel_version' => assistant_local_panel_version()),
		'have' => array(), 'unavailable' => array(), 'diag_state' => 'unknown', 'status' => array(), 'raw' => array(), 'agent' => array(),
		'state' => '', 'agent_state' => '', 'log' => array('lines' => array(), 'modified' => 'unknown', 'stale' => false), 'facts' => '', 'kb' => array(),
	);
	$have = array();

	$status = assistant_local_call($deps, 'status', $home_id);
	if (is_array($status) && !isset($status['error']) && isset($status['status']) && trim((string)$status['status']) !== '') {
		$have['status'] = true;
		$ev['status'] = $status;
		$ev['state'] = strtoupper(trim((string)$status['status']));
	} else {
		$ev['unavailable'][] = 'status' . (is_array($status) && isset($status['error']) ? ': ' . $status['error'] : '');
	}

	$down = is_array($status) && isset($status['error']) && stripos((string)$status['error'], 'not answering') !== false;
	$skip = $down ? 'the agent is not answering' : ($late() ? 'not gathered in time' : '');
	$diag = $skip !== '' ? null : assistant_local_call($deps, 'diagnose', $home_id);
	$diag = is_array($diag) && isset($diag['state']) ? $diag : array('state' => 'unknown', 'raw' => array());
	$ev['diag_state'] = (string)$diag['state'];
	$ev['agent'] = isset($diag['agent']) && is_array($diag['agent']) ? $diag['agent'] : array();
	$ev['agent_error'] = isset($diag['error']) ? (string)$diag['error'] : '';
	if (in_array($ev['diag_state'], array('ok', 'offline', 'agent_error'), true)) {
		$have['agent_known'] = true;
	}
	$raw = $ev['diag_state'] === 'ok' && is_array($diag['raw']) ? $diag['raw'] : array();
	if ($ev['diag_state'] === 'ok') {
		$ev['raw'] = $raw;
		$have['diag'] = true;
		$have['findings'] = isset($raw['findings']) && is_array($raw['findings']);
		$state = isset($raw['status']) && is_array($raw['status']) ? $raw['status'] : array();
		if (isset($state['state']) && (string)$state['state'] !== '') {
			$have['agent_state'] = true;
			$ev['agent_state'] = strtoupper((string)$state['state']);
		}
		$have['exit_code'] = isset($state['last_exit_code']) && is_numeric($state['last_exit_code']);
		$have['ports'] = !empty($raw['ports']) && is_array($raw['ports']);
		$have['memory'] = isset($raw['memory']['free_mb'], $raw['memory']['total_mb']) && is_numeric($raw['memory']['free_mb']);
		$have['disk'] = isset($raw['disk']['free_mb'], $raw['disk']['total_mb']) && is_numeric($raw['disk']['free_mb']);
		if ($ev['server']['os'] === '' && isset($raw['os'])) {
			$ev['server']['os'] = (string)$raw['os'];
		}
		if ($ev['server']['agent_version'] === '' && isset($raw['agent_version'])) {
			$ev['server']['agent_version'] = assistant_clean_agent_version($raw['agent_version']);
		}
		foreach (array('ports', 'memory', 'disk', 'exit_code') as $piece) {
			if (empty($have[$piece])) {
				$ev['unavailable'][] = $piece . ': not reported by the agent';
			}
		}
	} else {
		$ev['unavailable'][] = 'agent diagnostics (' . ($skip !== '' ? $skip : $ev['diag_state']) . ')';
	}

	$log_skip = $down ? 'the agent is not answering' : ($late() ? 'not gathered in time' : '');
	$log = $log_skip !== '' ? null : assistant_local_call($deps, 'log', $home_id);
	if ($log_skip !== '') {
		$ev['unavailable'][] = 'log (' . $log_skip . ')';
	} elseif (is_array($log) && count($log) >= 3 && $log[1] === '') {
		$loginfo = is_array($log[2]) ? $log[2] : array();
		$have['log'] = true;
		$modified = isset($loginfo['log_modified']) ? (string)$loginfo['log_modified'] : 'unknown';
		$stale = !empty($loginfo['stale']);
		$ev['log'] = array('lines' => assistant_local_log_lines((string)$log[0]), 'modified' => $modified, 'stale' => $stale);
		// Fresh = we know its time AND the last start, and it is not older than that start. Anything else is not current evidence.
		$start_known = isset($ev['raw']['status']['last_start_at']) && trim((string)$ev['raw']['status']['last_start_at']) !== '';
		$have['log_fresh'] = $modified !== 'unknown' && !$stale && $ev['diag_state'] === 'ok' && $start_known;
		if ($stale) {
			$ev['unavailable'][] = 'current log: the log is older than the last start';
		} elseif (empty($have['log_fresh'])) {
			$ev['unavailable'][] = 'current log: its time or the last start is unknown';
		}
	} else {
		$ev['unavailable'][] = 'log' . (is_array($log) && isset($log[1]) && $log[1] !== '' ? ': ' . $log[1] : '');
	}

	if ($late()) {
		$ev['unavailable'][] = 'game facts and knowledge notes (not gathered in time)';
		$ev['have'] = $have;
		return $ev;
	}
	$facts = $ev['server']['game_key'] === '' ? '' : assistant_local_call($deps, 'facts', $home_id, $ev['server']['game_key']);
	$ev['facts'] = is_string($facts) ? $facts : '';
	$hits = assistant_local_call($deps, 'kb_search', $question);
	$ev['kb'] = assistant_local_clean_hits(is_array($hits) ? $hits : array(), $admin);
	$ev['have'] = $have;
	return $ev;
}

function assistant_local_panel_version()
{
	$version = @file_get_contents(dirname(__DIR__, 2) . '/VERSION');
	return $version === false ? '' : trim($version);
}

// The last lines of the log text, without the data wrapper, secrets hidden, each line short. [STALE] marks stay.
function assistant_local_log_lines($text)
{
	$text = preg_replace('#</?log_data>#i', '', $text);
	$lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', assistant_local_redact($text))), 'strlen'));
	$out = array();
	foreach (array_slice($lines, -ASSISTANT_LOCAL_LOG_LINES) as $line) {
		$out[] = mb_substr($line, 0, 200);
	}
	return $out;
}

// Customers never get administrator-only hits, whatever the search returned.
function assistant_local_clean_hits(array $hits, $admin)
{
	$out = array();
	foreach ($hits as $hit) {
		if (!isset($hit['score'], $hit['body']) || (!$admin && isset($hit['source']) && $hit['source'] === 'kb_admin')) {
			continue;
		}
		$out[] = array('source' => isset($hit['source']) ? (string)$hit['source'] : '', 'ref' => isset($hit['ref']) ? (string)$hit['ref'] : '',
			'title' => isset($hit['title']) ? (string)$hit['title'] : '', 'body' => (string)$hit['body'], 'score' => (float)$hit['score']);
	}
	usort($out, function ($a, $b) {
		return $b['score'] <=> $a['score'];
	});
	return $out;
}

// ---- the rules ----------------------------------------------------------------------------------------

// The values a template may use for one finding. $admin adds the machine detail a customer must never see.
function assistant_local_vars(array $ev, $finding, $admin)
{
	$raw = $ev['raw'];
	$state = isset($raw['status']) && is_array($raw['status']) ? $raw['status'] : array();
	$vars = array('server' => $ev['server']['name'], 'game' => $ev['server']['game_key'], 'state' => $ev['agent_state'] !== '' ? $ev['agent_state'] : $ev['state'],
		'last_start' => isset($state['last_start_at']) && (string)$state['last_start_at'] !== '' ? (string)$state['last_start_at'] : '',
		'log_modified' => $ev['log']['modified'] !== 'unknown' ? $ev['log']['modified'] : '');
	if (isset($state['last_exit_code']) && is_numeric($state['last_exit_code'])) {
		$vars['exit_code'] = (string)(int)$state['last_exit_code'];
		$vars['exit_meaning'] = assistant_exit_code_meaning($state['last_exit_code'], isset($raw['os']) ? $raw['os'] : $ev['server']['os']);
	}
	if (isset($state['restarts']) && $state['restarts'] !== '') {
		$vars['restarts'] = (string)$state['restarts'];
	}
	if (isset($raw['memory']['free_mb'], $raw['memory']['total_mb'])) {
		$vars['free_mb'] = (string)(int)$raw['memory']['free_mb'];
		$vars['total_mb'] = (string)(int)$raw['memory']['total_mb'];
	}
	if (isset($raw['disk']['free_mb'], $raw['disk']['total_mb'])) {
		$vars['disk_free_mb'] = (string)(int)$raw['disk']['free_mb'];
		$vars['disk_total_mb'] = (string)(int)$raw['disk']['total_mb'];
	}
	$taken = null;
	$mine = null;
	foreach (isset($raw['ports']) && is_array($raw['ports']) ? $raw['ports'] : array() as $port) {
		if (!empty($port['listening']) && empty($port['owned_by_home']) && $taken === null) {
			$taken = $port;
		}
		if (!empty($port['listening']) && !empty($port['owned_by_home']) && $mine === null) {
			$mine = $port;
		}
	}
	$port = $taken !== null ? $taken : $mine;
	if ($port !== null && isset($port['port'])) {
		$vars['port'] = (string)(int)$port['port'];
		$vars['proto'] = isset($port['proto']) ? (string)$port['proto'] : '';
	}
	if ($finding !== null) {
		$roots = array(isset($raw['game_path']) ? $raw['game_path'] : '', isset($raw['home_path']) ? $raw['home_path'] : '');
		list($action, $argument) = assistant_fix_parts(isset($finding['fix']) ? $finding['fix'] : '');
		$path = in_array($action, array('reset_acl', 'chmod_x', 'chown'), true) ? assistant_relative_path($argument, $roots) : '';
		if ($path !== '') {
			$vars['where'] = ' (' . $path . ')';
		}
		foreach (assistant_list_cap(isset($raw['logs']) ? $raw['logs'] : array()) as $log) {
			if (!empty($log['stale']) && !empty($log['name'])) {
				$vars['log_name'] = ' (' . basename(str_replace('\\', '/', (string)$log['name'])) . ')';
				break;
			}
		}
	}
	if ($admin) {
		$vars['agent_error'] = $ev['agent_error'];
		if ($finding !== null) {
			$vars['evidence'] = isset($finding['evidence']) ? mb_substr(assistant_local_redact((string)$finding['evidence']), 0, 200) : '';
			$code = isset($finding['code']) ? (string)$finding['code'] : '';
			foreach (assistant_admin_fix_lines($raw, $ev['agent']) as $line) {
				if ($line['code'] === $code) {
					$vars['fix_line'] = $line['run'];
					break;
				}
			}
		}
		if ($taken !== null) {
			$vars['owner'] = isset($taken['owner_name']) ? assistant_local_redact((string)$taken['owner_name']) : '';
			$vars['pid'] = isset($taken['owner_pid']) ? (string)(int)$taken['owner_pid'] : '';
		}
	}
	return array_filter($vars, function ($v) {
		return $v !== '';
	});
}

// Fills {name} (required) and {name?} (optional) from $vars. Returns array(text or null, missing names).
function assistant_local_render($template, array $vars)
{
	$missing = array();
	$text = preg_replace_callback('/\{([a-z_]+)(\?)?\}/', function ($m) use ($vars, &$missing) {
		if (isset($vars[$m[1]])) {
			return $vars[$m[1]];
		}
		if (empty($m[2])) {
			$missing[] = $m[1];
		}
		return '';
	}, (string)$template);
	return array($missing ? null : trim(preg_replace('/\s+/', ' ', $text)), $missing);
}

// The first of several wordings that renders completely (a list), or the one string. '' when none does.
function assistant_local_pick($options, array $vars)
{
	foreach (is_array($options) ? $options : array($options) as $option) {
		list($text, $missing) = assistant_local_render($option, $vars);
		if ($text !== null && $text !== '') {
			return $text;
		}
	}
	return '';
}

function assistant_local_findings(array $ev)
{
	return $ev['diag_state'] === 'ok' && isset($ev['raw']['findings']) && is_array($ev['raw']['findings']) ? assistant_list_cap($ev['raw']['findings']) : array();
}

// Do the conditions of a "healthy" style rule hold?
function assistant_local_conditions_hold(array $conditions, array $ev)
{
	foreach ($conditions as $name => $want) {
		if ($name === 'diag_state') {
			$ok = $ev['diag_state'] === $want;
		} elseif ($name === 'state_running') {
			$words = array('RUNNING', 'ONLINE');
			$known = array_filter(array($ev['state'], $ev['agent_state']), 'strlen');
			$ok = $known && count(array_diff($known, $words)) === 0;
		} elseif ($name === 'no_findings') {
			$ok = count(assistant_local_findings($ev)) === 0;
		} elseif ($name === 'ports_listening') {
			$ok = !empty($ev['have']['ports']);
			foreach (isset($ev['raw']['ports']) && is_array($ev['raw']['ports']) ? $ev['raw']['ports'] : array() as $port) {
				$ok = $ok && !empty($port['listening']) && !empty($port['owned_by_home']);
			}
		} elseif ($name === 'log_fresh') {
			$ok = !empty($ev['have']['log_fresh']);
		} else {
			$ok = false; // an unknown condition never lets a rule answer
		}
		if ($ok !== (bool)$want) {
			return false;
		}
	}
	return true;
}

// Runs every rule over the evidence. Returns array(answers, tried, unmatched_findings).
// An answer is array(rule_id, severity, text); tried lists "rule_id: reason" for rules that were close but did not answer.
function assistant_local_run_rules(array $ev, $admin, array $rules)
{
	$answers = array();
	$tried = array();
	$findings = assistant_local_findings($ev);
	$covered = array();
	foreach ($rules as $rule) {
		$id = (string)$rule['rule_id'];
		$candidates = array(); // each is a finding or null
		if (isset($rule['match'])) {
			$candidates = array(null);
		} else {
			foreach ($findings as $finding) {
				if (isset($finding['code']) && in_array($finding['code'], (array)$rule['codes'], true)) {
					$candidates = array($finding);
					break;
				}
			}
		}
		if (!$candidates) {
			continue;
		}
		$conditions = isset($rule['matching_conditions']) ? (array)$rule['matching_conditions'] : array();
		if (!assistant_local_conditions_hold($conditions, $ev)) {
			if (isset($rule['match']) && $rule['match']['type'] !== 'healthy') {
				continue; // not this situation at all
			}
			if (isset($rule['match'])) {
				$tried[] = $id . ': conditions not met';
				continue;
			}
		}
		$missing = array();
		foreach ((array)$rule['required_evidence'] as $need) {
			if (empty($ev['have'][$need])) {
				$missing[] = $need;
			}
		}
		if ($missing) {
			$tried[] = $id . ': missing evidence (' . implode(', ', $missing) . ')';
			continue;
		}
		$vars = assistant_local_vars($ev, $candidates[0], $admin);
		$template = $admin ? (isset($rule['admin_text']) ? $rule['admin_text'] : '') : (isset($rule['customer_text']) ? $rule['customer_text'] : '');
		list($text, $missing_vars) = assistant_local_render($template, $vars);
		if ($text === null || $text === '') {
			$tried[] = $id . ': missing values (' . implode(', ', $missing_vars) . ')';
			continue;
		}
		$who = $admin ? 'admin' : 'customer';
		$fix = isset($rule['fix'][$who]) ? assistant_local_pick($rule['fix'][$who], $vars) : '';
		$verify = isset($rule['verification'][$who]) ? assistant_local_pick($rule['verification'][$who], $vars) : '';
		$answers[] = array('rule_id' => $id, 'symptom' => !empty($rule['symptom']), 'severity' => isset($rule['severity']) ? (string)$rule['severity'] : 'info',
			'text' => trim($text . ($fix !== '' ? ' ' . $fix : '') . ($verify !== '' ? "\n" . $verify : '')));
		foreach ((array)$rule['codes'] as $code) {
			$covered[$code] = true;
		}
	}
	$unmatched = array();
	foreach ($findings as $finding) {
		$code = isset($finding['code']) ? (string)$finding['code'] : '';
		if (!isset($covered[$code]) && isset($finding['severity']) && $finding['severity'] === 'red') {
			$unmatched[] = $code;
		}
	}
	$order = array('red' => 0, 'yellow' => 1, 'info' => 2);
	usort($answers, function ($a, $b) use ($order) {
		// A symptom (the start failed, a stale log) comes after the causes.
		return array($a['symptom'], isset($order[$a['severity']]) ? $order[$a['severity']] : 3) <=> array($b['symptom'], isset($order[$b['severity']]) ? $order[$b['severity']] : 3);
	});
	return array($answers, $tried, $unmatched);
}

// ---- knowledge answers --------------------------------------------------------------------------------

function assistant_local_knowledge_schema()
{
	return array('type' => 'object', 'properties' => array('answer' => array('type' => 'string')), 'required' => array('answer'));
}

// At most this many notes go to the local model, each cut to this many characters (a short prompt is a fast answer).
if (!defined('ASSISTANT_LOCAL_KB_NOTES')) define('ASSISTANT_LOCAL_KB_NOTES', 3);
if (!defined('ASSISTANT_LOCAL_KB_NOTE_CHARS')) define('ASSISTANT_LOCAL_KB_NOTE_CHARS', 600);

// Cuts a note to $max characters at the last line break before the limit (a single long line is cut at $max).
function assistant_local_trim_note($body, $max = ASSISTANT_LOCAL_KB_NOTE_CHARS)
{
	$body = trim((string)$body);
	if (mb_strlen($body) <= $max) {
		return $body;
	}
	$cut = mb_substr($body, 0, $max);
	$line_end = mb_strrpos($cut, "\n");
	return trim($line_end > 0 ? mb_substr($cut, 0, $line_end) : $cut);
}

// The hits the local answer may use: the best ones scoring at least $need, at most ASSISTANT_LOCAL_KB_NOTES. $hits is sorted best first.
function assistant_local_used_hits(array $hits, $need)
{
	$used = array();
	foreach ($hits as $hit) {
		if ($hit['score'] >= $need && count($used) < ASSISTANT_LOCAL_KB_NOTES) {
			$used[] = $hit;
		}
	}
	return $used;
}

function assistant_local_knowledge_prompts($question, array $hits)
{
	$system = "You answer questions about the GameServer Engine game server panel. Use ONLY the snippets below. "
		. "If they do not answer the question, return an empty answer. Be short and concrete: at most six sentences or steps. "
		. "Do not mention the snippets and do not talk about servers or accounts that are not named in the question.";
	$user = '';
	foreach (array_slice($hits, 0, ASSISTANT_LOCAL_KB_NOTES) as $i => $hit) {
		$user .= '[' . ($i + 1) . '] ' . $hit['title'] . "\n" . assistant_local_trim_note($hit['body']) . "\n";
	}
	return array($system, $user . "\nQuestion: " . mb_substr($question, 0, 500));
}

// Do any of these hits come from a fact that is marked one_source or unverified?
function assistant_local_hits_weak(array $hits)
{
	foreach ($hits as $hit) {
		if (preg_match('/\[(?:one_source|unverified)\]/', $hit['body'])) {
			return true;
		}
	}
	return false;
}

function assistant_local_weak_note()
{
	return "\n\nNote: some of this comes from a single source and is not yet verified on our servers.";
}

// The notes themselves as the answer, when the local model is too slow or unusable: the top 1 or 2 notes, cleaned, with titles.
function assistant_local_notes_answer(array $used)
{
	$text = 'From our game notes:';
	foreach (array_slice($used, 0, 2) as $hit) {
		$body = preg_replace('/\s*\[(?:one_source|unverified)\]/', '', assistant_local_trim_note($hit['body']));
		$body = preg_replace('/^- /m', '', $body);
		$text .= "\n\n" . $hit['title'] . "\n" . trim($body);
	}
	return $text;
}

// Is the local model's text fit to show? Returns '' when yes, otherwise the reason.
// $servers: the asker's servers (home_id, name). A named server or id outside them is a claim about another account.
function assistant_local_validate_answer($text, array $servers)
{
	$text = trim((string)$text);
	if ($text === '') {
		return 'empty_answer';
	}
	if (mb_strlen($text) >= ASSISTANT_LOCAL_ANSWER_MAX) {
		return 'answer_too_long';
	}
	$ids = array();
	$names = array();
	foreach ($servers as $server) {
		$ids[(int)$server['home_id']] = true;
		$names[strtolower(trim((string)$server['name']))] = true;
	}
	if (preg_match_all('/\b(?:server|home)\s+(?:id\s+)?#?(\d+)\b/i', $text, $m)) {
		foreach ($m[1] as $id) {
			if (!isset($ids[(int)$id])) {
				return 'names_server_out_of_scope';
			}
		}
	}
	if (preg_match_all('/\bserver\s+["\x{201C}\']([^"\x{201D}\']{1,60})["\x{201D}\']/iu', $text, $m)) {
		foreach ($m[1] as $name) {
			if (!isset($names[strtolower(trim($name))])) {
				return 'names_server_out_of_scope';
			}
		}
	}
	return '';
}

// ---- the escalation package ---------------------------------------------------------------------------

// A compact, redacted package for the cloud model. $info: question, admin, scope_type, ev (evidence or null),
// hits, tried, reason. The JSON of the returned array is at most ASSISTANT_LOCAL_PACKAGE_MAX bytes.
function assistant_local_package(array $info)
{
	$admin = !empty($info['admin']);
	$ev = isset($info['ev']) ? $info['ev'] : null;
	$pkg = array('question' => mb_substr((string)$info['question'], 0, 500), 'asker' => array('role' => $admin ? 'admin' : 'customer', 'chat' => (string)$info['scope_type']));
	if (is_array($ev)) {
		$raw = $ev['raw'];
		$state = isset($raw['status']) && is_array($raw['status']) ? $raw['status'] : array();
		$pkg['server'] = $ev['server'];
		unset($pkg['server']['home_id']);
		$pkg['server']['id'] = $ev['server']['home_id'];
		$pkg['state'] = array_filter(array('panel' => $ev['state'], 'agent' => $ev['agent_state'], 'reason' => isset($state['reason']) ? $state['reason'] : '',
			'exit_code' => isset($state['last_exit_code']) ? $state['last_exit_code'] : '', 'restarts' => isset($state['restarts']) ? $state['restarts'] : '',
			'last_start' => isset($state['last_start_at']) ? $state['last_start_at'] : '', 'diagnostics' => $ev['diag_state']), function ($v) {
			return $v !== '';
		});
		$pkg['unavailable'] = $ev['unavailable'];
		if ($ev['diag_state'] === 'ok') {
			if ($admin) {
				$pkg['findings'] = array();
				foreach (array_slice(assistant_local_findings($ev), 0, 8) as $f) {
					$pkg['findings'][] = array_filter(array_intersect_key($f, array_flip(array('severity', 'code', 'text', 'evidence', 'fix'))), 'is_scalar');
				}
				$pkg['ports'] = array_slice(isset($raw['ports']) && is_array($raw['ports']) ? $raw['ports'] : array(), 0, 6);
			} else {
				$pkg['findings'] = assistant_customer_findings($raw);
				$pkg['ports_in_use_by_others'] = assistant_customer_ports($raw);
			}
			foreach (array('memory', 'disk') as $key) {
				if (isset($raw[$key]) && is_array($raw[$key])) {
					$pkg[$key] = $raw[$key];
				}
			}
		}
		if (!empty($ev['have']['log'])) {
			$pkg['log'] = array('modified' => $ev['log']['modified'], 'stale' => $ev['log']['stale'], 'lines' => $ev['log']['lines']);
		}
		if ($ev['facts'] !== '') {
			$pkg['game_facts'] = mb_substr($ev['facts'], 0, 800);
		}
	}
	$pkg['kb'] = array();
	foreach (array_slice(isset($info['hits']) ? $info['hits'] : array(), 0, 3) as $hit) {
		$pkg['kb'][] = array('ref' => $hit['ref'], 'title' => $hit['title'], 'score' => round($hit['score'], 2), 'text' => mb_substr($hit['body'], 0, 600));
	}
	$pkg['rules_tried'] = array_slice(isset($info['tried']) ? $info['tried'] : array(), 0, 12);
	$pkg['escalation_reason'] = (string)$info['reason'];
	return assistant_local_package_fit(assistant_local_redact_deep($pkg));
}

// Trims a package, least valuable part first, until its JSON fits.
function assistant_local_package_fit(array $pkg)
{
	$size = function ($p) {
		return strlen(json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
	};
	$steps = array(
		function ($p) { foreach ($p['kb'] as $i => $h) { $p['kb'][$i]['text'] = mb_substr($h['text'], 0, 250); } return $p; },
		function ($p) { if (isset($p['log'])) { $p['log']['lines'] = array_slice($p['log']['lines'], -6); } return $p; },
		function ($p) { unset($p['game_facts']); return $p; },
		function ($p) { $p['rules_tried'] = array_slice($p['rules_tried'], 0, 4); return $p; },
		function ($p) { foreach ($p['kb'] as $i => $h) { $p['kb'][$i]['text'] = ''; } return $p; },
		function ($p) { unset($p['ports'], $p['memory'], $p['disk']); return $p; },
		function ($p) { if (isset($p['log'])) { $p['log']['lines'] = array(); } return $p; },
		function ($p) { if (isset($p['findings'])) { foreach ($p['findings'] as $i => $f) { unset($p['findings'][$i]['evidence'], $p['findings'][$i]['text']); } } return $p; },
		function ($p) { $p['kb'] = array(); $p['rules_tried'] = array(); unset($p['unavailable']); return $p; },
	);
	foreach ($steps as $step) {
		if ($size($pkg) <= ASSISTANT_LOCAL_PACKAGE_MAX) {
			break;
		}
		$pkg = $step($pkg);
	}
	if ($size($pkg) > ASSISTANT_LOCAL_PACKAGE_MAX) {
		$pkg = array_intersect_key($pkg, array_flip(array('question', 'asker', 'escalation_reason')));
		$pkg['question'] = mb_substr($pkg['question'], 0, 300);
	}
	return $pkg;
}

// The text put in front of the cloud model's first user message.
function assistant_local_package_text(array $pkg)
{
	return "Pre-gathered evidence (do not re-fetch unless needed):\n" . json_encode($pkg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

// ---- the investigation --------------------------------------------------------------------------------

function assistant_local_escalate($reason, array $info)
{
	$info['reason'] = $reason;
	return array('escalate' => true, 'reason' => $reason, 'package' => assistant_local_package($info));
}

// $scope: type (admin|user|server|product), servers (array of home_id, name: the ones this chat may use), home_id for a server chat.
// $triage: route and server_home_id (already matched against the asker's servers, but checked again here).
// Returns array(answered_by, text, evidence) or array(escalate => true, reason, package).
function assistant_local_investigate($question, $triage, $scope, $cfg, $deps)
{
	$admin = isset($scope['type']) && $scope['type'] === 'admin';
	$servers = isset($scope['servers']) && is_array($scope['servers']) ? $scope['servers'] : array();
	$route = isset($triage['route']) ? (string)$triage['route'] : '';
	$info = array('question' => $question, 'admin' => $admin, 'scope_type' => isset($scope['type']) ? (string)$scope['type'] : '', 'hits' => array(), 'tried' => array());

	// Which server? Only one of this chat's own servers is ever used.
	$home = null;
	$allowed = array();
	foreach ($servers as $server) {
		$allowed[(int)$server['home_id']] = $server;
	}
	$wanted = isset($triage['server_home_id']) ? (int)$triage['server_home_id'] : 0;
	if ($wanted > 0 && isset($allowed[$wanted])) {
		$home = $allowed[$wanted];
	} elseif (isset($scope['type']) && $scope['type'] === 'server' && isset($scope['home_id']) && isset($allowed[(int)$scope['home_id']])) {
		$home = $allowed[(int)$scope['home_id']];
	} elseif (count($allowed) === 1) {
		$home = reset($allowed);
	}

	if (in_array($route, array('status', 'diagnose', 'player'), true)) {
		if ($home === null) {
			return assistant_local_escalate('server_not_identified', $info);
		}
		return assistant_local_server($question, $home, $info, $cfg, $deps);
	}
	return assistant_local_knowledge($question, $info, $servers, $cfg, $deps);
}

function assistant_local_server($question, $home, array $info, $cfg, $deps)
{
	$admin = $info['admin'];
	// One shared deadline for everything this investigation reads (setting assistant_local_deadline, default 4 s).
	$seconds = isset($cfg['assistant_local_deadline']) && (float)$cfg['assistant_local_deadline'] > 0 ? (float)$cfg['assistant_local_deadline'] : 4.0;
	$ev = assistant_local_gather($home, $deps, $question, $admin, microtime(true) + $seconds);
	$info['ev'] = $ev;
	$info['hits'] = $ev['kb'];
	list($answers, $tried, $unmatched) = assistant_local_run_rules($ev, $admin, assistant_local_rules());
	$info['tried'] = $tried;
	if ($unmatched) {
		return assistant_local_escalate('no_answer_for_finding:' . implode(',', array_unique($unmatched)), $info);
	}
	// A symptom alone (the last start failed; a log is old) says WHAT happened, not WHY: that is for the cloud model.
	$causes = array_filter($answers, function ($a) {
		return !$a['symptom'];
	});
	if (!$causes) {
		if ($answers) {
			$info['tried'][] = 'only symptoms found (' . implode(', ', array_column($answers, 'rule_id')) . '), no cause';
			return assistant_local_escalate('symptom_without_cause', $info);
		}
		if (!in_array($ev['diag_state'], array('ok', 'offline', 'agent_error'), true)) {
			return assistant_local_escalate('diagnostics_unavailable:' . $ev['diag_state'], $info);
		}
		return assistant_local_escalate($tried ? 'rules_not_satisfied' : 'no_rule_matched', $info);
	}
	$text = implode("\n\n", array_map(function ($a) {
		return $a['text'];
	}, array_slice($answers, 0, 3)));
	return array('answered_by' => 'rules', 'text' => $text, 'evidence' => array('rules' => array_column($answers, 'rule_id'), 'diag_state' => $ev['diag_state'],
		'state' => $ev['agent_state'] !== '' ? $ev['agent_state'] : $ev['state'], 'unavailable' => $ev['unavailable']));
}

function assistant_local_knowledge($question, array $info, array $servers, $cfg, $deps)
{
	$hits = assistant_local_clean_hits(assistant_local_call($deps, 'kb_search', $question) ?: array(), $info['admin']);
	$info['hits'] = $hits;
	if (!$hits) {
		return assistant_local_escalate('kb_no_hits', $info);
	}
	$need = isset($cfg['assistant_kb_answer_score']) ? (float)$cfg['assistant_kb_answer_score'] : 0.70;
	if ($hits[0]['score'] < $need) {
		return assistant_local_escalate('kb_low_score:' . round($hits[0]['score'], 2), $info);
	}
	// From here the notes are good: a slow or unusable local model is answered with the notes, never escalated.
	$used = assistant_local_used_hits($hits, $need);
	$evidence = array('kb' => array_column($used, 'ref'), 'score' => $hits[0]['score']);
	$answer = assistant_local_model_answer($question, $used, $servers, $cfg, $deps);
	if ($answer === '') {
		$shown = array_slice($used, 0, 2);
		return array('answered_by' => 'kb_notes', 'text' => assistant_local_notes_answer($shown) . (assistant_local_hits_weak($shown) ? assistant_local_weak_note() : ''), 'evidence' => $evidence);
	}
	return array('answered_by' => 'local_llm', 'text' => $answer . (assistant_local_hits_weak($used) ? assistant_local_weak_note() : ''), 'evidence' => $evidence);
}

// The local model's answer from the notes, or '' when it timed out, failed or gave an answer that is not fit to show.
function assistant_local_model_answer($question, array $used, array $servers, $cfg, $deps)
{
	$seconds = isset($cfg['assistant_local_answer_timeout']) && (float)$cfg['assistant_local_answer_timeout'] > 0 ? (float)$cfg['assistant_local_answer_timeout'] : 8.0;
	list($system, $user) = assistant_local_knowledge_prompts($question, $used);
	$reply = assistant_local_call($deps, 'llm', $system, $user, assistant_local_knowledge_schema(), $seconds);
	$data = is_string($reply) ? json_decode($reply, true) : null;
	if (!is_array($data) || !isset($data['answer']) || !is_string($data['answer'])) {
		return '';
	}
	$answer = trim($data['answer']);
	return assistant_local_validate_answer($answer, $servers) === '' ? $answer : '';
}

// ---- production wiring (needs the panel) ---------------------------------------------------------------

// The callables for one request. Every server read goes through assistant_open_home, which checks that this user
// may use the server (a customer: their own only), exactly as the cloud model's tools do.
function assistant_local_deps($db, $user_id, $panel_root, $scope, $cfg)
{
	require_once(__DIR__ . '/assistant_tools.php');
	require_once(__DIR__ . '/assistant_retrieval.php');
	$admin = $scope['type'] === 'admin';
	$open = function ($home_id) use ($db, $user_id) {
		list($home, $why) = assistant_open_home($db, $user_id, $home_id);
		return $home;
	};
	return array(
		'server' => function ($home_id) use ($open) {
			$home = $open($home_id);
			return $home === null ? null : array('name' => (string)$home['home_name'], 'game_key' => isset($home['game_key']) ? (string)$home['game_key'] : '',
				'os' => function_exists('os_for_install_row') ? (string)os_for_install_row($home) : '');
		},
		'status' => function ($home_id) use ($open, $panel_root) {
			$home = $open($home_id);
			return $home === null ? array('error' => 'not available') : assistant_server_status_report($home, $panel_root);
		},
		'diagnose' => function ($home_id) use ($open, $admin) {
			$home = $open($home_id);
			if ($home === null) {
				return array('state' => 'unknown', 'raw' => array());
			}
			$diag = assistant_diagnose_cached($home);
			if ($admin) {
				require_once(__DIR__ . '/assistant_admin.php');
				$diag['agent'] = assistant_admin_agent_entry($home, 4);
			}
			return $diag;
		},
		'log' => function ($home_id) use ($open, $db, $user_id, $panel_root) {
			$home = $open($home_id);
			return $home === null ? array('', 'not available', array()) : assistant_read_server_log($db, $user_id, $home, 'recent', $panel_root, ASSISTANT_LOCAL_LOG_LINES * 2, 2500);
		},
		'facts' => function ($home_id, $game_key) use ($db, $user_id, $scope) {
			$out = assistant_tool_game_facts($db, $user_id, $home_id, array('section' => 'known_problems', 'game_key' => $game_key), $scope['type']);
			return isset($out['data']['found']) && $out['data']['found'] ? mb_substr(json_encode($out['data']['items']), 0, 1200) : '';
		},
		'kb_search' => function ($question) use ($db, $cfg, $admin) {
			assistant_kb_db($db);
			return assistant_kb_search($question, $cfg, 5, null, $admin, $ready);
		},
		'llm' => function ($system, $user, $schema, $seconds = null) use ($cfg) {
			$base = assistant_triage_base_url($cfg);
			if ($base === '' || $cfg['assistant_local_fast_model'] === '') {
				return null;
			}
			$body = array('model' => $cfg['assistant_local_fast_model'], 'stream' => false, 'think' => false, 'format' => $schema, 'keep_alive' => -1,
				'options' => array('temperature' => 0.1, 'num_ctx' => 2048, 'num_predict' => 220),
				'messages' => array(array('role' => 'system', 'content' => $system), array('role' => 'user', 'content' => $user)));
			list($code, $data) = assistant_triage_http($base . '/api/chat', $body, $seconds !== null ? (float)$seconds : (float)$cfg['assistant_local_timeout']);
			return $code === 200 && isset($data['message']['content']) ? (string)$data['message']['content'] : null;
		},
	);
}

// Runs the investigator for one request (after the triage). $hint is the triage hint (route, home_id) or null.
// Returns the investigator's result, or null when it could not run at all (the old flow then continues).
function assistant_local_for_request($req, $hint)
{
	require_once(__DIR__ . '/assistant_triage.php');
	try {
		$scope = $req['scope'];
		$scope['servers'] = assistant_triage_servers($req['db'], $req['user_id'], $scope);
		$triage = array('route' => $hint === null ? 'howto' : $hint['route'], 'server_home_id' => $hint === null || (int)$hint['home_id'] < 1 ? null : (int)$hint['home_id']);
		$deps = assistant_local_deps($req['db'], $req['user_id'], $req['panel_root'], $scope, $req['cfg']);
		return assistant_local_investigate($req['question'], $triage, $scope, $req['cfg'], $deps);
	} catch (Throwable $e) {
		error_log('[assistant local] ' . $e->getMessage());
		return null;
	}
}
?>

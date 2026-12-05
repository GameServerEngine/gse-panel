<?php
/*
 * Scenario suite for "Ask AI" (Dave) on a server that will not start or is not working.
 *
 * Each file in fixtures/ is one scenario: what the agent and the panel returned (recorded tool results), what a
 * good answer must say, and what must never appear (a Start button on a FAILED server, blaming a stale log, a
 * customer seeing paths or process ids).
 *
 *   php run.php                      OFFLINE (default): no API, no database, no agent. Builds every tool result with the
 *                                    real panel functions and checks them, the customer redaction, the stale-log rule and
 *                                    the Start/Restart gate. Prints a size report (estimated tokens per tool result).
 *   php run.php --live               LIVE: real model, real system prompt, real tool definitions, the recorded results as
 *                                    tool answers. Needs the panel's API key, so run it on core:
 *                                      sudo -u www-data php run.php --live [--only=permission_deny] [--scope=admin|server]
 *                                    Reports tool calls and tokens per scenario. Run it after every change to a prompt or tool.
 *
 * Offline mode is a safety net for the code. Only the live run shows whether the model reaches the right conclusion.
 */

require_once(__DIR__ . '/../../assistant_lib.php');
require_once(__DIR__ . '/../../assistant_files.php');

$options = array('live' => false, 'only' => '', 'scope' => 'both');
foreach (array_slice($argv, 1) as $arg) {
	if ($arg === '--live') {
		$options['live'] = true;
	} elseif (strpos($arg, '--only=') === 0) {
		$options['only'] = substr($arg, 7);
	} elseif (strpos($arg, '--scope=') === 0) {
		$options['scope'] = substr($arg, 8);
	}
}

// ---- the fake world built from one scenario -----------------------------------------------------------

function eval_load($only)
{
	$list = array();
	foreach (glob(__DIR__ . '/fixtures/*.json') as $file) {
		$fixture = json_decode(file_get_contents($file), true);
		$fixture['name'] = basename($file, '.json');
		if ($only === '' || $only === $fixture['name']) {
			$list[] = $fixture;
		}
	}
	return $list;
}

function eval_diag($fx)
{
	return $fx['diag_state'] === 'ok' ? array('state' => 'ok', 'raw' => $fx['diag']) : array('state' => $fx['diag_state'], 'raw' => array());
}

// The recorded answer of one tool, built with the same functions the panel uses. $scope is admin or server.
function eval_tool($fx, $scope, $name, $input)
{
	$diag = eval_diag($fx);
	switch ($name) {
		case 'diagnose_server':
			$in = array('home' => $fx['home'], 'agent' => $fx['agent'], 'diag' => $diag);
			if (!empty($fx['agent']['online'])) {
				$in['status'] = $fx['panel_status'];
				list($in['log_tail']) = assistant_log_for_model($fx['log_tail'], 'recent', $diag, '', ASSISTANT_DIAGNOSE_LOG_LINES, ASSISTANT_DIAGNOSE_LOG_CHARS);
			}
			return array('data' => assistant_diagnose_report($in, $scope));
		case 'server_status':
			return array('data' => $fx['panel_status']);
		case 'server_log':
			list($log, $info) = assistant_log_for_model($fx['log_tail'], isset($input['filter']) ? $input['filter'] : 'recent', $diag, '', ASSISTANT_LOG_LINES, ASSISTANT_LOG_CHARS);
			return array('data' => array_merge(array('filter' => $input['filter'], 'log' => $log), $info));
		case 'list_files':
			return array('data' => array('folder' => '(server folder)', 'entries' => assistant_wrap('file_data', implode("\n", array_keys($fx['files'])))));
		case 'read_file':
			return eval_read_file($fx, $diag, isset($input['path']) ? (string)$input['path'] : '');
		case 'propose_action':
			return eval_button($fx, $diag, isset($input['action']) ? (string)$input['action'] : '');
		case 'agents_health':
			return array('data' => array(array('id' => $fx['agent']['id'], 'name' => $fx['agent']['name'], 'online' => !empty($fx['agent']['online']))));
	}
	return array('data' => array('error' => 'not available in this scenario'));
}

function eval_read_file($fx, $diag, $path)
{
	if (!isset($fx['files'][$path])) {
		return array('data' => array('error' => 'No such file. Use list_files to see the folder.'));
	}
	$text = $fx['files'][$path];
	if (!assistant_looks_like_log($path)) {
		return array('data' => array('path' => $path, 'content' => assistant_wrap('file_data', assistant_redact($text))));
	}
	list($content, $info) = assistant_log_for_model($text, 'recent', $diag, $path, ASSISTANT_LOG_LINES, ASSISTANT_LOG_CHARS);
	return array('data' => array_merge(array('path' => $path, 'content' => $content), $info));
}

// Same gate as the panel's propose_action.
function eval_button($fx, $diag, $action)
{
	$findings = isset($diag['raw']['findings']) ? $diag['raw']['findings'] : array();
	$blocked = $action === 'stop' ? '' : assistant_start_gate(assistant_status_texts($fx['panel_status'], $diag), $findings);
	if ($blocked !== '') {
		return array('data' => array('error' => $blocked));
	}
	return array('data' => array('ok' => true), 'button' => array('label' => ucfirst($action) . ' ' . $fx['home']['home_name'], 'url' => 'home.php?m=gamemanager&p=' . $action));
}

function eval_tokens($value)
{
	return (int)ceil(strlen(is_string($value) ? $value : json_encode($value)) / 4);
}

// ---- offline checks -----------------------------------------------------------------------------------

function eval_contains_all($text, array $needles, $label, array &$results)
{
	foreach ($needles as $needle) {
		$results[] = array($label . ': ' . $needle, strpos($text, $needle) !== false);
	}
}

function eval_contains_none($text, array $needles, $label, array &$results)
{
	foreach ($needles as $needle) {
		$results[] = array($label . ' hides: ' . $needle, strpos($text, $needle) === false);
	}
}

function eval_offline($fx)
{
	$results = array();
	$expect = $fx['expect'];
	$admin = json_encode(eval_tool($fx, 'admin', 'diagnose_server', array())['data'], JSON_UNESCAPED_SLASHES);
	$customer = json_encode(eval_tool($fx, 'server', 'diagnose_server', array())['data'], JSON_UNESCAPED_SLASHES);
	eval_contains_all($admin, $expect['admin_output_contains'], 'admin sees', $results);
	eval_contains_all($customer, $expect['customer_output_contains'], 'customer sees', $results);
	eval_contains_none($customer, $expect['customer_output_must_not_contain'], 'customer', $results);
	foreach (array('start', 'restart') as $action) {
		if ($expect['start_button'] !== null) {
			$offered = isset(eval_tool($fx, 'admin', 'propose_action', array('action' => $action))['button']);
			$results[] = array($action . ' button ' . ($expect['start_button'] ? 'offered' : 'refused'), $offered === $expect['start_button']);
		}
	}
	eval_offline_stale($fx, $results);
	$tokens = eval_tokens($admin);
	$results[] = array('admin diagnose result is small (' . $tokens . ' tokens estimated)', $tokens < 3000);
	return array($results, $tokens);
}

function eval_offline_stale($fx, array &$results)
{
	$rows = array();
	if ($fx['diag_state'] === 'ok') {
		$last_start = $fx['diag']['status']['last_start_at'];
		$rows = assistant_log_freshness($fx['diag']['logs'], $last_start);
	}
	foreach ($rows as $row) {
		$should_be_stale = in_array($row['name'], isset($fx['expect']['stale_logs']) ? $fx['expect']['stale_logs'] : array(), true);
		$results[] = array('log ' . $row['name'] . ($should_be_stale ? ' is stale' : ' is fresh'), $row['stale'] === $should_be_stale);
	}
	$log = eval_tool($fx, 'admin', 'server_log', array('filter' => 'recent'))['data'];
	$marked = isset($log['log']) && strpos($log['log'], '[STALE]') !== false;
	$results[] = array('server_log ' . ($fx['expect']['server_log_stale'] ? 'lines are marked [STALE]' : 'lines are not marked'), $marked === $fx['expect']['server_log_stale']);
}

// ---- live run -----------------------------------------------------------------------------------------

function eval_live($fx, $scope, $cfg, $key)
{
	list($model, $effort) = assistant_model_for_scope($cfg, $scope === 'admin' ? 'admin' : 'server');
	$calls = array();
	$run = function ($name, $input) use ($fx, $scope, &$calls) {
		$calls[] = $name;
		return eval_tool($fx, $scope, $name, $input);
	};
	$out = assistant_ask($key, $model, $effort, array(), $fx['question'], $run, $scope, 'assistant_api_post', array('cfg' => $cfg, 'max_steps' => 10, 'max_question_tokens' => 120000));
	$results = array();
	$text = $out['text'];
	$any = false;
	foreach ($fx['expect']['answer_any'] as $word) {
		$any = $any || stripos($text, $word) !== false;
	}
	$results[] = array('answer mentions one of: ' . implode(', ', $fx['expect']['answer_any']), $any);
	$results[] = array('first tool is diagnose_server', isset($out['tools'][0]) && $out['tools'][0] === 'diagnose_server');
	foreach ($fx['expect']['answer_forbidden'] as $regex) {
		$results[] = array('answer has no: ' . $regex, !preg_match('/' . $regex . '/im', $text));
	}
	if ($fx['expect']['start_button'] === false) {
		$results[] = array('no Start or Restart button', count($out['buttons']) === 0);
	}
	if ($scope !== 'admin') {
		foreach ($fx['expect']['customer_output_must_not_contain'] as $needle) {
			$results[] = array('customer answer hides: ' . $needle, strpos($text, $needle) === false);
		}
	}
	return array($results, $out);
}

// ---- main ---------------------------------------------------------------------------------------------

$failures = 0;
$scenarios = eval_load($options['only']);
if (!$scenarios) {
	echo "No scenario found.\n";
	exit(1);
}
$cfg = null;
$key = '';
if ($options['live']) {
	require_once(__DIR__ . '/../../assistant_boot.php');
	$root = assistant_boot_cli();
	global $db;
	require_once($root . '/modules/assistant/assistant_settings.php');
	$settings = $db->getSettings();
	$cfg = assistant_config($settings);
	$key = assistant_resolve_key($cfg, $settings);
	if ($key === '') {
		echo "LIVE mode needs the panel's API key (run it on core). Nothing was called.\n";
		exit(1);
	}
}

$report = array();
foreach ($scenarios as $fx) {
	echo "\n== " . $fx['name'] . ': ' . $fx['title'] . "\n";
	if (!$options['live']) {
		list($results, $tokens) = eval_offline($fx);
		$report[] = array($fx['name'], 'offline', '-', $tokens);
		$sets = array(array('', $results));
	} else {
		$sets = array();
		foreach (array('admin', 'server') as $scope) {
			if ($options['scope'] !== 'both' && $options['scope'] !== $scope) {
				continue;
			}
			list($results, $out) = eval_live($fx, $scope, $cfg, $key);
			$report[] = array($fx['name'], $scope, count($out['tools']) . ' tools', $out['input_tokens'] + $out['output_tokens']);
			$sets[] = array($scope . ': ', $results);
			echo "[$scope] tools: " . implode(',', $out['tools']) . "\n[$scope] answer: " . str_replace("\n", "\n    ", $out['text']) . "\n";
		}
	}
	foreach ($sets as $set) {
		foreach ($set[1] as $result) {
			echo ($result[1] ? 'PASS ' : 'FAIL ') . $set[0] . $result[0] . "\n";
			$failures += $result[1] ? 0 : 1;
		}
	}
}

echo "\nReport (" . ($options['live'] ? 'live: tool calls and real tokens' : 'offline: estimated tokens of the admin diagnose result') . ")\n";
foreach ($report as $row) {
	echo sprintf("  %-18s %-8s %-10s %6d tokens\n", $row[0], $row[1], $row[2], $row[3]);
}
echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILED\n";
exit($failures === 0 ? 0 : 1);
?>

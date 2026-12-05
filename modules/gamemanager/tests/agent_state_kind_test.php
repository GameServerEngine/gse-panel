<?php
// The server box and the server list dot take their state from the agent only.
// Checks agent_state_kind(), agent_state_text() and that game queries are off unless the setting is 1.
chdir(dirname(__DIR__, 3));
$LANG = array(
	'state_running' => 'Running', 'state_starting' => 'Starting', 'state_stopping' => 'Stopping',
	'state_stopped' => 'Stopped', 'state_unknown' => 'Unknown', 'unknown_errors' => 'Unknown errors.',
);
function get_lang($key) { global $LANG; return $LANG[$key] ?? $key; }
function get_lang_f($key, $arg) { return 'Failed: ' . $arg; }
require_once 'includes/game_query_port.php';

// Load only the two state functions and the readiness check, not the whole helper file.
$source = file_get_contents('modules/gamemanager/home_handling_functions.php');
$start = strpos($source, 'function agent_status_ready');
$end = strpos($source, 'function is_agent_status_online');
eval(substr($source, $start, $end - $start));

$failures = 0;
function check($name, $actual, $expected)
{
	global $failures;
	if ($actual !== $expected) { echo "  FAIL: $name (got " . var_export($actual, true) . ", want " . var_export($expected, true) . ")\n"; $failures++; }
}

$running = array('status' => 'RUNNING', 'process_running' => 1, 'port_listening' => 1);
check('running kind', agent_state_kind($running), 'online');
check('running text', agent_state_text($running), 'Running');
$no_port = array('status' => 'RUNNING', 'process_running' => 1, 'port_listening' => 0);
check('process up, port not listening is starting', agent_state_kind($no_port), 'starting');
check('starting text', agent_state_text(array('status' => 'STARTING')), 'Starting');
check('stopping text', agent_state_text(array('status' => 'STOPPING')), 'Stopping');
check('stopped kind', agent_state_kind(array('status' => 'OFFLINE')), 'offline');
check('stopped text', agent_state_text(array('status' => 'OFFLINE')), 'Stopped');
check('failed text has reason', agent_state_text(array('status' => 'FAILED', 'reason' => 'exit code 1')), 'Failed: exit code 1');
check('crashed uses last_error', agent_state_text(array('status' => 'CRASHED', 'last_error' => 'boom')), 'Failed: boom');
check('unknown kind', agent_state_kind(array('status' => 'UNKNOWN')), 'unknown');
check('no answer kind', agent_state_kind(null), 'unknown');

// The game query setting: missing or 0 means off.
$settings = array();
check('query off when setting missing', game_query_enabled(), false);
$settings = array('game_query_enabled' => '0');
check('query off when 0', game_query_enabled(), false);
$settings = array('game_query_enabled' => '1');
check('query on when 1', game_query_enabled(), true);

echo $failures === 0 ? "All tests passed\n" : "$failures failed\n";
exit($failures === 0 ? 0 : 1);

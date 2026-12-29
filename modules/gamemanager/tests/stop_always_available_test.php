<?php
// Stop is always offered and always sent to the agent (docs/STOP_ALWAYS_AVAILABLE.md).
// Renders the monitor control boxes with stubbed agent statuses. The agent is never called.
// Run: php modules/gamemanager/tests/stop_always_available_test.php   (exit 0 = all passed)
chdir(dirname(__DIR__, 3));
function get_lang($key) { return $key; }
function check_theme_image($path) { return $path; }
require_once 'includes/game_query_port.php';
require_once 'modules/gamemanager/group_operations.php';
require_once 'modules/gamemanager/stop_controls.php';

// Only the state functions from the helper file (same trick as agent_state_kind_test.php).
$source = file_get_contents('modules/gamemanager/home_handling_functions.php');
$start = strpos($source, 'function agent_status_ready');
$end = strpos($source, 'function is_agent_status_online');
eval(substr($source, $start, $end - $start));

function check($name, $ok)
{
	if (!$ok) { fwrite(STDERR, "FAIL: $name\n"); exit(1); }
	echo "PASS: $name\n";
}

$home = array('home_id' => 52, 'mod_id' => 7, 'ip' => '10.0.0.5', 'port' => 2302);
$stop_value = 'value="stop-52-7-10.0.0.5-2302"';
$force_value = 'value="force_stop-52-7-10.0.0.5-2302"';
$start_value = 'value="start-52-7-10.0.0.5-2302"';
$restart_value = 'value="restart-52-7-10.0.0.5-2302"';

function render($home, $status, $update = false)
{
	return monitor_control_boxes($home, agent_state_kind($status), $status, $update);
}

// The incident: FAILED, pid 0, desired RUNNING, process still alive, port closed.
$failed = array('status' => 'FAILED', 'pid' => 0, 'desired' => 'RUNNING', 'process_running' => 1, 'port_listening' => 0);
$html = render($home, $failed);
$first_html = $html;
check('FAILED with live process: Stop radio', strpos($html, $stop_value) !== false);
check('FAILED with live process: Force Stop radio', strpos($html, $force_value) !== false);
check('FAILED with live process: Start radio', strpos($html, $start_value) !== false);
check('FAILED with live process: Restart radio', strpos($html, $restart_value) !== false);
check('FAILED with live process: Stop is prominent', strpos($html, 'stop-prominent') !== false);
check('FAILED with live process: label says processes still running', monitor_offline_label($failed) === 'FAILED (processes still running)');

$stopped = array('status' => 'OFFLINE', 'process_running' => 0, 'session_running' => 0, 'port_listening' => 0);
$html = render($home, $stopped);
check('STOPPED clean: Stop radio', strpos($html, $stop_value) !== false);
check('STOPPED clean: Force Stop radio', strpos($html, $force_value) !== false);
check('STOPPED clean: Start radio', strpos($html, $start_value) !== false);
check('STOPPED clean: Stop is not marked prominent', strpos($html, 'stop-prominent') === false);
check('STOPPED clean: label', monitor_offline_label($stopped) === 'STOPPED');

foreach (array(array('status' => 'UNKNOWN'), null) as $unknown) {
	$html = render($home, $unknown);
	check('UNKNOWN: Stop radio', strpos($html, $stop_value) !== false);
	check('UNKNOWN: Force Stop radio', strpos($html, $force_value) !== false);
}
check('UNKNOWN label', monitor_offline_label(array('status' => 'UNKNOWN')) === 'UNKNOWN');

$online = array('status' => 'RUNNING', 'ready' => 1, 'process_running' => 1, 'port_listening' => 1);
$html = render($home, $online);
check('online: Stop radio', strpos($html, $stop_value) !== false);
check('online: Restart radio', strpos($html, $restart_value) !== false);
check('online: Force Stop radio', strpos($html, $force_value) !== false);
check('online: no Start radio', strpos($html, $start_value) === false);

foreach (array('STARTING', 'STOPPING') as $state) {
	$html = render($home, array('status' => $state, 'process_running' => 1));
	check("$state: Stop radio", strpos($html, $stop_value) !== false);
	check("$state: Force Stop radio", strpos($html, $force_value) !== false);
}

$crashed = array('status' => 'CRASHED', 'process_running' => 0);
check('CRASHED: Stop radio', strpos(render($home, $crashed), $stop_value) !== false);
check('CRASHED label', monitor_offline_label($crashed) === 'CRASHED');

check('update in progress still offers Stop', strpos(render($home, $stopped, true), $stop_value) !== false);
check('agent unreachable: Stop radio', strpos(monitor_stop_box($home, true), $stop_value) !== false);

// Single server view: Stop and Force Stop in every state.
foreach (array('failed' => $failed, 'stopped' => $stopped, 'unknown' => array('status' => 'UNKNOWN'), 'online' => $online) as $name => $status) {
	$html = monitor_single_controls(52, 7, '10.0.0.5', 2302, agent_state_kind($status), $status);
	check("single view $name: Stop link", strpos($html, 'p=stop&amp;home_id=52') !== false);
	check("single view $name: Force Stop form", strpos($html, "name='force' value='1'") !== false);
}

// The controls are text buttons (no control images), in the list and in the single view.
$list_html = render($home, $failed);
check('list: Stop is a text button', strpos($list_html, '>stop_server</button>') !== false);
check('list: Force Stop is a text button', strpos($list_html, '>force_stop_server</button>') !== false);
check('list: Start and Restart are text buttons', strpos($list_html, '>start_server</button>') !== false && strpos($list_html, '>restart_server</button>') !== false);
check('list: no images and no old boxes', strpos($list_html, '<img') === false && strpos($list_html, 'server_icon') === false);
$single_html = monitor_single_controls(52, 7, '10.0.0.5', 2302, 'online', $online);
check('single view: buttons carry text, no images', strpos($single_html, '<img') === false && strpos($single_html, '>restart_server</a>') !== false && strpos($single_html, '>stop_server</a>') !== false && strpos($single_html, '>force_stop_server</button>') !== false);
check('single view: Force Stop keeps POST form and confirm', strpos($single_html, "method='post'") !== false && strpos($single_html, 'confirm(') !== false);
check('control stylesheet is sent once, with the first control', substr_count($first_html, 'control_buttons.css?v=') === 1 && substr_count($list_html . $single_html, 'control_buttons.css') === 0);

// Group operations and the stop failure text.
check('group runner accepts force_stop', group_parse_row_value('force_stop-52-7-10.0.0.5-2302') !== NULL);
check('group runner accepts stop', group_parse_row_value('stop-52-7-10.0.0.5-2302') !== NULL);
function lifecycle_result_message($result, $fallback) { return isset($result['message']) ? $result['message'] : $fallback; }
$text = lifecycle_stop_failure_text_stub();
function lifecycle_stop_failure_text_stub()
{
	$start = strpos(file_get_contents('modules/gamemanager/home_handling_functions.php'), 'function lifecycle_stop_failure_text');
	$src = file_get_contents('modules/gamemanager/home_handling_functions.php');
	$end = strpos($src, 'function lifecycle_print_failure');
	eval(substr($src, $start, $end - $start));
	return lifecycle_stop_failure_text(array('status' => 'stop_not_verified', 'message' => 'port 2302 still in use', 'status_evidence' => array('last_error' => 'pid 99 survived')));
}
check('stop failure text shows the agent reason', strpos($text, 'port 2302 still in use') !== false && strpos($text, 'stop_not_verified') !== false && strpos($text, 'pid 99 survived') !== false);

echo "All stop-always-available tests passed.\n";

<?php
// Plain checks for assistant_lib.php. Run: php modules/assistant/tests/assistant_lib_test.php
require_once(__DIR__ . '/../assistant_lib.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

// Log filtering
$log = "Server started\nERROR: could not load map\nPlayer Bob joined\nall fine\nFatal exception in plugin\n";
$errors = assistant_filter_log($log, 'errors');
check('errors keeps error lines', strpos($errors, 'could not load map') !== false && strpos($errors, 'Fatal exception') !== false);
check('errors drops normal lines', strpos($errors, 'all fine') === false);
check('logins keeps join lines', strpos(assistant_filter_log($log, 'logins'), 'Bob joined') !== false);
check('empty result is labelled', assistant_filter_log('nothing here', 'errors') === '(no matching lines)');
$big = str_repeat("error " . str_repeat('x', 500) . "\n", 200);
check('size is capped', strlen(assistant_filter_log($big, 'errors')) <= ASSISTANT_LOG_CHARS);

// Tool lists: customers get server-bound tools with no server id to choose; admins get read-only diagnostics
$names = function ($scope) { return array_map(function ($t) { return $t['name']; }, assistant_tool_definitions($scope)); };
check('server tools', $names('server') === array('server_status', 'diagnose_server', 'game_facts', 'kb_search', 'server_log', 'database_info', 'ftp_info', 'propose_action', 'notify_server', 'propose_reset', 'list_files', 'read_file', 'db_query', 'propose_file_edit'));
check('admin has the panel diagnostics and the patch tool', count(array_diff(array('list_servers', 'panel_health', 'mysql_health', 'game_databases', 'agents_health', 'panel_list', 'panel_read', 'panel_search', 'agent_list', 'agent_read', 'propose_patch'), $names('admin'))) === 0);
check('admin has the repair proposals', count(array_diff(array('propose_changes', 'db_read'), $names('admin'))) === 0);
check('customers never get repair proposals', count(array_intersect($names('server'), array('propose_changes', 'db_read'))) === 0);
check('customers never get admin tools', count(array_intersect($names('server'), array('list_servers', 'panel_health', 'panel_read', 'panel_search', 'agent_read', 'propose_patch'))) === 0);
$admin_server_log = array();
foreach (assistant_tool_definitions('admin') as $t) {
	if ($t['name'] === 'server_log') {
		$admin_server_log = $t['input_schema'];
	}
}
check('admin server tools take a server id', isset($admin_server_log['properties']['home_id']) && in_array('home_id', $admin_server_log['required'], true));
$leak = false;
foreach (assistant_tool_definitions('server') as $t) {
	if (isset($t['input_schema']['properties']) && is_array($t['input_schema']['properties']) && isset($t['input_schema']['properties']['home_id'])) {
		$leak = true;
	}
}
check('customer tools never take a server id', !$leak);
check('customer prompt is limited to one server', strpos(assistant_system_prompt('server'), 'ONE game server') !== false);
check('admin prompt says it only proposes', strpos(assistant_system_prompt('admin'), 'cannot change anything yourself') !== false && strpos(assistant_system_prompt('admin'), 'propose_changes') !== false);

// Generated passwords: three plain words, one capital, symbols, easy to type
$ok = true;
$seen = array();
for ($i = 0; $i < 200; $i++) {
	$p = assistant_make_password();
	$seen[$p] = true;
	if (!preg_match('/^[A-Z][a-z]+[-_+=][a-z]+[-_+=][a-z]+$/', $p) || strlen($p) < 12 || strlen($p) > 40) {
		$ok = false;
	}
}
check('passwords are typeable words with a capital and symbols', $ok);
check('passwords differ', count($seen) > 190);

// Conversation loop with a fake API: one tool call, then an answer
$calls = 0;
$fake_api = function ($key, $body) use (&$calls) {
	$calls++;
	if ($calls === 1) {
		return array(200, array('stop_reason' => 'tool_use', 'usage' => array('input_tokens' => 100, 'output_tokens' => 10),
			'content' => array(array('type' => 'tool_use', 'id' => 't1', 'name' => 'list_servers', 'input' => array()))));
	}
	return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 150, 'output_tokens' => 20),
		'content' => array(array('type' => 'text', 'text' => 'You have one server.'))));
};
$run = function ($name, $input) { return array('data' => array('servers' => array())); };
$result = assistant_ask('k', 'm', 'medium', array(), 'what servers do I have?', $run, 'server', $fake_api);
check('loop returns the final text', $result['text'] === 'You have one server.');
check('loop adds up tokens', $result['input_tokens'] === 250 && $result['output_tokens'] === 30);
check('loop records the tool used', $result['tools'] === array('list_servers'));

// API failure gives a friendly message and flags the error
$bad_api = function ($key, $body) { return array(500, null); };
$result = assistant_ask('k', 'm', '', array(), 'hi', $run, 'server', $bad_api);
check('api failure is flagged', $result['error'] === true);

// A model that never stops asking for tools is cut off
$loop_api = function ($key, $body) {
	return array(200, array('stop_reason' => 'tool_use', 'usage' => array('input_tokens' => 1, 'output_tokens' => 1),
		'content' => array(array('type' => 'tool_use', 'id' => 'x', 'name' => 'list_servers', 'input' => array()))));
};
$result = assistant_ask('k', 'm', '', array(), 'hi', $run, 'server', $loop_api);
check('tool loop is limited', count($result['tools']) <= ASSISTANT_MAX_TOOL_STEPS + 1);

// ---- tool results: trimming, stubs, partial answer, quick stage -------------------------------------
// A fake model that asks for $n tool steps (each result is $size characters), then answers. It keeps every request it got.
function fake_model($n, $size, &$seen)
{
	$calls = 0;
	return function ($key, $body) use (&$calls, &$seen, $n, $size) {
		$calls++;
		$seen[] = $body;
		$tools_off = isset($body['tool_choice']['type']) && $body['tool_choice']['type'] === 'none';
		if ($calls <= $n && !$tools_off) {
			return array(200, array('stop_reason' => 'tool_use', 'usage' => array('input_tokens' => 1000, 'output_tokens' => 10),
				'content' => array(array('type' => 'tool_use', 'id' => 't' . $calls, 'name' => 'server_log', 'input' => array('filter' => 'errors')))));
		}
		return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 500, 'output_tokens' => 50),
			'content' => array(array('type' => 'text', 'text' => $tools_off ? 'Summary: the log shows a crash. Check the map.' : 'All done.'))));
	};
}
$big_tool = function ($name, $input) { return array('data' => array('log' => str_repeat('x', 20000))); };

check('cap keeps short results', assistant_cap_result('abc') === 'abc');
$capped = assistant_cap_result(str_repeat("\xC3\xA9", 10000)); // 20000 bytes of 2-byte characters
check('cap cuts long results and keeps valid UTF-8', strlen($capped) < ASSISTANT_RESULT_CHARS + 100 && mb_check_encoding($capped, 'UTF-8') && strpos($capped, '[cut:') !== false);

$seen = array();
$result = assistant_ask('k', 'm', '', array(), 'q', $big_tool, 'server', fake_model(4, 20000, $seen), array('max_steps' => 8));
$last_request = end($seen);
$first_result_len = null;
foreach ($last_request['messages'] as $message) {
	if (assistant_is_result_message($message) && $first_result_len === null) {
		$first_result_len = strlen($message['content'][0]['content']);
	}
}
check('a tool result sent to the model is capped', $first_result_len !== null && $first_result_len < ASSISTANT_RESULT_CHARS + 100);
check('four tool steps then an answer', $result['text'] === 'All done.' && count($result['tools']) === 4);

// Stubs: after 4 steps only the last 2 results are in full, the older ones are stubs that keep their tool_use ids
$stubs = 0;
$full = 0;
$ids_ok = true;
$use_ids = array();
foreach ($last_request['messages'] as $message) {
	if ($message['role'] === 'assistant' && is_array($message['content'])) {
		foreach ($message['content'] as $block) {
			if ($block['type'] === 'tool_use') {
				$use_ids[$block['id']] = true;
			}
		}
	}
	if (assistant_is_result_message($message)) {
		$text = $message['content'][0]['content'];
		strpos($text, '[earlier result omitted: server_log, ') === 0 ? $stubs++ : $full++;
		if (!isset($use_ids[$message['content'][0]['tool_use_id']])) {
			$ids_ok = false;
		}
	}
}
check('results older than the last 2 steps become stubs', $stubs === 2 && $full === 2);
check('stubs keep valid tool_use ids', $ids_ok);
check('a stub names the tool and the size', preg_match('/^\[earlier result omitted: server_log, \d+ chars\]$/', $last_request['messages'][2]['content'][0]['content']) === 1);
$request_sizes = array_map(function ($b) { return strlen(json_encode($b['messages'])); }, $seen);
check('the request stops growing by a full result each step', ($request_sizes[4] - $request_sizes[3]) < 2 * ASSISTANT_RESULT_CHARS);

// Step cap: the work is kept, one final call with the tools switched off writes the summary
$seen = array();
$result = assistant_ask('k', 'm', '', array(), 'q', $big_tool, 'server', fake_model(99, 100, $seen), array('max_steps' => 3));
$final = end($seen);
check('step cap gives a summary and not an error message', strpos($result['text'], 'Summary: the log shows a crash') !== false && strpos($result['text'], 'too many steps') === false && !$result['error']);
check('the final call has the tools switched off', isset($final['tool_choice']['type']) && $final['tool_choice']['type'] === 'none');
check('the final call asks for what was found, what is wrong, what to check', strpos(json_encode($final['messages']), 'what you found') !== false && strpos(json_encode($final['messages']), 'check next') !== false);
check('the final call does not end on an unanswered tool request', end($final['messages'])['role'] === 'user');
check('step cap: tools ran only for the allowed rounds', count($result['tools']) === 3);

// Token cap
$seen = array();
$result = assistant_ask('k', 'm', '', array(), 'q', $big_tool, 'server', fake_model(99, 100, $seen), array('max_steps' => 8, 'max_question_tokens' => 1500));
check('token cap gives a summary too', strpos($result['text'], 'Summary:') !== false);
check('token cap: the summary call counts its tokens', $result['input_tokens'] >= 2500 && $result['output_tokens'] >= 50);

// If the final call fails, the old messages come back
$calls = 0;
$fail_last = function ($key, $body) use (&$calls) {
	$calls++;
	if (isset($body['tool_choice'])) {
		return array(500, null);
	}
	return array(200, array('stop_reason' => 'tool_use', 'usage' => array('input_tokens' => 1, 'output_tokens' => 1),
		'content' => array(array('type' => 'tool_use', 'id' => 'a' . $calls, 'name' => 'server_log', 'input' => array()))));
};
$result = assistant_ask('k', 'm', '', array(), 'q', $run, 'server', $fail_last, array('max_steps' => 2));
check('step cap with a failing summary call keeps the old message', strpos($result['text'], 'too many steps') !== false);
$result = assistant_ask('k', 'm', '', array(), 'q', $run, 'server', $fail_last, array('max_steps' => 8, 'max_question_tokens' => 1));
check('token cap with a failing summary call keeps the old message', strpos($result['text'], 'more work than one question') !== false);

// Progress callback is told every tool before it runs
$told = array();
$seen = array();
assistant_ask('k', 'm', '', array(), 'q', $run, 'server', fake_model(2, 10, $seen), array('max_steps' => 5, 'progress' => function ($tool) use (&$told) { $told[] = $tool; }));
check('progress is reported per tool step', $told === array('server_log', 'server_log'));

// Quick stage: marker parsing and the call itself
list($text, $deep) = assistant_quick_parse("I'll check the log. [[DEEP]]");
check('quick marker is stripped and turned into deep', $text === "I'll check the log." && $deep === true);
list($text, $deep) = assistant_quick_parse('Open Game Monitor and press Restart.');
check('no marker means no deep', $text === 'Open Game Monitor and press Restart.' && $deep === false);
list($text, $deep) = assistant_quick_parse('[[DEEP]]');
check('a marker alone still gives a sentence', $deep === true && $text !== '');
list($text, $deep) = assistant_quick_parse("Checking now\n[[deep]]\n");
check('marker is found in any case and anywhere', $deep === true && strpos($text, 'DEEP') === false && strpos($text, 'deep]]') === false);

$seen = array();
$quick_api = function ($key, $body) use (&$seen) {
	$seen[] = $body;
	return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 300, 'output_tokens' => 20),
		'content' => array(array('type' => 'text', 'text' => "I'll check the server status and read its log. [[DEEP]]"))));
};
$quick = assistant_quick('k', 'claude-haiku-5-5', 'low', array(), 'why is it down?', 'server', $quick_api);
check('quick: deep reply', $quick['deep'] === true && $quick['text'] === "I'll check the server status and read its log." && !$quick['error']);
check('quick: one call, no tools, low effort', count($seen) === 1 && !isset($seen[0]['tools']) && $seen[0]['output_config']['effort'] === 'low' && $seen[0]['model'] === 'claude-haiku-5-5');
check('quick: counts tokens', $quick['input_tokens'] === 300 && $quick['output_tokens'] === 20);
check('quick prompt explains the marker and has the product facts', strpos($seen[0]['system'], '[[DEEP]]') !== false && strpos($seen[0]['system'], '<product_facts>') !== false);
$quick = assistant_quick('k', 'm', 'low', array(), 'hi', 'server', $bad_api);
check('quick: api failure is flagged', $quick['error'] === true && $quick['deep'] === false);

// Settings and prompt
require_once __DIR__ . '/../assistant_settings.php';
$cfg = assistant_config(array());
check('new settings have their defaults', $cfg['assistant_model'] === 'claude-haiku-5-5' && $cfg['assistant_upgrade_model'] === 'claude-sonnet-5-5' && $cfg['assistant_high_effort'] === 'high' && $cfg['assistant_deep_max_steps'] === '12' && $cfg['assistant_deep_max_question_tokens'] === '120000');
check('existing settings keep their defaults', $cfg['assistant_max_tool_steps'] === '8' && $cfg['assistant_max_question_tokens'] === '60000');
check('question limit is 2000 characters', ASSISTANT_MAX_QUESTION_CHARS === 2000);
foreach (array('server', 'user', 'admin') as $scope_type) {
	check("$scope_type prompt: diagnose_server first, all_servers_status over many status calls", strpos(assistant_system_prompt($scope_type), 'diagnose_server') !== false && strpos(assistant_system_prompt($scope_type), 'all_servers_status') !== false);
}
check('prompt says to state what could not be determined', stripos(assistant_system_prompt('server'), 'could not find out') !== false && stripos(assistant_system_prompt('admin'), 'could not determine') !== false);
check('new tools are in the catalog for the right scopes', in_array('diagnose_server', $names('server'), true) && in_array('diagnose_server', $names('user'), true) && in_array('diagnose_server', $names('admin'), true)
	&& in_array('all_servers_status', $names('admin'), true) && in_array('all_servers_status', $names('user'), true) && !in_array('all_servers_status', $names('server'), true));

// ---- notifications (ntfy) ------------------------------------------------------------------
require_once __DIR__ . '/../assistant_tools.php';
class NotifyStubDb
{
	public $settings;
	public $notifications = array();
	public $recipients = 0;
	function __construct($settings) { $this->settings = $settings; }
	function getSettings() { return $this->settings; }
	function real_escape_string($v) { return addslashes((string)$v); }
	function query($sql) { if (strpos($sql, 'notification_recipients') !== false) { $this->recipients++; } return true; }
	function resultInsertId($table, $fields) { $this->notifications[] = $fields; return count($this->notifications); }
}
$panel_root = realpath(__DIR__ . '/../../..');
$r = assistant_send_ntfy(new NotifyStubDb(array()), $panel_root, array(1), array('title' => 't', 'message' => 'm'), '');
check('notify says when ntfy is not set up', strpos($r['data']['error'], 'not set up') !== false);
$r = assistant_send_ntfy(new NotifyStubDb(array('ntfy_base_url' => 'http://127.0.0.1:9')), $panel_root, array(1), array('title' => 't', 'message' => '   '), '');
check('notify refuses an empty message', strpos($r['data']['error'], 'empty') !== false);
$r = assistant_send_ntfy(new NotifyStubDb(array('ntfy_base_url' => 'http://127.0.0.1:9')), $panel_root, array(), array('title' => 't', 'message' => 'm'), '');
check('notify refuses when nobody is assigned to receive it', strpos($r['data']['error'], 'Nobody') !== false);
$stub = new NotifyStubDb(array('ntfy_base_url' => 'http://127.0.0.1:9'));
$r = assistant_send_ntfy($stub, $panel_root, array(1, 2), array('title' => "a\r\nb", 'message' => 'm'), '');
check('a notice is kept in the panel for each person even when the ntfy server does not answer',
	isset($r['data']['ok']) && $r['data']['ok'] === true && $r['data']['sent_to_users'] === 2 && $r['data']['pushed_to_phones'] === 0 && count($stub->notifications) === 1 && $stub->recipients === 2);
check('customers cannot notify the administrators', !in_array('notify_admins', assistant_allowed_tools('server'), true) && in_array('notify_admins', assistant_allowed_tools('admin'), true));
check('both chats can notify a server', in_array('notify_server', assistant_allowed_tools('server'), true) && in_array('notify_server', assistant_allowed_tools('admin'), true));

echo $failures === 0 ? "All passed\n" : "$failures failed\n";
exit($failures === 0 ? 0 : 1);

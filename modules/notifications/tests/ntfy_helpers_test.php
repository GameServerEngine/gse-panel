<?php
// Tests for ntfy_helpers.php: personal topics, who gets what, priority mapping and request building.
// No network calls (a fake sender stands in for curl) and no database (a fake one). Run with:
//   php modules/notifications/tests/ntfy_helpers_test.php

require_once(dirname(__DIR__) . '/ntfy_helpers.php');

function ntfy_test_assert($condition, $message)
{
	if (!$condition) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

/* A database that keeps just what the helpers read and write. */
class NtfyFakeDb
{
	public $settings = array();
	public $queries = array();
	public $notifications = array();
	public $recipients = array();
	public $users_of_home = array();
	public $group_users_of_home = array();

	public function getSettings() { return $this->settings; }
	public function real_escape_string($v) { return addslashes((string)$v); }
	public function query($sql)
	{
		$this->queries[] = $sql;
		if (preg_match("/INTO `DB_PREFIXnotification_recipients` VALUES\\('(\\d+)','(\\d+)','0'\\)/", $sql, $m)) {
			$this->recipients[] = array((int)$m[1], (int)$m[2]);
		}
		return true;
	}
	public function resultInsertId($table, $fields)
	{
		$this->notifications[] = $fields;
		return count($this->notifications);
	}
	public function getUsersByHomeId($home_id) { return $this->users_of_home[(int)$home_id] ?? false; }
	public function getGroupUsersByHomeId($home_id) { return $this->group_users_of_home[(int)$home_id] ?? false; }
}

/* ---------- topics: one per user, impossible to guess ---------- */
$t7 = ntfy_topic_name(7, 'secret-a');
ntfy_test_assert(preg_match('/^gse-u7-[0-9a-f]{20}$/', $t7) === 1, 'a personal topic is gse-u<id>- plus 20 hex characters');
ntfy_test_assert($t7 === ntfy_topic_name('7', 'secret-a'), 'the topic for a user is stable (an id given as a string gives the same topic)');
ntfy_test_assert($t7 !== ntfy_topic_name(8, 'secret-a'), 'two users never share a topic');
ntfy_test_assert($t7 !== ntfy_topic_name(7, 'secret-b'), 'without the panel secret another user cannot work out a topic');
ntfy_test_assert(strpos($t7, 'admin') === false && strpos($t7, 'notices') === false, 'no admin-wide or shared topic exists');

$db = new NtfyFakeDb();
$topic_a = ntfy_topic_for_user($db, 5);
$inserts = array_filter($db->queries, function ($q) { return strpos($q, 'ntfy_topic_secret') !== false; });
ntfy_test_assert(count($inserts) === 1 && preg_match('/^gse-u5-[0-9a-f]{20}$/', $topic_a) === 1, 'the topic secret is made once and saved in the settings');
ntfy_test_assert(ntfy_topic_for_user($db, 5) === $topic_a && count(array_filter($db->queries, function ($q) { return strpos($q, 'ntfy_topic_secret') !== false; })) === 1, 'asking again gives the same topic and saves nothing again');

/* ---------- priority and request building (unchanged behaviour) ---------- */
ntfy_test_assert(ntfy_priority_for_event('crash') === 'high', 'crash is high priority');
ntfy_test_assert(ntfy_priority_for_event('give_up') === 'high', 'give_up is high priority');
ntfy_test_assert(ntfy_priority_for_event('task_failed') === 'default', 'a task that failed once is a warning (default priority)');
ntfy_test_assert(ntfy_priority_for_event('start') === 'low', 'start is low priority');
ntfy_test_assert(ntfy_priority_for_event('something_unrecognized') === 'low', 'unknown events default to low, never high, so a typo cannot page someone');

$req = ntfy_build_request('http://127.0.0.1:8080/', 'gse-u4-abc', 'Title', 'Body', 'high', array('crash'));
ntfy_test_assert($req['url'] === 'http://127.0.0.1:8080/gse-u4-abc', 'trailing slash on base URL is stripped before joining the topic');
ntfy_test_assert($req['method'] === 'POST' && $req['body'] === 'Body' && in_array('Priority: high', $req['headers'], true), 'method, body and priority are set');
$req = ntfy_build_request('http://127.0.0.1:8080', 'weird topic/x', 'T', 'B');
ntfy_test_assert(strpos($req['url'], ' ') === false, 'topic names are URL-encoded (no raw spaces in the request URL)');

/* ---------- who a server's events go to ---------- */
$db = new NtfyFakeDb();
$db->settings = array('ntfy_enabled' => '1', 'ntfy_base_url' => 'http://127.0.0.1:2586', 'ntfy_publish_token' => 'tk_publishtoken');
$db->users_of_home[9] = array(array('user_id' => 3), array('user_id' => 4));
$db->group_users_of_home[9] = array(array('user_id' => 4), array('user_id' => 6));
ntfy_test_assert(ntfy_home_owner_ids($db, 9) === array(3, 4, 6), 'the owners are the assigned users plus the group users, each once');
ntfy_test_assert(ntfy_home_owner_ids($db, 10) === array(), 'a server nobody is assigned to has no owners (getters return false)');

$sent = array();
$fake_send = function ($request) use (&$sent) { $sent[] = $request; return true; };
$result = ntfy_publish_event($db, 9, 'start', "Start\nof server 9", 'It started.', array('x'), $fake_send);
$urls = array_column($sent, 'url');
ntfy_test_assert($result['users'] === 3 && $result['pushed'] === 3 && $result['admin'] === null && count($sent) === 3, 'a blue event is pushed once to each owner and not to an admin topic');
ntfy_test_assert(count(array_unique($urls)) === 3 && !array_filter($urls, function ($u) { return strpos($u, 'gse-admin') !== false; }), 'each owner gets their own topic');
ntfy_test_assert(in_array('Priority: low', $sent[0]['headers'], true), 'a blue event is pushed with low priority');
ntfy_test_assert(strpos(implode('', $sent[0]['headers']), "\n") === false, 'a title with a line break cannot inject a header');
ntfy_test_assert(count($db->notifications) === 1 && count($db->recipients) === 3 && $db->recipients[0][1] === 1, 'the event is also kept as one unread in-panel notification for each owner');
ntfy_test_assert(strpos($db->notifications[0]['message'], '<') === false || strpos($db->notifications[0]['message'], '<br') !== false, 'the kept message is escaped (only line breaks become HTML)');

/* ---------- the publish token ---------- */
ntfy_test_assert(in_array('Authorization: Bearer tk_publishtoken', $sent[0]['headers'], true), 'publishing uses the panel publish token');
$req = ntfy_build_request('http://127.0.0.1:2586', 'gse-x', 'T', 'B');
ntfy_test_assert(strpos(implode('|', $req['headers']), 'Authorization') === false, 'with no token no Authorization header is sent');

/* ---------- severity mapping: one table ---------- */
$expected = array(
	'blue' => array('start', 'stop', 'scheduled_restart', 'task_ok', 'server_start_confirmed', 'server_stop_confirmed'),
	'yellow' => array('server_unresponsive', 'restart_attempted', 'resource_overuse', 'task_failed'),
	'red' => array('crash', 'automatic_restart_failed', 'give_up', 'agent_unreachable', 'agent_offline', 'backup_failed', 'payment_failed', 'billing_failed', 'server_crash_detected'),
);
foreach ($expected as $level => $events) {
	foreach ($events as $event) {
		ntfy_test_assert(ntfy_level_for_event($event) === $level, "$event is $level");
	}
}
ntfy_test_assert(ntfy_level_for_event('something_unrecognized') === 'blue', 'an unknown event is blue, so a typo never alarms an admin');
ntfy_test_assert(!ntfy_level_is_issue('blue') && ntfy_level_is_issue('yellow') && ntfy_level_is_issue('red'), 'yellow and red are issues, blue is not');

/* ---------- issue events also go to the right admin level ---------- */
$sent = array();
$result = ntfy_publish_event($db, 9, 'crash', 'Crash', 'It crashed.', array(), $fake_send);
$admin = array_values(array_filter($sent, function ($r) { return strpos($r['url'], '/gse-admin-') !== false; }));
ntfy_test_assert(count($sent) === 4 && count($admin) === 1 && $admin[0]['url'] === 'http://127.0.0.1:2586/gse-admin-red' && $result['admin'] === true, 'a crash goes to every owner AND once to the red admin topic');
ntfy_test_assert(in_array('Priority: high', $admin[0]['headers'], true) && in_array('Authorization: Bearer tk_publishtoken', $admin[0]['headers'], true), 'the red copy has high priority and uses the publish token');

$sent = array();
ntfy_publish_event($db, 9, 'task_failed', 'Task', 'A task failed once.', array(), $fake_send);
$urls = array_column($sent, 'url');
ntfy_test_assert(in_array('http://127.0.0.1:2586/gse-admin-yellow', $urls, true) && !in_array('http://127.0.0.1:2586/gse-admin-red', $urls, true), 'a warning goes to the yellow admin topic only');

$sent = array();
$result = ntfy_publish_event($db, 10, 'crash', 'T', 'M', array(), $fake_send);
ntfy_test_assert(count($sent) === 1 && $result['users'] === 0 && $result['admin'] === true, 'an issue on a server with no owners still reaches the admin topic');
$sent = array();
$result = ntfy_publish_event($db, 10, 'start', 'T', 'M', array(), $fake_send);
ntfy_test_assert($sent === array() && $result['users'] === 0, 'a normal event on a server with no owners sends nothing');

/* ---------- optional mode: ntfy off means panel notices only, no HTTP ---------- */
$http_calls = 0;
$counting_send = function ($request) use (&$http_calls) { $http_calls++; return true; };
foreach (array(
	'switched off' => array('ntfy_enabled' => '0', 'ntfy_base_url' => 'http://127.0.0.1:2586'),
	'not set up at all' => array(),
	'on but no address' => array('ntfy_enabled' => '1'),
) as $why => $settings) {
	$off = new NtfyFakeDb();
	$off->settings = $settings;
	$off->users_of_home[9] = array(array('user_id' => 3));
	$r = ntfy_publish_event($off, 9, 'crash', 'Crash', 'It crashed.', array(), $counting_send);
	ntfy_test_assert($http_calls === 0 && $r['users'] === 1 && $r['pushed'] === 0 && $r['admin'] === null && count($off->recipients) === 1, "ntfy $why: the panel notice is kept and nothing is sent");
}

/* ---------- ntfy failing never blocks the panel notice ---------- */
$failing = function ($request) { return false; };
$r = ntfy_notify_users($db, array(3, 4), 'T', 'M', 'red', array(), $failing);
ntfy_test_assert($r === array('users' => 2, 'pushed' => 0, 'admin' => false), 'a push ntfy refuses is counted, and does not break the caller');
$throwing = function ($request) { throw new RuntimeException('connection reset'); };
$before = count($db->notifications);
$r = ntfy_notify_users($db, array(3), 'T', 'M', 'red', array(), $throwing);
ntfy_test_assert($r['users'] === 1 && $r['pushed'] === 0 && count($db->notifications) === $before + 1, 'a sender that throws is caught and the panel notice is still kept');

echo "All ntfy helper tests passed.\n";

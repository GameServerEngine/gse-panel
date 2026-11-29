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
ntfy_test_assert(ntfy_priority_for_event('task_failed') === 'high', 'task_failed is high priority');
ntfy_test_assert(ntfy_priority_for_event('start') === 'low', 'start is low priority');
ntfy_test_assert(ntfy_priority_for_event('something_unrecognized') === 'low', 'unknown events default to low, never high, so a typo cannot page someone');

$req = ntfy_build_request('http://127.0.0.1:8080/', 'gse-u4-abc', 'Title', 'Body', 'high', array('crash'));
ntfy_test_assert($req['url'] === 'http://127.0.0.1:8080/gse-u4-abc', 'trailing slash on base URL is stripped before joining the topic');
ntfy_test_assert($req['method'] === 'POST' && $req['body'] === 'Body' && in_array('Priority: high', $req['headers'], true), 'method, body and priority are set');
$req = ntfy_build_request('http://127.0.0.1:8080', 'weird topic/x', 'T', 'B');
ntfy_test_assert(strpos($req['url'], ' ') === false, 'topic names are URL-encoded (no raw spaces in the request URL)');

/* ---------- who a server's events go to ---------- */
$db = new NtfyFakeDb();
$db->users_of_home[9] = array(array('user_id' => 3), array('user_id' => 4));
$db->group_users_of_home[9] = array(array('user_id' => 4), array('user_id' => 6));
ntfy_test_assert(ntfy_home_owner_ids($db, 9) === array(3, 4, 6), 'the owners are the assigned users plus the group users, each once');
ntfy_test_assert(ntfy_home_owner_ids($db, 10) === array(), 'a server nobody is assigned to has no owners (getters return false)');

$sent = array();
$fake_send = function ($request) use (&$sent) { $sent[] = $request; return true; };
$result = ntfy_publish_event($db, 'http://ntfy.test:2586', 9, 'crash', "Crash\nof server 9", 'It stopped.', array('x'), $fake_send);
$urls = array_column($sent, 'url');
ntfy_test_assert($result === array('users' => 3, 'pushed' => 3) && count($sent) === 3, 'a server event is pushed once to each owner');
ntfy_test_assert(count(array_unique($urls)) === 3 && !array_filter($urls, function ($u) { return strpos($u, 'gse-admin') !== false || strpos($u, 'gse-notices') !== false || preg_match('#/gse-\d+$#', $u); }), 'each owner gets their own topic; no admin, shared or per-server topic gets anything');
ntfy_test_assert(in_array('Priority: high', $sent[0]['headers'], true), 'a crash is pushed with high priority');
ntfy_test_assert(strpos(implode('', $sent[0]['headers']), "\n") === false, 'a title with a line break cannot inject a header');
ntfy_test_assert(count($db->notifications) === 1 && count($db->recipients) === 3 && $db->recipients[0][1] === 1, 'the event is also kept as one unread in-panel notification for each owner');
ntfy_test_assert(strpos($db->notifications[0]['message'], '<') === false || strpos($db->notifications[0]['message'], '<br') !== false, 'the kept message is escaped (only line breaks become HTML)');

$sent = array();
$result = ntfy_publish_event($db, 'http://ntfy.test:2586', 10, 'crash', 'T', 'M', array(), $fake_send);
ntfy_test_assert($result === array('users' => 0, 'pushed' => 0) && $sent === array(), 'an event on a server with no owners sends nothing to anyone');

$sent = array();
$r = ntfy_notify_users($db, '', array(3), 'T', 'M', 'low', array(), $fake_send);
ntfy_test_assert($sent === array() && $r['users'] === 1 && $r['pushed'] === 0, 'with no ntfy address the notice is still kept in the panel, nothing is pushed');

$failing = function ($request) { return false; };
$r = ntfy_notify_users($db, 'http://ntfy.test', array(3, 4), 'T', 'M', 'low', array(), $failing);
ntfy_test_assert($r === array('users' => 2, 'pushed' => 0), 'a push ntfy refuses is counted, and does not break the caller');

echo "All ntfy helper tests passed.\n";

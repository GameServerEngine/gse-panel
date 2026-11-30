<?php
// Agent events: the state-change types are accepted, stored, and tell the server's owners through the notifications
// module (crash high, start and stop low). Fake database, no network. Run from anywhere:
//   php includes/tests/agent_event_notify_test.php

require_once(dirname(__DIR__) . '/agent_event_log.php');

function aen_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

class AenDb
{
	public $settings = array();      // ntfy off: nothing is pushed
	public $logged = array();
	public $notifications = array();
	public $recipients = array();
	public $seen = array();
	function getSettings() { return $this->settings; }
	function real_escape_string($v) { return addslashes((string)$v); }
	function getGameHome($home_id) { return $home_id == 49 ? array('home_id' => 49, 'home_name' => 'My Arma', 'remote_server_id' => 3) : false; }
	function getUsersByHomeId($home_id) { return $home_id == 49 ? array(array('user_id' => 7)) : array(); }
	function getGroupUsersByHomeId($home_id) { return $home_id == 49 ? array(array('user_id' => 8), array('user_id' => 7)) : array(); }
	function loggerEventExists($uuid) { return isset($this->seen[$uuid]); }
	function loggerEx($message, $options) { $this->seen[$options['event_uuid']] = 1; $this->logged[] = array($message, $options); }
	function resultInsertId($table, $fields) { $this->notifications[] = $fields; return count($this->notifications); }
	function query($sql)
	{
		if (preg_match("/notification_recipients` VALUES\\('(\\d+)','(\\d+)','0'\\)/", $sql, $m)) { $this->recipients[] = array((int)$m[1], (int)$m[2]); }
		return true;
	}
}

function aen_event($type, $uuid, $home_id = 49)
{
	return array('event_uuid' => $uuid, 'timestamp_utc' => 'now', 'event_type' => $type, 'severity' => 'error',
		'remote_server_id' => 3, 'home_id' => $home_id, 'reason' => 'process died', 'game_port' => 2302);
}

$remote = array('remote_server_id' => 3, 'remote_server_name' => 'kcwin');

// The types the game manager reports are all accepted.
foreach (array('server_crash_detected', 'server_unresponsive', 'automatic_restart_started', 'automatic_restart_succeeded',
	'automatic_restart_failed', 'server_start_confirmed', 'server_start_failed', 'server_stop_confirmed', 'server_stop_failed',
	'server_force_stop_confirmed', 'server_force_stop_failed') as $type) {
	aen_assert(agent_event_validate(aen_event($type, 'uuid-validate-0000001')) === array(), "$type is an accepted event type");
}

aen_assert(agent_event_notice_level('server_crash_detected') === 'red', 'a crash is a red notice');
aen_assert(agent_event_notice_level('automatic_restart_failed') === 'red', 'a failed automatic restart is red');
aen_assert(agent_event_notice_level('server_unresponsive') === 'yellow', 'an unresponsive server is yellow');
aen_assert(agent_event_notice_level('server_start_confirmed') === 'blue', 'a normal start is blue');
aen_assert(agent_event_notice_level('server_stop_confirmed') === 'blue', 'a normal stop is blue');
aen_assert(agent_event_notice_level('agent_event_queue_replayed') === '', 'an agent-level event tells nobody');

// A crash: stored, then one unread notice for the two owners (user 7 directly and through a group counts once).
$db = new AenDb();
$r = agent_event_insert($db, aen_event('server_crash_detected', 'uuid-crash-000000001'), $remote);
aen_assert($r['ok'] && !$r['duplicate'] && count($db->logged) === 1, 'the crash event is stored in the log');
aen_assert($r['notified'] === 2 && count($db->recipients) === 2, 'both owners of the server get a notice');
aen_assert(count($db->notifications) === 1, 'one notice is kept for all the owners of the server');
aen_assert($db->notifications[0]['subject'] === 'Game server My Arma: crashed', 'the notice names the server and what happened');
aen_assert(strpos($db->notifications[0]['message'], 'My Arma') !== false, 'the notice text names the server too');

// The same event delivered twice (the agent re-sends after a timeout): stored once, told once.
$r = agent_event_insert($db, aen_event('server_crash_detected', 'uuid-crash-000000001'), $remote);
aen_assert($r['duplicate'] && count($db->notifications) === 1, 'a repeated delivery is neither stored nor told again');

// A server nobody is assigned to: stored, nobody told.
$db = new AenDb();
$r = agent_event_insert($db, aen_event('server_start_confirmed', 'uuid-start-000000001', 0), $remote);
aen_assert($r['ok'] && $r['notified'] === 0 && count($db->notifications) === 0, 'an event without a server tells nobody');

// An agent-level event: stored, nobody told.
$db = new AenDb();
$r = agent_event_insert($db, aen_event('agent_event_queue_replayed', 'uuid-replay-00000001'), $remote);
aen_assert($r['ok'] && $r['notified'] === 0 && count($db->logged) === 1, 'an agent-level event is stored but tells nobody');

echo "All agent event notify tests passed.\n";

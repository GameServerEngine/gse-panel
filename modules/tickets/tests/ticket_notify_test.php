<?php
// A staff or automatic message on a ticket tells the ticket's owner. Run from anywhere:
//   php modules/tickets/tests/ticket_notify_test.php

require_once(dirname(__DIR__) . '/include/ticket.php');

function tk_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

class TkFakeDb
{
	public $notifications = array();
	public $recipients = array();
	public $ticket_owner = 5;
	function getSettings() { return array(); }
	function real_escape_string($v) { return addslashes((string)$v); }
	function query($sql)
	{
		if (preg_match("/notification_recipients` VALUES\\('(\\d+)','(\\d+)','0'\\)/", $sql, $m)) { $this->recipients[] = array((int)$m[1], (int)$m[2]); }
		return true;
	}
	function resultQuery($sql)
	{
		return strpos($sql, 'SELECT user_id, subject FROM') !== false ? array(array('user_id' => $this->ticket_owner, 'subject' => 'My server crashed')) : false;
	}
	function resultInsertId($table, $fields)
	{
		if ($table === 'notification') { $this->notifications[] = $fields; return count($this->notifications); }
		return 77; // the ticket message
	}
}

function tk_ticket(TkFakeDb $db)
{
	$t = (new ReflectionClass('Ticket'))->newInstanceWithoutConstructor();
	$p = new ReflectionProperty('Ticket', 'db');
	$p->setAccessible(true);
	$p->setValue($t, $db);
	return $t;
}

$db = new TkFakeDb();
tk_ticket($db)->message(3, 9, '127.0.0.1', 'Secret detail: the root password is hunter2', true, 'abcd1234');
tk_assert(count($db->notifications) === 1 && $db->recipients === array(array(5, 1)), 'when support replies, the ticket owner (not the author) gets one unread notification');
tk_assert($db->notifications[0]['subject'] === 'Ticket update: My server crashed' && strpos($db->notifications[0]['message'], 'Support replied') !== false, 'it names the ticket and says support replied');
tk_assert(strpos($db->notifications[0]['subject'] . $db->notifications[0]['message'], 'hunter2') === false, 'the text of the reply is never put in the notification (it is read in the ticket)');

$db = new TkFakeDb();
tk_ticket($db)->message(3, 5, '127.0.0.1', 'my own follow-up', false, 'abcd1234');
tk_assert($db->notifications === array(), 'a message from the customer creates no notification');

$db = new TkFakeDb();
tk_ticket($db)->message(3, 5, '127.0.0.1', 'staff account replying on its own ticket', true, 'abcd1234');
tk_assert($db->notifications === array(), 'someone replying on their own ticket is not told about it');

$db = new TkFakeDb();
tk_ticket($db)->message(3, 5, '127.0.0.1', 'A crash was detected by the panel', false, 'abcd1234', true);
tk_assert(count($db->notifications) === 1 && strpos($db->notifications[0]['message'], 'The system added a message') !== false, 'an automatic message (a crash report) tells the owner even when the owner is the author');

echo "All ticket notification tests passed.\n";

<?php
// The dashboard's Notifications card, with a fake database. Run from the panel root:
//   php modules/dashboard/tests/dashboard_cards_test.php

chdir(dirname(__DIR__, 3));
require_once 'modules/dashboard/dashboard.php';

function card_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

class CardFakeDb
{
	public $unread;
	public $queries = array();
	function __construct(array $unread) { $this->unread = $unread; }
	function resultQuery($sql)
	{
		$this->queries[] = $sql;
		if (strpos($sql, 'COUNT(1)') !== false) {
			return array(array('c' => count($this->unread)));
		}
		preg_match('/LIMIT (\d+)/', $sql, $m);
		return array_slice($this->unread, 0, (int)$m[1]);
	}
}

$_SESSION = array('user_id' => 5);

$none = dash_notifications_card(new CardFakeDb(array()));
card_assert(strpos($none, 'No unread notifications.') !== false && strpos($none, '&#9888;') === false, 'with nothing unread the card says so and shows no important icon');
card_assert(strpos($none, 'All notifications') !== false && strpos($none, 'p=my_notifications') !== false, 'the card always links to all notifications (the current and expired page)');

$some = dash_notifications_card(new CardFakeDb(array(
	array('notification_id' => 11, 'subject' => 'Server 49 <b>stopped</b>'),
	array('notification_id' => 10, 'subject' => 'Welcome'),
)));
card_assert(strpos($some, '<h4>Notifications <span class=\'dash-important\' title=\'Unread notifications\' style=\'color:#ffb000;\'>&#9888; 2</span></h4>') !== false, 'with unread notifications the title shows an important icon and how many');
card_assert(substr_count($some, '&#9888;') === 3, 'each unread notification has its own important icon (and the title has one)');
card_assert(strpos($some, 'read_notification=11') !== false && strpos($some, 'read_notification=10') !== false, 'each unread notification links to it');
card_assert(strpos($some, '<b>stopped</b>') === false && strpos($some, '&lt;b&gt;stopped&lt;/b&gt;') !== false, 'a subject is shown as text, never as HTML');
card_assert(strpos($some, 'No unread notifications') === false, 'the empty message is not shown when there is something unread');

$many_rows = array();
for ($i = 12; $i >= 1; $i--) {
	$many_rows[] = array('notification_id' => $i, 'subject' => 'N' . $i);
}
$many = dash_notifications_card(new CardFakeDb($many_rows));
card_assert(substr_count($many, 'read_notification=') === 5 && strpos($many, 'and 7 more') !== false && strpos($many, '&#9888; 12') !== false, 'only the newest five are listed, with "and 7 more" and the full count in the title');

foreach (array('Servers:', 'Open tickets', 'Unpaid invoices', 'Latest News', 'Account Overview') as $gone) {
	card_assert(strpos($some . $none, $gone) === false, "the card no longer shows \"$gone\"");
}
echo "All dashboard card tests passed.\n";

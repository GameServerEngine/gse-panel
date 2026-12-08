<?php
// Renders the customer Notifications page with a fake database and checks what it shows.
//   php modules/notifications/tests/my_notifications_page_test.php   (run from the panel root)

chdir(dirname(__DIR__, 3));
function get_lang($key) { return defined('LANG_' . $key) ? constant('LANG_' . $key) : $key; }
require 'lang/English/modules/notifications.php';
require_once 'modules/notifications/my_notifications.php';

function page_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

class PageFakeDb
{
	public $rows;
	public $queries = array();
	public $settings = array('ntfy_enabled' => '1', 'ntfy_base_url' => 'http://127.0.0.1:2586', 'ntfy_public_url' => 'https://ntfy.test/');
	public $token = null;
	function __construct(array $rows) { $this->rows = $rows; }
	function resultQuery($sql)
	{
		if (strpos($sql, 'ntfy_user_tokens') !== false) {
			return $this->token === null ? array() : array($this->token);
		}
		return $this->rows;
	}
	function getSettings() { return $this->settings; }
	function real_escape_string($v) { return addslashes((string)$v); }
	function query($sql)
	{
		$this->queries[] = $sql;
		if (strpos($sql, 'DELETE FROM') !== false && preg_match("/notification_id` = '(\\d+)'/", $sql, $m)) {
			foreach ($this->rows as $k => $r) { if ((int)$r['notification_id'] === (int)$m[1]) { unset($this->rows[$k]); } }
		}
		if (preg_match("/SET `status` = '1' WHERE `notification_id` = '(\\d+)'/", $sql, $m)) {
			foreach ($this->rows as &$r) { if ((int)$r['notification_id'] === (int)$m[1]) { $r['status'] = '1'; } }
			unset($r);
		}
		if (strpos($sql, "SET `status` = '1' WHERE `user_id`") !== false) {
			foreach ($this->rows as &$r) { $r['status'] = '1'; }
			unset($r);
		}
		return true;
	}
}

function render_page(PageFakeDb $db, array $get, array $post = array())
{
	global $settings;
	$GLOBALS['db'] = $db;
	$settings = $db->getSettings();
	$_SESSION = array('user_id' => 5, 'ntfy_user_csrf' => 'tok');
	$_GET = $get;
	$_POST = $post;
	ob_start();
	exec_module();
	return ob_get_clean();
}

$rows = array(
	array('notification_id' => 1, 'user_id' => 5, 'status' => '1', 'subject' => 'Old news', 'message' => 'seen', 'timestamp' => '2026-11-01 10:00:00', 'level' => 'blue'),
	array('notification_id' => 2, 'user_id' => 5, 'status' => '0', 'subject' => 'Server 49 stopped', 'message' => 'It <b>stopped</b> at 3am', 'timestamp' => '2026-11-28 03:00:00', 'level' => 'red'),
	array('notification_id' => 3, 'user_id' => 5, 'status' => '0', 'subject' => 'Yellow: Newer one', 'message' => 'x', 'timestamp' => '2026-11-29 01:00:00', 'level' => 'yellow'),
);

// The list: every notification, newest first, with the counts and the unread filter.
$html = render_page(new PageFakeDb($rows), array());
page_assert(strpos($html, '2 unread, 3 total.') !== false, 'the page says how many are unread and how many there are');
page_assert(strpos($html, 'Old news') !== false && strpos($html, 'Server 49 stopped') !== false, 'read and unread notifications are both listed');
page_assert(strpos($html, 'Newer one') < strpos($html, 'Server 49 stopped') && strpos($html, 'Server 49 stopped') < strpos($html, 'Old news'), 'the newest notification comes first');
page_assert(strpos($html, 'Yellow:') === false, 'the level word is stripped from the start of the subject');
page_assert(strpos($html, 'p=my_notifications&amp;read=3') !== false && strpos($html, 'p=inbox') === false, 'a subject opens on this same page, never on the old inbox page');
page_assert(substr_count($html, 'name="ids[]"') === 3 && strpos($html, '>Mark read<') !== false && strpos($html, '>Delete marked<') !== false, 'each row has a checkbox, with Mark read / Delete marked buttons');
page_assert(strpos($html, 'p=notification_settings') !== false, 'the page links to the phone / browser alert settings');
$html = render_page(new PageFakeDb($rows), array('show' => 'unread'));
page_assert(strpos($html, 'Old news') === false && strpos($html, 'Server 49 stopped') !== false && strpos($html, 'Show all') !== false, 'Show unread only hides the read ones and links back');
$html = render_page(new PageFakeDb($rows), array('mark_all_read' => '1', 'show' => 'unread'));
page_assert(strpos($html, 'Nothing unread.') !== false, 'Mark all as read leaves nothing unread');
$html = render_page(new PageFakeDb(array()), array());
page_assert(strpos($html, 'You have no notifications.') !== false, 'an empty list says so');

// One notification: opening it shows the message, marks it read and links back to the list.
$db = new PageFakeDb($rows);
$html = render_page($db, array('read' => '2'));
page_assert(strpos($html, '<h2>Server 49 stopped</h2>') !== false && strpos($html, 'It <b>stopped</b> at 3am') !== false, 'the message is shown');
page_assert(strpos($html, 'p=my_notifications">&laquo; All notifications') !== false, 'the back link goes to the Notifications list');
page_assert($db->rows[1]['status'] === '1', 'opening a notification marks it read');
page_assert(strpos($html, 'value="delete:2"') !== false, 'the notification can be deleted from its page');
$html = render_page(new PageFakeDb($rows), array('read' => '999'));
page_assert(strpos($html, 'deleted or is not yours') !== false, 'an unknown or foreign id shows nothing private');

// The bell: unread count, total and the newest items as JSON.
$json = json_decode(render_page(new PageFakeDb($rows), array('bell' => '1')), true);
page_assert(is_array($json) && $json['unread'] === 2 && $json['total'] === 3, 'the bell gets the unread count and the total');
page_assert($json['items'][0]['id'] === 3 && $json['items'][0]['subject'] === 'Newer one' && $json['items'][0]['level'] === 'yellow' && $json['items'][0]['unread'] === true, 'the bell items are newest first, cleaned, with level and unread flag');
page_assert($json['items'][2]['unread'] === false, 'a read notification is marked as read in the bell');

// Bulk actions: a wrong token does nothing; ids that are not the user's are ignored.
$db = new PageFakeDb($rows);
$html = render_page($db, array('show' => 'unread'), array('list_action' => 'read', 'list_csrf' => 'bad', 'ids' => array('2', '3')));
page_assert(strpos($html, 'Server 49 stopped') !== false, 'a wrong token changes nothing');
$html = render_page($db, array('show' => 'unread'), array('list_action' => 'read', 'list_csrf' => 'tok', 'ids' => array('2', '999', 'x')));
page_assert(strpos($html, 'Server 49 stopped') === false && strpos($html, 'Newer one') !== false, 'Mark read marks only the checked rows that belong to the user');
$html = render_page($db, array('show' => 'unread'), array('list_action' => 'read:3', 'list_csrf' => 'tok'));
page_assert(strpos($html, 'Newer one') === false, 'a single-row button marks that row');
$html = render_page($db, array(), array('list_action' => 'delete', 'list_csrf' => 'tok', 'ids' => array('1', '999')));
page_assert(count($db->rows) === 2 && strpos(end($db->queries), 'user_id') !== false, 'Delete marked removes only the user\'s own checked rows');

echo "All Notifications page tests passed.\n";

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
	array('notification_id' => 1, 'user_id' => 5, 'status' => '1', 'subject' => 'Old news', 'message' => 'seen', 'timestamp' => '2026-11-01 10:00:00'),
	array('notification_id' => 2, 'user_id' => 5, 'status' => '0', 'subject' => 'Server 49 stopped', 'message' => 'It <b>stopped</b> at 3am', 'timestamp' => '2026-11-28 03:00:00'),
	array('notification_id' => 3, 'user_id' => 5, 'status' => '0', 'subject' => 'Newer one', 'message' => 'x', 'timestamp' => '2026-11-29 01:00:00'),
);
$html = render_page(new PageFakeDb($rows), array());
page_assert(strpos($html, 'Current notifications') !== false && strpos($html, 'Server 49 stopped') !== false && strpos($html, 'Newer one') !== false, 'the unread notifications are listed under Current notifications');
page_assert(strpos($html, 'Old news') === false, 'a read notification is not in the current list');
page_assert(strpos($html, 'Newer one') < strpos($html, 'Server 49 stopped'), 'the newest notification comes first');
page_assert(strpos($html, 'Show expired notifications (already read) (1)') !== false && strpos($html, 'show=expired') !== false, 'a link shows the expired notifications and says how many there are');
page_assert(strpos($html, '<b>stopped</b>') === false, 'a message is shown as plain text, never as HTML');
page_assert(strpos($html, 'Create my access') !== false && strpos($html, 'ntfy.test') === false, 'before the user has an ntfy account the page offers to create it and shows no link');
$with_token = new PageFakeDb($rows);
$with_token->token = array('token' => 'tk_userreadtoken', 'password' => 'pw123');
$html = render_page($with_token, array());
$auth = rtrim(strtr(base64_encode('Bearer tk_userreadtoken'), '+/', '-_'), '=');
page_assert(preg_match('#https://ntfy\\.test/gse-u5-[0-9a-f]{20}/sse\\?auth=' . preg_quote($auth, '#') . '#', $html) === 1, 'the subscribe link uses the PUBLIC address and this user\'s own read token');
page_assert(strpos($html, '127.0.0.1') === false && strpos($html, 'tk_publish') === false, 'the internal publish address and the publish token are never shown to a customer');
page_assert(strpos($html, 'gse-u5') !== false && strpos($html, 'pw123') !== false && strpos($html, 'Make a new token') !== false, 'the app login (user name and password) is shown with a button to make a new token');
page_assert(strpos($html, 'gse-admin') === false && strpos($html, 'gse-notices') === false && !preg_match('#/gse-\\d+"#', $html), 'there is no admin, shared or per-server topic on the page');
page_assert(substr_count($html, 'name="ids[]"') === 2 && substr_count($html, 'value="read:') === 2, 'each current notification has a checkbox and a Mark as read button');
page_assert(strpos($html, 'Check all') !== false && strpos($html, '>Mark read<') !== false && strpos($html, '>Delete marked<') !== false, 'the table has a check-all box and Mark read / Delete marked buttons');
page_assert(strpos($html, '&#9679;') === false, 'there is no coloured dot column');

$html = render_page(new PageFakeDb($rows), array('show' => 'expired'));
page_assert(strpos($html, 'Expired notifications') !== false && strpos($html, 'Old news') !== false && strpos($html, 'Hide expired notifications') !== false, 'the expired list shows the read notifications and a link back');

$html = render_page(new PageFakeDb($rows), array('mark_all_read' => '1'));
page_assert(strpos($html, 'You have no new notifications.') !== false, 'Mark all as read empties the current list');

$db = new PageFakeDb(array());
$db->settings = array();
$html = render_page($db, array());
page_assert(strpos($html, 'You have no new notifications.') !== false && strpos($html, 'not set up yet') !== false && strpos($html, 'gse-u') === false, 'with ntfy off the page still works and says push is not set up');

$issue = array('notification_id' => 99, 'user_id' => 5, 'status' => '1', 'subject' => 'Game configurations require updating',
    'message' => 'Review configuration changes', 'timestamp' => '2026-11-30 12:00:00', 'level' => 'yellow', 'issue_key' => 'game_configurations', 'resolved_at' => 0);
$issueDb = new PageFakeDb(array($issue));
$issueDb->settings = array();
$html = render_page($issueDb, array('mark_all_read' => '1'));
page_assert(strpos($html, 'Game configurations require updating') !== false && strpos($html, 'You have no new notifications.') === false, 'read active configuration issue remains in Current with ntfy disabled');
$issue['resolved_at'] = 123;
$issue['status'] = '0';
$resolvedDb = new PageFakeDb(array($issue));
$resolvedDb->settings = array();
$html = render_page($resolvedDb, array());
page_assert(strpos($html, 'Game configurations require updating') === false, 'resolved issue stays out of Current even if recipient status is unread');
$html = render_page($resolvedDb, array('show' => 'expired'));
page_assert(strpos($html, 'Game configurations require updating') !== false, 'resolved configuration issue remains accessible in history');

$prefixed = array(array('notification_id' => 7, 'user_id' => 5, 'status' => '0', 'subject' => 'Yellow: Conan cannot be installed', 'message' => 'm', 'timestamp' => '2026-11-30 01:00:00', 'level' => 'yellow'));
$html = render_page(new PageFakeDb($prefixed), array());
page_assert(strpos($html, 'Conan cannot be installed') !== false && strpos($html, 'Yellow:') === false, 'the level word is stripped from the start of the subject');

// Bulk actions: a wrong token does nothing; ids that are not the user's are ignored; ntfy off still works.
$db = new PageFakeDb($rows);
$db->settings = array();
$html = render_page($db, array(), array('list_action' => 'read', 'list_csrf' => 'bad', 'ids' => array('2', '3')));
page_assert(strpos($html, 'Server 49 stopped') !== false, 'a wrong token changes nothing');
$html = render_page($db, array(), array('list_action' => 'read', 'list_csrf' => 'tok', 'ids' => array('2', '999', 'x')));
page_assert(strpos($html, 'Server 49 stopped') === false && strpos($html, 'Newer one') !== false && count($db->queries) === 1, 'Mark read marks only the checked rows that belong to the user (ntfy off)');
$html = render_page($db, array(), array('list_action' => 'read:3', 'list_csrf' => 'tok'));
page_assert(strpos($html, 'Newer one') === false, 'a single-row button marks that row');
$html = render_page($db, array(), array('list_action' => 'delete', 'list_csrf' => 'tok', 'ids' => array('1', '999')));
page_assert(count($db->rows) === 2 && strpos(end($db->queries), 'user_id') !== false, 'Delete marked removes only the user\'s own checked rows');

echo "All Notifications page tests passed.\n";

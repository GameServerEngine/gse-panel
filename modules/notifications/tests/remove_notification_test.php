<?php
// Run: php modules/notifications/tests/remove_notification_test.php
require_once(__DIR__ . '/../functions.php');

class FakeDb
{
	public $notice = array();
	public $deletes = 0;
	function real_escape_string($value) { return (string)$value; }
	function resultQuery($query) { return array($this->notice); }
	function query($query) { $this->deletes++; return true; }
}

$failed = 0;
function check($name, $notice, $admin, $expected_deletes)
{
	global $db, $failed;
	$db = new FakeDb();
	$db->notice = $notice;
	remove_notification(5, $admin);
	$ok = $db->deletes === $expected_deletes;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok)
		$failed++;
}

$_SESSION = array('user_id' => 1);
check('user can delete a resolved warning', array('issue_key' => 'game_configurations', 'resolved_at' => 100), false, 1);
check('open warning is kept', array('issue_key' => 'game_configurations', 'resolved_at' => 0), false, 0);
check('admin delete keeps warning history', array('issue_key' => 'game_configurations', 'resolved_at' => 100), true, 0);
check('ordinary notice is deleted', array('issue_key' => '', 'resolved_at' => 0), false, 1);

exit($failed ? 1 : 0);

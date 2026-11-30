<?php
// Checks the dashboard chat's server rule: a customer can only reach their own servers, and with
// several servers and no server named the assistant must ask which one.
// Run: php modules/assistant/tests/assistant_user_scope_test.php   (fake database, no network)
require_once(__DIR__ . '/../assistant_tools.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

// User 5 owns servers in $owned; server 99 belongs to somebody else.
class FakeDb
{
	public $owned;
	function __construct(array $owned) { $this->owned = $owned; }
	function isAdmin($user_id) { return false; }
	function getIpPortsForUser($user_id)
	{
		$rows = array();
		foreach ($this->owned as $id) {
			$rows[] = array('home_id' => $id, 'home_name' => 'Server ' . $id, 'ip' => '1.2.3.4', 'port' => 27000 + $id);
		}
		return $rows;
	}
	function getUserGameHome($user_id, $home_id) { return in_array((int)$home_id, $this->owned, true) ? array('home_id' => $home_id) : false; }
	function getGameHome($home_id, $with_address = false)
	{
		return array('home_id' => $home_id, 'home_name' => 'Server ' . $home_id, 'ip' => '1.2.3.4', 'port' => 27000 + $home_id, 'mods' => array(1 => array()));
	}
}

$scope = array('type' => 'user', 'key' => 'user');
$restart = array('action' => 'restart');

$two = new FakeDb(array(10, 11));
$reply = assistant_run_tool($two, 5, '/tmp', 'propose_action', $restart, $scope);
check('two servers and none named: the reply asks which server', !empty($reply['data']['needs_server']) && !isset($reply['button']));

$reply = assistant_run_tool($two, 5, '/tmp', 'propose_action', array('action' => 'restart', 'home_id' => 11), $scope);
check('two servers, one named: the button is for that server', isset($reply['button']) && strpos($reply['button']['url'], 'home_id=11') !== false);

$reply = assistant_run_tool($two, 5, '/tmp', 'propose_action', array('action' => 'restart', 'home_id' => 99), $scope);
check('a server that belongs to someone else is refused', isset($reply['data']['error']) && !isset($reply['button']));

$one = new FakeDb(array(10));
$reply = assistant_run_tool($one, 5, '/tmp', 'propose_action', $restart, $scope);
check('exactly one server: it is used without asking', isset($reply['button']) && strpos($reply['button']['url'], 'home_id=10') !== false);

$none = new FakeDb(array());
$reply = assistant_run_tool($none, 5, '/tmp', 'propose_action', $restart, $scope);
check('no servers: an error, no question and no button', isset($reply['data']['error']) && empty($reply['data']['needs_server']));

$reply = assistant_run_tool($two, 5, '/tmp', 'list_servers', array(), $scope);
check('list_servers shows only the customer\'s servers', count($reply['data']['servers']) === 2);

$reply = assistant_run_tool($two, 5, '/tmp', 'panel_read', array('path' => 'index.php'), $scope);
check('admin tools are not available in the user scope', isset($reply['data']['error']) && $reply['data']['error'] === 'Unknown tool.');

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);

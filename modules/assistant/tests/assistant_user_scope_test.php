<?php
// Checks the dashboard chat's server rule: a customer can only reach their own servers, and with
// several servers and no server named the assistant must ask which one.
// Run: php modules/assistant/tests/assistant_user_scope_test.php   (fake database, no network)
require_once(__DIR__ . '/../assistant_tools.php');
require_once(__DIR__ . '/../assistant_boot.php');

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
	public $admin;
	public $all = array(10, 11, 99);
	function __construct(array $owned, $admin = false) { $this->owned = $owned; $this->admin = $admin; }
	function isAdmin($user_id) { return $this->admin; }
	function getIpPorts() { return $this->rows($this->all); }
	function getIpPortsForUser($user_id) { return $this->rows($this->owned); }
	// An agent that cannot be reached (nothing listens on port 9), so no test needs a real machine.
	private function rows(array $ids)
	{
		$rows = array();
		foreach ($ids as $id) {
			$rows[] = array('home_id' => $id, 'home_name' => 'Server ' . $id, 'ip' => '1.2.3.4', 'port' => 27000 + $id, 'game_name' => 'Game',
				'remote_server_id' => 1, 'agent_ip' => '127.0.0.1', 'agent_port' => 9, 'encryption_key' => 'x');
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

// ---- the dashboard chat for everybody (scope token 'user') ---------------------------------------
$_SESSION = array();
$customer = new FakeDb(array(10, 11));
$resolved = assistant_scope_resolve($customer, 5, 'user');
check('a customer may open the dashboard scope: type user, key user', $resolved === array('type' => 'user', 'key' => 'user'));
check('a customer still cannot open the admin scope', assistant_scope_resolve($customer, 5, 'admin') === null);
check('an unknown token is refused', assistant_scope_resolve($customer, 5, 'nonsense') === null);
$administrator = new FakeDb(array(), true);
check('an administrator keeps type admin', assistant_scope_resolve($administrator, 1, 'admin') === array('type' => 'admin', 'key' => 'admin'));

// Every per-server tool refuses a server that is not the person's, on every call
$other_input = array('home_id' => 99, 'action' => 'restart', 'what' => 'ftp_password', 'path' => 'cfg/server.cfg', 'sql' => 'SELECT 1', 'filter' => 'recent',
	'title' => 't', 'message' => 'm', 'summary' => 's', 'content' => 'x');
$checked = 0;
$all_refused = true;
foreach (assistant_catalog() as $tool) {
	if (!$tool['per_server'] || !assistant_tool_in_scope($tool, 'user') || $tool['name'] === 'list_servers') {
		continue;
	}
	$checked++;
	$reply = assistant_run_tool($customer, 5, '/tmp', $tool['name'], $other_input, $scope);
	if (!isset($reply['data']['error']) || isset($reply['button'])) {
		$all_refused = false;
		echo '  not refused: ' . $tool['name'] . "\n";
	}
}
check('every per-server tool refuses another user\'s server (' . $checked . ' tools)', $checked >= 12 && $all_refused);
$reply = assistant_run_tool($customer, 5, '/tmp', 'diagnose_server', array('home_id' => 99), $scope);
check('diagnose_server refuses another user\'s server', isset($reply['data']['error']) && !isset($reply['data']['agent']));

// No tool of the admin group is reachable in the user scope, even by name
$user_tools = assistant_allowed_tools('user');
$admin_only = array('propose_changes', 'db_read', 'notify_admins', 'panel_health', 'mysql_health', 'game_databases', 'agents_health', 'panel_list', 'panel_read', 'panel_search', 'agent_list', 'agent_read', 'propose_patch');
check('no admin tool is in the user tool list', count(array_intersect($admin_only, $user_tools)) === 0);
$reachable = array();
foreach ($admin_only as $name) {
	$reply = assistant_run_tool($customer, 5, '/tmp', $name, array('path' => 'index.php', 'query' => 'x', 'sql' => 'SELECT 1', 'database' => 'panel', 'summary' => 's', 'steps' => array(), 'title' => 't', 'message' => 'm'), $scope);
	if (!isset($reply['data']['error']) || $reply['data']['error'] !== 'Unknown tool.') {
		$reachable[] = $name;
	}
}
check('every admin tool answers "Unknown tool." in the user scope', $reachable === array());
$reply = assistant_run_tool($customer, 5, '/tmp', 'no_such_tool', array(), $scope);
check('an invented tool name is refused', $reply['data']['error'] === 'Unknown tool.');
check('the user scope has the two overview tools', in_array('list_servers', $user_tools, true) && in_array('all_servers_status', $user_tools, true));

// list_servers and all_servers_status show only the person's servers; the administrator sees all
$ids = function ($reply, $key) { return array_map(function ($row) use ($key) { return $row[$key]; }, $reply['data']['servers']); };
$reply = assistant_run_tool($customer, 5, '/tmp', 'list_servers', array(), $scope);
check('list_servers (user scope): only own servers', $ids($reply, 'home_id') === array(10, 11));
ob_start(); // the XML-RPC library prints a parser notice when a machine does not answer
$reply = assistant_run_tool($customer, 5, __DIR__ . '/../../..', 'all_servers_status', array(), $scope);
ob_end_clean();
check('all_servers_status (user scope): only own servers, no question about which one', !isset($reply['data']['needs_server']) && $ids($reply, 'id') === array(10, 11));
check('all_servers_status rows are compact: id, name, game, state, agent_online', array_keys($reply['data']['servers'][0]) === array('id', 'name', 'game', 'state', 'agent_online'));
check('all_servers_status: an unreachable agent gives state unknown and agent_online false', $reply['data']['servers'][0]['state'] === 'unknown' && $reply['data']['servers'][0]['agent_online'] === false);
ob_start();
$reply = assistant_run_tool($administrator, 1, __DIR__ . '/../../..', 'all_servers_status', array(), array('type' => 'admin', 'key' => 'admin'));
ob_end_clean();
check('all_servers_status (admin scope): every server', $ids($reply, 'id') === array(10, 11, 99));
$reply = assistant_run_tool($none, 5, __DIR__ . '/../../..', 'all_servers_status', array(), $scope);
check('all_servers_status with no servers: an empty list', $reply['data']['servers'] === array());

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);

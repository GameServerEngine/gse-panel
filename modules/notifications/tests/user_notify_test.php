<?php
// gse_notify_user / gse_notify_user_mysqli with fake database handles. Run from anywhere:
//   php modules/notifications/tests/user_notify_test.php

require_once(dirname(__DIR__) . '/user_notify.php');

function un_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

class UnStmt
{
	private $db;
	private $sql;
	private $params = array();
	function __construct($db, $sql) { $this->db = $db; $this->sql = $sql; }
	function bind_param($types, &...$vars) { $this->params = array_values(array_map(function ($v) { return $v; }, $vars)); return true; }
	function execute()
	{
		if ($this->db->fail) { throw new RuntimeException('db down'); }
		$this->db->executed[] = array($this->sql, $this->params);
		if (strpos($this->sql, '`notification` (') !== false) { $this->db->insert_id = ++$this->db->next_id; }
		return true;
	}
	function close() {}
}
class UnResult
{
	private $rows;
	function __construct($rows) { $this->rows = $rows; }
	function fetch_assoc() { return array_shift($this->rows) ?: null; }
}
class UnMysqli
{
	public $insert_id = 0;
	public $next_id = 100;
	public $executed = array();
	public $settings = array();
	public $fail = false;
	function prepare($sql) { if ($this->fail) { throw new RuntimeException('db down'); } return new UnStmt($this, $sql); }
	function query($sql)
	{
		$rows = array();
		foreach ($this->settings as $k => $v) { $rows[] = array('setting' => $k, 'value' => $v); }
		return new UnResult($rows);
	}
	function statements($needle)
	{
		return array_values(array_filter($this->executed, function ($e) use ($needle) { return strpos($e[0], $needle) !== false; }));
	}
}

/* ---------- a plain mysqli connection (billing) ---------- */
$db = new UnMysqli();
$id = gse_notify_user_mysqli($db, '', 7, 'Renewal invoice due: My <b>Server</b>', "Invoice #5\nPay it.");
$n = $db->statements('`notification` (');
$r = $db->statements('`notification_recipients`');
un_assert($id === 101 && count($n) === 1 && count($r) === 1, 'one notification and one unread recipient row are kept');
un_assert($n[0][1][0] === 'Renewal invoice due: My <b>Server</b>' && strpos($n[0][1][1], '<b>') === false && strpos($n[0][1][1], '<br') !== false, 'the subject is kept as text and the message is escaped (only line breaks become HTML)');
un_assert($r[0][1] === array(7, 101) && strpos($r[0][0], 'VALUES (?, ?, 0)') !== false, 'it is unread (status 0) for exactly that user');
un_assert(count($db->statements('ntfy_topic_secret')) === 0, 'with push off nothing is pushed and no topic secret is made');

$db = new UnMysqli();
$db->settings = array('ntfy_enabled' => '1', 'ntfy_base_url' => 'http://127.0.0.1:9');
$id = gse_notify_user_mysqli($db, '', 7, 'T', 'M');
$sec = $db->statements('ntfy_topic_secret');
un_assert($id === 101 && count($sec) === 1 && preg_match('/^[0-9a-f]{32}$/', $sec[0][1][0]) === 1, 'with push on the topic secret is made once, and the notice is kept even though ntfy does not answer');

$db = new UnMysqli();
$before = count($db->executed);
un_assert(gse_notify_user_mysqli($db, '', 0, 'T', 'M') === 0 && count($db->executed) === $before, 'no user, nothing kept');

$db = new UnMysqli();
gse_notify_user_mysqli($db, '', 7, "Ticket update: caf\u{00E9} \u{1F600} server", 'M');
$n = $db->statements('`notification` (');
un_assert($n[0][1][0] === "Ticket update: caf\u{00E9} ? server", 'characters the Latin-1 table cannot keep become "?" instead of failing the save');

$db = new UnMysqli();
$db->fail = true;
$threw = false;
try { $res = gse_notify_user_mysqli($db, '', 7, 'T', 'M'); } catch (Throwable $e) { $threw = true; }
un_assert(!$threw && $res === 0, 'a database failure never reaches the caller (a payment or a ticket must not fail because of a notice)');

/* ---------- the panel database object (tickets) ---------- */
class UnPanelDb
{
	public $settings = array();
	public $notifications = array();
	public $recipients = array();
	function getSettings() { return $this->settings; }
	function real_escape_string($v) { return addslashes((string)$v); }
	function query($sql)
	{
		if (preg_match("/notification_recipients` VALUES\\('(\\d+)','(\\d+)','0'\\)/", $sql, $m)) { $this->recipients[] = array((int)$m[1], (int)$m[2]); }
		return true;
	}
	function resultInsertId($table, $fields) { $this->notifications[] = $fields; return count($this->notifications); }
}
$p = new UnPanelDb();
$r = gse_notify_user($p, 9, 'Ticket update: X', 'Support replied.');
un_assert($r === array('users' => 1, 'pushed' => 0, 'admin' => null) && $p->recipients === array(array(9, 1)), 'the panel version keeps the notice for the user and pushes nothing when push is off');

echo "All user notify tests passed.\n";

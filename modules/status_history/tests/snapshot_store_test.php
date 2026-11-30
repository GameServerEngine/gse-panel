<?php
// A received status report must update the agent's agent_resource_snapshots row.
// No database needed: a fake mysqli records the SQL and the values the poller sends.
// Run from anywhere:  php modules/status_history/tests/snapshot_store_test.php
require_once dirname(__DIR__) . '/includes/status_history_lib.php';
function ss_assert($ok, $m) { if (!$ok) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "PASS: $m\n"; }

class FakeStatement
{
	public $values = array();
	public $types = '';
	public function bind_param($types, &...$vars) { $this->types = $types; foreach ($vars as $v) { $this->values[] = $v; } return true; }
	public function execute() { return true; }
	public function close() { return true; }
}

class FakeMysqli extends mysqli
{
	public $sql = '';
	public $statement;
	public function __construct() { $this->statement = new FakeStatement(); }
	#[\ReturnTypeWillChange]
	public function prepare($query) { $this->sql = $query; return $this->statement; }
}

// A report that came in at time 5000: 8 of 16 GB RAM used, 50 of 100 GB disk used.
$reply = array('cores' => 4, 'load1' => 0.75, 'mem_total' => 16000, 'mem_used' => 8000, 'disk_total' => 100000, 'disk_used' => 50000);
$sample = sh_build_sample($reply, 5000, null);
$server = array('remote_server_id' => 7, 'agent_ip' => '10.0.0.5', 'agent_port' => 12679);

$db = new FakeMysqli();
ss_assert(sh_store_snapshot($db, 'ogp_', $server, $sample) === true, 'storing the snapshot succeeds');
ss_assert(strpos($db->sql, 'INSERT INTO `ogp_agent_resource_snapshots`') === 0 && strpos($db->sql, 'ON DUPLICATE KEY UPDATE') !== false, 'it inserts or updates the one row of this agent');
ss_assert(strpos($db->sql, "'ok'") !== false, 'the status is ok');
ss_assert($db->statement->values === array(7, '10.0.0.5', 12679, null, 50.0, 50.0, '0.75', 5000), 'figures and collected_at come from the report (cpu is unknown on the first report)');

echo "All snapshot store tests passed\n";

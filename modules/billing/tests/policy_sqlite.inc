<?php
// A small mysqli stand-in on in-memory SQLite for the policy tests. It runs the production SQL unchanged.
// Like current mysqli, a failed statement (for example a UNIQUE violation) throws.
// A test file that includes this must run without the mysqli extension: require policy_rerun.inc first and call
// policy_test_rerun_without_mysqli(__FILE__) before requiring this file.
require_once __DIR__ . '/../classes/RefundGatewayInterface.php';

class mysqli
{
    public $insert_id = 0;
    public $affected_rows = 0;
    public $error = '';
    public PDO $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->sqliteCreateFunction('NOW', function () { return date('Y-m-d H:i:s'); });
    }

    public function query($sql)
    {
        $stmt = $this->pdo->query($sql);
        $this->insert_id = (int)$this->pdo->lastInsertId();
        return new policy_test_result($stmt);
    }

    public function prepare($sql)
    {
        return new policy_test_statement($this, $this->pdo->prepare($sql));
    }

    public function real_escape_string($text)
    {
        return str_replace("'", "''", (string)$text);
    }

    public function close() {}
}

class policy_test_result
{
    private $rows;
    public $num_rows;

    public function __construct($stmt)
    {
        $this->rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : array();
        $this->num_rows = count($this->rows);
    }

    public function fetch_assoc()
    {
        return array_shift($this->rows);
    }
}

class policy_test_statement
{
    private $db;
    private $stmt;
    private $args = array();
    public $insert_id = 0;
    public $affected_rows = 0;
    public $error = '';

    public function __construct($db, $stmt)
    {
        $this->db = $db;
        $this->stmt = $stmt;
    }

    public function bind_param($types, &...$args)
    {
        $this->args = &$args;
        return true;
    }

    public function execute()
    {
        $values = array();
        foreach ($this->args as $value) {
            $values[] = $value;
        }
        $this->stmt->execute($values);
        $this->affected_rows = $this->stmt->rowCount();
        $this->insert_id = (int)$this->db->pdo->lastInsertId();
        return true;
    }

    public function get_result()
    {
        return new policy_test_result($this->stmt);
    }

    public function close() {}
}

/** The tables the policy code reads and writes, in SQLite. The unique keys are the same as in the real schema. */
function policy_test_schema(mysqli $db, string $p): void
{
    $tables = array(
        "CREATE TABLE {$p}billing_config (config_id INTEGER PRIMARY KEY AUTOINCREMENT, game_key TEXT NULL, enabled INT DEFAULT 1, grace_days INT DEFAULT 0, delete_after_expired_days INT DEFAULT 7,
            refund_full_days INT DEFAULT 30, refund_policy TEXT DEFAULT 'prorated', refund_auto INT DEFAULT 0, performance_policy TEXT DEFAULT 'none', performance_target_pct REAL DEFAULT 99)",
        "CREATE TABLE {$p}server_homes (home_id INTEGER PRIMARY KEY, remote_server_id INT, user_id_main INT, home_name TEXT, billing_status TEXT DEFAULT 'Active', billing_enabled INT DEFAULT 1, cancel_at_expiry INT DEFAULT 0)",
        "CREATE TABLE {$p}billing_orders (order_id INTEGER PRIMARY KEY, user_id INT, home_id TEXT, status TEXT, price REAL, paid_ts TEXT, order_date TEXT, end_date TEXT, policy_snapshot TEXT NULL)",
        "CREATE TABLE {$p}billing_invoices (invoice_id INTEGER PRIMARY KEY, order_id INT, home_id INT, total_due REAL, currency TEXT, payment_status TEXT, payment_method TEXT, payment_txid TEXT, period_start TEXT, period_end TEXT, policy_snapshot TEXT NULL)",
        "CREATE TABLE {$p}billing_cancellation_requests (request_id INTEGER PRIMARY KEY AUTOINCREMENT, home_id INT, order_id INT, user_id INT, mode TEXT, status TEXT DEFAULT 'pending', requested_at TEXT DEFAULT CURRENT_TIMESTAMP,
            decided_at TEXT NULL, decided_by INT NULL, refund_amount REAL NULL, refund_currency TEXT DEFAULT 'USD', refund_status TEXT DEFAULT 'none', refund_txid TEXT NULL, note TEXT NULL)",
        "CREATE TABLE {$p}billing_autopay (home_id INTEGER PRIMARY KEY, user_id INT, gateway TEXT, customer_ref TEXT, method_ref TEXT, enabled INT DEFAULT 0, enabled_at TEXT, disabled_at TEXT, disabled_reason TEXT DEFAULT '')",
        "CREATE TABLE {$p}billing_refunds (refund_id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id INT NOT NULL, request_id INT DEFAULT 0, order_id INT DEFAULT 0, home_id INT DEFAULT 0, gateway TEXT, capture_id TEXT, amount REAL, currency TEXT,
            idempotency_key TEXT, status TEXT DEFAULT 'queued', source TEXT DEFAULT 'admin', refund_txid TEXT DEFAULT '', error TEXT DEFAULT '', attempts INT DEFAULT 0, created_at INT DEFAULT 0, updated_at INT DEFAULT 0)",
        "CREATE UNIQUE INDEX {$p}billing_refunds_invoice ON {$p}billing_refunds (invoice_id)",
        "CREATE TABLE {$p}billing_refund_attempts (attempt_id INTEGER PRIMARY KEY AUTOINCREMENT, refund_id INT, attempt_no INT, amount REAL, started_at INT DEFAULT 0, finished_at INT DEFAULT 0,
            result TEXT DEFAULT 'started', error TEXT DEFAULT '', response_txid TEXT DEFAULT '', http_code INT DEFAULT 0)",
        "CREATE TABLE {$p}billing_compensation (comp_id INTEGER PRIMARY KEY AUTOINCREMENT, home_id INT, order_id INT, remote_server_id INT, window_start INT, window_end INT, uptime_pct REAL, seconds INT DEFAULT 0,
            status TEXT, note TEXT DEFAULT '', created_at INT DEFAULT 0, applied_at INT DEFAULT 0)",
        "CREATE UNIQUE INDEX {$p}billing_compensation_window ON {$p}billing_compensation (home_id, window_start)",
        "CREATE TABLE {$p}status_day (remote_server_id INT, bucket_start INT, samples INT, up_samples INT, PRIMARY KEY (remote_server_id, bucket_start))",
    );
    foreach ($tables as $sql) {
        $db->query($sql);
    }
}

/** A refund gateway that never touches the network. It records every call and answers from a script. */
class StubRefundGateway implements RefundGatewayInterface
{
    public $calls = array();
    public $replies = array();

    public function refund(array $params): array
    {
        $this->calls[] = $params;
        if ($this->replies) {
            return array_shift($this->replies);
        }
        return array('success' => true, 'status' => 'refunded', 'transaction_id' => 'REFUND' . count($this->calls));
    }
}

/** A tiny pass/fail reporter shared by the policy tests. */
function policy_check(bool $ok, string $name): void
{
    global $policyFailures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $policyFailures = ($policyFailures ?? 0) + 1;
    }
}

function policy_finish(): void
{
    global $policyFailures;
    exit(($policyFailures ?? 0) > 0 ? 1 : 0);
}

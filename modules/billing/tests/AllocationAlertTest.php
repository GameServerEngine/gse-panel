<?php
// Proactive resource restrictions: detection, one notice per restriction, accept (the check mark), resolve, return.
// Uses an in-memory SQLite stand-in for the database (like PlacementFlowTest). Run:
//   php modules/billing/tests/AllocationAlertTest.php
if (extension_loaded('mysqli')) {
    // The stand-in replaces the mysqli class, so run again without that extension.
    passthru(escapeshellarg(PHP_BINARY) . ' -n -d extension=pdo -d extension=pdo_sqlite -d extension=simplexml ' . escapeshellarg(__FILE__), $rc);
    exit($rc);
}

class mysqli
{
    public $insert_id = 0;
    public $breakEverything = false;
    private PDO $db;
    public function __construct()
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec("CREATE TABLE users (user_id INTEGER, users_role TEXT)");
        $this->db->exec("INSERT INTO users VALUES (1,'admin'),(2,'admin'),(3,'user')");
        $this->db->exec("CREATE TABLE notification (notification_id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT, message TEXT, timestamp TEXT, level TEXT DEFAULT 'blue')");
        $this->db->exec("CREATE TABLE notification_recipients (user_id INTEGER, notification_id INTEGER, status INTEGER)");
        $this->db->exec("CREATE TABLE placement_alert (alert_id INTEGER PRIMARY KEY AUTOINCREMENT, home_cfg_id INTEGER, remote_server_id INTEGER,
            reason_code TEXT, state TEXT DEFAULT 'pending', signature TEXT DEFAULT '', details_json TEXT, first_seen_at INTEGER DEFAULT 0,
            last_seen_at INTEGER DEFAULT 0, notification_id INTEGER DEFAULT 0, reviewed_by INTEGER DEFAULT 0, reviewed_at INTEGER DEFAULT 0,
            review_note TEXT DEFAULT '', resolved_at INTEGER DEFAULT 0, UNIQUE (home_cfg_id, remote_server_id, reason_code))");
        $this->db->exec("CREATE TABLE placement_alert_history (history_id INTEGER PRIMARY KEY AUTOINCREMENT, alert_id INTEGER, happened_at INTEGER,
            event TEXT, notification_id INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0, note TEXT DEFAULT '')");
    }
    public function real_escape_string($text)
    {
        return str_replace("'", "''", (string)$text);
    }
    public function query($sql)
    {
        if ($this->breakEverything) {
            throw new RuntimeException('database is gone');
        }
        $stmt = $this->db->query($sql);
        if (stripos(ltrim($sql), 'INSERT') === 0) {
            $this->insert_id = (int)$this->db->lastInsertId();
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return new class($rows) {
            private $rows;
            public function __construct($rows) { $this->rows = $rows; }
            public function fetch_assoc() { return array_shift($this->rows); }
        };
    }
    public function count($sql)
    {
        return (int)$this->db->query($sql)->fetchColumn();
    }
}

require_once __DIR__ . '/../includes/allocation_alerts.php';

function al_assert($ok, $message)
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}

$GB = 1073741824;
$now = 1800000000;
$sample = array('sampled_at' => $now - 60, 'is_up' => 1, 'cores' => 8, 'cpu_pct' => 10.0,
    'mem_total_b' => 20 * $GB, 'mem_used_b' => 9.8 * $GB, 'disk_total_b' => 500 * $GB, 'disk_used_b' => 100 * $GB);
$noHeld = array('ram_bytes' => 0, 'disk_bytes' => 0);
$global = array('ram' => 70, 'disk' => 85);
$dayz = array('mode' => 'manual', 'ram_base_mb' => 6666.0, 'ram_slot_mb' => 0.0, 'disk_gb' => 20.0, 'staging_gb' => 5.0);
$roomy = array(3 => array('ram' => 95, 'disk' => null)); // agent 3 may use 95% of its RAM

/** One game on agent 3, decided by the same function an order uses. */
function make_pair(array $sample, array $limitRows, int $game, int $now, array $noHeld, array $global, array $dayz, ?string $os = ''): array
{
    $decision = allocation_decide_pair($sample, $noHeld, 'dayz', $game, 3, 1, array($game => $dayz), $limitRows, $global, $now);
    return array('home_cfg_id' => $game, 'game_name' => 'Game ' . $game, 'game_key' => 'dayz', 'agent_id' => 3, 'agent_name' => 'game3',
        'location' => 'Dallas', 'slots' => 1, 'os_reason' => (string)$os, 'decision' => $decision);
}
$run = function (mysqli $db, array $pairs, int $at) {
    return allocation_alert_process_pairs($db, '', 3, $pairs, $at);
};

/* ---------- found without any customer, one yellow notice for the administrators ---------- */
$db = new mysqli();
$restricted = make_pair($sample, array(), 7, $now, $noHeld, $global, $dayz);
al_assert(!$restricted['decision']['allowed'], 'DayZ on game3 is restricted (RAM)');
$counts = $run($db, array($restricted), $now);
al_assert($counts['open'] === 1, 'the restriction is detected from the stored report alone');
al_assert($db->count("SELECT COUNT(*) FROM notification WHERE level = 'yellow'") === 1, 'one yellow notification is created');
al_assert($db->count("SELECT COUNT(*) FROM notification_recipients") === 2, 'it goes to both administrators and not to the customer');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 1, 'the restriction is saved as pending review');

/* ---------- the link opens the review table ---------- */
$message = $db->query("SELECT message FROM notification")->fetch_assoc()['message'];
al_assert(strpos($message, 'm=billing') !== false && strpos($message, 's=game_catalog') !== false && strpos($message, '#allocation-review') !== false,
    'the notice links to the review table on the Game Catalog');
al_assert(strpos($message, 'Dallas') !== false && strpos($message, 'Projected use') !== false && strpos($message, 'Allowed:') !== false, 'the notice shows location, projected use and the allowance');
al_assert(stripos($message, 'CPU') === false, 'the notice does not mention CPU');

/* ---------- more polls, and reading the notice, change nothing ---------- */
$fluctuating = make_pair(array_merge($sample, array('mem_used_b' => 10.1 * $GB)), array(), 7, $now, $noHeld, $global, $dayz);
$counts = $run($db, array($fluctuating), $now + 60);
$counts2 = $run($db, array($restricted), $now + 120);
al_assert($counts['keep'] === 1 && $counts2['keep'] === 1 && $db->count("SELECT COUNT(*) FROM notification") === 1, 'repeated polls do not create more notifications');
$db->query("UPDATE notification_recipients SET status = 1 WHERE user_id = 1");
$run($db, array($restricted), $now + 180);
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 1 && $db->count("SELECT COUNT(*) FROM notification") === 1,
    'reading a notice does not accept the restriction and does not send another');

/* ---------- accept: the check mark of a review row ---------- */
al_assert(allocation_alert_accept_game($db, '', 8, 1, $now + 190) === 0, 'accepting a game with no restriction does nothing');
al_assert(allocation_alert_accept_game($db, '', 7, 1, $now + 200) === 1, 'the restriction of game 7 is accepted');
al_assert($db->count("SELECT COUNT(*) FROM notification_recipients WHERE status = 0") === 0, 'the active notification is cleared (the dashboard warning counts only pending rows)');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 0, 'no pending restriction is left, so the review table is empty');
al_assert($db->count("SELECT COUNT(*) FROM notification") === 1, 'the notification stays in the history');
$again = make_pair($sample, array(), 7, $now, $noHeld, $global, $dayz);
al_assert(!$again['decision']['allowed'], 'accepting does not enable installation: the decision still refuses');
al_assert(allocation_alert_accept_game($db, '', 7, 1, $now + 210) === 0, 'a restriction that is already accepted is not accepted twice');
$counts = $run($db, array($fluctuating), $now + 300);
al_assert($counts['keep'] === 1 && $db->count("SELECT COUNT(*) FROM notification") === 1, 'an accepted restriction is not warned about again when use only fluctuates');
$row = $db->query("SELECT * FROM placement_alert")->fetch_assoc();
al_assert($row['state'] === 'accepted' && $row['reviewed_by'] == 1 && $row['reviewed_at'] == $now + 200, 'the reviewer and time are saved');

/* ---------- an accepted restriction stays accepted while the game still does not fit ---------- */
$fullDisk = make_pair(array_merge($sample, array('disk_used_b' => 499 * $GB)), array(), 7, $now, $noHeld, $global, $dayz);
$counts = $run($db, array($fullDisk), $now + 400);
al_assert($counts['keep'] === 1 && $db->count("SELECT COUNT(*) FROM notification") === 1 && $db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 0,
    'another failing resource does not bring the row back: it comes back only after the game fitted');

/* ---------- resolved, history kept, returns as a new warning ---------- */
$open = make_pair($sample, $roomy, 7, $now, $noHeld, $global, $dayz);
al_assert($open['decision']['allowed'], 'with a higher allowance the game is available');
$counts = $run($db, array($open), $now + 500);
al_assert($counts['resolve'] === 1, 'an accepted restriction clears by itself when capacity is available');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'resolved'") === 1, 'the restriction is resolved');
al_assert($db->count("SELECT COUNT(*) FROM notification_recipients WHERE status = 0") === 0, 'no active notification is left');
$before = $db->count("SELECT COUNT(*) FROM notification");
$counts = $run($db, array($restricted), $now + 600);
al_assert($counts['open'] === 1 && $db->count("SELECT COUNT(*) FROM notification") === $before + 1, 'a restriction that returns sends a new notice and shows in the review table again');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 1, 'it is pending review again');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert") === 1, 'the same restriction row is reused (identity is unique)');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert_history WHERE event = 'opened'") === 2 && $db->count("SELECT COUNT(*) FROM placement_alert_history WHERE event = 'resolved'") === 1
    && $db->count("SELECT COUNT(*) FROM placement_alert_history WHERE event = 'accepted'") === 1, 'the opening, acceptance and resolution history is kept');

/* ---------- a game no longer sold on the agent clears ---------- */
$counts = $run($db, array(), $now + 700);
al_assert($counts['resolve'] === 1, 'a game that is no longer sold on the agent is resolved');

/* ---------- CPU never makes a restriction ---------- */
$db = new mysqli();
$cpuBusy = make_pair(array_merge($sample, array('cpu_pct' => 99.0)), $roomy, 7, $now, $noHeld, $global, $dayz);
$cpuUnknown = make_pair(array_merge($sample, array('cpu_pct' => null, 'cores' => null)), $roomy, 8, $now, $noHeld, $global, $dayz);
$counts = $run($db, array($cpuBusy, $cpuUnknown), $now);
al_assert($counts['nothing'] === 2 && $db->count("SELECT COUNT(*) FROM placement_alert") === 0 && $db->count("SELECT COUNT(*) FROM notification") === 0,
    'a busy or unknown CPU opens no restriction and sends no notice');

/* ---------- host telemetry: one warning, not one per game ---------- */
$db = new mysqli();
$pairs = array();
foreach (array(7, 8, 9) as $game) {
    $pairs[] = make_pair(array_merge($sample, array('sampled_at' => $now - 7200)), array(), $game, $now, $noHeld, $global, $dayz);
}
$counts = $run($db, $pairs, $now);
al_assert($counts['open'] === 1 && $db->count("SELECT COUNT(*) FROM notification") === 1, 'stale data on a host gives one host-level warning, not one per game');
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE home_cfg_id = 0 AND reason_code = 'telemetry'") === 1, 'the host warning is stored once for the agent');
al_assert(allocation_alert_accept_game($db, '', 0, 1) === 0, 'the check mark never accepts the host-level warning');
$healthy = array(make_pair($sample, $roomy, 7, $now, $noHeld, $global, $dayz));
$run($db, $healthy, $now + 60);
al_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'resolved'") === 1, 'the host warning clears when readings are back');

/* ---------- a paid order that cannot be provisioned ---------- */
$db = new mysqli();
allocation_paid_order_failed($db, '', 55, 12, 7, 3, 'Placement capacity unavailable for this configuration.');
allocation_paid_order_failed($db, '', 55, 12, 7, 3, 'Placement capacity unavailable for this configuration.');
al_assert($db->count("SELECT COUNT(*) FROM notification WHERE level = 'red'") === 1, 'a paid order that cannot be provisioned gives one red notification');

/* ---------- works without ntfy, and a failure never reaches the poller ---------- */
al_assert($db->count("SELECT COUNT(*) FROM notification_recipients") === 2, 'the in-panel notice works with ntfy off (no ntfy settings exist here)');
$db->breakEverything = true;
al_assert(allocation_recheck($db, '', 3) === null, 'a failing check is caught and returns null instead of stopping the poller');

echo "All allocation alert tests passed.\n";

<?php
// The review table end to end on an in-memory SQLite stand-in: which games are listed, which servers are offered (OS
// from the game XML), saving RAM and disk, ticking servers without overriding RAM and disk, accepting a row (one or
// many), and when a row comes back. Run:
//   php modules/billing/tests/AllocationReviewTest.php
if (extension_loaded('mysqli')) {
    // The stand-in replaces the mysqli class, so run again without that extension.
    passthru(escapeshellarg(PHP_BINARY) . ' -n -d extension=pdo -d extension=pdo_sqlite -d extension=simplexml -d extension=ctype ' . escapeshellarg(__FILE__), $rc);
    exit($rc);
}

/** Just enough of mysqli on top of SQLite for the statements the review table uses. */
class mysqli
{
    public $insert_id = 0;
    public $error = '';
    public PDO $db;
    // The unique key each table needs for ON DUPLICATE KEY UPDATE.
    private const KEYS = array('placement_requirements' => 'home_cfg_id', 'placement_limits' => 'remote_server_id',
        'catalog_offer' => 'home_cfg_id, remote_server_id', 'catalog_tier' => 'offer_id, tier_key');

    public function __construct()
    {
        $this->db = new PDO('sqlite::memory:');
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->sqliteCreateFunction('NOW', function () { return date('Y-m-d H:i:s'); });
        $this->db->sqliteCreateFunction('UNIX_TIMESTAMP', 'time');
        $this->db->exec("CREATE TABLE users (user_id INTEGER, users_role TEXT)");
        $this->db->exec("INSERT INTO users VALUES (1,'admin')");
        $this->db->exec("CREATE TABLE notification (notification_id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT, message TEXT, timestamp TEXT, level TEXT DEFAULT 'blue')");
        $this->db->exec("CREATE TABLE notification_recipients (user_id INTEGER, notification_id INTEGER, status INTEGER)");
        $this->db->exec("CREATE TABLE placement_alert (alert_id INTEGER PRIMARY KEY AUTOINCREMENT, home_cfg_id INTEGER, remote_server_id INTEGER,
            reason_code TEXT, state TEXT DEFAULT 'pending', signature TEXT DEFAULT '', details_json TEXT, first_seen_at INTEGER DEFAULT 0,
            last_seen_at INTEGER DEFAULT 0, notification_id INTEGER DEFAULT 0, reviewed_by INTEGER DEFAULT 0, reviewed_at INTEGER DEFAULT 0,
            review_note TEXT DEFAULT '', resolved_at INTEGER DEFAULT 0, UNIQUE (home_cfg_id, remote_server_id, reason_code))");
        $this->db->exec("CREATE TABLE placement_alert_history (history_id INTEGER PRIMARY KEY AUTOINCREMENT, alert_id INTEGER, happened_at INTEGER,
            event TEXT, notification_id INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0, note TEXT DEFAULT '')");
        $this->db->exec("CREATE TABLE config_homes (home_cfg_id INTEGER PRIMARY KEY, game_key TEXT, game_name TEXT, home_cfg_file TEXT)");
        $this->db->exec("CREATE TABLE catalog_game (home_cfg_id INTEGER PRIMARY KEY, display_name TEXT, description TEXT, img_url TEXT)");
        $this->db->exec("CREATE TABLE remote_servers (remote_server_id INTEGER PRIMARY KEY, remote_server_name TEXT, server_os TEXT, install_enabled INTEGER, hardware_class TEXT, location_id INTEGER)");
        $this->db->exec("CREATE TABLE billing_locations (location_id INTEGER PRIMARY KEY, parent_id INTEGER, kind TEXT, name TEXT, enabled INTEGER)");
        $this->db->exec("CREATE TABLE catalog_offer (offer_id INTEGER PRIMARY KEY AUTOINCREMENT, home_cfg_id INTEGER, remote_server_id INTEGER, enabled INTEGER DEFAULT 0,
            pricing_mode TEXT, period_default TEXT, currency TEXT, slot_min_qty INTEGER, slot_max_qty INTEGER,
            per_slot_price_daily REAL, per_slot_price_monthly REAL, per_slot_price_year REAL, base_slots INTEGER,
            base_price_daily REAL, base_price_monthly REAL, base_price_year REAL, extra_price_per_slot_daily REAL,
            extra_price_per_slot_monthly REAL, extra_price_per_slot_year REAL, updated_at TEXT, UNIQUE (home_cfg_id, remote_server_id))");
        $this->db->exec("CREATE TABLE catalog_tier (offer_id INTEGER, tier_key TEXT, slot_count INTEGER, price_daily REAL, price_monthly REAL, price_year REAL, UNIQUE (offer_id, tier_key))");
        $this->db->exec("CREATE TABLE placement_requirements (home_cfg_id INTEGER PRIMARY KEY, mode TEXT DEFAULT 'default', ram_base_mb REAL, ram_slot_mb REAL, ram_max_mb REAL,
            cpu_base REAL, cpu_slot REAL, disk_gb REAL, staging_gb REAL, updated_at INTEGER DEFAULT 0)");
        $this->db->exec("CREATE TABLE placement_limits (remote_server_id INTEGER PRIMARY KEY, ram_pct INTEGER, disk_pct INTEGER, updated_at INTEGER DEFAULT 0)");
        $this->db->exec("CREATE TABLE billing_config (config_id INTEGER, game_key TEXT, headroom_cpu_pct INTEGER, headroom_ram_pct INTEGER, headroom_disk_pct INTEGER)");
        $this->db->exec("INSERT INTO billing_config VALUES (1, '__global__', 70, 70, 85)");
        $this->db->exec("CREATE TABLE status_sample (remote_server_id INTEGER, sampled_at INTEGER, is_up INTEGER, cores INTEGER, cpu_pct REAL,
            mem_total_b INTEGER, mem_used_b INTEGER, disk_total_b INTEGER, disk_used_b INTEGER)");
        $this->db->exec("CREATE TABLE placement_hold (invoice_id INTEGER PRIMARY KEY, remote_server_id INTEGER, offer_id INTEGER, slots INTEGER, expires_at INTEGER, demand_json TEXT)");
        $this->db->exec("CREATE TABLE game_measurement_day (game_key TEXT, build TEXT, platform TEXT, day_start INTEGER, active_samples INTEGER, ram_p95_b INTEGER)");
    }
    public function real_escape_string($text)
    {
        return str_replace("'", "''", (string)$text);
    }
    /** MySQL's "ON DUPLICATE KEY UPDATE a = VALUES(a)" as SQLite's "ON CONFLICT (...) DO UPDATE SET a = excluded.a". */
    private function translate(string $sql): string
    {
        if (preg_match('/INSERT INTO `?(\w+)`?/', $sql, $table) && strpos($sql, 'ON DUPLICATE KEY UPDATE') !== false) {
            $sql = str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT (' . self::KEYS[$table[1]] . ') DO UPDATE SET', $sql);
            $sql = preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $sql);
            $sql = preg_replace('/(VALUES \([^)]*\)\s+ON CONFLICT)/', '$1', $sql);
        }
        return str_replace(' FOR UPDATE', '', $sql);
    }
    public function query($sql)
    {
        $stmt = $this->db->query($this->translate($sql));
        if (stripos(ltrim($sql), 'INSERT') === 0) {
            $this->insert_id = (int)$this->db->lastInsertId();
        }
        return new class($stmt->fetchAll(PDO::FETCH_ASSOC)) {
            private $rows;
            public $num_rows;
            public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
            public function fetch_assoc() { return array_shift($this->rows); }
        };
    }
    public function prepare($sql)
    {
        return new class($this->db->prepare($this->translate($sql))) {
            private $stmt;
            private $args = array();
            public function __construct($stmt) { $this->stmt = $stmt; }
            public function bind_param($types, ...$args) { $this->args = $args; }
            public function execute() { return $this->stmt->execute($this->args); }
            public function get_result()
            {
                $rows = $this->stmt->fetchAll(PDO::FETCH_ASSOC);
                return new class($rows) {
                    private $rows;
                    public function __construct($rows) { $this->rows = $rows; }
                    public function fetch_assoc() { return array_shift($this->rows); }
                };
            }
            public function close() {}
        };
    }
    public function begin_transaction() { return $this->db->beginTransaction(); }
    public function commit() { return $this->db->commit(); }
    public function rollback() { return $this->db->rollBack(); }
    public function count($sql) { return (int)$this->db->query($sql)->fetchColumn(); }
}

require_once __DIR__ . '/../includes/allocation_view.php';

function ar_assert($ok, $message)
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    echo "PASS: {$message}\n";
}
// The page helpers normally come from admin_catalog.php.
function cat_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function cat_url(array $params = array()): string
{
    return 'home.php?' . http_build_query($params);
}

$GB = 1073741824;
$now = time();
$db = new mysqli();
$db->db->exec("INSERT INTO billing_locations VALUES (1, NULL, 'region', 'Central', 1), (2, 1, 'city', 'Dallas', 1)");
$db->db->exec("INSERT INTO remote_servers (remote_server_id, remote_server_name, server_os, install_enabled, location_id) VALUES (3, 'game3', 'linux', 1, 2), (4, 'game4', 'linux', 1, 2), (5, 'winbox', 'windows', 1, 2), (6, 'mystery', '', 1, 2)");
// garrysmod.xml runs on Windows and Linux, arma2oa.xml on Windows only.
$db->db->exec("INSERT INTO config_homes VALUES (10, 'rust', 'Rust', 'garrysmod.xml'), (11, 'acc', 'Assetto Corsa Competizione', 'arma2oa.xml')");
// game3: 16 GB RAM, 14 GB used, so Rust (about 6 GB) does not fit. game4: empty, fits. winbox: empty.
$sample = function (int $agent, float $ramUsedGb, float $cpu = 12.0) use ($db, $now, $GB) {
    $db->db->exec("DELETE FROM status_sample WHERE remote_server_id = $agent");
    $db->db->exec("INSERT INTO status_sample VALUES ($agent, " . ($now - 60) . ", 1, 8, $cpu, " . (16 * $GB) . ", " . (int)($ramUsedGb * $GB) . ", " . (500 * $GB) . ", " . (100 * $GB) . ")");
};
$sample(3, 14.0, 91.0);
$sample(4, 2.0);
$sample(5, 2.0);
$sample(6, 2.0);
$offer = function (int $game, int $agent) use ($db) {
    $db->db->exec("INSERT INTO catalog_offer (home_cfg_id, remote_server_id, enabled, pricing_mode, period_default, currency, slot_min_qty, slot_max_qty,
        per_slot_price_daily, per_slot_price_monthly, per_slot_price_year, base_slots, base_price_daily, base_price_monthly, base_price_year,
        extra_price_per_slot_daily, extra_price_per_slot_monthly, extra_price_per_slot_year)
        VALUES ($game, $agent, 1, 'per_slot', 'monthly', 'USD', 10, 50, 0.1, 3, 36, 0, 0, 0, 0, 0, 0, 0)");
};
$offer(10, 3);

/* ---------- a restriction is found and the game is listed ---------- */
$counts = allocation_recheck($db, '');
ar_assert($counts !== null && $counts['open'] === 1, 'Rust on game3 (14 of 16 GB used) is found without any customer');
$rows = allocation_review_rows($db, '', $now);
ar_assert(count($rows) === 1 && $rows[0]['home_cfg_id'] === 10 && $rows[0]['game_name'] === 'Rust', 'the review table lists the game');
$names = array_column($rows[0]['servers'], 'name');
ar_assert($names === array('game3', 'game4', 'winbox'), 'the Servers column lists only servers whose OS the XML supports (the server with no OS is left out)');
ar_assert($rows[0]['servers'][0]['ticked'] && !$rows[0]['servers'][1]['ticked'], 'the tick boxes are the same data as the game page: sold on game3 only');
ar_assert($rows[0]['servers'][0]['reason'] !== '' && $rows[0]['servers'][0]['cpu_seen'] == 91.0, 'a ticked server that does not fit says why, and the CPU is shown as a note');
ar_assert($rows[0]['ram_gb'] > 0.5 && $rows[0]['disk_gb'] > 0.5, 'the RAM and disk boxes start from the default estimate');
$db->db->exec("INSERT INTO game_measurement_day VALUES ('rust', '', 'linux', " . ($now - 86400) . ", 40, " . (int)(2.1 * $GB) . ")");
ar_assert(allocation_review_rows($db, '', $now)[0]['seen_ram'] === '2.1 GB', 'measured usage shows as the "seen" hint');

/* ---------- accept one row: save RAM, disk and servers ---------- */
$error = allocation_review_accept($db, '', array(10 => array('ram_gb' => 7.0, 'disk_gb' => 12.5, 'servers' => array(3, 4))), 1);
ar_assert($error === "", "the row is saved" . ($error === "" ? "" : ": " . $error));
$saved = $db->query("SELECT * FROM placement_requirements WHERE home_cfg_id = 10")->fetch_assoc();
ar_assert($saved['mode'] === 'manual' && (float)$saved['disk_gb'] === 12.5, 'whatever was in the boxes is saved as the game requirement');
$demand = placement_effective_demand('rust', 10, $saved);
ar_assert(abs($demand['ram_bytes'] - 7 * $GB) < 1048576, 'the saved RAM is what the smallest order (10 slots) needs');
ar_assert($db->count("SELECT COUNT(*) FROM catalog_offer WHERE home_cfg_id = 10 AND remote_server_id = 4 AND enabled = 1") === 1, 'ticking game4 sells the game there');
ar_assert((float)$db->query("SELECT per_slot_price_monthly FROM catalog_offer WHERE remote_server_id = 4")->fetch_assoc()['per_slot_price_monthly'] === 3.0, 'the new offer gets the game\'s price');
ar_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE home_cfg_id = 10 AND state = 'accepted'") === 1, 'game3 still does not fit, so its restriction is accepted');
ar_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 0 && allocation_review_rows($db, '', $now) === array(), 'the accepted row leaves the review table');
ar_assert($db->count("SELECT COUNT(*) FROM notification_recipients WHERE status = 0") === 0, 'the dashboard warning (pending alert and open notice) is cleared');
$pairs = allocation_pairs($db, '');
$byAgent = array();
foreach ($pairs as $pair) {
    $byAgent[$pair['agent_id']] = $pair['decision']['allowed'];
}
ar_assert($byAgent[3] === false && $byAgent[4] === true, 'ticking is not an override: game3 stays Unavailable (RAM), game4 is available');

/* ---------- the row comes back only when new data makes it not fit again ---------- */
$sample(3, 2.0);
allocation_recheck($db, '');
ar_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'resolved'") === 1, 'room on game3 resolves the accepted restriction by itself');
$sample(3, 15.0);
allocation_recheck($db, '');
ar_assert(count(allocation_review_rows($db, '', $now)) === 1, 'when new agent data makes it not fit again, the row is back');
$sample(3, 14.9);
allocation_recheck($db, '');
ar_assert(count(allocation_review_rows($db, '', $now)) === 1 && $db->count("SELECT COUNT(*) FROM notification") === 2, 'normal fluctuation does not send another warning');

/* ---------- OS is enforced on the server ---------- */
$error = allocation_review_accept($db, '', array(10 => array('ram_gb' => 7.0, 'disk_gb' => 12.5, 'servers' => array(3, 6))), 1);
ar_assert($error !== '' && strpos($error, 'Nothing was saved') === 0, 'a server with an unknown OS is rejected');
$db->db->exec("INSERT INTO catalog_offer (home_cfg_id, remote_server_id, enabled, pricing_mode, slot_min_qty, slot_max_qty) VALUES (11, 3, 0, 'per_slot', 1, 10)");
$error = allocation_review_accept($db, '', array(10 => array('ram_gb' => 7.0, 'disk_gb' => 12.5, 'servers' => array(3))), 1);
ar_assert($error === '', 'a good row still saves after a rejected one');
$db->db->exec("UPDATE catalog_offer SET enabled = 1 WHERE home_cfg_id = 11");
$error = allocation_review_accept($db, '', array(11 => array('ram_gb' => 4.0, 'disk_gb' => 20.0, 'servers' => array(3))), 1);
ar_assert($error !== '', 'the Windows-only game cannot be ticked on a Linux server (checked on the server, not only in the form)');
ar_assert((float)$db->query("SELECT ram_base_mb FROM placement_requirements WHERE home_cfg_id = 10")->fetch_assoc()['ram_base_mb'] > 0
    && $db->count("SELECT COUNT(*) FROM placement_requirements WHERE home_cfg_id = 11") === 0, 'a rejected row saved nothing at all');

/* ---------- accept several rows at once ---------- */
$db->db->exec("DELETE FROM placement_alert");
$sample(3, 14.9);
$sample(5, 15.0); // winbox is nearly full as well
$offer(10, 5);
$db->db->exec("UPDATE catalog_offer SET enabled = 0 WHERE home_cfg_id = 11");
$offer(11, 5);
allocation_recheck($db, '');
$rows = allocation_review_rows($db, '', $now);
ar_assert(count($rows) === 2, 'two games are waiting for review');
$error = allocation_review_accept($db, '', array(
    10 => array('ram_gb' => 7.0, 'disk_gb' => 12.5, 'servers' => array(3, 4, 5)),
    11 => array('ram_gb' => 6.0, 'disk_gb' => 30.0, 'servers' => array(5)),
), 1);
ar_assert($error === '' && allocation_review_rows($db, '', $now) === array(), 'Accept selected saves every ticked row and clears them all');

/* ---------- a sold game with no saved numbers is listed as a guess ---------- */
$db->db->exec("INSERT INTO config_homes VALUES (12, 'some_game_nobody_knows', 'Mystery Game', 'garrysmod.xml'), (13, 'another_unknown', 'Unsold Game', 'garrysmod.xml')");
// An old saved fallback row (home_cfg_id 0) must be ignored completely.
$db->db->exec("INSERT INTO placement_requirements (home_cfg_id, mode, ram_base_mb, ram_slot_mb, disk_gb) VALUES (0, 'manual', 60000, 500, 900)");
$offer(12, 4); // sold on the empty game4: it fits, so there is no restriction
allocation_recheck($db, '');
$rows = allocation_review_rows($db, '', $now);
ar_assert(count($rows) === 1 && $rows[0]['home_cfg_id'] === 12 && $rows[0]['guess'] === true,
    'a game ticked on a server with no saved numbers is listed even though it fits, marked as a guess');
ar_assert($db->count("SELECT COUNT(*) FROM placement_alert WHERE state = 'pending'") === 0, 'the guess row is not a restriction');
$bundled = game_profiles_dataset()['general'];
ar_assert(abs($rows[0]['ram_gb'] - ($bundled['ram_base_mb'] + $bundled['ram_slot_mb'] * 10) / 1024) < 0.001 && abs($rows[0]['disk_gb'] - $bundled['disk_gb']) < 0.001,
    'the row starts from the bundled general numbers; the old saved fallback row (home_cfg_id 0) is not read');
ob_start();
alloc_render_review($db, '', 'token');
$html = ob_get_clean();
ar_assert(strpos($html, '>guess</small>') !== false && strpos($html, 'id="alloc-pick-all"') !== false && strpos($html, 'name="accept_one"') !== false,
    'the page shows the guess label, select-all and the accept buttons');
ar_assert(strpos($html, 'Unsold Game') === false, 'a game that is sold nowhere is not listed');
$error = allocation_review_accept($db, '', array(12 => array('ram_gb' => 3.0, 'disk_gb' => 11.0, 'servers' => array(4))), 1);
$saved = $db->query("SELECT * FROM placement_requirements WHERE home_cfg_id = 12")->fetch_assoc();
ar_assert($error === '' && $saved['mode'] === 'manual' && (float)$saved['disk_gb'] === 11.0, 'accepting a guess row saves the numbers as the game\'s own (manual)');
ar_assert(allocation_review_rows($db, '', $now) === array(), 'the accepted guess row is gone');

/* ---------- allowances are saved per agent and globally ---------- */
list($global, $agents, $error) = allocation_read_allowances(array('headroom_ram_pct' => '80', 'headroom_disk_pct' => '90', 'agent3_ram' => '95', 'agent3_disk' => ''), array(3, 4));
ar_assert($error === '' && allocation_save_allowances($db, '', $global, $agents) === '', 'allowances are saved');
ar_assert(storefront_load_headroom($db, '') === array('ram' => 80, 'disk' => 90), 'the global default is read back');
$limits = placement_load_limits($db, '', 3);
ar_assert($limits['ram'] === 95.0 && $limits['sources']['ram'] === 'agent' && $limits['disk'] === 90.0, 'agent 3 has its own RAM allowance and the global disk allowance');
ar_assert($db->count("SELECT COUNT(*) FROM placement_limits") === 1, 'an agent with both boxes empty has no row');
ar_assert((int)$db->query("SELECT headroom_cpu_pct FROM billing_config")->fetch_assoc()['headroom_cpu_pct'] === 70, 'the old CPU column is left alone');

/* ---------- the page parts draw ---------- */
$sample(3, 14.9);
$db->db->exec("DELETE FROM placement_alert");
$db->db->exec("UPDATE placement_limits SET ram_pct = 70");
allocation_recheck($db, '');
ob_start();
alloc_render_review($db, '', 'token');
$html = ob_get_clean();
ar_assert(strpos($html, 'id="allocation-review"') !== false && strpos($html, 'id="alloc-pick-all"') !== false && strpos($html, 'name="accept_one"') !== false
    && strpos($html, 'value="accept_selected"') !== false && strpos($html, '<th>RAM (GB)</th><th>Disk (GB)</th><th>Servers</th>') !== false,
    'the table has a select-all box, RAM and Disk boxes, a Servers column, a check mark per row and Accept selected');
ob_start();
alloc_render_allowances($db, '', 'token', catalog_admin_agents($db, ''));
$html = ob_get_clean();
ar_assert(strpos($html, 'name="agent3_ram"') !== false && strpos($html, 'name="agent3_disk"') !== false && stripos($html, 'cpu') === false, 'the allowances form has RAM and disk per agent and nothing for CPU');

ar_assert(allocation_parse_ram_max('', 1536.0) === null, 'a blank Max RAM inherits the dataset cap');
ar_assert(allocation_parse_ram_max('2048', 1536.0) === 2048.0, 'a Max RAM at least the base RAM is accepted');
ar_assert(allocation_parse_ram_max('1000', 1536.0) === false && allocation_parse_ram_max('-5', 1536.0) === false && allocation_parse_ram_max('2 GB', 1536.0) === false, 'a Max RAM below the base RAM, negative or not a number is refused');
echo "All allocation review tests passed\n";

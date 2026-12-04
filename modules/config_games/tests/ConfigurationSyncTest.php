<?php
// Single process, in-memory SQLite. Never launches itself or connects to a panel database.
chdir(dirname(__DIR__, 3));
require_once 'includes/database_mysqli.php';
require_once 'modules/config_games/configuration_import.php';

class ConfigurationTestResult
{
    private array $rows;
    function __construct(array $rows) { $this->rows = $rows; }
    function fetch_assoc() { return array_shift($this->rows); }
    function fetch_all($mode = null) { return $this->rows; }
}

class ConfigurationTestStatement
{
    private ConfigurationTestConnection $connection;
    private string $sql;
    private array $values = array();
    private array $rows = array();
    function __construct($connection, $sql) { $this->connection = $connection; $this->sql = $sql; }
    function bind_param($types, &...$values) { $this->values = &$values; }
    function execute()
    {
        if ($this->connection->fail !== '' && strpos($this->sql, $this->connection->fail) !== false) {
            throw new RuntimeException('Simulated write failure');
        }
        if (strpos($this->sql, 'information_schema.COLUMNS') !== false) {
            $this->rows = array();
            foreach ($this->connection->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
                foreach ($this->connection->pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC) as $column) {
                    if (in_array($column['name'], array('home_cfg_id', 'mod_cfg_id'), true)) {
                        $this->rows[] = array('TABLE_NAME' => $table, 'COLUMN_NAME' => $column['name']);
                    }
                }
            }
            return true;
        }
        $sql = str_replace('DATABASE()', "'configuration_test'", $this->sql);
        if (strpos($sql, 'GET_LOCK') !== false || strpos($sql, 'RELEASE_LOCK') !== false) {
            $this->rows = array(array('acquired' => 1));
            return true;
        }
        // Only MySQL upsert syntax is translated; the application importer runs unchanged.
        if (strpos($sql, 'ON DUPLICATE KEY') !== false) {
            $key = strpos($sql, 'config_homes') !== false ? 'game_key' : 'home_cfg_id, mod_key';
            $sql = str_replace('ON DUPLICATE KEY UPDATE', "ON CONFLICT ($key) DO UPDATE SET", $sql);
            $sql = preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $sql);
        }
        $statement = $this->connection->pdo->prepare($sql);
        $statement->execute($this->values);
        $this->rows = $statement->columnCount() ? $statement->fetchAll(PDO::FETCH_ASSOC) : array();
        $this->connection->insert_id = (int)$this->connection->pdo->lastInsertId();
        return true;
    }
    function get_result() { return new ConfigurationTestResult($this->rows); }
    function close() {}
}

class ConfigurationTestConnection
{
    public PDO $pdo;
    public int $insert_id = 0;
    public string $fail = '';
    function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $tables = array(
            'config_homes' => 'home_cfg_id INTEGER PRIMARY KEY AUTOINCREMENT, game_key TEXT UNIQUE, game_name TEXT, home_cfg_file TEXT',
            'config_mods' => 'mod_cfg_id INTEGER PRIMARY KEY AUTOINCREMENT, home_cfg_id INTEGER, mod_key TEXT, mod_name TEXT, UNIQUE(home_cfg_id, mod_key)',
            'game_mods' => 'home_id INTEGER, mod_cfg_id INTEGER',
            'server_homes' => 'home_id INTEGER, home_cfg_id INTEGER',
            'catalog_offer' => 'offer_id INTEGER, home_cfg_id INTEGER, enabled INTEGER, price TEXT',
            'notification' => "notification_id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT, message TEXT, level TEXT DEFAULT 'blue', issue_key TEXT, resolved_at INTEGER DEFAULT 0",
            'notification_recipients' => 'notification_id INTEGER, user_id INTEGER, status INTEGER, PRIMARY KEY(notification_id,user_id)',
            'users' => 'user_id INTEGER, users_role TEXT, users_email TEXT',
            'settings' => 'setting TEXT, value TEXT',
            'configuration_import' => "xml_file TEXT PRIMARY KEY, game_key TEXT, content_hash TEXT, variants_json TEXT, database_json TEXT, imported_xml TEXT, imported_at INTEGER, attempted_at INTEGER, last_error TEXT, retired_at INTEGER",
            'configuration_check' => 'check_id INTEGER PRIMARY KEY, checked_at INTEGER, report_json TEXT',
        );
        foreach ($tables as $table => $columns) $this->pdo->exec("CREATE TABLE $table ($columns)");
        $this->pdo->exec("INSERT INTO configuration_check VALUES (1,0,'{}')");
        $this->pdo->exec("INSERT INTO users VALUES (1,'admin',''),(2,'user','')");
        $this->pdo->exec("INSERT INTO settings VALUES ('ntfy_enabled','0')");
    }
    function prepare($sql) { return new ConfigurationTestStatement($this, $sql); }
    function begin_transaction() { return $this->pdo->beginTransaction(); }
    function commit() { return $this->pdo->commit(); }
    function rollback() { return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true; }
}

class ConfigurationTestPanel extends DatabaseMySQL
{
    function __construct($connection) { $this->link = $connection; $this->table_prefix = ''; }
    function __destruct() {}
    function getMysqli() { return $this->link; }
}

$mailCalls = array();
function mymail($email, $title, $message, $settings, $userToPanel = false, $sender = null, $timeout = null) {
    $GLOBALS['mailCalls'][] = array($email, $timeout);
    return true;
}
$checks = 0;
function check_configuration($ok, $message)
{
    global $checks;
    if (!$ok) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
    echo 'PASS: ' . $message . "\n";
}

$connection = new ConfigurationTestConnection();
$db = new ConfigurationTestPanel($connection);
$connection->pdo->exec("INSERT INTO settings VALUES ('smtp_server','smtp.test')");
$connection->pdo->exec("UPDATE users SET users_email='admin@example.invalid' WHERE user_id=1");
$directory = sys_get_temp_dir() . '/configuration-sync-' . bin2hex(random_bytes(6));
mkdir($directory);
$path = $directory . '/luanti.xml';
$original = file_get_contents('modules/config_games/server_configs/luanti.xml.inactive');
file_put_contents($path, $original);
try {
    $report = configuration_recheck($connection, '', true, $directory);
    check_configuration($report['counts']['new'] === 1, 'new XML is detected without a database row');
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM notification')->fetchColumn() === 1, 'one aggregate yellow warning');
    for ($i = 0; $i < 3; $i++) configuration_recheck($connection, '', true, $directory);
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM notification')->fetchColumn() === 1, 'repeated checks do not duplicate notifications with ntfy disabled');
    check_configuration(count($mailCalls) === 1 && $mailCalls[0][1] === 10, 'one bounded email delivery with ntfy disabled; repeated checks do not resend');
    $connection->pdo->exec('UPDATE notification_recipients SET status=1');
    check_configuration(!configuration_recheck($connection, '', true, $directory)['synchronized'], 'reading a warning does not resolve the issue');

    file_put_contents($directory . '/extra_fixture.xml', str_replace(array('<game_key>luanti</game_key>', '<game_name>Luanti</game_name>'), array('<game_key>extra_fixture</game_key>', '<game_name>Extra fixture</game_name>'), $original));
    $additional = configuration_recheck($connection, '', true, $directory);
    check_configuration($additional['counts']['new'] === 2 && (int)$connection->pdo->query('SELECT COUNT(*) FROM notification')->fetchColumn() === 1, 'additional XML updates the one active issue with accurate counts');
    $notice = $connection->pdo->query('SELECT message FROM notification')->fetchColumn();
    check_configuration(strpos($notice, 'extra_fixture.xml') !== false && strpos($notice, 'New configurations: 2') !== false && count($mailCalls) === 1, 'active warning identifies additional game without repeating email');
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM configuration_import')->fetchColumn() === 0, 'discovering XML never records a successful-import hash');
    unlink($directory . '/extra_fixture.xml');
    configuration_recheck($connection, '', true, $directory);
    // Historical database row without a trustworthy manifest must be explicitly imported.
    $config = read_server_config($path);
    check_configuration($db->addGameCfg($config), 'existing importer processes Luanti');
    $report = configuration_recheck($connection, '', true, $directory);
    check_configuration($report['counts']['unverified'] === 1, 'migration does not seed a false baseline');
    $result = configuration_import_all($db, '', $directory);
    check_configuration($result['report']['synchronized'], 'successful import establishes verified baseline');
    check_configuration((int)$connection->pdo->query('SELECT resolved_at FROM notification')->fetchColumn() > 0, 'successful import resolves notification with timestamp');
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM notification')->fetchColumn() === 1, 'resolved notice remains in history');
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM catalog_offer')->fetchColumn() === 0, 'import does not create commercial offers');
    $id = $connection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn();
    $connection->pdo->exec("INSERT INTO catalog_offer VALUES (7,$id,0,'12.34')");
    $connection->pdo->exec("INSERT INTO server_homes VALUES (42,$id)");
    touch($path, time() + 600);
    check_configuration(configuration_recheck($connection, '', true, $directory)['synchronized'], 'timestamp-only change does not generate discrepancy');
    file_put_contents($path, str_replace('<game_name>Luanti</game_name>', "<game_name>Luanti's server</game_name>", $original));
    $report = configuration_recheck($connection, '', true, $directory);
    check_configuration($report['counts']['modified'] === 1, 'content hash detects modified configuration');
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM notification')->fetchColumn() === 2, 'new change after resolution opens a new notification');
    $oldHash = $connection->pdo->query('SELECT content_hash FROM configuration_import')->fetchColumn();
    $connection->fail = 'INSERT INTO `config_mods`';
    $result = configuration_import_all($db, '', $directory);
    $connection->fail = '';
    check_configuration(count($result['failed']) === 1 && !$result['report']['synchronized'], 'failed import stays active');
    check_configuration($connection->pdo->query('SELECT content_hash FROM configuration_import')->fetchColumn() === $oldHash, 'failed import preserves successful hash');
    check_configuration($connection->pdo->query('SELECT game_name FROM config_homes')->fetchColumn() === 'Luanti', 'failed mod import rolls back game update');
    $result = configuration_import_all($db, '', $directory);
    check_configuration($result['report']['synchronized'], 'retry resolves failed import');
    check_configuration($connection->pdo->query('SELECT game_name FROM config_homes')->fetchColumn() === "Luanti's server", 'prepared importer accepts apostrophes');
    check_configuration($connection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn() == $id, 'existing configuration ID preserved');
    check_configuration($connection->pdo->query('SELECT price FROM catalog_offer')->fetchColumn() === '12.34' && (int)$connection->pdo->query('SELECT enabled FROM catalog_offer')->fetchColumn() === 0, 'prices and disabled offers survive imports');
    rename($path, $directory . '/renamed_luanti.xml');
    $renamed = configuration_import_all($db, '', $directory);
    check_configuration($renamed['report']['synchronized'], 'successful import reconciles a filename rename by stable key and preserved ID');
    check_configuration($connection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn() == $id, 'filename rename preserves customer and offer configuration ID');
    rename($directory . '/renamed_luanti.xml', $path);
    check_configuration(configuration_import_all($db, '', $directory)['report']['synchronized'], 'explicit reimport of original filename safely restores renamed configuration');
    $changed = file_get_contents($path);
    $variant = str_replace('<os>', '<os><windows arch="x64"><exe>luanti.exe</exe></windows>', $changed);
    file_put_contents($path, $variant);
    check_configuration(configuration_recheck($connection, '', true, $directory)['counts']['modified'] === 1, 'adding OS variant detected');
    check_configuration(configuration_import_all($db, '', $directory)['report']['synchronized'], 'OS variant imports');
    file_put_contents($path, $changed);
    check_configuration(configuration_recheck($connection, '', true, $directory)['counts']['modified'] === 1, 'removing OS variant detected');
    file_put_contents($directory . '/invalid.xml', '<broken');
    $partial = configuration_import_all($db, '', $directory);
    check_configuration(count($partial['updated']) === 1 && count($partial['failed']) === 1 && !$partial['report']['synchronized'], 'partial import records successes and retains unresolved invalid file');
    unlink($directory . '/invalid.xml');
    check_configuration(configuration_recheck($connection, '', true, $directory)['synchronized'], 'removing an invalid never-imported file clears its failed attempt without a false deletion issue');
    configuration_import_all($db, '', $directory);
    $originalModId = $connection->pdo->query('SELECT mod_cfg_id FROM config_mods LIMIT 1')->fetchColumn();
    $connection->pdo->exec("INSERT INTO game_mods VALUES (42,$originalModId)");
    $connection->pdo->exec('DELETE FROM config_mods');
    check_configuration(configuration_recheck($connection, '', true, $directory)['counts']['missing_database'] === 1, 'missing mod database representation detected');
    configuration_import_all($db, '', $directory);
    check_configuration($connection->pdo->query('SELECT mod_cfg_id FROM config_mods LIMIT 1')->fetchColumn() == $originalModId, 'missing mod row is repaired with original ID for customer assignments');
    $beforeModChange = file_get_contents($path);
    $modEdit = simplexml_load_string($beforeModChange);
    $modEdit->mods->mod[0]['key'] = 'replacement_mod';
    file_put_contents($path, $modEdit->asXML());
    check_configuration(configuration_import_all($db, '', $directory)['report']['synchronized'] && (int)$connection->pdo->query("SELECT COUNT(*) FROM config_mods WHERE mod_cfg_id=$originalModId")->fetchColumn() === 1, 'mod removed from XML remains available to existing customer assignments');
    file_put_contents($path, $beforeModChange);
    configuration_import_all($db, '', $directory);
    $connection->pdo->exec('DELETE FROM config_homes');
    check_configuration(configuration_recheck($connection, '', true, $directory)['counts']['missing_database'] === 1, 'missing game row is detected even with customer references remaining');
    check_configuration(configuration_import_all($db, '', $directory)['report']['synchronized'], 'administrator import repairs missing game representation');
    check_configuration($connection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn() == $id, 'missing game row is restored with original customer/offer ID');
    // Equal counts hide nothing: replace one game identity in place.
    $connection->pdo->exec("UPDATE config_homes SET game_key='wrong'");
    check_configuration(configuration_recheck($connection, '', true, $directory)['counts']['missing_database'] === 1, 'equal counts do not hide incorrect game identity');
    $conflict = configuration_import_all($db, '', $directory);
    check_configuration(count($conflict['failed']) === 1 && $connection->pdo->query('SELECT game_key FROM config_homes')->fetchColumn() === 'wrong', 'reused conflicting identity requires review and is not overwritten');
    $connection->pdo->exec("UPDATE config_homes SET game_key='luanti'");
    configuration_import_all($db, '', $directory);
    unlink($path);
    $report = configuration_recheck($connection, '', true, $directory);
    check_configuration($report['counts']['removed'] === 1, 'deleted XML detected');
    check_configuration((int)$connection->pdo->query('SELECT COUNT(*) FROM server_homes')->fetchColumn() === 1, 'deleted XML does not delete customer servers');
    check_configuration(read_server_config($path) !== false, 'existing installation can read successfully imported XML archive');
    $connection->pdo->exec('UPDATE configuration_import SET retired_at=123');
    check_configuration(configuration_recheck($connection, '', true, $directory)['synchronized'], 'explicitly retained removed configuration distinguished from unexplained removal');
    file_put_contents($path, $changed);
    check_configuration(configuration_recheck($connection, '', true, $directory)['synchronized'], 'restoring unchanged retired XML retains intentional retirement');
    check_configuration(configuration_import_all($db, '', $directory)['report']['synchronized'] && (int)$connection->pdo->query("SELECT retired_at FROM configuration_import WHERE xml_file='luanti.xml'")->fetchColumn() > 0, 'bulk import does not reactivate a retired configuration or its offers');
    check_configuration(configuration_activate_retired($db, 'luanti.xml', $directory) === '' && (int)$connection->pdo->query("SELECT retired_at FROM configuration_import WHERE xml_file='luanti.xml'")->fetchColumn() === 0, 'reactivation requires a separate explicit administrator action');
    file_put_contents($path, '<!DOCTYPE game_config [<!ENTITY test SYSTEM "file:///etc/passwd">]>' . preg_replace('/<\?xml[^>]*>/', '', $original));
    check_configuration(configuration_file_state($path)['error'] !== '', 'DOCTYPE/external entities rejected');
    $connection->fail = 'SELECT checked_at';
    check_configuration(configuration_recheck($connection, '', true, $directory) === null, 'checker failure is contained for status poller');
    $connection->fail = '';
    // Exercise explicit retirement against real importer results, with all customer dependencies retained.
    $retireConnection = new ConfigurationTestConnection();
    $retireDb = new ConfigurationTestPanel($retireConnection);
    $retirePath = $directory . '/retirement_fixture.xml';
    file_put_contents($retirePath, $original);
    check_configuration(configuration_import_one($retireDb, '', $retirePath) === '', 'retirement fixture imports through existing importer');
    $retireId = $retireConnection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn();
    $retireConnection->pdo->exec("INSERT INTO server_homes VALUES (99,$retireId)");
    $retireConnection->pdo->exec("INSERT INTO catalog_offer VALUES (77,$retireId,1,'99.00')");
    unlink($retirePath);
    $error = configuration_reconcile_removed($retireDb, 'retirement_fixture.xml', true);
    check_configuration(strpos($error, 'still referenced') !== false, 'dependency review prevents deleting a used configuration');
    check_configuration(configuration_reconcile_removed($retireDb, 'retirement_fixture.xml', false) === '', 'explicit retirement preserves dependencies and resolves review');
    check_configuration((int)$retireConnection->pdo->query('SELECT COUNT(*) FROM server_homes')->fetchColumn() === 1 && $retireConnection->pdo->query('SELECT price FROM catalog_offer')->fetchColumn() === '99.00', 'retirement preserves customer servers and commercial pricing');
    check_configuration((int)$retireConnection->pdo->query('SELECT retired_at FROM configuration_import')->fetchColumn() > 0, 'retirement timestamp recorded');
    $retireConnection->pdo->exec('DELETE FROM config_homes');
    $missingRetired = configuration_compare(array(), configuration_manifest($retireConnection, ''), configuration_database_states($retireConnection, ''));
    check_configuration($missingRetired['counts']['missing_database'] === 1, 'missing retained database configuration is still a discrepancy');
    check_configuration(isset(configuration_dependencies($retireConnection, '', 'retirement_fixture.xml')['server_homes']), 'archived IDs detect dependencies even when configuration database row is missing');
    check_configuration(configuration_reconcile_removed($retireDb, 'retirement_fixture.xml', false) !== '', 'retirement cannot conceal incomplete imported database state');
    $retireConnection->pdo->exec('DELETE FROM server_homes');
    $retireConnection->pdo->exec('DELETE FROM catalog_offer');
    check_configuration(configuration_reconcile_removed($retireDb, 'retirement_fixture.xml', true) === '', 'unused removed configuration can be explicitly cleaned up');
    check_configuration((int)$retireConnection->pdo->query('SELECT COUNT(*) FROM config_homes')->fetchColumn() === 0, 'explicit cleanup removes only unreferenced configuration records');
    $catalogConnection = new ConfigurationTestConnection();
    $catalogDb = new ConfigurationTestPanel($catalogConnection);
    // ut3.xml is held as ut3.xml.inactive (not tested, not for sale) but this test needs its OS-specific mod identities.
    $catalogDir = sys_get_temp_dir() . '/cfgsync-catalog-' . getmypid();
    @mkdir($catalogDir);
    foreach (glob(__DIR__ . '/../server_configs/*.xml') as $catalogFile) copy($catalogFile, $catalogDir . '/' . basename($catalogFile));
    copy(__DIR__ . '/../server_configs/ut3.xml.inactive', $catalogDir . '/ut3.xml');
    $full = configuration_import_all($catalogDb, '', $catalogDir);
    $configurationCount = count(glob($catalogDir . '/*.xml'));
    check_configuration(!$full['failed'] && count($full['imported']) === $configurationCount && $full['report']['synchronized'], $configurationCount . ' shipped XML configurations import through existing importer and establish verified manifests');
    check_configuration((int)$catalogConnection->pdo->query('SELECT COUNT(DISTINCT home_cfg_file) FROM config_homes')->fetchColumn() === $configurationCount && (int)$catalogConnection->pdo->query('SELECT COUNT(*) FROM catalog_offer')->fetchColumn() === 0, 'all imported configurations are available as catalog identities without publishing offers');
    foreach (array('ut3.xml' => array('default', 'UTGame.UTDeathmatch', 'UTGame.UTDuelGame '), 'harsh.xml' => array('default', 'harsh')) as $filename => $required) {
        $keys = $catalogConnection->pdo->query("SELECT cm.mod_key FROM config_mods cm JOIN config_homes ch ON ch.home_cfg_id=cm.home_cfg_id WHERE ch.home_cfg_file='" . $filename . "'")->fetchAll(PDO::FETCH_COLUMN);
        check_configuration(!array_diff($required, $keys), $filename . ' imports Windows-specific and Linux-specific mod identities without replacing legacy IDs');
    }
    $profiles = $catalogConnection->pdo->query("SELECT cm.* FROM config_mods cm JOIN config_homes ch ON ch.home_cfg_id=cm.home_cfg_id WHERE ch.home_cfg_file='ut3.xml'")->fetchAll(PDO::FETCH_ASSOC);
    $windowsProfiles = config_mod_rows_for_runtime($profiles, read_server_config('modules/config_games/server_configs/ut3.xml.inactive', 'Windows'));
    $linuxProfiles = config_mod_rows_for_runtime($profiles, read_server_config('modules/config_games/server_configs/ut3.xml.inactive', 'linux'));
    check_configuration(count($windowsProfiles) === 6 && !in_array('default', array_column($windowsProfiles, 'mod_key'), true), 'Windows mod selection excludes Linux-only default profile');
    check_configuration(count($linuxProfiles) === 1 && $linuxProfiles[0]['mod_key'] === 'default', 'Linux mod selection excludes Windows-only game modes');
    $inherit = new DOMDocument();
    $inherit->loadXML('<game_config><mods><mod key="root"><name>Root</name></mod></mods><os><windows><exe>w.exe</exe></windows><linux><exe>l</exe><mods><mod key="linux"><name>Linux</name></mod></mods></linux></os></game_config>');
    check_configuration(array_keys(config_import_mods($inherit)) === array('linux', 'root'), 'Windows root fallback is retained when Linux overrides mods');
    require_once 'modules/config_games/configuration_admin.php';
    require_once 'modules/config_games/config_servers.php';
    check_configuration((bool)config_games_validate_xml_file($path), 'administrative XML validation rejects DOCTYPE before saving');
    $_SESSION = array('configuration_csrf' => 'test-token');
    ob_start();
    configuration_render_status($catalogDb);
    $html = ob_get_clean();
    check_configuration(strpos($html, 'Game Configuration Status') !== false && strpos($html, 'Status: Synchronized') !== false, 'administrative status renders successful verified import state');
    $errorConnection = new ConfigurationTestConnection();
    $errorDb = new ConfigurationTestPanel($errorConnection);
    configuration_recheck($errorConnection, '', true, $directory);
    ob_start();
    configuration_render_status($errorDb);
    $html = ob_get_clean();
    check_configuration(strpos($html, 'Update required') !== false && strpos($html, 'Correct XML before importing') !== false, 'administrative status lists invalid XML with a corrective action');
    $errorConnection->fail = 'SELECT checked_at';
    ob_start();
    configuration_render_status($errorDb);
    $html = ob_get_clean();
    check_configuration(strpos($html, 'could not be checked') !== false && strpos($html, 'Status: Synchronized') === false, 'status failure never displays false synchronization success');
    // Live / inactive toggle: NAME.xml <-> NAME.xml.inactive, records and IDs kept, offers switched off, never switched back on.
    $toggleDir = $directory . '-toggle';
    mkdir($toggleDir);
    $toggleConnection = new ConfigurationTestConnection();
    $toggleDb = new ConfigurationTestPanel($toggleConnection);
    $togglePath = $toggleDir . '/toggle_fixture.xml';
    file_put_contents($togglePath, $original);
    check_configuration(configuration_import_one($toggleDb, '', $togglePath) === '', 'toggle fixture imports');
    $toggleId = $toggleConnection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn();
    $toggleConnection->pdo->exec("INSERT INTO catalog_offer VALUES (88,$toggleId,1,'10.00')");
    $toggleConnection->pdo->exec("INSERT INTO server_homes VALUES (98,$toggleId)");
    $error = configuration_deactivate($toggleDb, 'toggle_fixture.xml', $toggleDir);
    check_configuration(strpos($error, 'still use') !== false && is_file($togglePath) && !is_file($togglePath . '.inactive'), 'a game with servers cannot be made inactive and its file stays live');
    $toggleConnection->pdo->exec('DELETE FROM server_homes');
    check_configuration(configuration_deactivate($toggleDb, 'toggle_fixture.xml', $toggleDir) === '', 'a game without servers can be made inactive');
    check_configuration(!is_file($togglePath) && is_file($togglePath . '.inactive'), 'inactive game is stored as NAME.xml.inactive');
    check_configuration((int)$toggleConnection->pdo->query('SELECT enabled FROM catalog_offer')->fetchColumn() === 0, 'making a game inactive switches its offers off');
    check_configuration($toggleConnection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn() == $toggleId, 'making a game inactive keeps its database record and ID');
    $report = configuration_recheck($toggleConnection, '', true, $toggleDir);
    check_configuration($report['synchronized'] && (int)$report['inactive_count'] === 1 && !$report['issues'], 'an inactive game is not a discrepancy and is counted');
    check_configuration(configuration_deactivate($toggleDb, 'toggle_fixture.xml', $toggleDir) !== '', 'a game that is already inactive cannot be made inactive again');
    file_put_contents($togglePath, $original);
    check_configuration(strpos(configuration_activate_inactive($toggleDb, 'toggle_fixture.xml', $toggleDir), 'already exists') !== false, 'an inactive game is not made live over an existing live file');
    unlink($togglePath);
    check_configuration(configuration_activate_inactive($toggleDb, 'toggle_fixture.xml', $toggleDir) === '', 'an inactive game can be made live');
    check_configuration(is_file($togglePath) && !is_file($togglePath . '.inactive'), 'live game is stored as NAME.xml again');
    check_configuration((int)$toggleConnection->pdo->query('SELECT enabled FROM catalog_offer')->fetchColumn() === 0, 'making a game live does not switch its offers back on');
    check_configuration($toggleConnection->pdo->query('SELECT home_cfg_id FROM config_homes')->fetchColumn() == $toggleId, 'making a game live restores the same record and ID');
    foreach (array('../x.xml', 'a/b.xml', 'x.txt', '') as $badName) {
        check_configuration(configuration_deactivate($toggleDb, $badName, $toggleDir) === 'Invalid configuration filename' && configuration_activate_inactive($toggleDb, $badName, $toggleDir) === 'Invalid configuration filename', 'invalid file name is refused: ' . $badName);
    }
    file_put_contents($togglePath . '.inactive', 'not xml at all');
    unlink($togglePath);
    check_configuration(strpos(configuration_activate_inactive($toggleDb, 'toggle_fixture.xml', $toggleDir), 'Fix the XML') !== false && is_file($togglePath . '.inactive'), 'broken inactive XML is not made live');
    check_configuration(configuration_import_saved_file($toggleDb, $togglePath . '.inactive') === '', 'saving an inactive file in the editor only writes it to disk');
    ob_start();
    configuration_render_live_toggle();
    $html = ob_get_clean();
    check_configuration(strpos($html, 'Make live') !== false && strpos($html, 'Make inactive') !== false || strpos($html, 'Make live') !== false, 'admin page lists games with a switch button');
    foreach (glob($toggleDir . '/*') as $file) unlink($file);
    rmdir($toggleDir);

    echo "$checks configuration synchronization checks passed.\n";
} finally {
    foreach (glob($directory . '/*') as $file) unlink($file);
    rmdir($directory);
}

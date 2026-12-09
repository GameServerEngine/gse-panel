<?php
// Total Conversion game configs: key helpers, moving a server between configs, the install checks and the shipped XMLs.
// Run: php modules/addonsmanager/tests/total_conversion_test.php
define('DB_PREFIX', 'ogp_');
require_once(__DIR__ . '/../server_content_categories.php');
require_once(__DIR__ . '/../server_content_helpers.php');
require_once(__DIR__ . '/../server_content_rsync.php');

$failures = 0;
function t($ok, $name) { global $failures; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $failures++; } }

/** The few panel database calls the conversion code makes, on SQLite. */
class ConversionFakeDb
{
	public $pdo;
	public $log = array();
	function __construct()
	{
		$this->pdo = new PDO('sqlite::memory:');
		$this->pdo->exec('CREATE TABLE ogp_config_homes (home_cfg_id INTEGER PRIMARY KEY, game_key TEXT UNIQUE, game_name TEXT)');
		$this->pdo->exec('CREATE TABLE ogp_config_mods (mod_cfg_id INTEGER PRIMARY KEY, home_cfg_id TEXT, mod_key TEXT, mod_name TEXT)');
		$this->pdo->exec('CREATE TABLE ogp_server_homes (home_id INTEGER PRIMARY KEY, home_cfg_id INTEGER)');
		$this->pdo->exec('CREATE TABLE ogp_game_mods (mod_id INTEGER PRIMARY KEY, home_id INTEGER, mod_cfg_id INTEGER, max_players INTEGER)');
		$this->pdo->exec('CREATE TABLE ogp_addons (addon_id INTEGER PRIMARY KEY, name TEXT, addon_type TEXT, requires_stop INTEGER DEFAULT 0)');
		$this->pdo->exec('CREATE TABLE ogp_server_content_manifest (id INTEGER PRIMARY KEY, home_id INTEGER, addon_id INTEGER, install_state TEXT)');
	}
	function realEscapeSingle($s) { return str_replace("'", "''", (string)$s); }
	function resultQuery($q) { $r = $this->pdo->query($q); return $r ? $r->fetchAll(PDO::FETCH_ASSOC) : false; }
	function query($q) { return $this->pdo->exec($q) !== false; }
	function logger($m) { $this->log[] = $m; }
}
class ConversionFakeRemote { public $running = 0; function is_screen_running($n, $id) { return $this->running; } }

$db = new ConversionFakeDb();
$db->query("INSERT INTO ogp_config_homes VALUES (1, 'hldm', 'Half Life: Death Match'), (2, 'hldm_mod_actionhalflife', 'HL - Action'), (3, 'hldm_mod_naturalselection', 'HL - NS'), (4, 'cstrike', 'Counter-Strike')");
$db->query("INSERT INTO ogp_config_mods VALUES (10, '1', 'valve', 'none'), (20, '2', 'ahl', 'Action Half-Life'), (30, '3', 'ns', 'Natural Selection'), (40, '4', 'cstrike', 'none')");
$db->query("INSERT INTO ogp_server_homes VALUES (100, 1), (101, 4)");
$db->query("INSERT INTO ogp_game_mods VALUES (1000, 100, 10, 24)");
$db->query("INSERT INTO ogp_addons (addon_id, name, addon_type) VALUES (7, 'Action Half-Life (mod)', 'total_conversion'), (8, 'A plugin', 'file_download')");

// Keys.
t(gse_is_conversion_game_key('hldm_mod_actionhalflife') && !gse_is_conversion_game_key('hldm') && !gse_is_conversion_game_key('_mod_x') && !gse_is_conversion_game_key('hldm_mod_'), 'conversion keys are recognised, ordinary and malformed keys are not');
t(gse_conversion_base_key('hldm_mod_actionhalflife') === 'hldm' && gse_conversion_base_key('hldm') === '', 'the base key is the part before _mod_');
t(gse_conversion_game_key('hldm', 'ns') === 'hldm_mod_ns', 'a conversion key is base + _mod_ + folder');
t(strpos(gse_conversion_sql_exclude('ch.game_key'), 'NOT LIKE') !== false, 'sale and add-server lists get a filter that leaves conversions out');
t(isset(get_server_content_categories()['total_conversion']), 'Total Conversion is a Server Content type');

// Content follows the base game.
t(scm_content_cfg_id($db, 2) === 1 && scm_content_cfg_id($db, 1) === 1 && scm_content_cfg_id($db, 4) === 4, 'a server on a conversion config uses the base game content');

// Moving a server.
$m = '';
t(scm_conversion_switch_home($db, 100, 2, $m), 'server moves onto the conversion config');
$home = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100');
$gm = $db->resultQuery('SELECT mod_cfg_id, max_players FROM ogp_game_mods WHERE home_id=100');
t((int)$home[0]['home_cfg_id'] === 2, 'server home points at the conversion config');
t((int)$gm[0]['mod_cfg_id'] === 20 && (int)$gm[0]['max_players'] === 24, 'its mod entry follows to the new config and keeps its slots');
t(scm_conversion_switch_home($db, 100, 2, $m), 'moving to the config it is already on is a no-op success');
t(scm_content_cfg_id($db, (int)$home[0]['home_cfg_id']) === 1, 'content still lists the base game items while on the conversion');
t(scm_conversion_switch_home($db, 100, 1, $m), 'server moves back to the base game');
$home = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100');
$gm = $db->resultQuery('SELECT mod_cfg_id FROM ogp_game_mods WHERE home_id=100');
t((int)$home[0]['home_cfg_id'] === 1 && (int)$gm[0]['mod_cfg_id'] === 10, 'base config and its mod entry are restored');
$db->query("INSERT INTO ogp_config_homes VALUES (5, 'hldm_mod_empty', 'No mods')");
t(!scm_conversion_switch_home($db, 100, 5, $m) && $m !== '', 'a config without mods is refused');
$home = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100');
t((int)$home[0]['home_cfg_id'] === 1, 'a refused move changes nothing');
t(!scm_conversion_switch_home($db, 999, 2, $m), 'an unknown server is refused');

// Install checks.
$addon = array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/actionhalflife/', 'addon_type' => 'total_conversion');
$home_info = array('home_id' => 100, 'home_cfg_id' => 1);
t(scm_conversion_precheck($db, $home_info, 7, $addon, $m), 'install is allowed when the conversion config is imported');
$addon_missing = array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/vampireslayer/', 'addon_type' => 'total_conversion');
t(!scm_conversion_precheck($db, $home_info, 9, $addon_missing, $m) && strpos($m, 'hldm_mod_vampireslayer') !== false, 'install is refused, naming the key, when the XML is not imported');
$db->query("INSERT INTO ogp_addons (addon_id, name, addon_type) VALUES (9, 'Natural Selection (mod)', 'total_conversion')");
$db->query("ALTER TABLE ogp_addons ADD COLUMN url TEXT");
$db->query("ALTER TABLE ogp_addons ADD COLUMN bot_uninstall_script TEXT");
$db->query("UPDATE ogp_addons SET url='rsync://files.vpn.isaserver.net/repository/mods/actionhalflife/' WHERE addon_id=7");
$db->query("UPDATE ogp_addons SET url='rsync://files.vpn.isaserver.net/repository/mods/naturalselection/' WHERE addon_id=9");
$db->query("INSERT INTO ogp_server_content_manifest VALUES (1, 100, 7, 'installed'), (3, 100, 9, 'installed')");
t(scm_conversion_is_manifest_row($db, 1, 100) && !scm_conversion_is_manifest_row($db, 1, 101), 'the installed record is recognised as a conversion only for its own server');

// Install and uninstall.
$remote = new ConversionFakeRemote();
$info = function () use ($db) { $h = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100'); return array('home_id' => 100, 'home_name' => 'srv', 'home_cfg_id' => (int)$h[0]['home_cfg_id']); };
$cfg = function () use ($db) { $h = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100'); return (int)$h[0]['home_cfg_id']; };
scm_conversion_apply($db, $info(), array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/naturalselection/'), $m);
t($cfg() === 3, 'after the files are copied the server is on the Natural Selection config');
t(scm_conversion_manifest_uninstall($db, $remote, $info(), 3, 1, $m) && $cfg() === 1, 'uninstall puts the server back on the base game');
$left = $db->resultQuery('SELECT id FROM ogp_server_content_manifest WHERE home_id=100');
t(count($left) === 1 && (int)$left[0]['id'] === 1, 'only that mod\'s record is removed');
t(scm_conversion_manifest_uninstall($db, $remote, $info(), 1, 1, $m) && $cfg() === 1, 'a record of a mod that is not running uninstalls too');
$db->query("INSERT INTO ogp_server_content_manifest VALUES (4, 100, 8, 'installed')");
t(!scm_conversion_manifest_uninstall($db, $remote, $info(), 4, 1, $m), 'other content types are not handled by the conversion uninstall');

// Shipped catalog and XMLs.
$types = array();
foreach (scm_rsync_content_catalog() as $c) {
	$types[$c['name']] = isset($c['type']) ? $c['type'] : 'plugin';
	$p = scm_rsync_content_parse_source($c['url'], 'linux', $m);
	if ($types[$c['name']] !== 'total_conversion') { continue; } // plain content (for example Arma 2 Combined Operations) has no conversion XML
	foreach ($c['game_keys'] as $base) {
		$file = __DIR__ . '/../../config_games/server_configs/' . gse_conversion_game_key($base, $p['key']) . '.xml';
		t(is_file($file), 'a conversion XML ships for ' . $c['name']);
		if (!is_file($file)) { continue; }
		$xml = simplexml_load_file($file);
		t((string)$xml->game_key === gse_conversion_game_key($base, $p['key']), 'its game key is base + _mod_ + folder: ' . $c['name']);
		$mod = $xml->mods->mod[0];
		$dir = (string)$mod['key'];
		if ($base === 'hldm') {
			t($dir !== 'valve' && strpos((string)$xml->maps_location, $dir . '/') === 0, 'it launches the mod folder, not valve: ' . $c['name']);
			t(strpos(file_get_contents($file), 'valve/') === false && strpos(file_get_contents($file), 'cstrike/') === false, 'no config path still points at another game folder: ' . $c['name']);
			t(!isset($xml->os->windows), 'Linux only, like its files-server tree: ' . $c['name']);
		}
		if ($base === 'arma2oa') {
			$keys = array();
			foreach ($xml->replace_texts->text as $text) { $keys[] = (string)$text['key']; }
			t(isset($xml->os->windows) && !isset($xml->os->linux), 'Windows only, like its files-server tree: ' . $c['name']);
			t(count(array_intersect(array('db_host', 'db_port', 'db_name', 'db_user', 'db_pass'), $keys)) === 5, 'cfg/hiveext.ini gets the server database at every start: ' . $c['name']);
			t(scm_database_sql_source($c['url']) === $c['url'] . 'sql/', 'its database tables come from the sql/ folder next to its files: ' . $c['name']);
		}
	}
}
$modTypes = array_filter($types, function ($t) { return $t !== 'plugin'; });
t(count(array_unique($modTypes)) === 1 && reset($modTypes) === 'total_conversion', 'every seeded mod is a Total Conversion');
t(($types['Arma 2 Combined Operations (content)'] ?? '') === 'plugin', 'Arma 2 Combined Operations is plain content (plugin), not a Total Conversion');

exit($failures ? 1 : 0);

require_once __DIR__ . '/../server_content_database.php';
$vals = gse_home_database_values_from_row(array('mysql_ip' => '10.0.0.5', 'mysql_port' => 3306, 'db_name' => 'server_50', 'db_user' => 'u50', 'db_passwd' => 'pw'));
t($vals === array('db_host' => '10.0.0.5', 'db_port' => '3306', 'db_name' => 'server_50', 'db_user' => 'u50', 'db_pass' => 'pw'), 'database values come from the linked database row');
t(gse_home_database_values_from_row(null)['db_name'] === '', 'a server without a database gives empty values');
t(scm_database_sql_source('rsync://files.vpn.isaserver.net/repository/mods/epochmod/') === 'rsync://files.vpn.isaserver.net/repository/mods/epochmod/sql/', 'the sql folder is found next to the content files');
t(scm_database_sql_source('https://example.com/x.zip') === '', 'a url that is not a files-server folder has no database part');
t(scm_database_parse_list("# order\nepoch.sql\n\n../evil.sql\n/abs.sql\n events.sql \n") === array('epoch.sql', 'events.sql'), 'install.list keeps plain file names in order');
t(scm_database_install(1, array('url' => 'https://example.com/x.zip'), $m) === true, 'content without a files-server folder installs no tables');

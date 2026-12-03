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
		$this->pdo->exec('CREATE TABLE ogp_addons (addon_id INTEGER PRIMARY KEY, name TEXT, addon_type TEXT)');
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
$db->query("INSERT INTO ogp_addons VALUES (7, 'Action Half-Life (mod)', 'total_conversion'), (8, 'A plugin', 'file_download')");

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
$db->query("INSERT INTO ogp_addons VALUES (9, 'Natural Selection (mod)', 'total_conversion')");
$db->query("ALTER TABLE ogp_addons ADD COLUMN url TEXT");
$db->query("ALTER TABLE ogp_addons ADD COLUMN bot_uninstall_script TEXT");
$db->query("UPDATE ogp_addons SET url='rsync://files.vpn.isaserver.net/repository/mods/actionhalflife/' WHERE addon_id=7");
$db->query("UPDATE ogp_addons SET url='rsync://files.vpn.isaserver.net/repository/mods/naturalselection/' WHERE addon_id=9");
$db->query("INSERT INTO ogp_server_content_manifest VALUES (1, 100, 7, 'installed'), (3, 100, 9, 'installed')");
t(scm_conversion_precheck($db, $home_info, 9, array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/naturalselection/', 'addon_type' => 'total_conversion'), $m), 'a second mod can be installed next to the first');
t(scm_conversion_is_manifest_row($db, 1, 100) && !scm_conversion_is_manifest_row($db, 1, 101), 'the installed record is recognised as a conversion only for its own server');

// Switching between installed mods, and back, without touching files.
$remote = new ConversionFakeRemote();
$info = function () use ($db) { $h = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100'); return array('home_id' => 100, 'home_name' => 'srv', 'home_cfg_id' => (int)$h[0]['home_cfg_id']); };
$cfg = function () use ($db) { $h = $db->resultQuery('SELECT home_cfg_id FROM ogp_server_homes WHERE home_id=100'); return (int)$h[0]['home_cfg_id']; };
t(scm_conversion_manifest_action($db, $remote, $info(), 1, 'activate', 1, $m) && $cfg() === 2, 'Switch to this mod puts the server on Action Half-Life');
t(scm_conversion_is_active($db, $info(), array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/actionhalflife/')) && !scm_conversion_is_active($db, $info(), array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/naturalselection/')), 'only the mod the server runs is active');
t(scm_conversion_manifest_action($db, $remote, $info(), 3, 'activate', 1, $m) && $cfg() === 3, 'switching straight to another installed mod works');
t(scm_conversion_manifest_action($db, $remote, $info(), 3, 'deactivate', 1, $m) && $cfg() === 1, 'Switch back returns to the base game');
$left = $db->resultQuery('SELECT id FROM ogp_server_content_manifest WHERE home_id=100');
t(count($left) === 2, 'both mods stay installed after switching');
$remote->running = 1;
t(!scm_conversion_manifest_action($db, $remote, $info(), 1, 'activate', 1, $m) && strpos($m, 'Stop the server') !== false && $cfg() === 1, 'switching is refused while the server runs');
$remote->running = 0;
t(!scm_conversion_manifest_action($db, $remote, $info(), 1, 'explode', 1, $m), 'an unknown action is refused');

// Uninstall: removes the record, switches back when active, the content row's script decides the rest.
scm_conversion_manifest_action($db, $remote, $info(), 3, 'activate', 1, $m);
t(scm_conversion_manifest_action($db, $remote, $info(), 3, 'uninstall', 1, $m) && $cfg() === 1, 'uninstalling the active mod moves the server back to the base game');
$left = $db->resultQuery('SELECT id FROM ogp_server_content_manifest WHERE home_id=100');
t(count($left) === 1 && (int)$left[0]['id'] === 1, 'only that mod\'s record is removed');
scm_conversion_manifest_action($db, $remote, $info(), 1, 'activate', 1, $m);
t(scm_conversion_manifest_action($db, $remote, $info(), 1, 'uninstall', 1, $m) && $cfg() === 1, 'the last mod uninstalls the same way');
$db->query("INSERT INTO ogp_server_content_manifest VALUES (4, 100, 8, 'installed')");
t(!scm_conversion_manifest_action($db, $remote, $info(), 4, 'uninstall', 1, $m), 'other content types are not handled by the conversion actions');

// Shipped catalog and XMLs.
$types = array();
foreach (scm_rsync_content_catalog() as $c) {
	$types[$c['name']] = isset($c['type']) ? $c['type'] : 'plugin';
	$p = scm_rsync_content_parse_source($c['url'], 'linux', $m);
	foreach ($c['game_keys'] as $base) {
		$file = __DIR__ . '/../../config_games/server_configs/' . gse_conversion_game_key($base, $p['key']) . '.xml';
		t(is_file($file), 'a conversion XML ships for ' . $c['name']);
		if (!is_file($file)) { continue; }
		$xml = simplexml_load_file($file);
		t((string)$xml->game_key === gse_conversion_game_key($base, $p['key']), 'its game key is base + _mod_ + folder: ' . $c['name']);
		$mod = $xml->mods->mod[0];
		$dir = (string)$mod['key'];
		t($dir !== 'valve' && strpos((string)$xml->maps_location, $dir . '/') === 0, 'it launches the mod folder, not valve: ' . $c['name']);
		t(strpos(file_get_contents($file), 'valve/') === false && strpos(file_get_contents($file), 'cstrike/') === false, 'no config path still points at another game folder: ' . $c['name']);
		t(!isset($xml->os->windows), 'Linux only, like its files-server tree: ' . $c['name']);
	}
}
t(count(array_unique($types)) === 1 && reset($types) === 'total_conversion', 'every seeded Half-Life mod is a Total Conversion');

exit($failures ? 1 : 0);

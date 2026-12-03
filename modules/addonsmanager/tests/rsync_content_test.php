<?php
// Server Content rsync method: source parsing, validation and the seeded catalog. Run: php modules/addonsmanager/tests/rsync_content_test.php
define('DB_PREFIX', 'ogp_');
require_once(__DIR__ . '/../server_content_categories.php');
require_once(__DIR__ . '/../server_content_helpers.php');
require_once(__DIR__ . '/../server_content_rsync.php');

$failures = 0;
function t($ok, $name) { global $failures; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $failures++; } }

$m = '';
$p = scm_rsync_content_parse_source('rsync://files.vpn.isaserver.net/repository/mods/naturalselection/', 'linux', $m);
t($p && $p['key'] === 'naturalselection' && $p['source'] === 'rsync://files.vpn.isaserver.net/repository/mods/naturalselection/linux/', 'mods folder gets the OS added (linux)');
$p = scm_rsync_content_parse_source('rsync://files.vpn.isaserver.net/repository/tools/bec', 'windows', $m);
t($p && $p['area'] === 'tools' && $p['source'] === 'rsync://files.vpn.isaserver.net/repository/tools/bec/windows/', 'tools folder without trailing slash gets the OS added (windows)');
foreach (array(
	'empty' => '',
	'games area' => 'rsync://files.vpn.isaserver.net/repository/games/cswon/',
	'other host' => 'rsync://evil.example.com/repository/mods/x/',
	'http' => 'http://files.vpn.isaserver.net/repository/mods/x/',
	'with OS already' => 'rsync://files.vpn.isaserver.net/repository/mods/x/linux/',
	'traversal' => 'rsync://files.vpn.isaserver.net/repository/mods/../games/x/',
	'user info' => 'rsync://u@files.vpn.isaserver.net/repository/mods/x/',
	'shell characters' => 'rsync://files.vpn.isaserver.net/repository/mods/x;id/',
	'space' => 'rsync://files.vpn.isaserver.net/repository/mods/a b/',
	'key ends with dot' => 'rsync://files.vpn.isaserver.net/repository/mods/x./',
) as $name => $url) {
	t(scm_rsync_content_parse_source($url, 'linux', $m) === null && $m !== '', "refused: $name");
}
t(scm_rsync_content_parse_source('rsync://files.vpn.isaserver.net/repository/mods/x/', 'plan9', $m) === null, 'refused: unknown OS');
t(scm_validate_install_method_payload('rsync', array('url' => 'rsync://files.vpn.isaserver.net/repository/mods/x/'), $m) === true, 'form accepts an rsync content row');
t(scm_validate_install_method_payload('rsync', array('url' => ''), $m) === false, 'form refuses an empty folder');
t(isset(scm_get_install_methods()['rsync']) && scm_get_addon_type_from_install_method('rsync') === 'file_download', 'rsync is an install method');

$cat = scm_rsync_content_catalog();
t(count($cat) === 7, 'catalog lists the four Half-Life mods, DayZ Epoch, DayZ Mod and Arma 2 Combined Operations');
foreach ($cat as $c) {
	t(scm_rsync_content_parse_source($c['url'], 'linux', $m) !== null, 'catalog url is valid: ' . $c['name']);
	if (in_array('hldm', $c['game_keys'], true)) {
		t(strpos($c['post_script'], 'steamclient.so') !== false, 'catalog post script carries the steamclient link: ' . $c['name']);
	}
}

class RsyncSeedFakeDb { public $queries = array(); function realEscapeSingle($s) { return addslashes($s); } function query($q) { $this->queries[] = $q; return true; } }
$db = new RsyncSeedFakeDb();
$seedOk = scm_seed_rsync_content_catalog($db);
$inserts = array_filter($db->queries, function ($q) { return stripos(ltrim($q), 'INSERT') === 0; });
t($seedOk && count($inserts) === 7, 'seed runs one insert per package');
t(count(array_filter($db->queries, function ($q) { return strpos($q, 'requires_addons') !== false; })) === 2, 'DayZ Mod and DayZ Epoch are marked as requiring Combined Operations');
t(strpos($db->queries[0], "'rsync'") !== false && strpos($db->queries[0], 'NOT EXISTS') !== false, 'seed uses the rsync method and never inserts twice');

exit($failures ? 1 : 0);

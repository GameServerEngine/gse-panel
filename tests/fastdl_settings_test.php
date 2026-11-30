<?php
// Tests for FastDL file server settings, URL building and server.cfg lines.
// Run: php tests/fastdl_settings_test.php   (exit 0 = all passed)
require_once(__DIR__ . '/../modules/fast_download/functions.php');

$failures = 0;
function check($name, $got, $want) {
	global $failures;
	if ($got === $want) { echo "PASS $name\n"; return; }
	$failures++;
	echo "FAIL $name: wanted " . var_export($want, true) . ", got " . var_export($got, true) . "\n";
}

$set = array('delivery' => 'fileserver', 'public_base_url' => 'https://fastdl.example.com/', 'rsync_base' => 'fd@host:/var/www/fastdl');
check('default is daemon', fastdl_uses_fileserver(array()), false);
check('no settings is daemon', fastdl_uses_fileserver(false), false);
check('fileserver chosen', fastdl_uses_fileserver($set), true);
check('download url', fastdl_download_url($set, 42), 'https://fastdl.example.com/42/');
check('rsync target', fastdl_rsync_target($set, 42), 'fd@host:/var/www/fastdl/42/');
check('url empty when not set', fastdl_download_url(array(), 42), '');
check('target empty when not set', fastdl_rsync_target(array(), 42), '');
check('bad home id', fastdl_download_url($set, '../x'), '');

check('gmod', fastdl_game_type('garrysmod', 'srcds_run'), 'gmod');
check('source', fastdl_game_type('tf2', 'srcds_run'), 'source');
check('goldsrc', fastdl_game_type('cstrike', 'hlds_run'), 'goldsrc');
check('other game hidden', fastdl_game_type('minecraft', 'java'), '');

$url = 'https://fastdl.example.com/42/';
$both = "sv_downloadurl \"$url\"\nsv_allowdownload 1\n";
check('append to empty', fastdl_add_cfg_lines('', $url), $both);
check('append after text without newline', fastdl_add_cfg_lines('hostname x', $url), "hostname x\n" . $both);
check('not added twice', fastdl_add_cfg_lines($both, $url), $both);
check('only missing line added', fastdl_add_cfg_lines("sv_allowdownload 1\n", $url), "sv_allowdownload 1\nsv_downloadurl \"$url\"\n");

exit($failures ? 1 : 0);

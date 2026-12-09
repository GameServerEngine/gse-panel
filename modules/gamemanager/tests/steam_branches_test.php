<?php
// Run: php modules/gamemanager/tests/steam_branches_test.php
require_once(__DIR__ . '/../../../includes/steam_branches.php');

$fail = 0;
function check($ok, $name)
{
	global $fail;
	echo ($ok ? 'ok ' : 'FAIL ') . $name . "\n";
	$fail += $ok ? 0 : 1;
}

$json = json_encode(array('data' => array('294420' => array('depots' => array('branches' => array(
	'public' => array('buildid' => '3', 'timeupdated' => '300'),
	'v1.4' => array('description' => 'Version 1.4 Stable', 'timeupdated' => '100'),
	'v2.6' => array('description' => 'Version 2.6 Stable', 'timeupdated' => '200'),
	'secret' => array('pwdrequired' => '1'),
	'bad name; quit' => array(),
))))));

$branches = steam_branches_parse($json, '294420');
check(array_keys($branches) === array('public', 'v1.4', 'v2.6'), 'password and unsafe branches are left out');
$options = steam_branch_options($branches, 'Latest release');
check(array_keys($options) === array('public', 'v2.6', 'v1.4'), 'latest first, then newest');
check($options['v2.6'] === 'Version 2.6 Stable (v2.6)', 'label has the description and name');
check(steam_branch_options(array('public' => array('description' => '', 'updated' => 1)), 'L') === array(), 'one version shows no list');
check(!steam_branch_name_valid("v1\n"), 'newline is refused');

check(steam_branch_requested($options, 'v2.6', '') === 'v2.6', 'listed version is used');
check(steam_branch_requested($options, 'v2.6', ' v2.7.40 ') === 'v2.7.40', 'typed version replaces the list');
check(steam_branch_requested($options, 'v2.6', 'x; quit') === '', 'unsafe typed version is refused');
check(steam_branch_requested($options, 'nope', '') === '', 'unlisted choice is refused');

check(steam_branch_selected(array('steam_branch' => 'v2.6'), 'latest_experimental') === 'v2.6', 'saved version wins');
check(steam_branch_selected(array('steam_branch' => ''), 'latest_experimental') === 'latest_experimental', 'game definition is the default');
check(steam_branch_selected(array(), '') === '', 'no branch by default');

$dir = sys_get_temp_dir() . '/steam_branches_test_' . getmypid();
mkdir($dir);
$calls = 0;
$download = function () use ($json, &$calls) { $calls++; return $json; };
check(count(steam_branches_fetch('294420', $download, $dir)) === 3, 'list is downloaded');
steam_branches_fetch('294420', $download, $dir);
check($calls === 1, 'second read uses the cache');
touch($dir . '/gse_steam_branches_294420.json', time() - 7200);
check(count(steam_branches_fetch('294420', function () { return ''; }, $dir)) === 3, 'old cache is used when the download fails');
check(steam_branches_fetch('../x', $download, $dir) === array(), 'app id must be a number');
unlink($dir . '/gse_steam_branches_294420.json');
rmdir($dir);

exit($fail ? 1 : 0);

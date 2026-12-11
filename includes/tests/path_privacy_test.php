<?php
// Run: php includes/tests/path_privacy_test.php
require_once(__DIR__ . '/../path_privacy.php');

$failed = 0;
function path_privacy_check($ok, $name)
{
	global $failed;
	if (!$ok)
	{
		$failed++;
		echo "FAIL: $name\n";
	}
}

$linux = '/home/gameserver/951';
path_privacy_check(path_privacy_strip('Loading /home/gameserver/951/gamefiles/cfg/a.cfg', $linux) === 'Loading /cfg/a.cfg', 'linux gamefiles removed');
path_privacy_check(path_privacy_strip('start /home/gameserver/951/start.sh', $linux) === 'start /start.sh', 'linux other path removed');
path_privacy_check(path_privacy_strip('/home/gameserver/9511/x', $linux) === '/home/gameserver/9511/x', 'longer id is kept');
path_privacy_check(path_privacy_strip('/home/gameserver/951', $linux . '/') === '', 'trailing slash on home_path');
path_privacy_check(path_privacy_strip('\\home\\gameserver\\951\\gamefiles\\a', $linux) === '\\a', 'backslash style');

$win = 'C:\\GSE\\Agent\\home\\gameserver\\951';
path_privacy_check(path_privacy_strip('C:\\GSE\\Agent\\home\\gameserver\\951\\gamefiles\\x.log', $win) === '\\x.log', 'windows X:\\ form');
path_privacy_check(path_privacy_strip('/cygdrive/c/GSE/Agent/home/gameserver/951/gamefiles/x.log', $win) === '/x.log', 'cygdrive form from windows path');
path_privacy_check(path_privacy_strip('c:/gse/agent/home/gameserver/951/z', $win) === '/z', 'mixed slashes and case');
path_privacy_check(path_privacy_strip('C:\\GSE\\Agent\\home\\gameserver\\951\\a', '/cygdrive/c/GSE/Agent/home/gameserver/951') === '\\a', 'cygdrive home_path matches X:\\ text');

path_privacy_check(path_privacy_strip('nothing here', '') === 'nothing here', 'empty home_path changes nothing');
path_privacy_check(path_privacy_for_user('/home/gameserver/951/a', $linux, true) === '/home/gameserver/951/a', 'admin text unchanged');
path_privacy_check(path_privacy_for_user('/home/gameserver/951/a', $linux, false) === '/a', 'user text stripped');

$homes = array(
	array('home_id' => 5, 'home_path' => '/home/gameserver/5'),
	array('home_id' => 6, 'home_path' => '/home/gameserver/6/'),
);
path_privacy_check(path_privacy_token(5) === 'home:5', 'token format');
path_privacy_check(path_privacy_resolve_token('home:5', $homes) === '/home/gameserver/5/', 'token resolves');
path_privacy_check(path_privacy_resolve_token('home:6', $homes) === '/home/gameserver/6/', 'token resolves, one slash');
path_privacy_check(path_privacy_resolve_token('home:7', $homes) === '', 'token for another user is refused');
path_privacy_check(path_privacy_allowed_path('/home/gameserver/5/maps', $homes) === '/home/gameserver/5/maps', 'old saved path inside own home kept');
path_privacy_check(path_privacy_allowed_path('/home/gameserver/7/', $homes) === '', 'path of another server refused');
path_privacy_check(path_privacy_allowed_path('/home/gameserver/5/../7/', $homes) === '', 'traversal refused');
path_privacy_check(path_privacy_allowed_path('/etc/', $homes) === '', 'any other path refused');

// ftp folder for game server logins
require_once(__DIR__ . '/../lib_remote.php');
path_privacy_check(RemoteLibrary::ftp_game_folder('/home/gameserver/951') === '/home/gameserver/951/gamefiles', 'ftp folder linux');
path_privacy_check(RemoteLibrary::ftp_game_folder('/home/gameserver/951/') === '/home/gameserver/951/gamefiles', 'ftp folder trailing slash');
path_privacy_check(RemoteLibrary::ftp_agent_path(RemoteLibrary::ftp_game_folder('C:\\GSE\\home\\951')) === '/cygdrive/c/GSE/home/951/gamefiles', 'ftp folder windows');

if ($failed)
{
	echo "$failed check(s) failed.\n";
	exit(1);
}
echo "All path privacy tests passed.\n";

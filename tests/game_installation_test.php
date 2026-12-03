<?php
// Installation contract: rsync_source and rsync_protect in the schema, platform overrides in the
// parser, and the resolver that decides how a game is installed. No database, no agent.
chdir(dirname(__DIR__));
require_once 'modules/config_games/server_config_parser.php';
require_once 'includes/game_installation.php';

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function fixture($name) { return read_server_config(__DIR__ . '/fixtures/installation/' . $name, null); }
function fixture_os($name, $os) { return read_server_config(__DIR__ . '/fixtures/installation/' . $name, $os); }
function resolve($xml, $os, $mod = 'default') { return resolve_game_installation_definition($xml, $os, $mod, '64'); }
function xml_with($installer, $extra, $mod = '<installer_name>740</installer_name>', $tail = '')
{
	$file = tempnam(sys_get_temp_dir(), 'gsei_') . '.xml';
	file_put_contents($file, '<?xml version="1.0"?><game_config><game_key>t_game</game_key>'
		. ($installer === '' ? '' : "<installer>$installer</installer>") . $extra
		. "<game_name>T</game_name><server_exec_name>t</server_exec_name><mods><mod key=\"default\"><name>D</name>$mod</mod></mods>$tail</game_config>");
	$xml = read_server_config($file, null);
	unlink($file);
	return $xml;
}
$base = 'rsync://files.vpn.isaserver.net/repository/games/';

// Schema: root and platform level tags are accepted, and the real catalog still validates.
check('schema accepts root rsync_source and rsync_protect and per-OS rsync_source', fixture('dual_rsync.xml') !== false && fixture('dual_mixed.xml') !== false);
check('schema rejects empty rsync_source', xml_with('rsync', '<rsync_source></rsync_source>') === false);
exec('php ' . escapeshellarg(__DIR__ . '/../modules/config_games/tests/validate_server_configs.php') . ' 2>&1', $out, $code);
check('existing catalog XMLs still validate', $code === 0);

// Parser: the platform's own values replace the root ones.
$linux = fixture_os('dual_rsync.xml', 'linux');
$windows = fixture_os('dual_rsync.xml', 'windows');
check('linux block rsync_source selected', (string)$linux->rsync_source === $base . 'fixture_repo/linux/');
check('windows block rsync_source selected', (string)$windows->rsync_source === $base . 'fixture_repo/windows/');
check('exe still becomes server_exec_name', (string)$linux->server_exec_name === 'fixture_server' && (string)$windows->server_exec_name === 'fixture_server.exe');
check('root rsync_protect is kept for both platforms', strpos((string)$linux->rsync_protect, 'saves/') !== false && strpos((string)$windows->rsync_protect, 'saves/') !== false);
check('platform installer overrides root installer', (string)fixture_os('dual_mixed.xml', 'windows')->installer === 'steamcmd' && (string)fixture_os('dual_mixed.xml', 'linux')->installer === 'rsync');
check('an operating system the game does not list is rejected by the parser', fixture_os('dual_rsync.xml', 'beos') === false);

// Windows and Linux XML selection through the resolver.
$r = resolve($linux, 'linux');
check('rsync linux resolves', $r['ok'] && $r['definition']['installer'] === 'rsync' && $r['definition']['rsync_source'] === $base . 'fixture_repo/linux/' && $r['definition']['executable'] === 'fixture_server');
$r = resolve($windows, 'windows');
check('rsync windows resolves', $r['ok'] && $r['definition']['rsync_source'] === $base . 'fixture_repo/windows/' && $r['definition']['executable'] === 'fixture_server.exe');
check('rsync protect list is split', $r['definition']['rsync_protect'] === array('server.cfg', 'saves/'));
check('install script is carried', resolve($linux, 'linux')['definition']['post_install'] === 'chmod +x fixture_server');
check('definition has no steam fields for rsync', $r['definition']['app_id'] === '' && $r['definition']['installer_login'] === '');
check('rsync definition ignores the inherited bad installer_name', $r['ok']);

// OS-specific installer override and inherited-field isolation.
$r = resolve(fixture_os('dual_mixed.xml', 'windows'), 'windows');
check('windows steamcmd override resolves with app id', $r['ok'] && $r['definition']['installer'] === 'steamcmd' && $r['definition']['app_id'] === '123456' && $r['definition']['installer_login'] === 'anonymous');
check('steamcmd ignores the inherited rsync_source', $r['ok'] && $r['definition']['rsync_source'] === '');
$r = resolve(fixture_os('dual_mixed.xml', 'linux'), 'linux');
check('linux keeps rsync from the root with root source', $r['ok'] && $r['definition']['installer'] === 'rsync');
$r = resolve(fixture_os('dual_mixed.xml', 'linux'), 'windows');
check('root linux source is refused for a windows host', !$r['ok'] && strpos($r['error'], 'linux') !== false);
$r = resolve(fixture('linux_only_steam.xml'), 'linux');
check('steamcmd with a garbage inherited rsync_source resolves', $r['ok'] && $r['definition']['app_id'] === '740');

// Unknown or unsupported operating system.
foreach (array('unknown', '', 'darwin', 'win', 'Linux64') as $os) {
	check("operating system '$os' is rejected", !resolve($linux, $os)['ok']);
}
check('operating system is case-insensitive for linux/windows', resolve($linux, ' Linux ')['ok']);

// Steam application ID.
foreach (array('' => 'missing', 'abc' => 'name', '0' => 'zero', '-5' => 'negative', '12 3' => 'space', '1.5' => 'decimal', '99999999999' => 'too long') as $id => $why) {
	$mod = $id === '' ? '' : '<installer_name>' . $id . '</installer_name>';
	$r = resolve(xml_with('steamcmd', '', $mod), 'linux');
	check("steam app id $why is rejected", !$r['ok']);
}
$r = resolve(xml_with('steamcmd', '', ''), 'linux');
check('missing app id is never replaced by the mod key or game key', !$r['ok'] && strpos($r['error'], 'installer_name') !== false);
check('legacy spelling steam is steamcmd', resolve(xml_with('steam', ''), 'linux')['definition']['installer'] === 'steamcmd');
check('steam definition passes validate_steam_installation', validate_steam_installation(xml_get_mod(xml_with('steamcmd', ''), 'default')) === '');
check('unknown mod is rejected for steamcmd', !resolve(xml_with('steamcmd', ''), 'linux', 'nope')['ok']);

// Installer kinds.
check('no installer and no scripts is manual', resolve(xml_with('', ''), 'linux')['definition']['installer'] === 'manual');
check('no installer with a script is legacy', resolve(xml_with('', '', '', '<post_install>echo hi</post_install>'), 'linux')['definition']['installer'] === 'legacy');
check('unknown installer is rejected', !resolve(xml_with('ftp', ''), 'linux')['ok']);

// rsync source validation.
$ok = $base . 'urban_terror_4/linux/';
check('valid linux source', validate_rsync_source($ok, 'linux') === '');
check('valid windows source', validate_rsync_source($base . 'urban_terror_4/windows/', 'windows') === '');
check('repository key may differ from the game key', validate_rsync_source($base . 'unreal_tournament_99/linux/', 'linux') === '');
$bad = array(
	'missing source' => '',
	'no trailing slash' => $base . 'urban_terror_4/linux',
	'extra path after os' => $base . 'urban_terror_4/linux/extra/',
	'wrong os directory' => $base . 'urban_terror_4/windows/',
	'wrong host' => 'rsync://rsync.gameserverpanel.org/repository/games/urban_terror_4/linux/',
	'public mirror host' => 'rsync://files.isaserver.net/repository/games/urban_terror_4/linux/',
	'host suffix trick' => 'rsync://files.vpn.isaserver.net.evil.com/repository/games/urban_terror_4/linux/',
	'wrong scheme' => 'http://files.vpn.isaserver.net/repository/games/urban_terror_4/linux/',
	'missing scheme' => 'files.vpn.isaserver.net/repository/games/urban_terror_4/linux/',
	'ssh syntax' => 'user@files.vpn.isaserver.net:/repository/games/urban_terror_4/linux/',
	'userinfo' => 'rsync://bob@files.vpn.isaserver.net/repository/games/urban_terror_4/linux/',
	'userinfo with password' => 'rsync://bob:pw@files.vpn.isaserver.net/repository/games/urban_terror_4/linux/',
	'port' => 'rsync://files.vpn.isaserver.net:873/repository/games/urban_terror_4/linux/',
	'wrong module' => 'rsync://files.vpn.isaserver.net/other/games/urban_terror_4/linux/',
	'mods tree' => 'rsync://files.vpn.isaserver.net/repository/mods/urban_terror_4/linux/',
	'tools tree' => 'rsync://files.vpn.isaserver.net/repository/tools/x/linux/',
	'games root only' => $base,
	'empty key' => $base . '/linux/',
	'traversal' => $base . '../linux/',
	'traversal inside key' => $base . 'a/../b/linux/',
	'traversal to root' => $base . 'urban/../../linux/',
	'encoded traversal' => $base . '%2e%2e/linux/',
	'encoded slash' => $base . 'a%2fb/linux/',
	'double encoded' => $base . '%252e%252e/linux/',
	'query string' => $base . 'urban_terror_4/linux/?x=1',
	'fragment' => $base . 'urban_terror_4/linux/#x',
	'semicolon' => $base . 'a;rm -rf x/linux/',
	'backtick' => $base . 'a`id`/linux/',
	'dollar' => $base . 'a$(id)/linux/',
	'pipe' => $base . 'a|b/linux/',
	'ampersand' => $base . 'a&b/linux/',
	'space' => $base . 'a b/linux/',
	'newline' => $base . "a\nb/linux/",
	'quote' => $base . "a'b/linux/",
	'backslash' => $base . 'a\\b/linux/',
	'leading dot key' => $base . '.hidden/linux/',
	'maintenance log dir' => $base . '.logs/linux/',
	'cross platform source' => $base . 'urban_terror_4/windows/',
	'option injection' => '--rsh=evil ' . $ok,
);
foreach ($bad as $why => $source) {
	check("source rejected: $why", validate_rsync_source($source, 'linux') !== '');
}
check('missing source on an rsync game is refused by the resolver', !resolve(xml_with('rsync', ''), 'linux')['ok']);
check('invalid source on an rsync game is refused by the resolver', !resolve(xml_with('rsync', '<rsync_source>rsync://evil.example/x/linux/</rsync_source>'), 'linux')['ok']);
check('valid source on an rsync game resolves with no app id needed', resolve(xml_with('rsync', "<rsync_source>{$ok}</rsync_source>", ''), 'linux')['ok']);

// rsync_protect.
check('empty protect list is valid', validate_rsync_protect('') === '');
check('protect list with files and folders is valid', validate_rsync_protect("server.cfg\nconfig/server.ini\nsaves/\r\nmy world/") === '');
foreach (array('/etc/passwd', '../x', 'a/../b', './x', 'C:/x', 'a//b', 'a;b', 'a*', '$HOME', "a\0b", '-rf', '~/x', 'a\\b', '..') as $path) {
	check('protect path rejected: ' . json_encode($path), validate_rsync_protect($path) !== '');
}
$r = resolve(xml_with('rsync', "<rsync_source>{$ok}</rsync_source><rsync_protect>../x</rsync_protect>", ''), 'linux');
check('invalid protect path fails an rsync definition', !$r['ok']);
$r = resolve(xml_with('steamcmd', '<rsync_protect>../x</rsync_protect>'), 'linux');
check('invalid protect path is ignored by a steamcmd definition', $r['ok']);

// Hooks and secrets.
$hooks = resolve_installation_hooks(xml_with('', '', '', '<pre_install>xml pre</pre_install><post_install>xml post</post_install>'), array('precmd' => '', 'def_precmd' => 'default pre', 'postcmd' => 'home post', 'def_postcmd' => 'default post'));
check('hooks: home beats default beats xml', $hooks === array('pre_install' => 'default pre', 'post_install' => 'home post'));
$hooks = resolve_installation_hooks(xml_with('', '', '', '<pre_install>xml pre</pre_install>'));
check('hooks fall back to xml, empty when none', $hooks === array('pre_install' => 'xml pre', 'post_install' => ''));
$r = resolve(fixture('linux_only_steam.xml'), 'linux');
check('beta settings are carried for steamcmd', $r['definition']['beta'] === 'beta' && $r['definition']['beta_password'] === 'hunter2-fixture');
$logged = json_encode(game_installation_log_view($r['definition']));
check('log view has no beta password or login', strpos($logged, 'hunter2') === false && strpos($logged, 'anonymous') === false);
check('definition never carries steam account fields', !array_key_exists('steam_user', $r['definition']) && !array_key_exists('steam_pass', $r['definition']));
check('definition has all normalised keys', array_keys($r['definition']) === array('game_key', 'os', 'architecture', 'installer', 'mod_key', 'app_id', 'installer_login', 'beta', 'beta_password', 'steam_bitness', 'rsync_source', 'rsync_protect', 'executable', 'executable_location', 'pre_install', 'post_install', 'lock_files'));
exit($fail ? 1 : 0);

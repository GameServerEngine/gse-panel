<?php
// The game catalog XML that is installed by rsync, checked with the panel's own parser and resolver
// and against the saved repository listing: every migrated platform must resolve to rsync with the
// right source for its OS, a valid protect list, no Steam fields, no game download in post_install,
// and a dedicated-server executable that the listing really shows.
chdir(dirname(__DIR__));
require_once 'modules/config_games/server_config_parser.php';
require_once 'includes/game_installation.php';

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }

// Files of the repository listing: "<key>/<os>/<path>" => type letter (d, -, l).
function load_listing($gz)
{
	$entries = array();
	foreach (gzfile($gz) as $line) {
		if (preg_match('/^(\S{10})\s+[\d,]+\s+\d{4}\/\d\d\/\d\d\s+\d\d:\d\d:\d\d (.*)$/', rtrim($line, "\r\n"), $m)) {
			$name = explode(' -> ', $m[2])[0];
			$entries[$name] = $m[1][0];
		}
	}
	return $entries;
}
$listing = load_listing(__DIR__ . '/fixtures/repository/games-listing-2026-12-03.txt.gz');
check('listing fixture loaded', count($listing) > 60000);

// xml file => [os => [repository key, mod key]]
$migrated = array(
	'urban_terror_4.xml' => array('linux' => array('urban_terror_4', 'none'), 'windows' => array('urban_terror_4', 'none')),
	'factorio.xml' => array('linux' => array('factorio', 'none')),
	'etlegacy.xml' => array('linux' => array('etlegacy', 'default')),
	'quakeworld.xml' => array('linux' => array('quakeworld', 'default')),
	// Batch 2: the repository key of Unreal Tournament is unreal_tournament_99, the XML source is authoritative.
	'unreal_tournament.xml' => array('linux' => array('unreal_tournament_99', 'ut')),
	'teamspeak3.xml' => array('linux' => array('teamspeak3', 'default'), 'windows' => array('teamspeak3', 'default')),
);

$download_words = '/\b(wget|curl|steamcmd|rsync|git\s+clone|unzip|gunzip|bunzip2|7z|Invoke-WebRequest)\b|\btar\s+-?[a-z]*[xz][a-z]*\b|https?:\/\//i';
foreach ($migrated as $file => $platforms) {
	$path = 'modules/config_games/server_configs/' . $file . (is_file('modules/config_games/server_configs/' . $file) ? '' : '.inactive');
	foreach ($platforms as $os => $info) {
		list($repo_key, $mod_key) = $info;
		$label = $file . ' ' . $os;
		$xml = read_server_config($path, $os);
		check($label . ' loads with the panel parser', $xml !== false && $xml !== null);
		$r = resolve_game_installation_definition($xml, $os, $mod_key, '64');
		check($label . ' resolves', $r['ok']);
		if (!$r['ok']) {
			echo '  ' . $r['error'] . "\n";
			continue;
		}
		$d = $r['definition'];
		check($label . ' installer is rsync', $d['installer'] === 'rsync');
		check($label . ' source is the repository package for this OS', $d['rsync_source'] === GAME_RSYNC_BASE . $repo_key . '/' . $os . '/');
		check($label . ' source validates', validate_rsync_source($d['rsync_source'], $os) === '' && rsync_source_key($d['rsync_source']) === $repo_key);
		check($label . ' has no Steam fields', $d['app_id'] === '' && $d['installer_login'] === '' && $d['beta'] === '');
		check($label . ' has a protect list that validates', count($d['rsync_protect']) > 0 && validate_rsync_protect(implode("\n", $d['rsync_protect'])) === '');
		$script = preg_replace('/^\s*#.*$/m', '', $d['post_install'] . "\n" . $d['pre_install']);
		check($label . ' post_install downloads nothing', !preg_match($download_words, $script));
		// A start step must not fail on a missing file: a plain rm of a file the game may not have yet is a bug.
		check($label . ' pre_start uses rm -f only', !preg_match('/^\s*rm\s+(?!-[a-z]*f)/m', (string)$xml->pre_start));
		check($label . ' mod has no installer_name', !isset(xml_get_mod($xml, $mod_key)->installer_name));
		$relative = trim($d['executable_location'], '/') . '/' . preg_replace('#^\./#', '', $d['executable']);
		$relative = ltrim(preg_replace('#/+#', '/', $relative), '/');
		$type = isset($listing[$repo_key . '/' . $os . '/' . $relative]) ? $listing[$repo_key . '/' . $os . '/' . $relative] : '';
		check($label . ' executable ' . $relative . ' is in the repository listing', $type === '-' || $type === 'l');
	}
}

// The two operating systems of one game pick different sources and the parser rejects an unknown OS.
$linux = read_server_config('modules/config_games/server_configs/urban_terror_4.xml', 'linux');
$windows = read_server_config('modules/config_games/server_configs/urban_terror_4.xml', 'windows');
check('urban_terror_4 linux and windows use different sources', (string)$linux->rsync_source !== (string)$windows->rsync_source
	&& substr((string)$linux->rsync_source, -7) === '/linux/' && substr((string)$windows->rsync_source, -9) === '/windows/');
check('urban_terror_4 uses the OS own executable', (string)$linux->server_exec_name === 'Quake3-UrT-Ded.x86_64' && (string)$windows->server_exec_name === 'Quake3-UrT-Ded.exe');
check('a linux source is refused for a windows server', !resolve_game_installation_definition(
	read_server_config('modules/config_games/server_configs/etlegacy.xml.inactive', 'linux'), 'windows', 'default', '64')['ok']);

// Identity is preserved: game keys, query setup, ports and start lines were not part of the migration.
$expect = array(
	'urban_terror_4.xml' => array('urban_terror_4', 'lgsl_query_name', 'urbanterror'),
	'factorio.xml' => array('factorio', 'gameq_query_name', 'source'),
	'etlegacy.xml' => array('etlegacy', 'lgsl_query_name', 'wolfet'),
	'quakeworld.xml' => array('quakeworld', 'lgsl_query_name', 'quakeworld'),
	'unreal_tournament.xml' => array('unreal_tournament', 'lgsl_query_name', 'ut'),
	'teamspeak3.xml' => array('teamspeak3', 'protocol', 'teamspeak3'),
);
foreach ($expect as $file => $e) {
	$xml = read_server_config('modules/config_games/server_configs/' . $file . (is_file('modules/config_games/server_configs/' . $file) ? '' : '.inactive'), 'linux');
	check($file . ' keeps its game key and query name', (string)$xml->game_key === $e[0] && (string)$xml->{$e[1]} === $e[2]);
}

// The isolated Teeworlds fixture resolves for both platforms, and the real teeworlds.xml installs over rsync like it.
foreach (array('linux' => 'teeworlds_srv', 'windows' => 'teeworlds_srv.exe') as $os => $exe) {
	$xml = read_server_config(__DIR__ . '/fixtures/installation/teeworlds_rsync.xml', $os);
	$r = resolve_game_installation_definition($xml, $os, 'default', '64');
	check('teeworlds rsync fixture resolves for ' . $os, $r['ok'] && $r['definition']['installer'] === 'rsync'
		&& $r['definition']['rsync_source'] === GAME_RSYNC_BASE . 'teeworlds/' . $os . '/' && $r['definition']['executable'] === $exe);
	check('teeworlds fixture executable is in the listing (' . $os . ')', in_array($listing['teeworlds/' . $os . '/' . $exe] ?? '', array('-', 'l'), true));
}
$real = resolve_game_installation_definition(read_server_config('modules/config_games/server_configs/teeworlds.xml', 'linux'), 'linux', 'default', '64');
check('the real teeworlds.xml installs over rsync from the repository, with no Steam app id',
	$real['ok'] && $real['definition']['installer'] === 'rsync' && $real['definition']['rsync_source'] === GAME_RSYNC_BASE . 'teeworlds/linux/'
		&& $real['definition']['executable'] === 'teeworlds_srv' && empty($real['definition']['app_id']));

echo $fail === 0 ? "All catalog installation checks passed.\n" : "$fail check(s) failed.\n";
exit($fail === 0 ? 0 : 1);


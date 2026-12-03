<?php
// The Game Type dropdown lists every game once, with no operating system, and selects the one a home uses.
$src = file_get_contents(__DIR__ . '/../includes/functions.php');
preg_match('/function get_game_selector\(.*?\n}\n/s', $src, $m);
eval($m[0]);
$cfgs = array(
	array('home_cfg_id' => 14, 'game_key' => 'arma3', 'game_name' => 'Arma 3'),
	array('home_cfg_id' => 218, 'game_key' => 'urban_terror_4', 'game_name' => 'Urban Terror 4'),
);
$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
foreach (array('Linux 64bit', 'CYGWIN_NT 64', 'Unknown OS') as $host) {
	$html = get_game_selector($host, $cfgs, 218);
	check("$host: both games listed", strpos($html, "value='14'") !== false && strpos($html, "value='218'") !== false);
	check("$host: the home's game is selected", strpos($html, "value='218' selected=\"selected\"") !== false && strpos($html, "value='14' selected") === false);
	check("$host: no OS in the labels", !preg_match('/linux|windows|64bit/i', strip_tags($html)));
}
$src2 = file_get_contents(__DIR__ . '/../includes/functions.php');
preg_match('/function game_host_platform\(.*?\n}\n/s', $src2, $p);
eval($p[0]);
class FakeRemote { public $os; function __construct($o){$this->os=$o;} function what_os(){return $this->os;} }
check('linux 64 host', game_host_platform(new FakeRemote('Linux 64bit')) === array('os' => 'linux', 'arch' => '64'));
check('windows host', game_host_platform(new FakeRemote('CYGWIN_NT-10.0 32')) === array('os' => 'windows', 'arch' => '32'));
exit($fail ? 1 : 0);

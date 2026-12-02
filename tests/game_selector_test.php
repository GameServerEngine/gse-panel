<?php
// The Game Type dropdown must list games whose key has no linux/win ending, and select the one a home uses.
define('IN_GSE_TEST', true);
$src = file_get_contents(__DIR__ . '/../includes/functions.php');
preg_match('/function get_game_selector\(.*?\n}\n/s', $src, $m);
eval($m[0]);
$cfgs = array(
	array('home_cfg_id' => 14, 'game_key' => 'arma3_linux64', 'game_name' => 'Arma 3'),
	array('home_cfg_id' => 15, 'game_key' => 'arma3_win64', 'game_name' => 'Arma 3'),
	array('home_cfg_id' => 218, 'game_key' => 'urban_terror_4', 'game_name' => 'Urban Terror 4'),
	array('home_cfg_id' => 219, 'game_key' => 'urt_win64', 'game_name' => 'Urban Terror 4'),
);
$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
$linux = get_game_selector('Linux 64bit', $cfgs, 218);
check('linux host lists the plain-key game', strpos($linux, "value='218' selected=\"selected\"") !== false);
check('linux host hides windows entries', strpos($linux, "value='219'") === false && strpos($linux, "value='15'") === false);
check('linux host still lists the suffixed game', strpos($linux, "value='14'") !== false);
$win = get_game_selector('CYGWIN_NT 64', $cfgs, 219);
check('windows host lists the windows entry selected', strpos($win, "value='219' selected=\"selected\"") !== false && strpos($win, "value='218'") === false);
exit($fail ? 1 : 0);

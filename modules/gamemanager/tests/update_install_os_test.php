<?php
// The install and update path takes the operating system from the destination agent and loads the
// game XML for that system. An unknown answer is refused, never taken to be Linux.
chdir(dirname(__DIR__, 3));
require_once 'modules/config_games/server_config_parser.php';
require_once 'modules/gamemanager/update_actions.php';
require_once 'includes/game_installation.php';
preg_match('/function game_host_platform\(.*?\n}\n/s', file_get_contents('includes/functions.php'), $m);
eval($m[0]);

class FakeAgent { public $os; function __construct($o) { $this->os = $o; } function what_os() { return $this->os; } }
$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
$home = array('home_id' => 7, 'server_os' => 'windows');

// game_host_platform: only a recognised answer gives an operating system.
check('linux answer', game_host_platform(new FakeAgent('Linux x86_64|wine-9.0'))['os'] === 'linux');
check('linux answer is 64 bit', game_host_platform(new FakeAgent('Linux x86_64'))['arch'] === '64');
check('cygwin answer', game_host_platform(new FakeAgent('CYGWIN_NT-10.0-20348 host 3.5.3 x86_64 Cygwin'))['os'] === 'windows');
foreach (array('' => 'empty', '0' => 'failed call (0)', 'Unknown' => 'agent says unknown', 'Bad Encryption Key' => 'bad key', 'Darwin 23.0' => 'other system', 'Linux CYGWIN' => 'contradictory') as $answer => $why) {
	check("$why is unknown, not linux", game_host_platform(new FakeAgent($answer))['os'] === 'unknown');
}
check('null answer is unknown', game_host_platform(new FakeAgent(null))['os'] === 'unknown');

// gamemanager_agent_os: live answer, checked against the saved one.
$error = '';
check('windows agent, windows saved', gamemanager_agent_os(new FakeAgent('CYGWIN_NT-10.0'), $home, $error) === 'windows' && $error === '');
check('linux agent, no saved os, uses the live answer', gamemanager_agent_os(new FakeAgent('Linux x86_64'), array('home_id' => 7), $error) === 'linux');
check('unknown live answer is refused', gamemanager_agent_os(new FakeAgent(''), $home, $error) === '' && $error !== '');
check('live and saved os that disagree are refused', gamemanager_agent_os(new FakeAgent('Linux x86_64'), $home, $error) === '' && strpos($error, 'saved as windows') !== false);

// Loading the XML for the agent's operating system, for a game that supports both.
$cfg = '../../../tests/fixtures/installation/dual_rsync.xml';
$path = gamemanager_server_config_path(array('home_id' => 7, 'home_cfg_file' => $cfg));
$linux = read_server_config($path, gamemanager_agent_os(new FakeAgent('Linux x86_64'), array('home_id' => 7), $error));
$windows = read_server_config($path, gamemanager_agent_os(new FakeAgent('CYGWIN_NT-10.0'), array('home_id' => 7), $error));
check('linux agent gets the linux block', $linux && (string)$linux->server_exec_name === 'fixture_server' && substr((string)$linux->rsync_source, -7) === '/linux/');
check('windows agent gets the windows block', $windows && (string)$windows->server_exec_name === 'fixture_server.exe' && substr((string)$windows->rsync_source, -9) === '/windows/');
check('windows resolves against its own source', resolve_game_installation_definition($windows, 'windows', 'default')['ok']);
check('windows xml is refused for a linux host', !resolve_game_installation_definition($windows, 'linux', 'default')['ok']);
check('no os still defaults to linux in the parser only when none is given (the old bug)', (string)read_server_config($path, null)->server_exec_name === 'fixture_server');
check('the install function passes the agent os to the parser', preg_match('/read_server_config\(\$xml_abs, \$agent_os\)/', file_get_contents('modules/gamemanager/update_actions.php')) === 1);
check('agent os is resolved before the xml is read', strpos(file_get_contents('modules/gamemanager/update_actions.php'), 'gamemanager_agent_os($remote, $home_info') < strpos(file_get_contents('modules/gamemanager/update_actions.php'), 'read_server_config($xml_abs'));
exit($fail ? 1 : 0);

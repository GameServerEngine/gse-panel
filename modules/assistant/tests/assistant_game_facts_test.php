<?php
// game_facts tool: scopes, default game, output cap, "not in our documentation".
// Run: php modules/assistant/tests/assistant_game_facts_test.php   (fake database, no network)

$root = sys_get_temp_dir() . '/gk_tool_' . getmypid();
define('GK_BUNDLED_DIR', $root . '/bundled');
define('GK_LIVE_DIR', $root . '/live');
require_once(__DIR__ . '/../assistant_tools.php');
require_once(__DIR__ . '/../assistant_jobs.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

class FakeDb
{
	function isAdmin($user_id) { return $user_id === 1; }
	function getGameHome($home_id, $ip = false) { return $home_id === 10 ? array('home_id' => 10, 'game_key' => 'dayz_win64', 'mods' => array(1)) : false; }
	function getUserGameHome($user_id, $home_id) { return $user_id === 5 && $home_id === 10 ? array('home_id' => 10) : false; }
}

mkdir(GK_BUNDLED_DIR . '/dayz', 0775, true);
$many = array();
for ($i = 0; $i < 60; $i++) {
	$many[] = array('name' => 'param' . $i, 'meaning' => str_repeat('long text ', 60), 'verified' => 'one_source', 'sources' => array('s1'));
}
file_put_contents(GK_BUNDLED_DIR . '/dayz/facts.json', json_encode(array('schema' => 1, 'game_key' => 'dayz', 'name' => 'DayZ',
	'ports' => array(array('port' => 2302, 'verified' => 'tested', 'sources' => array('s1', array('title' => 'Inline source', 'url' => 'https://x.invalid/')))),
	'parameters' => $many, 'scripting' => array(),
	'sources' => array(array('id' => 's1', 'title' => 'Bohemia wiki', 'url' => 'https://secret-link.invalid/')))));

$db = new FakeDb();
$run = function ($user, $scope, $input) use ($db) {
	return assistant_run_tool($db, $user, '/nonexistent', 'game_facts', $input, $scope);
};

$r = $run(5, array('type' => 'server', 'home_id' => 10), array('section' => 'ports'))['data'];
check('server scope defaults to the server\'s game (OS suffix handled)', $r['found'] === true && $r['game_key'] === 'dayz' && $r['items'][0]['port'] === 2302);
check('verified level and source titles are returned, not links', $r['items'][0]['verified'] === 'tested'
	&& $r['items'][0]['source_titles'] === array('Bohemia wiki', 'Inline source') && strpos(json_encode($r), 'secret-link') === false);
$r = $run(5, array('type' => 'user'), array('game_key' => 'dayz', 'section' => 'ports'))['data'];
check('user scope may read facts of a named game', $r['found'] === true);
check('admin scope may read facts', $run(1, array('type' => 'admin'), array('game_key' => 'dayz', 'section' => 'ports'))['data']['found'] === true);
check('user scope without a game asks for one', isset($run(5, array('type' => 'user'), array('section' => 'ports'))['data']['error']));
check('server scope of a server that is not the user\'s does not leak its game', isset($run(7, array('type' => 'server', 'home_id' => 10), array('section' => 'ports'))['data']['error']));
$r = $run(5, array('type' => 'user'), array('game_key' => 'dayz', 'section' => 'scripting'))['data'];
check('an empty section says it is not in our documentation', $r['found'] === false && strpos($r['note'], 'Not in our documentation') === 0);
$r = $run(5, array('type' => 'user'), array('game_key' => 'nogame', 'section' => 'ports'))['data'];
check('an unknown game says it is not in our documentation', $r['found'] === false);
check('a bad section is refused', isset($run(5, array('type' => 'user'), array('game_key' => 'dayz', 'section' => 'passwords'))['data']['error']));
$r = $run(5, array('type' => 'user'), array('game_key' => 'dayz', 'section' => 'parameters'))['data'];
check('big sections are capped in size and count', strlen(json_encode($r['items'])) <= ASSISTANT_FACTS_CHARS && $r['omitted'] > 0 && count($r['items']) < 60);
check('long texts are shortened', strlen($r['items'][0]['meaning']) <= 400);

check('tool is in every scope', in_array('game_facts', assistant_allowed_tools('user'), true) && in_array('game_facts', assistant_allowed_tools('server'), true) && in_array('game_facts', assistant_allowed_tools('admin'), true));
check('tool is not in the public product scope', !in_array('game_facts', assistant_allowed_tools('product'), true));
check('progress text exists', assistant_job_progress_text('game_facts') !== assistant_job_progress_text('no_such_tool'));
foreach (array('server', 'admin') as $type) {
	$p = assistant_system_prompt($type, 'Dave');
	check("$type prompt routes script, player and ports to game_facts", strpos($p, 'game_facts scripting') !== false && strpos($p, 'game_facts players') !== false && strpos($p, 'one_source or unverified') !== false);
}
check('quick prompt sends game questions to the deeper step', strpos(assistant_quick_system_prompt('server', 'Dave'), 'game_facts') !== false);

exec('rm -rf ' . escapeshellarg($root));
echo $failures === 0 ? "ALL PASSED\n" : "$failures FAILED\n";
exit($failures === 0 ? 0 : 1);

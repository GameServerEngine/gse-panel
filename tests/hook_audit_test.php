<?php
// The read-only hook audit tool on fixture data: JSON dump, SQL dump, patterns, no output of script text.
chdir(dirname(__DIR__));
require_once 'tools/audit_install_hooks.php';
$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function names($findings) { $names = array_keys($findings); sort($names); return $names; }

check('steamcmd is found', names(hook_audit_script('./steamcmd.sh +login anonymous +app_update 740 validate +quit')) === array('runs_steamcmd'));
check('rsync as a second installer is found', array_keys(hook_audit_script('rsync -a rsync://x/y/ ./')) === array('runs_rsync'));
check('wget and archive extraction and removal are found', names(hook_audit_script("wget https://x/g.tar.gz\ntar -xzf g.tar.gz\nrm -rf old")) === array('downloads_files', 'extracts_archive', 'removes_files'));
check('unzip is found', isset(hook_audit_script('unzip game.zip')['extracts_archive']));
check('an unconditional config overwrite is found', isset(hook_audit_script('cp base.cfg server.cfg')['overwrites_config']) && isset(hook_audit_script('echo x > motd.txt')['overwrites_config']));
check('a guarded config copy is not a finding', hook_audit_script('[ -f server.cfg ] || cp default.cfg server.cfg') === array() && hook_audit_script('cp -n default.cfg server.cfg') === array());
check('harmless scripts and comments are clean', hook_audit_script("chmod +x server\nmkdir -p cfg\n# wget in a comment") === array() && hook_audit_script('') === array() && hook_audit_script(null) === array());
check('line numbers are reported', hook_audit_script("echo a\nwget x")['downloads_files'] === array(2));

$rows = hook_audit_read_dump('tests/fixtures/hooks/hooks.json');
$report = hook_audit_rows($rows);
$where = array_map(function ($i) { return $i['table'] . ':' . $i['id'] . ':' . $i['column']; }, $report);
sort($where);
check('JSON dump: exactly the risky scripts are reported', $where === array('config_mods:2:def_precmd', 'config_mods:3:def_postcmd', 'game_mods:10:precmd', 'game_mods:11:postcmd', 'game_mods:12:postcmd'));

$sql = hook_audit_read_dump('tests/fixtures/hooks/hooks.sql');
check('SQL dump: only the two tables are read, strings and NULL decoded', count($sql['config_mods']) === 2 && count($sql['game_mods']) === 1 && !isset($sql['users'])
	&& $sql['config_mods'][1]['def_precmd'] === null && $sql['config_mods'][0]['def_postcmd'] === 'NULL' && strpos($sql['game_mods'][0]['precmd'], "it's") !== false && strpos($sql['game_mods'][0]['precmd'], "\n") !== false);
$sql_report = hook_audit_rows($sql);
check('SQL dump: findings match', count($sql_report) === 2 && isset($sql_report[0]['findings']['runs_steamcmd']) && isset($sql_report[1]['findings']['downloads_files']));

$text = hook_audit_format($report);
check('the report names rows and findings but never the script text', strpos($text, 'game_mods 10 home 7 precmd') !== false && strpos($text, 'example.invalid') === false && strpos($text, 'old') === false);
check('the report says nothing was changed', strpos($text, 'Nothing was changed') !== false && strpos(hook_audit_format(array()), 'No saved install script') !== false);

// The command line: exit codes, JSON, and no write anywhere.
$cmd = 'php ' . escapeshellarg('tools/audit_install_hooks.php');
$before = md5(file_get_contents('tests/fixtures/hooks/hooks.json') . file_get_contents('tests/fixtures/hooks/hooks.sql'));
exec("$cmd --dump tests/fixtures/hooks/hooks.json --json 2>&1", $out, $code);
check('CLI: JSON output parses and exit is 0', $code === 0 && is_array(json_decode(implode("\n", $out), true)));
exec("$cmd --dump tests/fixtures/hooks/hooks.sql --fail-on-findings 2>&1", $out2, $code2);
check('CLI: --fail-on-findings exits 3 on findings', $code2 === 3);
exec("$cmd --dump tests/fixtures/hooks/missing.json 2>&1", $out3, $code3);
check('CLI: an unreadable dump exits 2', $code3 === 2);
check('CLI: the dump files were not changed', md5(file_get_contents('tests/fixtures/hooks/hooks.json') . file_get_contents('tests/fixtures/hooks/hooks.sql')) === $before);
$source = file_get_contents('tools/audit_install_hooks.php');
preg_match_all('/->query\((["\'])(.*?)\1\)/', $source, $queries);
$only_reads = true;
foreach ($queries[2] as $query) { $only_reads = $only_reads && preg_match('/^(SELECT |SET TRANSACTION READ ONLY)/', $query); }
check('the tool sends only SELECT and a read-only transaction, and writes no file', count($queries[2]) === 2 && $only_reads && strpos($source, 'file_put_contents') === false && strpos($source, 'unlink(') === false && strpos($source, 'fopen(') === false);
exit($fail ? 1 : 0);

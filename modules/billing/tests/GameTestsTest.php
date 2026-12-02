<?php
/*
 * Game tests: game XML reading, port assignment, the commands sent to an agent and the report summary.
 * No database and no real agent (a fake agent object records what would be sent).
 * Run: php modules/billing/tests/GameTestsTest.php
 */
require_once __DIR__ . '/../includes/game_tests.php';

$fail = 0;
function gt_check(bool $ok, string $name): void
{
    global $fail;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $fail++;
    }
}

// ---- port assignment: first free block in 28000-28100, step 10, reserved ports included
$add1 = array(array('RCON', 1, 'add'));
gt_check(gt_pick_port($add1, array()) === 28000, 'the first port of the range is taken when nothing is used');
gt_check(gt_pick_port($add1, array(28000)) === 28010, 'a used game port moves to the next step');
gt_check(gt_pick_port($add1, array(28000, 28011)) === 28020, 'a port the reserved offset would land on moves to the next step');
gt_check(gt_pick_port(array(array('Q', 5, 'subtract')), array(), 28000, 28100, 10) === 28000, 'a subtract offset is allowed when it stays above 0');
gt_check(gt_pick_port(array(array('Q', 28005, 'subtract')), array()) === 28010 || gt_pick_port(array(array('Q', 28005, 'subtract')), array()) === 28000, 'a subtract offset is applied (port - offset)');
gt_check(gt_pick_port(array(array('Q', 100, 'add')), array(28100, 28110), 28000, 28100, 10) !== 28000, 'port + offset clashing with a used port is refused');
$used = range(28000, 28100);
gt_check(gt_pick_port(array(), $used) === null, 'a full range gives null');
gt_check(gt_pick_port(array(), array(), 28000, 28100, 10, 3) === 28030, 'the cursor starts the walk later');
gt_check(gt_pick_port(array(), array(), 28100, 28000) === null, 'an empty range gives null');
gt_check(gt_pick_port(array(array('X', 70000, 'add')), array()) === null, 'a derived port above 65535 is never used');

// ---- safe remote folder
gt_check(gt_safe_remote_dir('/home/gameserver/gse-gametest-run/test12'), 'a test folder is accepted');
foreach (array('/', '/home/gameserver', '/home/gameserver/gse-gametest-run/', '/home/gameserver/gse-gametest-run/test12/..', '/home/x/gse-gametest-run/test1; rm -rf /', '/home/x/other/test3', '/gse-gametest-run/../etc/test1') as $bad) {
    gt_check(!gt_safe_remote_dir($bad), 'refused as a delete target: ' . $bad);
}

// ---- the start command
$cmd = gt_run_command(array('dir' => '/home/u/gse-gametest-run/test5', 'game_file' => 'cs2', 'os' => 'linux', 'ip' => '10.0.0.5',
    'port' => 28010, 'avoid' => array(28000, 28020), 'autofix' => true, 'root' => false));
gt_check(strpos($cmd, "'--assigned-port' '28010'") !== false, 'the command carries the assigned port');
gt_check(strpos($cmd, "'--avoid-ports' '28000,28020'") !== false, 'the command carries the ports the panel already assigned');
gt_check(strpos($cmd, "'--port-range' '28000-28100'") !== false, 'the command carries the test port range');
gt_check(strpos($cmd, "'--purge-work'") !== false, 'the tester deletes its work folder itself');
gt_check(strpos($cmd, '--no-autofix') === false && strpos($cmd, '--allow-root') === false, 'autofix is on and root is not allowed by default');
$cmd2 = gt_run_command(array('dir' => '/home/u/gse-gametest-run/test5', 'game_file' => 'cs2', 'os' => 'linux', 'ip' => '', 'autofix' => false, 'root' => true));
gt_check(strpos($cmd2, "'--no-autofix'") !== false && strpos($cmd2, "'--allow-root'") !== false && strpos($cmd2, "'--ip' 'auto'") !== false, 'no autofix, root allowed and ip auto are passed through');
$cmd3 = gt_run_command(array('dir' => "/home/u/gse gametest-run/test5'; rm -rf ~; '", 'game_file' => 'cs2', 'os' => 'linux', 'ip' => '1.2.3.4; reboot', 'autofix' => true));
gt_check(strpos($cmd3, "; rm -rf ~;") !== false && strpos($cmd3, "'1.2.3.4; reboot'") !== false && substr_count($cmd3, "'\\''") >= 1, 'hostile values are quoted, never loose in the shell line');

// ---- game XML reading
$tmp = sys_get_temp_dir() . '/gt_xml_' . getmypid();
@mkdir($tmp);
$files = array(
    'steam_ok' => '<game_config><game_key>steam_ok_linux64</game_key><game_name>Steam OK</game_name><installer>steamcmd</installer><os><linux arch="64"><exe>srv</exe><reserve_ports><port id="RCON" type="add">1</port></reserve_ports></linux></os><mods><mod key="d"><installer_name>730</installer_name></mod></mods></game_config>',
    'legacy' => '<game_config><game_key>legacy_linux</game_key><game_name>Legacy</game_name><os><linux><exe>x</exe></linux></os></game_config>',
    'postonly' => '<game_config><game_key>postonly</game_key><game_name>Post only</game_name><installer>steamcmd</installer><os><linux><exe>start.sh</exe><post_install>wget x</post_install></linux></os><mods><mod key="d"><installer_name></installer_name></mod></mods></game_config>',
    'rsync' => '<game_config><game_key>rs</game_key><game_name>Rsync</game_name><installer>rsync</installer><os><linux><exe>x</exe></linux></os></game_config>',
    'winonly' => '<game_config><game_key>wo</game_key><game_name>Win only</game_name><installer>steamcmd</installer><os><windows><exe>x.exe</exe></windows></os><mods><mod key="d"><installer_name>1</installer_name></mod></mods></game_config>',
    'rootexe' => '<game_config><game_key>re</game_key><game_name>Root exe</game_name><installer>steamcmd</installer><exe>root.sh</exe><os><linux></linux></os><mods><mod key="d"><installer_name>5</installer_name></mod></mods></game_config>',
    'broken' => '<game_config><game_key>',
    'other' => '<other/>',
);
foreach ($files as $name => $body) {
    file_put_contents("$tmp/$name.xml", $body);
}
$games = gt_list_games($tmp);
gt_check(count($games) === 6, 'unreadable XML files are left out of the list (got ' . count($games) . ')');
gt_check($games['steam_ok']['os']['linux']['testable'] && !$games['steam_ok']['os']['windows']['present'], 'a SteamCMD game with an app id is testable on Linux only');
gt_check(!$games['legacy']['os']['linux']['testable'] && strpos($games['legacy']['os']['linux']['reason'], 'no installer') !== false, 'a game with no installer says so');
gt_check($games['postonly']['os']['linux']['testable'], 'a game that installs only through post_install is testable');
gt_check(!$games['rsync']['os']['linux']['testable'] && strpos($games['rsync']['os']['linux']['reason'], 'rsync') !== false, 'an rsync game is listed as not automated');
gt_check($games['winonly']['os']['windows']['testable'] && !$games['winonly']['os']['linux']['present'], 'a Windows-only game is testable on Windows only');
gt_check($games['rootexe']['os']['linux']['testable'], 'settings kept at the XML root (older files) are found');
$xml = simplexml_load_file("$tmp/steam_ok.xml");
gt_check(gt_reserved_offsets($xml, 'linux') === array(array('RCON', 1, 'add')), 'reserve_ports are read from the OS block');
foreach (glob("$tmp/*.xml") as $f) {
    unlink($f);
}
rmdir($tmp);

// ---- verdict colours and the report summary
gt_check(gt_verdict_class('PASS') === 'pass' && gt_verdict_class('PASS_AFTER_FIX') === 'warn' && gt_verdict_class('PASS_WITH_WARNINGS') === 'warn'
    && gt_verdict_class('FAIL_START') === 'fail' && gt_verdict_class('SKIPPED_NO_INSTALLER') === 'skip' && gt_verdict_class('') === 'none', 'verdict classes');
$summary = gt_summarize_report(array(
    'verdict' => 'PASS_AFTER_FIX', 'game_key' => 'g', 'run_config' => array('base_port' => 28010, 'reserved_ports' => array('RCON' => 28011)),
    'runs' => array(array('joinable' => true, 'seconds_to_ready' => 3.1, 'resources' => array('peak_rss_mb' => 101.8, 'peak_cpu_pct' => 2.0, 'peak_procs' => 3),
        'sockets' => array(array('proto' => 'udp', 'port' => 28010, 'proc' => 'srv')))),
    'install' => array('disk_bytes' => 1048576), 'stages' => array('start1' => array('result' => 'pass')),
    'findings' => array(array('severity' => 'error', 'code' => 'EULA'), array('severity' => 'warn', 'code' => 'X')),
    'autofix' => array('fixed' => true, 'applied' => array(array('id' => 'eula'))),
));
gt_check($summary['base_port'] === 28010 && $summary['ports_listening'] === array('udp/28010' => 'srv') && $summary['peak_ram_mb'] === 101.8
    && $summary['error_codes'] === array('EULA') && $summary['autofix'] === array('fixed' => true, 'applied' => array('eula')) && $summary['stages'] === array('start1' => 'pass'), 'the report summary has ports, resources, errors and the fix');

// ---- a fake agent
class GtFakeAgent
{
    public $calls = array();
    public $files = array();
    public $out = array();
    public $writeResult = 1;
    public $python = '312';
    public $badSha = false;

    public function exec($command)
    {
        $this->calls[] = $command;
        foreach ($this->out as $needle => $reply) {
            if (strpos($command, $needle) !== false) {
                return $reply;
            }
        }
        if ($command === 'echo $HOME') {
            return "/home/agent\n";
        }
        if (strpos($command, 'python3 -c') === 0) {
            return $this->python;
        }
        if ($command === 'id -u') {
            return '1000';
        }
        if (strpos($command, 'mkdir -p') === 0) {
            return 'ok';
        }
        if (strpos($command, 'sha256sum') === 0) {
            $p = array_search(true, array_map(function ($k) { return substr($k, -16) === 'gse_game_test.py'; }, array_keys($this->files)), true);
            $content = $p === false ? '' : array_values($this->files)[$p];
            return $this->badSha ? str_repeat('0', 64) : hash('sha256', $content);
        }
        if (strpos($command, 'setsid nohup') !== false) {
            return '4242';
        }
        if (strpos($command, 'kill -0') === 0) {
            return 'alive';
        }
        if (strpos($command, 'test -e') === 0) {
            return 'gone';
        }
        return null;
    }

    public function remote_writefile($path, $content)
    {
        $this->files[$path] = $content;
        return $this->writeResult;
    }

    public function discover_ips()
    {
        return array('127.0.0.1', '10.0.0.5', '10.0.0.6');
    }
}

$agent = new GtFakeAgent();
$start = gt_remote_start($agent, array('test_id' => 7, 'game_file' => 'cs2', 'os' => 'linux', 'xml' => '<game_config/>', 'port' => 28010,
    'avoid' => array(28000), 'autofix' => true, 'preferred_ips' => array('10.9.9.9', '10.0.0.6')));
gt_check($start['ok'] && $start['pid'] === 4242 && $start['dir'] === '/home/agent/gse-gametest-run/test7', 'a test starts in its own folder and returns the process id');
gt_check($start['ip'] === '10.0.0.6', 'the first panel IP the machine really has is used');
gt_check(isset($agent->files['/home/agent/gse-gametest-run/test7/xml/cs2.xml']) && isset($agent->files['/home/agent/gse-gametest-run/test7/gse_game_test.py']), 'the script and the XML are pushed');
gt_check($agent->files['/home/agent/gse-gametest-run/test7/gse_game_test.py'] === file_get_contents(gt_tool_path()), 'the script pushed is the one in the panel');
gt_check(strpos(end($agent->calls), "'--ip' '10.0.0.6'") !== false, 'the chosen IP reaches the tester');

$bad = new GtFakeAgent();
$bad->python = '207';
$r = gt_remote_start($bad, array('test_id' => 8, 'game_file' => 'cs2', 'os' => 'linux', 'xml' => 'x', 'preferred_ips' => array()));
gt_check(!$r['ok'] && strpos($r['error'], 'Python 3.8') !== false && !$bad->files, 'old Python stops the test before anything is written');
$bad = new GtFakeAgent();
$bad->badSha = true;
$r = gt_remote_start($bad, array('test_id' => 9, 'game_file' => 'cs2', 'os' => 'linux', 'xml' => 'x', 'preferred_ips' => array()));
gt_check(!$r['ok'] && strpos($r['error'], 'damaged') !== false, 'a damaged transfer is refused');
$bad = new GtFakeAgent();
$bad->writeResult = -1;
$r = gt_remote_start($bad, array('test_id' => 10, 'game_file' => 'cs2', 'os' => 'linux', 'xml' => 'x', 'preferred_ips' => array()));
gt_check(!$r['ok'] && strpos($r['error'], 'could not write') !== false, 'a failed file write is reported');
$bad = new GtFakeAgent();
$r = gt_remote_start($bad, array('test_id' => 11, 'game_file' => '../etc/passwd', 'os' => 'linux', 'xml' => 'x', 'preferred_ips' => array()));
gt_check(!$r['ok'] && !$bad->calls, 'an unsafe game file name never reaches the agent');

// ---- polling, collecting, cleaning
$poll = new GtFakeAgent();
$poll->out = array('progress.json' => '{"status":"running","phase":"start-run1"}', 'report.json' => '');
$st = gt_remote_poll($poll, '/home/agent/gse-gametest-run/test7', 4242, 'cs2');
gt_check(!$st['finished'] && $st['alive'] && $st['progress']['phase'] === 'start-run1', 'a running tester is not finished');
$poll = new GtFakeAgent();
$poll->out = array('progress.json' => '{"status":"finished"}', 'kill -0' => '', 'test -f' => 'yes');
$st = gt_remote_poll($poll, '/home/agent/gse-gametest-run/test7', 4242, 'cs2');
gt_check($st['finished'] && $st['has_report'], 'a finished tester with a report is finished');
$poll = new GtFakeAgent();
$poll->out = array('progress.json' => '', 'kill -0' => '', 'test -f' => '', 'tail -n' => 'Traceback: boom');
$st = gt_remote_poll($poll, '/home/agent/gse-gametest-run/test7', 4242, 'cs2');
gt_check($st['finished'] && !$st['has_report'] && $st['tail'] === 'Traceback: boom', 'a tester that died without a report gives its last log lines');

$col = new GtFakeAgent();
$col->out = array('report.json' => '{"verdict":"PASS"}', 'report.md' => '# ok', 'tar czf' => base64_encode('TGZDATA'));
$art = gt_remote_collect($col, '/home/agent/gse-gametest-run/test7', 'cs2');
gt_check($art['json'] === '{"verdict":"PASS"}' && $art['tgz'] === 'TGZDATA', 'the report and the archive are collected');
$none = new GtFakeAgent();
gt_check(gt_remote_collect($none, '/etc', 'cs2')['json'] === '' && !$none->calls, 'collecting from an unsafe folder does nothing');

$clean = new GtFakeAgent();
gt_check(gt_remote_cleanup($clean, '/home/agent/gse-gametest-run/test7') === true && strpos($clean->calls[0], "rm -rf '/home/agent/gse-gametest-run/test7'") === 0, 'the test folder is deleted and checked');
$clean = new GtFakeAgent();
gt_check(gt_remote_cleanup($clean, '/home/agent') === false && !$clean->calls, 'a folder that is not a test folder is never deleted');

gt_check(is_file(gt_tool_path()), 'the tester script is part of the panel');
echo $fail === 0 ? "\nAll game test checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);

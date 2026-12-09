<?php
/**
 * Game tests (Billing > Hardware > Game tests).
 *
 * Installs, starts, stops, restarts and uninstalls a game from its XML on a chosen agent, with the standalone
 * tester tools/game-tester/gse_game_test.py, and keeps the report. The tester runs ON the agent machine (the panel
 * pushes the script and the XML through the agent's own calls, starts it detached, polls its progress file, then
 * collects the report and deletes everything it put there).
 *
 * Rules this file follows:
 *  - One test at a time per agent. Different agents run side by side.
 *  - The game port is assigned the way the panel assigns ports: from the range 28000-28100 in steps of 10, skipping
 *    ports the panel database already gave to a game home on that IP, ports of other tests, and any port the game's
 *    <reserve_ports> offsets would land on. The tester checks the same ports are really free on the machine.
 *  - Everything on the agent lives in <agent user's home>/gse-gametest-run/test<id> and nothing outside it is deleted.
 *
 * The functions that talk to an agent take the RemoteLibrary object as a parameter (exec, remote_writefile and
 * discover_ips are the only calls used), so tests can pass a fake. The database functions are thin.
 */

const GT_PORT_START = 28000;
const GT_PORT_END = 28100;
const GT_PORT_STEP = 10;
const GT_RUN_DIR = 'gse-gametest-run';
const GT_MAX_MINUTES = 60;    // hard limit for one test, install to uninstall
const GT_STALL_MINUTES = 10;  // a test is stopped when nothing in its folder changed for this long
const GT_ARTIFACT_LIMIT = 8000000;

// --------------------------------------------------------------------------- paths

function gt_tool_path(): string
{
    return __DIR__ . '/../tools/game-tester/gse_game_test.py';
}

function gt_xml_dir(): string
{
    return dirname(__DIR__, 3) . '/modules/config_games/server_configs';
}

function gt_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// --------------------------------------------------------------------------- game XML

/** The XML element holding one OS's settings, or null when the game has no section for it. */
function gt_os_block(SimpleXMLElement $xml, string $os): ?SimpleXMLElement
{
    if (!isset($xml->os)) {
        return null;
    }
    foreach ($xml->os->children() as $child) {
        if (strtolower($child->getName()) === $os) {
            return $child;
        }
    }
    return null;
}

/** First non-empty text of a tag, looking in the OS block and then at the XML root (older files keep settings there). */
function gt_setting(SimpleXMLElement $xml, ?SimpleXMLElement $block, string $tag): string
{
    foreach (array($block, $xml) as $scope) {
        if ($scope !== null && isset($scope->$tag) && trim((string)$scope->$tag) !== '') {
            return trim((string)$scope->$tag);
        }
    }
    return '';
}

/** <reserve_ports> as a list of array(id, offset, type), read from the OS block, else from the root. */
function gt_reserved_offsets(SimpleXMLElement $xml, string $os): array
{
    $block = gt_os_block($xml, $os);
    $list = array();
    foreach (array($block, $xml) as $scope) {
        if ($scope === null || !isset($scope->reserve_ports->port)) {
            continue;
        }
        foreach ($scope->reserve_ports->port as $port) {
            $text = trim((string)$port);
            if ((string)$port['id'] !== '' && preg_match('/^-?\d+$/', $text)) {
                $list[] = array((string)$port['id'], (int)$text, (string)$port['type'] === 'subtract' ? 'subtract' : 'add');
            }
        }
        if ($list) {
            break;
        }
    }
    return $list;
}

/** What the tester can do with this game on one OS: array(present, testable, reason). */
function gt_os_support(SimpleXMLElement $xml, string $os): array
{
    $block = gt_os_block($xml, $os);
    if ($block === null) {
        return array('present' => false, 'testable' => false, 'reason' => 'no ' . $os . ' section in the XML');
    }
    $installer = gt_setting($xml, $block, 'installer');
    if (gt_setting($xml, $block, 'exe') === '') {
        return array('present' => true, 'testable' => false, 'reason' => 'the XML has no <exe>');
    }
    if ($installer === '') {
        return array('present' => true, 'testable' => false, 'reason' => 'the XML defines no installer');
    }
    if ($installer !== 'steamcmd') {
        return array('present' => true, 'testable' => false, 'reason' => 'installer "' . $installer . '" is a panel setting, not automated');
    }
    $appId = '';
    foreach ($xml->xpath('//mod') ?: array() as $mod) {
        $appId = trim((string)$mod->installer_name);
        break;
    }
    $post = gt_setting($xml, $block, 'post_install');
    if ($appId === '' && $post === '') {
        return array('present' => true, 'testable' => false, 'reason' => 'no Steam app id and no <post_install> to install from');
    }
    return array('present' => true, 'testable' => true, 'reason' => '');
}

/** One game XML file as array(key, name, file, os => array(linux => ..., windows => ...)) or null when it does not parse. */
function gt_game_info(string $file): ?array
{
    $prev = libxml_use_internal_errors(true);
    $xml = simplexml_load_file($file);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$xml instanceof SimpleXMLElement || $xml->getName() !== 'game_config') {
        return null;
    }
    $key = trim((string)$xml->game_key);
    if ($key === '') {
        return null;
    }
    return array(
        'key' => $key,
        'file' => basename($file, '.xml'),
        'name' => trim((string)$xml->game_name) ?: $key,
        'os' => array('linux' => gt_os_support($xml, 'linux'), 'windows' => gt_os_support($xml, 'windows')),
    );
}

/** Every game XML in the folder, by name. */
function gt_list_games(?string $dir = null): array
{
    $games = array();
    foreach (glob(rtrim($dir ?? gt_xml_dir(), '/') . '/*.xml') ?: array() as $file) {
        $info = gt_game_info($file);
        if ($info !== null) {
            $games[$info['file']] = $info;
        }
    }
    uasort($games, function ($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });
    return $games;
}

// --------------------------------------------------------------------------- port assignment

/**
 * The game port for a test, assigned like the panel does: walk the range in steps, take the first port where the game
 * port and every <reserve_ports> port derived from it (port + offset, or port - offset for "subtract") is unused.
 * $cursor lets a retry start after the previous pick. Returns null when the range has no room.
 */
function gt_pick_port(array $offsets, array $used, int $start = GT_PORT_START, int $end = GT_PORT_END, int $step = GT_PORT_STEP, int $cursor = 0): ?int
{
    $step = max(1, $step);
    $candidates = $start <= $end ? range($start, $end, $step) : array();
    if (!$candidates) {
        return null;
    }
    $usedSet = array_flip(array_map('intval', $used));
    $cursor = $cursor % count($candidates);
    $ordered = array_merge(array_slice($candidates, $cursor), array_slice($candidates, 0, $cursor));
    foreach ($ordered as $base) {
        $ports = array($base);
        foreach ($offsets as $o) {
            $ports[] = $base + ($o[2] === 'subtract' ? -$o[1] : $o[1]);
        }
        $clash = false;
        foreach ($ports as $p) {
            if ($p < 1 || $p > 65535 || isset($usedSet[$p])) {
                $clash = true;
                break;
            }
        }
        if (!$clash) {
            return $base;
        }
    }
    return null;
}

// --------------------------------------------------------------------------- remote work (no database)

/** Shell-quote one value for the agent's shell. */
function gt_q(string $value): string
{
    return escapeshellarg($value);
}

function gt_remote_dir(string $home, int $testId): string
{
    return rtrim($home, '/') . '/' . GT_RUN_DIR . '/test' . $testId;
}

/** True only for a path this feature created. Anything else is never deleted. */
function gt_safe_remote_dir(string $dir): bool
{
    return (bool)preg_match('~^/[A-Za-z0-9_./-]*/' . preg_quote(GT_RUN_DIR, '~') . '/test\d+$~', $dir) && strpos($dir, '..') === false;
}

/** exec() on the agent, always a string ('' when the call returned nothing). */
function gt_exec($remote, string $command): string
{
    $out = $remote->exec($command);
    return $out === null ? '' : trim((string)$out);
}

/**
 * The Steam account the panel uses for SteamCMD installs (Settings > Steam user / password / Steam Guard code).
 * Same source the game manager hands to the agents. Empty array when none is set. Never log or store the result.
 */
function gt_steam_account(mysqli $db, string $prefix): array
{
    $out = array();
    $res = $db->query("SELECT setting, value FROM `{$prefix}settings` WHERE setting IN ('steam_user','steam_pass','steam_guard')");
    while ($res && ($row = $res->fetch_assoc())) {
        $v = (string)$row['value'];
        $out[$row['setting']] = function_exists('strip_real_escape_string') ? (string)strip_real_escape_string($v) : $v;
    }
    if (empty($out['steam_user']) || strtolower((string)$out['steam_user']) === 'anonymous' || empty($out['steam_pass'])) {
        return array();
    }
    return array('user' => (string)$out['steam_user'], 'pass' => (string)$out['steam_pass'], 'guard' => (string)($out['steam_guard'] ?? ''));
}

/** The command that starts the tester detached and prints its process id. */
function gt_run_command(array $o): string
{
    $dir = $o['dir'];
    $args = array(
        '--xml', $dir . '/xml/' . $o['game_file'] . '.xml',
        '--os', $o['os'],
        '--work-dir', $dir . '/work',
        '--report-dir', $dir . '/reports',
        '--progress-file', $dir . '/progress.json',
        '--ip', $o['ip'] !== '' ? $o['ip'] : 'auto',
        '--port-range', GT_PORT_START . '-' . GT_PORT_END,
        '--port-increment', (string)GT_PORT_STEP,
        '--purge-work',
    );
    if (!empty($o['port'])) {
        $args[] = '--assigned-port';
        $args[] = (string)(int)$o['port'];
    }
    if (!empty($o['avoid'])) {
        $args[] = '--avoid-ports';
        $args[] = implode(',', array_map('intval', $o['avoid']));
    }
    if (empty($o['autofix'])) {
        $args[] = '--no-autofix';
    }
    if (!empty($o['root'])) {
        $args[] = '--allow-root';
    }
    if (!empty($o['steam_cred'])) {
        // The Steam account of the panel's settings, in a private file the tester deletes as soon as it has read it.
        $args[] = '--steam-cred-file';
        $args[] = $dir . '/steam.cred';
        $args[] = '--delete-steam-cred-file';
    }
    if (!empty($o['steamcmd'])) {
        $args[] = '--steamcmd';
        $args[] = $o['steamcmd'];
    }
    $quoted = implode(' ', array_map('gt_q', $args));
    return 'cd ' . gt_q($dir) . ' && (setsid nohup python3 -I gse_game_test.py ' . $quoted
        . ' > run.log 2>&1 < /dev/null & echo $! > pid; cat pid)';
}

/**
 * Push the tester and the game XML to the agent and start it. Returns array(ok, dir, pid, ip, error, steps).
 * $opts: test_id, game_file, os, xml (text), port, avoid (ports), autofix, preferred_ips (the IPs the panel has for the agent).
 */
function gt_remote_start($remote, array $opts): array
{
    $steps = array();
    $fail = function (string $why) use (&$steps) {
        return array('ok' => false, 'dir' => '', 'pid' => 0, 'ip' => '', 'error' => $why, 'steps' => $steps);
    };
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', (string)$opts['game_file'])) {
        return $fail('unsafe game file name');
    }
    $home = gt_exec($remote, 'echo $HOME');
    if ($home === '' || $home[0] !== '/') {
        return $fail('the agent did not report its user home folder, so there is nowhere to put the test');
    }
    $steps[] = 'agent home ' . $home;
    $py = (int)gt_exec($remote, 'python3 -c "import sys;print(sys.version_info[0]*100+sys.version_info[1])" 2>&1');
    if ($py < 308) {
        return $fail('Python 3.8 or newer (python3) is required on the agent machine and was not found');
    }
    $steps[] = 'python3 ok';
    $uid = gt_exec($remote, 'id -u');
    $dir = gt_remote_dir($home, (int)$opts['test_id']);
    if (!gt_safe_remote_dir($dir)) {
        return $fail('refusing an unsafe test folder ' . $dir);
    }
    if (gt_exec($remote, 'mkdir -p ' . gt_q($dir . '/xml') . ' && echo ok') !== 'ok') {
        return $fail('could not create ' . $dir . ' on the agent');
    }
    $script = (string)@file_get_contents(gt_tool_path());
    if ($script === '') {
        return $fail('the tester script is missing from the panel (modules/billing/tools/game-tester)');
    }
    $files = array($dir . '/gse_game_test.py' => $script, $dir . '/xml/' . $opts['game_file'] . '.xml' => (string)$opts['xml']);
    foreach ($files as $path => $content) {
        if ($remote->remote_writefile($path, $content) !== 1) {
            return $fail('could not write ' . basename($path) . ' to the agent');
        }
    }
    $remoteSha = strtolower(substr(gt_exec($remote, 'sha256sum ' . gt_q($dir . '/gse_game_test.py') . ' 2>/dev/null | cut -d" " -f1'), 0, 64));
    if ($remoteSha !== '' && $remoteSha !== hash('sha256', $script)) {
        return $fail('the tester arrived on the agent damaged (checksum differs)');
    }
    $steps[] = 'files pushed' . ($remoteSha === '' ? ' (no checksum tool on the agent)' : ' and verified');
    // The IP the game binds to: the first panel IP the machine really has, else its first non-loopback address.
    $local = array_values(array_filter(array_map('trim', (array)$remote->discover_ips())));
    $ip = '';
    foreach ((array)($opts['preferred_ips'] ?? array()) as $candidate) {
        if (in_array($candidate, $local, true)) {
            $ip = $candidate;
            break;
        }
    }
    if ($ip === '') {
        foreach ($local as $candidate) {
            if (strpos($candidate, '127.') !== 0) {
                $ip = $candidate;
                break;
            }
        }
    }
    $steps[] = 'ip ' . ($ip ?: 'auto');
    $steamcmd = '';
    if ($opts['os'] === 'linux') {
        // The agent's own SteamCMD (the one the panel's installs use) keeps a cached Steam Guard login for the account.
        $steamcmd = gt_exec($remote, 'find "$HOME" -maxdepth 3 -name steamcmd.sh -path "*/steamcmd/*" 2>/dev/null | head -n 1');
        if ($steamcmd === '' || $steamcmd[0] !== '/' || !preg_match('#^[A-Za-z0-9_./ -]+$#', $steamcmd)) {
            $steamcmd = '';
        }
        $steps[] = $steamcmd !== '' ? 'agent steamcmd ' . $steamcmd : 'no agent steamcmd found, the tester downloads its own';
    }
    $steamCred = false;
    $acct = (array)($opts['steam'] ?? array());
    if (!empty($acct['user']) && !empty($acct['pass'])) {
        $credPath = $dir . '/steam.cred';
        // Create it private first, then write the account in: it is never readable by other users.
        if (gt_exec($remote, '(umask 077; : > ' . gt_q($credPath) . ') && chmod 600 ' . gt_q($credPath) . ' && echo ok') !== 'ok'
            || $remote->remote_writefile($credPath, $acct['user'] . "\n" . $acct['pass'] . "\n" . ($acct['guard'] ?? '') . "\n") !== 1) {
            return $fail('could not hand the Steam account to the tester on the agent');
        }
        $steamCred = true;
        $steps[] = 'panel Steam account handed over (private file, deleted by the tester after reading)';
    }
    $cmd = gt_run_command(array('dir' => $dir, 'game_file' => $opts['game_file'], 'os' => $opts['os'], 'ip' => $ip,
        'port' => $opts['port'] ?? 0, 'avoid' => $opts['avoid'] ?? array(), 'autofix' => !empty($opts['autofix']), 'root' => $uid === '0',
        'steam_cred' => $steamCred, 'steamcmd' => $steamcmd));
    $pid = (int)gt_exec($remote, $cmd);
    if ($pid < 2) {
        return $fail('the tester did not start');
    }
    $steps[] = 'started pid ' . $pid;
    return array('ok' => true, 'dir' => $dir, 'pid' => $pid, 'ip' => $ip, 'error' => '', 'steps' => $steps);
}

/** @return array(finished, alive, progress, tail) */
function gt_remote_poll($remote, string $dir, int $pid, string $gameFile): array
{
    if (!gt_safe_remote_dir($dir)) {
        return array('finished' => true, 'alive' => false, 'progress' => array(), 'tail' => 'unsafe folder', 'has_report' => false);
    }
    $progress = gt_parse_progress(gt_exec($remote, 'cat ' . gt_q($dir . '/progress.json') . ' 2>/dev/null'));
    // "alive" / "dead" are both answers the agent has to give. An empty or odd answer means the agent did not reply
    // (busy, timed out), and that is never taken as "the tester died": ask again, and treat a second silence as alive
    // (the time limit and the stall rule still stop a test that is really stuck).
    $alive = false;
    if ($pid > 1) {
        $probe = 'if kill -0 ' . (int)$pid . ' 2>/dev/null; then echo alive; else echo dead; fi';
        $ans = gt_exec($remote, $probe);
        if ($ans !== 'alive' && $ans !== 'dead') {
            usleep(1500000);
            $ans = gt_exec($remote, $probe);
        }
        $alive = $ans !== 'dead';
    }
    $hasReport = gt_exec($remote, 'test -f ' . gt_q($dir . '/reports/' . $gameFile . '/report.json') . ' && echo yes') === 'yes';
    $done = in_array($progress['status'] ?? '', array('finished', 'aborted'), true) || !$alive;
    $tail = $done && !$hasReport ? gt_exec($remote, 'tail -n 15 ' . gt_q($dir . '/run.log') . ' 2>/dev/null') : '';
    // seconds since anything in the test folder (logs, downloaded game files, reports) was last written
    $idle = 0;
    if (!$done) {
        $newest = (int)gt_exec($remote, 'find ' . gt_q($dir) . ' -type f -printf "%T@\\n" 2>/dev/null | sort -n | tail -n 1 | cut -d. -f1');
        $now = (int)gt_exec($remote, 'date +%s');
        if ($newest > 0 && $now > 0) {
            $idle = max(0, $now - $newest);
        }
    }
    return array('finished' => $done, 'alive' => $alive, 'progress' => $progress, 'tail' => $tail, 'has_report' => $hasReport, 'idle' => $idle);
}

/** Read the report files the tester wrote. Returns array(md, json, diff, fixed_xml, tgz, truncated). */
function gt_remote_collect($remote, string $dir, string $gameFile): array
{
    $out = array('md' => '', 'json' => '', 'diff' => '', 'fixed_xml' => '', 'tgz' => '', 'truncated' => false);
    if (!gt_safe_remote_dir($dir)) {
        return $out;
    }
    $rep = $dir . '/reports/' . $gameFile;
    $cat = function (string $name) use ($remote, $rep) {
        return (string)$remote->exec('head -c 3000000 ' . gt_q($rep . '/' . $name) . ' 2>/dev/null');
    };
    $out['md'] = $cat('report.md');
    $out['json'] = $cat('report.json');
    $out['diff'] = $cat('game.xml.diff');
    $out['fixed_xml'] = $cat('game.fixed.xml');
    // Console logs and game logs travel as one archive. A file over 1.2 MB is cut to its last 1 MB first (the end of a
    // log is the part worth reading), and the whole archive is capped.
    $b64 = gt_exec($remote, 'cd ' . gt_q($dir . '/reports') . ' && find ' . gt_q($gameFile) . ' -type f -size +1200k -exec sh -c \'tail -c 1000000 "$1" > "$1.cut" && mv "$1.cut" "$1"\' _ {} \\; 2>/dev/null;'
        . ' find ' . gt_q($gameFile) . ' -type f -print0 2>/dev/null'
        . ' | tar czf - --null -T - 2>/dev/null | base64 -w0 | head -c ' . (int)(GT_ARTIFACT_LIMIT * 1.4));
    $bin = $b64 === '' ? '' : (string)base64_decode($b64, true);
    if ($bin !== '' && strlen($bin) <= GT_ARTIFACT_LIMIT) {
        $out['tgz'] = $bin;
    } elseif ($b64 !== '') {
        $out['truncated'] = true;
    }
    return $out;
}

/** Delete the test folder on the agent. Returns true when it is gone. */
function gt_remote_cleanup($remote, string $dir): bool
{
    if (!gt_safe_remote_dir($dir)) {
        return false;
    }
    gt_exec($remote, 'rm -rf ' . gt_q($dir));
    return gt_exec($remote, 'test -e ' . gt_q($dir) . ' && echo still || echo gone') === 'gone';
}

/** Stop a running tester (it kills its game and uninstalls on SIGTERM) and wait briefly. */
function gt_remote_stop($remote, int $pid, string $dir = ''): void
{
    if ($pid > 1) {
        gt_exec($remote, 'kill -TERM ' . (int)$pid . ' 2>/dev/null; sleep 5; kill -KILL ' . (int)$pid . ' 2>/dev/null; echo done');
    }
    // also whatever the test started inside its folder (game server, steamcmd) so it cannot block the next test
    if ($dir !== '' && gt_safe_remote_dir($dir)) {
        $pat = gt_kill_pattern($dir);
        gt_exec($remote, 'pkill -TERM -f ' . gt_q($pat) . ' 2>/dev/null; sleep 3; pkill -KILL -f ' . gt_q($pat) . ' 2>/dev/null; screen -wipe >/dev/null 2>&1; echo done');
    }
}

/**
 * Regex (for pkill -f) for processes whose command line names this test folder. The last character sits in a bracket
 * so the pattern does not match the pkill command that carries it, and test33 never matches test330.
 */
function gt_kill_pattern(string $dir): string
{
    $dir = rtrim($dir, '/');
    return substr($dir, 0, -1) . '[' . substr($dir, -1) . ']([^0-9]|$)';
}

// --------------------------------------------------------------------------- report reading

function gt_parse_progress(string $json): array
{
    $data = json_decode($json, true);
    return is_array($data) ? $data : array();
}

/** A short, flat summary of a report.json for the runs table and for AI scans. */
function gt_summarize_report(array $r): array
{
    $run = $r['runs'][0] ?? array();
    $res = $run['resources'] ?? array();
    $ports = array();
    foreach (($run['sockets'] ?? array()) as $s) {
        $ports[$s['proto'] . '/' . $s['port']] = $s['proc'] ?? '';
    }
    $errors = array();
    foreach (($r['findings'] ?? array()) as $f) {
        if (($f['severity'] ?? '') === 'error') {
            $errors[$f['code']] = true;
        }
    }
    $rc = $r['run_config'] ?? array();
    $stages = array();
    foreach (($r['stages'] ?? array()) as $name => $st) {
        $stages[$name] = $st['result'] ?? '';
    }
    return array(
        'verdict' => (string)($r['verdict'] ?? ''),
        'game_key' => (string)($r['game_key'] ?? ''),
        'base_port' => $rc['base_port'] ?? null,
        'reserved_ports' => $rc['reserved_ports'] ?? array(),
        'ports_listening' => $ports,
        'joinable' => $run['joinable'] ?? null,
        'seconds_to_ready' => $run['seconds_to_ready'] ?? null,
        'peak_ram_mb' => $res['peak_rss_mb'] ?? null,
        'peak_cpu_pct' => $res['peak_cpu_pct'] ?? null,
        'peak_processes' => $res['peak_procs'] ?? null,
        'disk_bytes' => $r['install']['disk_bytes'] ?? null,
        'stages' => $stages,
        'error_codes' => array_keys($errors),
        'stop_reason' => (string)($r['stop_reason'] ?? ''),
        'autofix' => isset($r['autofix']) ? array(
            'fixed' => !empty($r['autofix']['fixed']),
            'applied' => array_map(function ($f) { return $f['id']; }, $r['autofix']['applied'] ?? array()),
        ) : null,
    );
}

/** pass, warn, fail, skip or none, for the colour of a verdict. */
function gt_verdict_class(string $verdict): string
{
    if ($verdict === '') {
        return 'none';
    }
    if (strpos($verdict, 'PASS_WITH_WARNINGS') === 0 || $verdict === 'PASS_AFTER_FIX') {
        return 'warn';
    }
    foreach (array('PASS' => 'pass', 'FAIL' => 'fail', 'SKIPPED' => 'skip') as $prefix => $class) {
        if (strpos($verdict, $prefix) === 0) {
            return $class;
        }
    }
    return 'none';
}

// --------------------------------------------------------------------------- database

function gt_table(string $prefix): string
{
    return '`' . $prefix . 'billing_game_tests`';
}

function gt_install_sql(string $prefix): array
{
    return array("CREATE TABLE IF NOT EXISTS " . gt_table($prefix) . " (
        `test_id` INT(11) NOT NULL AUTO_INCREMENT,
        `batch_id` VARCHAR(24) NOT NULL DEFAULT '',
        `game_file` VARCHAR(120) NOT NULL,
        `game_name` VARCHAR(160) NOT NULL DEFAULT '',
        `agent_id` INT(11) NOT NULL,
        `agent_name` VARCHAR(100) NOT NULL DEFAULT '',
        `os` VARCHAR(10) NOT NULL DEFAULT 'linux',
        `status` VARCHAR(12) NOT NULL DEFAULT 'queued',
        `phase` VARCHAR(60) NOT NULL DEFAULT '',
        `verdict` VARCHAR(60) NOT NULL DEFAULT '',
        `autofix` TINYINT(1) NOT NULL DEFAULT 1,
        `assigned_port` INT(11) NULL,
        `agent_ip` VARCHAR(64) NOT NULL DEFAULT '',
        `remote_dir` VARCHAR(255) NOT NULL DEFAULT '',
        `remote_pid` INT(11) NOT NULL DEFAULT 0,
        `cleaned` TINYINT(1) NOT NULL DEFAULT 0,
        `summary_json` MEDIUMTEXT NULL,
        `report_md` MEDIUMTEXT NULL,
        `report_json` MEDIUMTEXT NULL,
        `xml_diff` MEDIUMTEXT NULL,
        `fixed_xml` MEDIUMTEXT NULL,
        `artifact_tgz` MEDIUMBLOB NULL,
        `error` TEXT NULL,
        `created_by` VARCHAR(100) NOT NULL DEFAULT '',
        `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `started_at` DATETIME NULL,
        `finished_at` DATETIME NULL,
        PRIMARY KEY (`test_id`),
        KEY `agent_status` (`agent_id`, `status`),
        KEY `batch` (`batch_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/** Creates the table when it is missing. Returns '' on success, otherwise the error text. */
function gt_ensure_table(mysqli $db, string $prefix): string
{
    try {
        foreach (gt_install_sql($prefix) as $sql) {
            $db->query($sql);
        }
    } catch (Throwable $e) {
        return $e->getMessage();
    }
    return '';
}

/** Enabled agents with their OS and IPs: array of array(id, name, os, ip, ips). */
function gt_agents(mysqli $db, string $prefix): array
{
    $agents = array();
    $res = $db->query("SELECT remote_server_id, remote_server_name, agent_ip, server_os FROM `{$prefix}remote_servers` WHERE enabled = 1 ORDER BY remote_server_name");
    while ($res && ($row = $res->fetch_assoc())) {
        $agents[(int)$row['remote_server_id']] = array('id' => (int)$row['remote_server_id'], 'name' => $row['remote_server_name'],
            'os' => $row['server_os'], 'ip' => $row['agent_ip'], 'ips' => array());
    }
    $res = $db->query("SELECT remote_server_id, ip FROM `{$prefix}remote_server_ips` ORDER BY ip_id");
    while ($res && ($row = $res->fetch_assoc())) {
        if (isset($agents[(int)$row['remote_server_id']])) {
            $agents[(int)$row['remote_server_id']]['ips'][] = $row['ip'];
        }
    }
    return $agents;
}

function gt_agent_row(mysqli $db, string $prefix, int $agentId): ?array
{
    $stmt = $db->prepare("SELECT remote_server_id, remote_server_name, agent_ip, agent_port, encryption_key, timeout, server_os FROM `{$prefix}remote_servers` WHERE remote_server_id = ?");
    $stmt->bind_param('i', $agentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ?: null;
}

/** Ports the panel already gave to game homes on the agent's IPs, plus ports of tests still queued or running there. */
function gt_used_ports(mysqli $db, string $prefix, int $agentId): array
{
    $used = array();
    $stmt = $db->prepare("SELECT p.port FROM `{$prefix}home_ip_ports` p JOIN `{$prefix}remote_server_ips` i ON i.ip_id = p.ip_id WHERE i.remote_server_id = ?");
    $stmt->bind_param('i', $agentId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $used[] = (int)$row['port'];
    }
    $stmt = $db->prepare("SELECT assigned_port FROM " . gt_table($prefix) . " WHERE agent_id = ? AND status IN ('running','collecting') AND assigned_port IS NOT NULL");
    $stmt->bind_param('i', $agentId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $used[] = (int)$row['assigned_port'];
    }
    return $used;
}

/**
 * Queue one test per selected game and agent. A game is skipped for an agent when its XML has nothing the tester can use
 * for that agent's OS. Returns array(queued => n, skipped => list of "game on agent: why").
 */
/**
 * Use the panel's time zone setting for every stored and compared time. The web pages already run in it; a command-line
 * run (cron) starts in UTC, which made a test look hours older than it was and stopped it as "ran longer than 120 minutes".
 */
function gt_use_panel_timezone(mysqli $db, string $prefix): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $res = $db->query("SELECT value FROM `{$prefix}settings` WHERE setting = 'time_zone'");
    $row = $res ? $res->fetch_assoc() : null;
    $tz = trim((string)($row['value'] ?? ''));
    if ($tz !== '') {
        @date_default_timezone_set($tz);
    }
}

function gt_queue(mysqli $db, string $prefix, array $gameFiles, array $agentIds, bool $autofix, string $user): array
{
    gt_use_panel_timezone($db, $prefix);
    $games = gt_list_games();
    $agents = gt_agents($db, $prefix);
    $batch = date('ymdHis') . substr(bin2hex(random_bytes(2)), 0, 4);
    $queued = 0;
    $skipped = array();
    $stmt = $db->prepare("INSERT INTO " . gt_table($prefix) . " (batch_id, game_file, game_name, agent_id, agent_name, os, autofix, created_by) VALUES (?,?,?,?,?,?,?,?)");
    foreach ($agentIds as $agentId) {
        $agent = $agents[(int)$agentId] ?? null;
        if ($agent === null || !in_array($agent['os'], array('linux', 'windows'), true)) {
            $skipped[] = 'agent ' . (int)$agentId . ': unknown, disabled or OS not set to linux or windows';
            continue;
        }
        foreach ($gameFiles as $file) {
            $game = $games[$file] ?? null;
            if ($game === null) {
                $skipped[] = $file . ': no such game XML';
                continue;
            }
            $support = $game['os'][$agent['os']];
            if (!$support['testable']) {
                $skipped[] = $game['name'] . ' on ' . $agent['name'] . ': ' . $support['reason'];
                continue;
            }
            $fix = $autofix ? 1 : 0;
            $aid = (int)$agentId;
            $stmt->bind_param('sssissis', $batch, $game['file'], $game['name'], $aid, $agent['name'], $agent['os'], $fix, $user);
            $stmt->execute();
            $queued++;
        }
    }
    return array('queued' => $queued, 'skipped' => $skipped);
}

function gt_set(mysqli $db, string $prefix, int $id, array $fields): void
{
    $sets = array();
    $types = '';
    $vals = array();
    foreach ($fields as $col => $val) {
        if (!preg_match('/^[a-z_]+$/', $col)) {
            continue;
        }
        $sets[] = "`$col` = ?";
        $types .= is_int($val) ? 'i' : 's';
        $vals[] = $val;
    }
    if (!$sets) {
        return;
    }
    $types .= 'i';
    $vals[] = $id;
    $stmt = $db->prepare("UPDATE " . gt_table($prefix) . " SET " . implode(', ', $sets) . " WHERE test_id = ?");
    $stmt->bind_param($types, ...$vals);
    $stmt->execute();
}

function gt_remote_for(array $agentRow)
{
    $panelRoot = dirname(__DIR__, 3);
    $cwd = getcwd();
    chdir($panelRoot);
    require_once $panelRoot . '/includes/lib_remote.php';
    if ($cwd !== false) {
        chdir($cwd);
    }
    return new RemoteLibrary($agentRow['agent_ip'], $agentRow['agent_port'], $agentRow['encryption_key'], max(5, (int)$agentRow['timeout']));
}

function gt_get(mysqli $db, string $prefix, int $id, bool $withReport = false): ?array
{
    $cols = $withReport ? '*' : 'test_id, batch_id, game_file, game_name, agent_id, agent_name, os, status, phase, verdict, autofix, assigned_port, agent_ip, remote_dir, remote_pid, cleaned, summary_json, error, created_by, created_at, started_at, finished_at';
    $stmt = $db->prepare("SELECT $cols FROM " . gt_table($prefix) . " WHERE test_id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ?: null;
}

/** Start one queued test on its agent. */
function gt_start_test(mysqli $db, string $prefix, array $test, $remote = null): void
{
    $id = (int)$test['test_id'];
    $agent = gt_agent_row($db, $prefix, (int)$test['agent_id']);
    $xmlFile = gt_xml_dir() . '/' . $test['game_file'] . '.xml';
    if ($agent === null || !is_file($xmlFile)) {
        gt_set($db, $prefix, $id, array('status' => 'error', 'error' => $agent === null ? 'the agent no longer exists' : 'the game XML no longer exists',
            'finished_at' => date('Y-m-d H:i:s')));
        return;
    }
    $remote = $remote ?: gt_remote_for($agent);
    $xml = @simplexml_load_file($xmlFile);
    $offsets = $xml ? gt_reserved_offsets($xml, $test['os']) : array();
    $used = gt_used_ports($db, $prefix, (int)$test['agent_id']);
    $port = gt_pick_port($offsets, $used);
    $ips = array();
    $res = $db->query("SELECT ip FROM `{$prefix}remote_server_ips` WHERE remote_server_id = " . (int)$test['agent_id'] . " ORDER BY ip_id");
    while ($res && ($row = $res->fetch_assoc())) {
        $ips[] = $row['ip'];
    }
    if ($port === null) {
        gt_set($db, $prefix, $id, array('status' => 'error', 'error' => 'no free game port in ' . GT_PORT_START . '-' . GT_PORT_END . ' for this game', 'finished_at' => date('Y-m-d H:i:s')));
        return;
    }
    gt_set($db, $prefix, $id, array('status' => 'running', 'phase' => 'starting', 'assigned_port' => $port, 'started_at' => date('Y-m-d H:i:s')));
    $started = gt_remote_start($remote, array('test_id' => $id, 'game_file' => $test['game_file'], 'os' => $test['os'],
        'xml' => (string)file_get_contents($xmlFile), 'port' => $port, 'avoid' => $used, 'autofix' => (int)$test['autofix'] === 1, 'preferred_ips' => $ips,
        'steam' => ($xml && (string)$xml->installer === 'steamcmd') ? gt_steam_account($db, $prefix) : array()));
    if (!$started['ok']) {
        gt_set($db, $prefix, $id, array('status' => 'error', 'error' => $started['error'], 'finished_at' => date('Y-m-d H:i:s')));
        gt_remote_cleanup($remote, gt_remote_dir((string)gt_exec($remote, 'echo $HOME'), $id));
        return;
    }
    gt_set($db, $prefix, $id, array('remote_dir' => $started['dir'], 'remote_pid' => $started['pid'], 'agent_ip' => $started['ip'], 'phase' => 'started'));
}

/** Check one running test; when the tester is done, collect the report, store it and delete the agent's folder. */
function gt_poll_test(mysqli $db, string $prefix, array $test, $remote = null): void
{
    $id = (int)$test['test_id'];
    $agent = gt_agent_row($db, $prefix, (int)$test['agent_id']);
    if ($agent === null) {
        gt_set($db, $prefix, $id, array('status' => 'error', 'error' => 'the agent no longer exists', 'finished_at' => date('Y-m-d H:i:s')));
        return;
    }
    $remote = $remote ?: gt_remote_for($agent);
    $state = gt_remote_poll($remote, (string)$test['remote_dir'], (int)$test['remote_pid'], (string)$test['game_file']);
    $started = $test['started_at'] ? strtotime($test['started_at']) : time();
    $why = '';
    if (!$state['finished']) {
        if ((time() - $started) > GT_MAX_MINUTES * 60) {
            $why = 'timeout';
        } elseif ((int)($state['idle'] ?? 0) > GT_STALL_MINUTES * 60) {
            $why = 'stalled';
        }
    }
    if ($why !== '') {
        gt_remote_stop($remote, (int)$test['remote_pid'], (string)$test['remote_dir']);
        $state['finished'] = true;
        $state[$why] = true;
        $state['stopped_in'] = (string)($state['progress']['phase'] ?? '');
    }
    if (!$state['finished']) {
        $phase = (string)($state['progress']['phase'] ?? '');
        if ($phase !== '' && $phase !== $test['phase']) {
            gt_set($db, $prefix, $id, array('phase' => $phase));
        }
        return;
    }
    gt_set($db, $prefix, $id, array('status' => 'collecting', 'phase' => 'collecting'));
    $art = gt_remote_collect($remote, (string)$test['remote_dir'], (string)$test['game_file']);
    $report = json_decode($art['json'], true);
    $fields = array('finished_at' => date('Y-m-d H:i:s'), 'phase' => 'done');
    $summary = array();
    if (is_array($report)) {
        $summary = gt_summarize_report($report);
        $fields += array('status' => 'done', 'verdict' => $summary['verdict'], 'summary_json' => json_encode($summary),
            'report_md' => $art['md'], 'report_json' => $art['json'], 'xml_diff' => $art['diff'], 'fixed_xml' => $art['fixed_xml']);
        if (!empty($summary['base_port'])) {
            $fields['assigned_port'] = (int)$summary['base_port'];
        }
    } else {
        $fields += array('status' => 'error', 'error' => !empty($state['timeout']) ? 'the test ran longer than ' . GT_MAX_MINUTES . ' minutes and was stopped'
            : 'the tester stopped without writing a report. ' . $state['tail']);
    }
    if ($why !== '') {
        // stopped by the watchdog: a clear verdict and reason, whatever the tester managed to write
        $reason = $why === 'timeout'
            ? 'the test ran longer than ' . GT_MAX_MINUTES . ' minutes and was stopped'
            : 'nothing happened for ' . GT_STALL_MINUTES . ' minutes (no progress, no file written) so the test was stopped';
        $verdict = $why === 'timeout' ? 'FAIL_TIMEOUT' : 'FAIL_STALLED';
        $summary['verdict'] = $verdict;
        $summary['stop_reason'] = $reason . ($state['stopped_in'] !== '' ? ' (during ' . $state['stopped_in'] . ')' : '');
        $fields['status'] = 'done';
        $fields['verdict'] = $verdict;
        $fields['summary_json'] = json_encode($summary);
        $fields['error'] = $summary['stop_reason'];
    }
    gt_set($db, $prefix, $id, $fields);
    if ($art['tgz'] !== '') {
        $stmt = $db->prepare("UPDATE " . gt_table($prefix) . " SET artifact_tgz = ? WHERE test_id = ?");
        $null = null;
        $stmt->bind_param('bi', $null, $id);
        $stmt->send_long_data(0, $art['tgz']);
        $stmt->execute();
    }
    gt_store_result($id, $art);
    $gone = gt_remote_cleanup($remote, (string)$test['remote_dir']);
    gt_set($db, $prefix, $id, array('cleaned' => $gone ? 1 : 0));
}

/** Stop a test and delete what it put on the agent. A queued test is just cancelled. */
function gt_cancel_test(mysqli $db, string $prefix, array $test, $remote = null): void
{
    $id = (int)$test['test_id'];
    if (in_array($test['status'], array('running', 'collecting'), true) && $test['remote_dir'] !== '') {
        $agent = gt_agent_row($db, $prefix, (int)$test['agent_id']);
        if ($agent !== null) {
            $remote = $remote ?: gt_remote_for($agent);
            gt_remote_stop($remote, (int)$test['remote_pid'], (string)$test['remote_dir']);
            gt_set($db, $prefix, $id, array('cleaned' => gt_remote_cleanup($remote, (string)$test['remote_dir']) ? 1 : 0));
        }
    }
    if (in_array($test['status'], array('queued', 'running', 'collecting'), true)) {
        gt_set($db, $prefix, $id, array('status' => 'cancelled', 'finished_at' => date('Y-m-d H:i:s')));
    }
}

/**
 * One step of the queue: poll every running test and start the next queued test of each agent that is free.
 * Safe to call from several places at once: a database lock lets only one caller work, the others return at once.
 * Returns the number of tests it touched.
 */
function gt_advance(mysqli $db, string $prefix, int $budgetSeconds = 20): int
{
    gt_use_panel_timezone($db, $prefix);
    $lockRes = $db->query("SELECT GET_LOCK('gse_gametest_advance', 0) AS got");
    $got = $lockRes ? (int)$lockRes->fetch_assoc()['got'] : 0;
    if ($got !== 1) {
        return 0;
    }
    $touched = 0;
    $deadline = time() + max(5, $budgetSeconds);
    try {
        $res = $db->query("SELECT test_id FROM " . gt_table($prefix) . " WHERE status = 'running' ORDER BY test_id");
        $running = array();
        while ($res && ($row = $res->fetch_assoc())) {
            $running[] = (int)$row['test_id'];
        }
        $busyAgents = array();
        foreach ($running as $id) {
            if (time() > $deadline) {
                break;
            }
            $test = gt_get($db, $prefix, $id);
            if ($test) {
                gt_poll_test($db, $prefix, $test);
                $touched++;
                $after = gt_get($db, $prefix, $id);
                if ($after && $after['status'] === 'running') {
                    $busyAgents[(int)$after['agent_id']] = true;
                }
            }
        }
        $res = $db->query("SELECT test_id, agent_id FROM " . gt_table($prefix) . " WHERE status = 'queued' ORDER BY test_id");
        $next = array();
        while ($res && ($row = $res->fetch_assoc())) {
            $agent = (int)$row['agent_id'];
            if (!isset($busyAgents[$agent]) && !isset($next[$agent])) {
                $next[$agent] = (int)$row['test_id'];
            }
        }
        foreach ($next as $agent => $id) {
            if (time() > $deadline) {
                break;
            }
            $test = gt_get($db, $prefix, $id);
            if ($test) {
                gt_start_test($db, $prefix, $test);
                $touched++;
            }
        }
    } finally {
        $db->query("SELECT RELEASE_LOCK('gse_gametest_advance')");
    }
    return $touched;
}

// --------------------------------------------------------------------------- stored reports and logs (a folder in the panel)

/** Where the reports and logs of finished tests are kept: <panel>/logs/game-tests/test<id>/. Never served directly. */
function gt_store_root(): string
{
    return defined('GT_STORE_ROOT') ? GT_STORE_ROOT : dirname(__DIR__, 3) . '/logs/game-tests';
}

function gt_store_dir(int $id): string
{
    return gt_store_root() . '/test' . $id;
}

/** Creates the root folder with a web server deny rule. Returns false when it cannot be written. */
function gt_store_prepare_root(): bool
{
    $root = gt_store_root();
    if (!is_dir($root) && !@mkdir($root, 0775, true)) {
        return false;
    }
    if (!is_file($root . '/.htaccess')) {
        @file_put_contents($root . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    if (!is_file($root . '/index.html')) {
        @file_put_contents($root . '/index.html', '');
    }
    return is_writable($root);
}

/** A relative path inside a test folder: plain names, no "..", no leading slash. */
function gt_safe_rel(string $rel): bool
{
    return $rel !== '' && strlen($rel) < 240 && preg_match('~^[A-Za-z0-9_][A-Za-z0-9_.@()+ /-]*$~', $rel) === 1
        && strpos($rel, '..') === false && strpos($rel, '//') === false && substr($rel, -1) !== '/';
}

/** Keep a file name from an archive usable: odd characters become "_". Returns '' for a name that must be skipped. */
function gt_clean_rel(string $rel): string
{
    $parts = array();
    foreach (explode('/', str_replace('\\', '/', $rel)) as $p) {
        if ($p === '' || $p === '.') {
            continue;
        }
        if ($p === '..' || strpos($p, "\0") !== false) {
            return '';
        }
        $parts[] = preg_replace('/[^A-Za-z0-9_.@()+ -]/', '_', $p);
    }
    $clean = implode('/', $parts);
    return gt_safe_rel($clean) ? $clean : '';
}

/**
 * Unpacks the tester's report archive (tar.gz, first folder level is the game) into $dest. Only plain files are written,
 * names are cleaned, nothing can land outside $dest. Returns the number of files written, or -1 when it cannot unpack.
 */
function gt_extract_archive(string $tgz, string $dest): int
{
    if (!class_exists('PharData') || $tgz === '') {
        return -1;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'gtx');
    $arch = $tmp . '.tar.gz';
    $count = 0;
    try {
        rename($tmp, $arch);
        file_put_contents($arch, $tgz);
        $phar = new PharData($arch);
        $prefix = 'phar://' . $arch . '/';
        foreach (new RecursiveIteratorIterator($phar, RecursiveIteratorIterator::LEAVES_ONLY) as $file) {
            $path = $file->getPathname();
            if (strpos($path, $prefix) !== 0 || !$file->isFile() || $file->getSize() > 30000000) {
                continue;
            }
            $parts = explode('/', substr($path, strlen($prefix)));
            if (count($parts) > 1) {
                array_shift($parts);
            }
            $rel = gt_clean_rel(implode('/', $parts));
            if ($rel === '') {
                continue;
            }
            $target = rtrim($dest, '/') . '/' . $rel;
            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0775, true)) {
                continue;
            }
            if (@file_put_contents($target, (string)file_get_contents($path)) !== false) {
                $count++;
            }
        }
    } catch (Throwable $e) {
        $count = $count > 0 ? $count : -1;
    }
    @unlink($arch);
    @unlink($tmp . '.tar');
    return $count;
}

/** Files of a stored test as array(relative path => size), the report first, then the console and game logs. */
function gt_store_list(string $dir): array
{
    $out = array();
    if (!is_dir($dir)) {
        return $out;
    }
    $base = rtrim($dir, '/') . '/';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile() && !$f->isLink()) {
            $rel = substr($f->getPathname(), strlen($base));
            if (gt_safe_rel($rel)) {
                $out[$rel] = $f->getSize();
            }
        }
    }
    $rank = function (string $rel): int {
        if ($rel === 'report.md') return 0;
        if ($rel === 'report.json') return 1;
        if (strpos($rel, 'game.xml.diff') === 0 || $rel === 'game.fixed.xml') return 2;
        if ($rel === 'timeline.log') return 3;
        if (strpos($rel, 'console_run') === 0) return 4;
        if (strpos($rel, 'game_logs_run') === 0) return 5;
        return 6;
    };
    uksort($out, function ($a, $b) use ($rank) {
        return ($rank($a) <=> $rank($b)) ?: strcmp($a, $b);
    });
    return $out;
}

/** The real path of a file inside a test folder, or null for anything that is not a plain file in there. */
function gt_store_resolve(string $dir, string $rel): ?string
{
    if (!gt_safe_rel($rel)) {
        return null;
    }
    $real = realpath(rtrim($dir, '/') . '/' . $rel);
    $base = realpath($dir);
    if ($real === false || $base === false || strpos($real, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($real)) {
        return null;
    }
    return $real;
}

/** Console and log text for the screen: colour codes and control characters removed, invalid UTF-8 replaced. */
function gt_clean_text(string $raw): string
{
    $raw = preg_replace('/\x1b\[[0-9;?]*[ -\/]*[@-~]/', '', $raw);
    $raw = preg_replace('/\x1b\][^\x07\x1b]*(\x07|\x1b\\\\)/', '', (string)$raw);
    $raw = str_replace(array("\r\n", "\r"), "\n", (string)$raw);
    $raw = preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $raw);
    if (function_exists('mb_convert_encoding')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
    } elseif (function_exists('iconv')) {
        $raw = (string)@iconv('UTF-8', 'UTF-8//IGNORE', $raw);
    }
    return (string)$raw;
}

/** The text of a stored file (the last $max bytes of a big one) as array(text, size, truncated), or null. */
function gt_store_read(string $dir, string $rel, int $max = 1500000): ?array
{
    $real = gt_store_resolve($dir, $rel);
    if ($real === null || ($fh = @fopen($real, 'rb')) === false) {
        return null;
    }
    $size = (int)filesize($real);
    $cut = $size > $max;
    if ($cut) {
        fseek($fh, -$max, SEEK_END);
    }
    $raw = (string)stream_get_contents($fh, $max);
    fclose($fh);
    return array('text' => gt_clean_text($raw), 'size' => $size, 'truncated' => $cut);
}

/** Writes a finished test's files into its folder. Returns the number of files, or -1 when the folder cannot be used. */
function gt_store_result(int $id, array $art): int
{
    if (!gt_store_prepare_root()) {
        return -1;
    }
    $dir = gt_store_dir($id);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return -1;
    }
    $n = max(0, gt_extract_archive((string)($art['tgz'] ?? ''), $dir));
    foreach (array('report.md' => 'md', 'report.json' => 'json', 'game.xml.diff' => 'diff', 'game.fixed.xml' => 'fixed_xml') as $name => $key) {
        if (!empty($art[$key]) && !is_file($dir . '/' . $name) && @file_put_contents($dir . '/' . $name, (string)$art[$key]) !== false) {
            $n++;
        }
    }
    return $n;
}

/** The folder of a test, filled from the database copy when it is missing (tests from before the folder existed). '' when there is nothing. */
function gt_store_ensure(array $test): string
{
    $id = (int)$test['test_id'];
    $dir = gt_store_dir($id);
    if (is_dir($dir) && gt_store_list($dir)) {
        return $dir;
    }
    if (empty($test['report_md']) && empty($test['artifact_tgz'])) {
        return '';
    }
    gt_store_result($id, array('tgz' => (string)($test['artifact_tgz'] ?? ''), 'md' => (string)($test['report_md'] ?? ''),
        'json' => (string)($test['report_json'] ?? ''), 'diff' => (string)($test['xml_diff'] ?? ''), 'fixed_xml' => (string)($test['fixed_xml'] ?? '')));
    return gt_store_list($dir) ? $dir : '';
}

/** Deletes a test's folder (only the one built from its id, only below the store root). */
function gt_store_remove(int $id): void
{
    $dir = gt_store_dir($id);
    $real = realpath($dir);
    $root = realpath(gt_store_root());
    if ($real === false || $root === false || strpos($real, $root . DIRECTORY_SEPARATOR) !== 0) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($real);
}

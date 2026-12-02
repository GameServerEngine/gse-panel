<?php
// Admin: game tests. Pick games and agents; each pair is installed, started, stopped, restarted and uninstalled on that
// agent by tools/game-tester/gse_game_test.py, one test at a time per agent, and the report is kept here.
// The logic is in includes/game_tests.php. This page only draws it.
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/includes/config_loader.php';
require_once __DIR__ . '/includes/game_tests.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['admin_csrf'];

$gtDb = function_exists('billing_get_db') ? billing_get_db() : null;
if (!($gtDb instanceof mysqli) && isset($db_host, $db_user, $db_pass, $db_name)) {
    $gtDb = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : null);
}
$gtPrefix = (string)($table_prefix ?? '');
$gtStatus = '';
$gtError = '';
$gtBase = 'home.php?m=billing&p=billing&s=game_tests';

if (!($gtDb instanceof mysqli)) {
    echo '<div class="failure">Database connection failed.</div>';
    return;
}
$gtDb->set_charset('utf8mb4');
$gtTableError = gt_ensure_table($gtDb, $gtPrefix);
if ($gtTableError !== '') {
    echo '<div class="failure">The game tests table could not be created: ' . gt_h($gtTableError) . '</div>';
    return;
}

// ---- actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $gtError = 'Invalid CSRF token.';
    } else {
        $do = (string)($_POST['do'] ?? '');
        if ($do === 'queue') {
            $games = array_values(array_filter(array_map('strval', (array)($_POST['games'] ?? array())), function ($g) {
                return preg_match('/^[A-Za-z0-9_.-]+$/', $g) === 1;
            }));
            $agentIds = array_values(array_unique(array_map('intval', (array)($_POST['agents'] ?? array()))));
            if (!$games || !$agentIds) {
                $gtError = 'Pick at least one game and one agent.';
            } else {
                $who = (string)($_SESSION['users_login'] ?? $_SESSION['users_name'] ?? 'admin');
                $result = gt_queue($gtDb, $gtPrefix, $games, $agentIds, isset($_POST['autofix']), $who);
                $gtStatus = $result['queued'] . ' test(s) queued. They run one at a time on each agent.';
                if ($result['skipped']) {
                    $gtStatus .= ' Skipped: ' . implode('; ', array_slice($result['skipped'], 0, 12)) . (count($result['skipped']) > 12 ? '; and more' : '') . '.';
                }
            }
        } elseif ($do === 'cancel' || $do === 'delete') {
            $test = gt_get($gtDb, $gtPrefix, (int)($_POST['test_id'] ?? 0));
            if ($test === null) {
                $gtError = 'No such test.';
            } elseif ($do === 'cancel') {
                gt_cancel_test($gtDb, $gtPrefix, $test);
                $gtStatus = 'Test ' . (int)$test['test_id'] . ' cancelled and its files removed from the agent.';
            } elseif (in_array($test['status'], array('queued', 'running', 'collecting'), true)) {
                $gtError = 'Cancel the test before deleting it.';
            } else {
                $stmt = $gtDb->prepare('DELETE FROM ' . gt_table($gtPrefix) . ' WHERE test_id = ?');
                $id = (int)$test['test_id'];
                $stmt->bind_param('i', $id);
                $stmt->execute();
                gt_store_remove($id);
                $gtStatus = 'Test ' . $id . ' deleted.';
            }
        }
    }
}

// Every page view moves the queue on a step; the page polls itself while something is active.
try {
    gt_advance($gtDb, $gtPrefix, 20);
} catch (Throwable $e) {
    $gtError = $gtError ?: 'The queue step failed: ' . $e->getMessage();
}

$runId = (int)($_GET['run'] ?? 0);
$res = $gtDb->query('SELECT test_id, batch_id, game_file, game_name, agent_id, agent_name, os, status, phase, verdict, autofix, assigned_port, summary_json, error, cleaned, created_at, started_at, finished_at FROM '
    . gt_table($gtPrefix) . ' ORDER BY test_id DESC LIMIT 200');
$runs = array();
while ($res && ($row = $res->fetch_assoc())) {
    $runs[] = $row;
}
$active = false;
foreach ($runs as $r) {
    if (in_array($r['status'], array('queued', 'running', 'collecting'), true)) {
        $active = true;
        break;
    }
}
$statusColors = array('pass' => '#2e9e5b', 'warn' => '#c9a227', 'fail' => '#d04848', 'skip' => '#7d8a99', 'none' => '#7d8a99');
?>
<style>
.gt-box{border:1px solid #3a5a7a;border-radius:6px;padding:12px 16px;margin:0 0 16px}
.gt-cols{display:flex;gap:18px;flex-wrap:wrap}
.gt-list{max-height:320px;overflow:auto;border:1px solid #3a5a7a;border-radius:4px;padding:6px 10px;min-width:280px}
.gt-list label{display:block;padding:1px 0;cursor:pointer}
.gt-list .muted,.gt-muted{color:#8da2b8}
.gt-table{border-collapse:collapse;width:100%}
.gt-table th,.gt-table td{border-bottom:1px solid #2c4560;padding:5px 8px;text-align:left;vertical-align:top}
.gt-pill{display:inline-block;padding:1px 8px;border-radius:10px;color:#fff;font-size:12px}
.gt-pre{white-space:pre-wrap;max-height:520px;overflow:auto;background:#10202f;padding:10px;border-radius:4px;font-size:12px}
</style>
<h2>Game tests</h2>
<p>Installs each chosen game on each chosen agent from its game XML, starts it, checks it is joinable, records the ports, processes and resources, stops it, checks everything is gone, starts it again and compares, then uninstalls it and deletes the test files from the agent.
Ports come from <?php echo GT_PORT_START . '-' . GT_PORT_END; ?>, assigned like the panel does. One test runs at a time on each agent. The tester repairs simple blockers in a copy of the XML (EULA, a wrong executable path, a missing execute permission, a port clash) and tests again; the panel's XML is never changed.</p>
<?php if ($gtStatus !== '') { echo '<div class="success">' . gt_h($gtStatus) . '</div>'; } ?>
<?php if ($gtError !== '') { echo '<div class="failure">' . gt_h($gtError) . '</div>'; } ?>
<?php
if ($runId > 0) {
    $test = gt_get($gtDb, $gtPrefix, $runId, true);
    if ($test === null) {
        echo '<div class="failure">No such test.</div>';
    } else {
        $sum = json_decode((string)$test['summary_json'], true) ?: array();
        $cls = gt_verdict_class((string)$test['verdict']);
        $storeDir = gt_store_ensure($test);
        $viewFile = (string)($_GET['file'] ?? '');
        $testUrl = $gtBase . '&amp;run=' . (int)$test['test_id'];
        $downloadForm = function (string $what, string $label, string $file = '') use ($csrf, $test) {
            return '<form method="POST" action="modules/billing/gametest_download.php" style="display:inline"><input type="hidden" name="csrf" value="' . gt_h($csrf) . '">'
                . '<input type="hidden" name="test_id" value="' . (int)$test['test_id'] . '"><input type="hidden" name="file" value="' . gt_h($file) . '">'
                . '<button type="submit" name="what" value="' . gt_h($what) . '">' . gt_h($label) . '</button></form> ';
        };
        if ($viewFile !== '') {
            $view = $storeDir !== '' ? gt_store_read($storeDir, $viewFile) : null;
            echo '<p><a href="' . $testUrl . '">&larr; ' . gt_h($test['game_name']) . ' on ' . gt_h($test['agent_name']) . '</a></p>';
            if ($view === null) {
                echo '<div class="failure">That file is not part of this test.</div>';
                return;
            }
            $isReport = in_array($viewFile, array('report.md', 'report.json', 'game.xml.diff', 'game.fixed.xml'), true);
            echo '<h3>' . gt_h($viewFile) . ' <span class="gt-muted">(' . gt_h(number_format($view['size'] / 1024, 1)) . ' KB)</span></h3>';
            echo '<p>' . $downloadForm('file', 'Download this file', $viewFile)
                . '<button type="button" id="gt-top">Top</button> <button type="button" id="gt-bottom">Bottom</button></p>';
            if ($view['truncated']) {
                echo '<p class="gt-muted">Showing the last 1.5 MB of this file. Download it for the rest.</p>';
            }
            echo '<pre class="gt-pre" id="gt-view" style="max-height:72vh" data-end="' . ($isReport ? '0' : '1') . '">' . gt_h($view['text']) . '</pre>';
            echo '<script>(function(){var p=document.getElementById("gt-view");if(p.getAttribute("data-end")==="1"){p.scrollTop=p.scrollHeight;}'
                . 'document.getElementById("gt-top").onclick=function(){p.scrollTop=0;};document.getElementById("gt-bottom").onclick=function(){p.scrollTop=p.scrollHeight;};})();</script>';
            return;
        }
        echo '<p><a href="' . $gtBase . '">&larr; All tests</a></p>';
        echo '<h3>' . gt_h($test['game_name']) . ' on ' . gt_h($test['agent_name']) . ' (' . gt_h($test['os']) . ') '
            . '<span class="gt-pill" style="background:' . $statusColors[$cls] . '">' . gt_h($test['verdict'] !== '' ? $test['verdict'] : $test['status']) . '</span></h3>';
        if ($test['error'] !== null && $test['error'] !== '') {
            echo '<div class="failure">' . gt_h($test['error']) . '</div>';
        }
        echo '<div class="gt-box"><table class="gt-table">';
        $facts = array(
            'Status' => $test['status'] . ($test['phase'] !== '' ? ' (' . $test['phase'] . ')' : ''),
            'Assigned game port' => $test['assigned_port'] ?? '-',
            'Reserved ports' => $sum ? json_encode($sum['reserved_ports'] ?? array()) : '-',
            'Ports listening' => $sum ? implode(', ', array_map(function ($k, $v) { return $k . ($v !== '' ? ' (' . $v . ')' : ''); }, array_keys($sum['ports_listening'] ?? array()), array_values($sum['ports_listening'] ?? array()))) : '-',
            'Joinable' => isset($sum['joinable']) ? ($sum['joinable'] ? 'yes' : 'no query answered') : '-',
            'Ready after' => isset($sum['seconds_to_ready']) ? $sum['seconds_to_ready'] . ' s' : '-',
            'Peak RAM / CPU / processes' => $sum ? ($sum['peak_ram_mb'] ?? '-') . ' MB / ' . ($sum['peak_cpu_pct'] ?? '-') . ' % / ' . ($sum['peak_processes'] ?? '-') : '-',
            'Disk used' => isset($sum['disk_bytes']) ? round($sum['disk_bytes'] / 1048576) . ' MB' : '-',
            'Test files removed from the agent' => $test['cleaned'] ? 'yes' : ($test['status'] === 'done' || $test['status'] === 'error' ? 'NO - delete ' . gt_h($test['remote_dir']) . ' by hand' : 'not yet'),
            'Started / finished' => ($test['started_at'] ?? '-') . ' / ' . ($test['finished_at'] ?? '-'),
        );
        foreach ($facts as $k => $v) {
            echo '<tr><th>' . gt_h($k) . '</th><td>' . gt_h($v) . '</td></tr>';
        }
        echo '</table>';
        if (!empty($sum['stages'])) {
            echo '<p>Stages: ';
            foreach ($sum['stages'] as $name => $result) {
                $c = $result === 'pass' ? 'pass' : ($result === 'fail' ? 'fail' : ($result === 'warn' ? 'warn' : 'skip'));
                echo '<span class="gt-pill" style="background:' . $statusColors[$c] . ';margin-right:4px">' . gt_h($name) . '</span>';
            }
            echo '</p>';
        }
        echo '</div>';
        $storeFiles = $storeDir !== '' ? gt_store_list($storeDir) : array();
        if ($storeFiles) {
            echo '<h4>Report and logs</h4><div class="gt-box">';
            foreach ($storeFiles as $rel => $size) {
                echo '<div><a href="' . $testUrl . '&amp;file=' . rawurlencode($rel) . '">' . gt_h($rel) . '</a> <span class="gt-muted">' . gt_h(number_format($size / 1024, 1)) . ' KB</span></div>';
            }
            echo '<p style="margin-top:10px">' . ($test['artifact_tgz'] !== null && $test['artifact_tgz'] !== '' ? $downloadForm('archive', 'Download everything (.tar.gz)') : '')
                . $downloadForm('json', 'report.json') . $downloadForm('md', 'report.md') . '</p>'
                . '<p class="gt-muted">The console output of each start is console_run1.log and console_run2.log. The game log is the file named in the game XML under &lt;console_log&gt;; it is in game_logs_run1 and game_logs_run2.</p></div>';
        } elseif (in_array($test['status'], array('done', 'error'), true)) {
            echo '<p class="gt-muted">No report files were kept for this test.</p>';
        }
        if ($test['xml_diff'] !== null && $test['xml_diff'] !== '') {
            echo '<h4>XML change that made it work</h4><pre class="gt-pre">' . gt_h($test['xml_diff']) . '</pre>'
                . '<p class="gt-muted">This is what the tester changed in its own copy. Apply it to the game XML yourself if you agree.</p>';
        }
        echo '<h4>Report</h4><pre class="gt-pre">' . gt_h((string)$test['report_md']) . '</pre>';
    }
    return;
}

$games = gt_list_games();
$agents = gt_agents($gtDb, $gtPrefix);
$testable = array();
$notTestable = array();
foreach ($games as $g) {
    if ($g['os']['linux']['testable'] || $g['os']['windows']['testable']) {
        $testable[] = $g;
    } else {
        $notTestable[] = $g;
    }
}
?>
<form method="POST" action="<?php echo $gtBase; ?>" class="gt-box">
<input type="hidden" name="csrf" value="<?php echo gt_h($csrf); ?>">
<input type="hidden" name="do" value="queue">
<div class="gt-cols">
  <div>
    <h3>Games (<?php echo count($testable); ?> testable)</h3>
    <input type="text" id="gt-filter" placeholder="Filter games" autocomplete="off">
    <button type="button" id="gt-all">Select shown</button> <button type="button" id="gt-none">Clear</button>
    <div class="gt-list" id="gt-games">
    <?php foreach ($testable as $g) {
        $badge = ($g['os']['linux']['testable'] ? 'L' : '') . ($g['os']['windows']['testable'] ? 'W' : ''); ?>
      <label data-name="<?php echo gt_h(strtolower($g['name'] . ' ' . $g['file'])); ?>"><input type="checkbox" name="games[]" value="<?php echo gt_h($g['file']); ?>"> <?php echo gt_h($g['name']); ?> <span class="muted">[<?php echo $badge; ?>]</span></label>
    <?php } ?>
    </div>
    <p class="gt-muted">L = Linux, W = Windows. A game only runs on agents of an OS it supports.</p>
  </div>
  <div>
    <h3>Agents</h3>
    <div class="gt-list">
    <?php foreach ($agents as $a) { ?>
      <label><input type="checkbox" name="agents[]" value="<?php echo (int)$a['id']; ?>"> <?php echo gt_h($a['name']); ?>
        <span class="muted">(<?php echo gt_h($a['os']); ?><?php echo $a['os'] === 'windows' ? ', experimental' : ''; ?>, <?php echo gt_h($a['ip']); ?>)</span></label>
    <?php } if (!$agents) { echo '<span class="muted">No enabled agents.</span>'; } ?>
    </div>
    <p><label><input type="checkbox" name="autofix" value="1" checked> Repair simple blockers and test again</label></p>
    <p><button type="submit">Queue tests</button></p>
    <p class="gt-muted">Each test installs real game files on the agent (several GB for some games) and removes them afterwards. Use machines with spare disk and no customer on the test ports.</p>
  </div>
</div>
</form>
<?php if ($notTestable) { ?>
<details class="gt-box"><summary><?php echo count($notTestable); ?> games the tester cannot run, and why</summary>
<table class="gt-table"><?php foreach ($notTestable as $g) {
    $why = array();
    foreach (array('linux', 'windows') as $os) {
        if ($g['os'][$os]['present']) {
            $why[] = $os . ': ' . $g['os'][$os]['reason'];
        }
    }
    echo '<tr><td>' . gt_h($g['name']) . '</td><td class="gt-muted">' . gt_h($why ? implode('; ', $why) : 'no linux or windows section in the XML') . '</td></tr>';
} ?></table></details>
<?php } ?>

<h3>Tests</h3>
<div id="gt-runs" data-active="<?php echo $active ? '1' : '0'; ?>">
<?php if (!$runs) { echo '<p class="gt-muted">No tests yet.</p>'; } else { ?>
<table class="gt-table">
<tr><th>#</th><th>Game</th><th>Agent</th><th>Status</th><th>Verdict</th><th>Port</th><th>Joinable</th><th>RAM</th><th>CPU</th><th>Started</th><th></th></tr>
<?php foreach ($runs as $r) {
    $sum = json_decode((string)$r['summary_json'], true) ?: array();
    $cls = gt_verdict_class((string)$r['verdict']);
    $isActive = in_array($r['status'], array('queued', 'running', 'collecting'), true); ?>
<tr>
  <td><?php echo (int)$r['test_id']; ?></td>
  <td><a href="<?php echo $gtBase . '&amp;run=' . (int)$r['test_id']; ?>"><?php echo gt_h($r['game_name']); ?></a></td>
  <td><?php echo gt_h($r['agent_name']); ?> <span class="gt-muted">(<?php echo gt_h($r['os']); ?>)</span></td>
  <td><?php echo gt_h($r['status']); ?><?php echo $r['phase'] !== '' && $isActive ? ' <span class="gt-muted">' . gt_h($r['phase']) . '</span>' : ''; ?></td>
  <td><?php if ($r['verdict'] !== '') { echo '<span class="gt-pill" style="background:' . $statusColors[$cls] . '">' . gt_h($r['verdict']) . '</span>'; }
        elseif ($r['status'] === 'error') { echo '<span class="gt-pill" style="background:' . $statusColors['fail'] . '" title="' . gt_h((string)$r['error']) . '">error</span>'; } ?></td>
  <td><?php echo gt_h($r['assigned_port'] ?? ''); ?></td>
  <td><?php echo isset($sum['joinable']) ? ($sum['joinable'] ? 'yes' : 'no') : ''; ?></td>
  <td><?php echo isset($sum['peak_ram_mb']) ? gt_h(round($sum['peak_ram_mb'])) . ' MB' : ''; ?></td>
  <td><?php echo isset($sum['peak_cpu_pct']) ? gt_h($sum['peak_cpu_pct']) . ' %' : ''; ?></td>
  <td class="gt-muted"><?php echo gt_h($r['started_at'] ?? $r['created_at']); ?></td>
  <td>
    <form method="POST" action="<?php echo $gtBase; ?>" style="display:inline">
      <input type="hidden" name="csrf" value="<?php echo gt_h($csrf); ?>"><input type="hidden" name="test_id" value="<?php echo (int)$r['test_id']; ?>">
      <?php if ($isActive) { ?><button name="do" value="cancel" onclick="return confirm('Cancel this test and delete its files from the agent?')">Cancel</button>
      <?php } else { ?><button name="do" value="delete" onclick="return confirm('Delete this test and its report?')">Delete</button><?php } ?>
    </form>
  </td>
</tr>
<?php } ?>
</table>
<?php } ?>
</div>
<script>
(function () {
  var filter = document.getElementById('gt-filter');
  var list = document.getElementById('gt-games');
  function shown() { return Array.prototype.filter.call(list.querySelectorAll('label'), function (l) { return l.style.display !== 'none'; }); }
  filter.addEventListener('input', function () {
    var q = filter.value.toLowerCase().trim();
    Array.prototype.forEach.call(list.querySelectorAll('label'), function (l) { l.style.display = !q || l.getAttribute('data-name').indexOf(q) >= 0 ? '' : 'none'; });
  });
  document.getElementById('gt-all').onclick = function () { shown().forEach(function (l) { l.querySelector('input').checked = true; }); };
  document.getElementById('gt-none').onclick = function () { Array.prototype.forEach.call(list.querySelectorAll('input'), function (i) { i.checked = false; }); };
  function poll() {
    var box = document.getElementById('gt-runs');
    if (!box || box.getAttribute('data-active') !== '1') { return; }
    fetch(location.href, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (html) {
      var doc = new DOMParser().parseFromString(html, 'text/html');
      var fresh = doc.getElementById('gt-runs');
      if (fresh) { box.innerHTML = fresh.innerHTML; box.setAttribute('data-active', fresh.getAttribute('data-active')); }
      setTimeout(poll, 8000);
    }).catch(function () { setTimeout(poll, 15000); });
  }
  setTimeout(poll, 8000);
})();
</script>

<?php
/*
 * Game resource stats (admin): what one game (by XML game key) uses on every server, over a chosen range.
 * Readings come from game_sample (raw), game_hour and game_day; the range decides which (see ch_ranges()).
 * CPU and RAM count only the time a server was RUNNING, the same rule as game_usage_lib.php; disk is the
 * largest folder size seen. Pages never call agents.
 */

require_once __DIR__ . '/includes/status_view.php';
require_once __DIR__ . '/includes/chart_lib.php';

/** Game keys that have readings in any of the game tables, sorted. */
function gs_game_keys($db)
{
	$rows = $db->resultQuery("SELECT game_key FROM DB_PREFIXgame_day WHERE game_key <> '' AND home_id > 0
		UNION SELECT game_key FROM DB_PREFIXgame_hour WHERE game_key <> '' AND home_id > 0
		UNION SELECT game_key FROM DB_PREFIXgame_sample WHERE game_key <> '' AND home_id > 0
		ORDER BY game_key");
	$keys = array();
	foreach (is_array($rows) ? $rows : array() as $row) {
		$keys[] = (string)$row['game_key'];
	}
	return $keys;
}

/**
 * Readings of one game key since $from, one row per game server and time:
 * t, sid, home, running (bool), ram_avg, ram_max (bytes), cpu_avg, cpu_max (cores), disk (bytes).
 */
function gs_rows($db, $source, $game, $from)
{
	$g = $db->realEscapeSingle($game);
	$from = (int)$from;
	if ($source === 'sample') {
		$sql = "SELECT sampled_at AS t, remote_server_id, home_id, state, ram_b AS ram_avg, ram_b AS ram_max,
			cpu_cores AS cpu_avg, cpu_cores AS cpu_max, disk_b AS disk
			FROM DB_PREFIXgame_sample WHERE game_key = '$g' AND home_id > 0 AND sampled_at >= $from ORDER BY sampled_at";
	} else {
		$table = $source === 'day' ? 'game_day' : 'game_hour';
		$sql = "SELECT bucket_start AS t, remote_server_id, home_id, running_samples, ram_avg_b AS ram_avg, ram_max_b AS ram_max,
			cpu_cores_avg AS cpu_avg, cpu_cores_max AS cpu_max, disk_max_b AS disk
			FROM DB_PREFIX$table WHERE game_key = '$g' AND home_id > 0 AND bucket_start >= $from ORDER BY bucket_start";
	}
	$rows = $db->resultQuery($sql);
	$out = array();
	foreach (is_array($rows) ? $rows : array() as $r) {
		$running = $source === 'sample' ? ($r['state'] === 'RUNNING') : ((int)$r['running_samples'] > 0);
		$out[] = array(
			't' => (int)$r['t'], 'sid' => (int)$r['remote_server_id'], 'home' => (int)$r['home_id'], 'running' => $running,
			'ram_avg' => ch_num($r['ram_avg']), 'ram_max' => ch_num($r['ram_max']),
			'cpu_avg' => ch_num($r['cpu_avg']), 'cpu_max' => ch_num($r['cpu_max']), 'disk' => ch_num($r['disk']),
		);
	}
	return $out;
}

/** Averages, peaks and largest disk of a set of rows (CPU and RAM from running rows only). */
function gs_summary(array $rows)
{
	$s = array('ram_avg' => null, 'ram_max' => null, 'cpu_avg' => null, 'cpu_max' => null, 'disk' => null, 'last' => null);
	$ram = array();
	$cpu = array();
	foreach ($rows as $r) {
		$s['last'] = max((int)$s['last'], $r['t']);
		if ($r['disk'] !== null) $s['disk'] = max((float)$s['disk'], $r['disk']);
		if (!$r['running']) continue;
		if ($r['ram_avg'] !== null) $ram[] = $r['ram_avg'];
		if ($r['cpu_avg'] !== null) $cpu[] = $r['cpu_avg'];
		if ($r['ram_max'] !== null) $s['ram_max'] = max((float)$s['ram_max'], $r['ram_max']);
		if ($r['cpu_max'] !== null) $s['cpu_max'] = max((float)$s['cpu_max'], $r['cpu_max']);
	}
	if ($ram) $s['ram_avg'] = array_sum($ram) / count($ram);
	if ($cpu) $s['cpu_avg'] = array_sum($cpu) / count($cpu);
	return $s;
}

/**
 * Chart points [t, average, peak] for one metric. Rows of several game servers that fall in the same
 * step are combined: the average of their averages and the highest peak.
 */
function gs_points(array $rows, $metric, $step)
{
	$buckets = array();
	foreach ($rows as $r) {
		if ($metric !== 'disk' && !$r['running']) continue;
		$avg = $metric === 'disk' ? $r['disk'] : $r[$metric . '_avg'];
		$max = $metric === 'disk' ? $r['disk'] : $r[$metric . '_max'];
		if ($avg === null && $max === null) continue;
		$t = $step > 0 ? intdiv($r['t'], $step) * $step : $r['t'];
		if (!isset($buckets[$t])) $buckets[$t] = array('sum' => 0, 'n' => 0, 'max' => null);
		if ($avg !== null) { $buckets[$t]['sum'] += $avg; $buckets[$t]['n']++; }
		if ($max !== null) $buckets[$t]['max'] = max((float)$buckets[$t]['max'], $max);
	}
	ksort($buckets);
	$scale = $metric === 'ram' ? 1048576 : ($metric === 'disk' ? 1073741824 : 1);
	$points = array();
	foreach ($buckets as $t => $b) {
		$points[] = array($t, $b['n'] ? $b['sum'] / $b['n'] / $scale : null, $b['max'] === null ? null : $b['max'] / $scale);
	}
	return $points;
}

function gs_fmt($value, $scale, $decimals, $unit)
{
	return $value === null ? '-' : number_format($value / $scale, $decimals) . ($unit === '' ? '' : ' ' . $unit);
}

function exec_module()
{
	global $db;
	$tz = sv_tz($db);
	$range = ch_clean_range(isset($_GET['range']) ? $_GET['range'] : '');
	$cfgRange = ch_ranges()[$range];
	$now = time();
	$from = $now - $cfgRange['seconds'];
	$keys = gs_game_keys($db);
	$game = isset($_GET['game_key']) ? (string)$_GET['game_key'] : '';
	if (!in_array($game, $keys, true)) $game = $keys ? $keys[0] : '';
	$sid = isset($_GET['rhost_id']) ? (int)$_GET['rhost_id'] : 0;
	$home = isset($_GET['home_id']) ? (int)$_GET['home_id'] : 0;
	$names = array();
	foreach (sv_servers($db) as $row) $names[(int)$row['remote_server_id']] = (string)$row['remote_server_name'];
	$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES); };

	echo "<style>.ch-tabs a{margin-right:14px}.ch-tabs .on{font-weight:bold;text-decoration:underline}.ch-box{margin:20px 0}.ch-legend{font-size:12px;margin:2px 0 4px 50px}.ch-note{font-size:13px;margin:4px 0}.ch-empty{opacity:.7}.gs-table td,.gs-table th{padding:2px 10px;text-align:left}</style>\n";
	echo "<h2>Game resource stats</h2>\n";
	if ($game === '') {
		echo "<p>No game readings yet. They appear once the status poller has asked an agent with stats on.</p><p><a href='?m=server'>&larr; Remote servers</a></p>";
		return;
	}
	$base = '?m=status_history&amp;p=game&amp;game_key=' . urlencode($game) . ($home > 0 ? '&amp;rhost_id=' . $sid . '&amp;home_id=' . $home : '');
	echo "<form method='get' action='home.php'><input type='hidden' name='m' value='status_history'><input type='hidden' name='p' value='game'><input type='hidden' name='range' value='" . $h($range) . "'>Game: <select name='game_key' onchange='this.form.submit()'>";
	foreach ($keys as $k) echo "<option value='" . $h($k) . "'" . ($k === $game ? ' selected' : '') . ">" . $h($k) . "</option>";
	echo "</select> <noscript><button>Show</button></noscript></form>\n<p class='ch-tabs'>";
	foreach (ch_ranges() as $key => $r) echo "<a" . ($key === $range ? " class='on'" : '') . " href='$base&amp;range=$key'>" . $h($r['label']) . "</a>";
	echo "</p>\n";

	$rows = gs_rows($db, $cfgRange['source'], $game, $from);
	$byHome = array();
	foreach ($rows as $r) $byHome[$r['sid'] . ':' . $r['home']][] = $r;

	echo "<table class='gs-table'><tr><th>Server</th><th>Game server</th><th>RAM avg</th><th>RAM peak</th><th>CPU avg (cores)</th><th>CPU peak (cores)</th><th>Disk</th><th>Last reading</th></tr>\n";
	$all = gs_summary($rows);
	echo "<tr><td colspan='2'><a href='?m=status_history&amp;p=game&amp;game_key=" . urlencode($game) . "&amp;range=$range'><b>All game servers</b></a></td><td>" . gs_fmt($all['ram_avg'], 1048576, 0, 'MB') . "</td><td>" . gs_fmt($all['ram_max'], 1048576, 0, 'MB') . "</td><td>" . gs_fmt($all['cpu_avg'], 1, 2, '') . "</td><td>" . gs_fmt($all['cpu_max'], 1, 2, '') . "</td><td>" . gs_fmt($all['disk'], 1073741824, 1, 'GB') . "</td><td>" . ($all['last'] ? $h(ch_fmt_time($all['last'], $tz)) : '-') . "</td></tr>\n";
	foreach ($byHome as $key => $homeRows) {
		list($rs, $rh) = array_map('intval', explode(':', $key));
		$s = gs_summary($homeRows);
		$link = "?m=status_history&amp;p=game&amp;game_key=" . urlencode($game) . "&amp;range=$range&amp;rhost_id=$rs&amp;home_id=$rh";
		echo "<tr" . ($rs === $sid && $rh === $home ? " style='font-weight:bold'" : '') . "><td><a href='?m=status_history&amp;p=chart&amp;rhost_id=$rs&amp;range=$range'>" . $h(isset($names[$rs]) ? $names[$rs] : "#$rs") . "</a></td><td><a href='$link'>home $rh</a></td><td>" . gs_fmt($s['ram_avg'], 1048576, 0, 'MB') . "</td><td>" . gs_fmt($s['ram_max'], 1048576, 0, 'MB') . "</td><td>" . gs_fmt($s['cpu_avg'], 1, 2, '') . "</td><td>" . gs_fmt($s['cpu_max'], 1, 2, '') . "</td><td>" . gs_fmt($s['disk'], 1073741824, 1, 'GB') . "</td><td>" . $h(ch_fmt_time($s['last'], $tz)) . "</td></tr>\n";
	}
	echo "</table>\n";

	$chartRows = $rows;
	$title = 'all game servers of ' . $game;
	if ($home > 0) {
		$chartRows = isset($byHome[$sid . ':' . $home]) ? $byHome[$sid . ':' . $home] : array();
		$title = (isset($names[$sid]) ? $names[$sid] : "#$sid") . ", home $home";
	}
	echo "<p class='ch-note'>Charts for " . $h($title) . ". CPU and RAM count only the time the server was running. "
		. ($cfgRange['source'] === 'sample' ? 'Live readings.' : 'Each point is an hour or a day: the blue line is its average, the orange line its peak.') . "</p>\n";
	$common = array('t_from' => $from, 't_to' => $now, 'tz' => $tz, 'step' => $cfgRange['step']);
	$source = $cfgRange['source'] === 'sample' && $home === 0 ? 'hour' : $cfgRange['source']; // several servers in one step: average and peak
	foreach (array('ram' => array('RAM', 'MB'), 'cpu' => array('CPU (cores)', ''), 'disk' => array('Disk', 'GB')) as $metric => $label) {
		$points = gs_points($chartRows, $metric, $cfgRange['step']);
		echo ch_block("game-$metric", $label[0], ch_series_for($points, $metric === 'disk' ? 'sample' : $source), $common + array('unit' => $label[1]), $points);
	}
	echo "<p><a href='?m=server'>&larr; Remote servers</a></p>\n";
}

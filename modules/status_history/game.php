<?php
require_once __DIR__ . '/includes/chart_lib.php';
require_once __DIR__ . '/includes/status_view.php';

function exec_module()
{
	global $db;
	$range = ch_clean_range(isset($_GET['range']) ? $_GET['range'] : '');
	$r = ch_ranges()[$range]; $now = time(); $from = $now - $r['seconds']; $p = $db->getTablePrefix();
	$game = isset($_GET['game_key']) ? preg_replace('/[^A-Za-z0-9._:-]/', '', (string)$_GET['game_key']) : '';
	$home = isset($_GET['home_id']) ? (int)$_GET['home_id'] : 0;
	$keys = $db->resultQuery("SELECT DISTINCT game_key FROM {$p}game_sample WHERE game_key <> '' AND sampled_at >= $from ORDER BY game_key");
	if ($game === '' && is_array($keys) && isset($keys[0])) $game = $keys[0]['game_key'];
	echo '<h2>Game resource stats</h2><p class="ch-tabs">';
	foreach (ch_ranges() as $key => $def) echo "<a" . ($key === $range ? " class='on'" : '') . " href='?m=status_history&amp;p=game&amp;range=$key&amp;game_key=" . urlencode($game) . "'>" . htmlspecialchars($def['label']) . '</a> ';
	echo '</p>';
	if ($game === '') { echo '<p>No game samples are available yet.</p>'; return; }
	echo '<p>Game: <select onchange="location.href=this.value">';
	foreach ((array)$keys as $row) echo "<option value='?m=status_history&amp;p=game&amp;range=$range&amp;game_key=" . urlencode($row['game_key']) . "'" . ($row['game_key'] === $game ? ' selected' : '') . '>' . htmlspecialchars($row['game_key']) . '</option>';
	echo '</select></p>';
	$rows = $db->resultQuery("SELECT sampled_at, remote_server_id, home_id, ram_b, cpu_cores, disk_b, state FROM {$p}game_sample WHERE game_key = '" . $db->real_escape_string($game) . "' AND sampled_at >= $from ORDER BY sampled_at");
	$series = array();
	foreach ((array)$rows as $row) { $k = (int)$row['remote_server_id'] . ':' . (int)$row['home_id']; if (!isset($series[$k])) $series[$k] = array('rows'=>array(), 'home_id'=>(int)$row['home_id'], 'sid'=>(int)$row['remote_server_id']); $series[$k]['rows'][] = $row; }
	if ($home > 0) $series = array_filter($series, function ($s) use ($home) { return $s['home_id'] === $home; });
	echo '<table><tr><th>Agent</th><th>Home</th><th>RAM avg/peak</th><th>CPU avg/peak</th><th>Disk largest</th><th>Last seen</th></tr>';
	$allRam = array(); $allCpu = array(); $allDisk = array();
	foreach ($series as $s) {
		$running = array_values(array_filter($s['rows'], function ($x) { return $x['state'] === 'RUNNING'; }));
		$ramValues = array_filter(array_map(function ($x) { return $x['ram_b'] === null ? null : (float)$x['ram_b'] / 1048576; }, $running), function ($x) { return $x !== null; });
		$cpuValues = array_filter(array_map(function ($x) { return $x['cpu_cores'] === null ? null : (float)$x['cpu_cores']; }, $running), function ($x) { return $x !== null; });
		$diskValues = array_filter(array_map(function ($x) { return $x['disk_b'] === null ? null : (float)$x['disk_b'] / 1073741824; }, $s['rows']), function ($x) { return $x !== null; });
		echo '<tr><td>' . (int)$s['sid'] . '</td><td><a href="?m=status_history&amp;p=game&amp;range=' . urlencode($range) . '&amp;game_key=' . urlencode($game) . '&amp;home_id=' . (int)$s['home_id'] . '">' . (int)$s['home_id'] . '</a></td><td>' . (count($ramValues) ? round(array_sum($ramValues) / count($ramValues), 1) : '-') . ' / ' . (count($ramValues) ? round(max($ramValues), 1) : '-') . ' MB</td><td>' . (count($cpuValues) ? round(array_sum($cpuValues) / count($cpuValues), 2) : '-') . ' / ' . (count($cpuValues) ? round(max($cpuValues), 2) : '-') . '</td><td>' . (count($diskValues) ? round(max($diskValues), 2) : '-') . ' GB</td><td>' . htmlspecialchars(sv_fmt_time(end($s['rows'])['sampled_at'], sv_tz($db))) . '</td></tr>';
		$ram = array(); $cpu = array(); $disk = array();
		foreach ($running as $x) { $ram[] = array((int)$x['sampled_at'], $x['ram_b'] === null ? null : (float)$x['ram_b'] / 1048576); $cpu[] = array((int)$x['sampled_at'], $x['cpu_cores'] === null ? null : (float)$x['cpu_cores']); }
		foreach ($s['rows'] as $x) $disk[] = array((int)$x['sampled_at'], $x['disk_b'] === null ? null : (float)$x['disk_b'] / 1073741824);
		$allRam = array_merge($allRam, $ram); $allCpu = array_merge($allCpu, $cpu); $allDisk = array_merge($allDisk, $disk);
		$common = array('t_from'=>$from,'t_to'=>$now,'tz'=>sv_tz($db),'step'=>$r['step']);
		echo '<h3>Agent ' . (int)$s['sid'] . ', home ' . (int)$s['home_id'] . '</h3>';
		echo ch_block('game-ram-' . (int)$s['home_id'], 'RAM (MB)', array(array('label'=>'running','color'=>'#4aa3df','width'=>2,'points'=>$ram)), $common + array('unit'=>'MB'), array_map(function($x){return array($x[0],$x[1],$x[1]);}, $ram));
		echo ch_block('game-cpu-' . (int)$s['home_id'], 'CPU cores', array(array('label'=>'running','color'=>'#5cb85c','width'=>2,'points'=>$cpu)), $common + array('unit'=>''), array_map(function($x){return array($x[0],$x[1],$x[1]);}, $cpu));
		echo ch_block('game-disk-' . (int)$s['home_id'], 'Disk (GB)', array(array('label'=>'largest','color'=>'#f0ad4e','width'=>2,'points'=>$disk)), $common + array('unit'=>'GB'), array_map(function($x){return array($x[0],$x[1],$x[1]);}, $disk));
	}
	echo '</table>';
	$common = array('t_from'=>$from,'t_to'=>$now,'tz'=>sv_tz($db),'step'=>$r['step']);
	foreach (array(array('all-ram','RAM across all homes (MB)',$allRam,'#4aa3df'), array('all-cpu','CPU cores across all homes',$allCpu,'#5cb85c'), array('all-disk','Largest disk across all homes (GB)',$allDisk,'#f0ad4e')) as $chart) {
		$points = array_map(function ($x) { return array($x[0], $x[1], $x[1]); }, $chart[2]);
		echo ch_block($chart[0], $chart[1], array(array('label'=>'running/largest','color'=>$chart[3],'width'=>2,'points'=>$chart[2])), $common, $points);
	}
	echo "<p><a href='?m=server'>&larr; Remote servers</a></p>";
}

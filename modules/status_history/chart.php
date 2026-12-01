<?php
/* Resource history charts for one server (admin). Linked from the Remote servers page. */

require_once __DIR__ . '/includes/status_view.php';
require_once __DIR__ . '/includes/chart_lib.php';

function ch_rows($db, $sid, $source, $from)
{
	$sid = (int)$sid;
	$from = (int)$from;
	if ($source === 'sample') {
		$sql = "SELECT sampled_at, is_up, cpu_pct, ram_pct, disk_pct, net_in_bytes_s, net_out_bytes_s, load1 FROM DB_PREFIXstatus_sample WHERE remote_server_id = $sid AND sampled_at >= $from ORDER BY sampled_at ASC";
	} else {
		$table = $source === 'day' ? 'status_day' : 'status_hour';
		$sql = "SELECT bucket_start, samples, up_samples, cpu_avg, cpu_max, ram_avg, ram_max, disk_avg, disk_max, net_in_avg, net_in_max, net_out_avg, net_out_max, load_max FROM DB_PREFIX$table WHERE remote_server_id = $sid AND bucket_start >= $from ORDER BY bucket_start ASC";
	}
	$rows = $db->resultQuery($sql);
	return is_array($rows) ? $rows : array();
}

function ch_page_limits($db)
{
	try {
		$rows = $db->resultQuery("SELECT headroom_ram_pct, headroom_disk_pct FROM DB_PREFIXbilling_config WHERE game_key = '__global__' ORDER BY config_id ASC LIMIT 1");
	} catch (Throwable $e) {
		$rows = false;
	}
	return ch_limits(is_array($rows) && isset($rows[0]) ? $rows[0] : null);
}

function exec_module()
{
	global $db;
	$tz = sv_tz($db);
	$servers = sv_servers($db);
	$sid = isset($_GET['rhost_id']) ? (int)$_GET['rhost_id'] : 0;
	$range = ch_clean_range(isset($_GET['range']) ? $_GET['range'] : '');
	$server = null;
	foreach ($servers as $row) {
		if ((int)$row['remote_server_id'] === $sid) {
			$server = $row;
		}
	}
	echo "<style>.ch-tabs a{margin-right:14px}.ch-tabs .on{font-weight:bold;text-decoration:underline}.ch-box{margin:20px 0}.ch-legend{font-size:12px;margin:2px 0 4px 50px}.ch-note{font-size:13px;margin:4px 0}.ch-bad{color:#d9534f}.ch-ok{color:#5cb85c}.ch-empty{opacity:.7}</style>\n";
	echo "<h2>Resource history</h2>\n";
	if ($server === null) {
		echo "<p>Choose a server:</p><p class='ch-tabs'>";
		foreach ($servers as $row) {
			echo "<a href='?m=status_history&amp;p=chart&amp;rhost_id=" . (int)$row['remote_server_id'] . "'>" . htmlspecialchars($row['remote_server_name']) . "</a>";
		}
		echo "</p><p><a href='?m=server'>&larr; Remote servers</a></p>";
		return;
	}

	$cfgRange = ch_ranges()[$range];
	$now = time();
	$from = $now - $cfgRange['seconds'];
	$rows = ch_rows($db, $sid, $cfgRange['source'], $from);
	$limits = ch_page_limits($db);
	$base = '?m=status_history&amp;p=chart&amp;rhost_id=' . $sid;

	echo "<h3>" . htmlspecialchars($server['remote_server_name']) . "</h3>\n";
	echo "<p class='ch-tabs'>";
	foreach (ch_ranges() as $key => $r) {
		echo "<a" . ($key === $range ? " class='on'" : '') . " href='$base&amp;range=$key'>" . htmlspecialchars($r['label']) . "</a>";
	}
	echo "</p>\n<p class='ch-tabs'>";
	foreach ($servers as $row) {
		$other = (int)$row['remote_server_id'];
		echo "<a" . ($other === $sid ? " class='on'" : '') . " href='?m=status_history&amp;p=chart&amp;rhost_id=$other&amp;range=$range'>" . htmlspecialchars($row['remote_server_name']) . "</a>";
	}
	echo "</p>\n";

	$pts = array();
	foreach (array('cpu', 'ram', 'disk', 'load', 'net_in', 'net_out', 'up') as $m) {
		$pts[$m] = ch_points_from_rows($rows, $cfgRange['source'], $m);
	}
	$common = array('t_from' => $from, 't_to' => $now, 'tz' => $tz, 'step' => $cfgRange['step']);

	// What is under pressure in this range
	$pressure = array();
	foreach (array('ram' => 'RAM', 'disk' => 'Disk') as $m => $label) { // CPU has no limit: it is shown below for information
		$p = ch_pressure($pts[$m], $limits[$m]);
		if ($p['over'] > 0) {
			$pressure[] = htmlspecialchars($label) . ' was over ' . (int)$limits[$m] . '% in ' . (int)$p['over'] . ' of ' . (int)$p['of'] . ' readings';
		}
	}
	echo $pressure
		? "<p class='ch-bad'><strong>Under pressure:</strong> " . implode('; ', $pressure) . ".</p>\n"
		: "<p class='ch-ok'>Nothing went over its limit in this range.</p>\n";
	echo "<p class='ch-note'>Limits are the global allowances set in the Game Catalog (Billing, Game Catalog). " . ($cfgRange['source'] === 'sample' ? 'Live readings, about every two minutes.' : 'Each point is an hour or a day: the blue line is its average, the orange line its peak.') . "</p>\n";

	echo ch_block('cpu', 'CPU (information only)', ch_series_for($pts['cpu'], $cfgRange['source']), $common + array('unit' => '%', 'ymax' => 100), $pts['cpu']);
	foreach (array('ram' => 'RAM', 'disk' => 'Disk') as $id => $title) {
		echo ch_block($id, $title, ch_series_for($pts[$id], $cfgRange['source']), $common + array('unit' => '%', 'ymax' => 100), $pts[$id], $limits[$id]);
	}
	echo ch_block('load', 'Load average' . ($cfgRange['source'] === 'sample' ? '' : ' (peak)'), ch_series_for($pts['load'], $cfgRange['source']), $common + array('unit' => ''), $pts['load']);
	echo ch_block('net_in', 'Network in', ch_series_for($pts['net_in'], $cfgRange['source']), $common + array('unit' => 'B/s'), $pts['net_in']);
	echo ch_block('net_out', 'Network out', ch_series_for($pts['net_out'], $cfgRange['source']), $common + array('unit' => 'B/s'), $pts['net_out']);
	echo ch_block('up', 'Availability', ch_series_for($pts['up'], $cfgRange['source']), $common + array('unit' => '%', 'ymax' => 100), $pts['up']);
	echo "<p><a href='?m=server'>&larr; Remote servers</a></p>\n";
}

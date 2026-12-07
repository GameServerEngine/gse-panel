<?php
/*
 * Charts of a server's resource history, drawn on the server as SVG (no scripts, readable on a phone).
 * Everything here is plain logic with no database, so it is unit tested directly; chart.php reads the rows.
 *
 * A "point" is [timestamp, average, peak]; a missing reading is null and leaves a gap in the line.
 */

function ch_ranges()
{
	return array(
		'30m' => array('label' => '30 minutes', 'seconds' => 1800, 'source' => 'sample', 'step' => 130),
		'1h' => array('label' => '1 hour', 'seconds' => 3600, 'source' => 'sample', 'step' => 130),
		'6h' => array('label' => '6 hours', 'seconds' => 21600, 'source' => 'sample', 'step' => 130),
		'24h' => array('label' => '24 hours', 'seconds' => 86400, 'source' => 'sample', 'step' => 130),
		'5d' => array('label' => '5 days', 'seconds' => 432000, 'source' => 'hour', 'step' => 3600),
		'10d' => array('label' => '10 days', 'seconds' => 864000, 'source' => 'hour', 'step' => 3600),
		'30d' => array('label' => '30 days', 'seconds' => 2592000, 'source' => 'day', 'step' => 86400),
		'3mo' => array('label' => '3 months', 'seconds' => 7776000, 'source' => 'day', 'step' => 86400),
		'6mo' => array('label' => '6 months', 'seconds' => 15724800, 'source' => 'day', 'step' => 86400),
	);
}

function ch_clean_range($value)
{
	return isset(ch_ranges()[(string)$value]) ? (string)$value : '24h';
}

/** The RAM and disk allowance limits (percent) from the Game Catalog page, with the same defaults as the order site. CPU has no limit. */
function ch_limits($row)
{
	$out = array('ram' => 70, 'disk' => 85);
	if (is_array($row)) {
		foreach (array('ram' => 'headroom_ram_pct', 'disk' => 'headroom_disk_pct') as $k => $col) {
			$v = isset($row[$col]) ? (int)$row[$col] : 0;
			if ($v >= 1 && $v <= 100) {
				$out[$k] = $v;
			}
		}
	}
	return $out;
}

function ch_num($v)
{
	return ($v === null || $v === '' || !is_numeric($v)) ? null : (float)$v;
}

/** Rows from status_sample, status_hour or status_day as points for one metric: cpu, ram, disk, load, net_in, net_out, up. */
function ch_points_from_rows(array $rows, $source, $metric)
{
	$sample = array('cpu' => 'cpu_pct', 'ram' => 'ram_pct', 'disk' => 'disk_pct', 'load' => 'load1', 'net_in' => 'net_in_bytes_s', 'net_out' => 'net_out_bytes_s');
	$points = array();
	foreach ($rows as $r) {
		if ($source === 'sample') {
			$t = (int)($r['sampled_at'] ?? 0);
			if ($metric === 'up') {
				$v = ch_num($r['is_up'] ?? null);
				$v = $v === null ? null : ($v >= 1 ? 100.0 : 0.0);
			} else {
				$v = ch_num($r[$sample[$metric]] ?? null);
			}
			$points[] = array($t, $v, $v);
			continue;
		}
		$t = (int)($r['bucket_start'] ?? 0);
		if ($metric === 'up') {
			$n = ch_num($r['samples'] ?? null);
			$u = ch_num($r['up_samples'] ?? null);
			$v = ($n !== null && $n > 0 && $u !== null) ? 100.0 * $u / $n : null;
			$points[] = array($t, $v, $v);
		} elseif ($metric === 'load') {
			$points[] = array($t, null, ch_num($r['load_max'] ?? null)); // the rollups keep only the peak of the load
		} else {
			$points[] = array($t, ch_num($r[$metric . '_avg'] ?? null), ch_num($r[$metric . '_max'] ?? null));
		}
	}
	usort($points, function ($a, $b) { return $a[0] <=> $b[0]; });
	return $points;
}

/** The chart lines for one metric: a single line for live readings, average and peak for the rollups. */
function ch_series_for(array $points, $source, $label = '')
{
	if ($source === 'sample') {
		$line = array();
		foreach ($points as $p) {
			$line[] = array($p[0], $p[1]);
		}
		return array(array('label' => $label === '' ? 'reading' : $label, 'color' => '#4aa3df', 'width' => 2, 'points' => $line));
	}
	$avg = array();
	$max = array();
	foreach ($points as $p) {
		$avg[] = array($p[0], $p[1]);
		$max[] = array($p[0], $p[2]);
	}
	$series = array();
	if (array_filter($avg, function ($p) { return $p[1] !== null; })) {
		$series[] = array('label' => 'average', 'color' => '#4aa3df', 'width' => 2, 'points' => $avg);
	}
	$series[] = array('label' => 'peak', 'color' => '#f0ad4e', 'width' => 1.2, 'points' => $max);
	return $series;
}

/** How often the peak (or the reading) went over a limit: array(over, of). */
function ch_pressure(array $points, $limit)
{
	$over = 0;
	$of = 0;
	foreach ($points as $p) {
		$v = $p[2] !== null ? $p[2] : $p[1];
		if ($v === null) {
			continue;
		}
		$of++;
		if ($v > $limit) {
			$over++;
		}
	}
	return array('over' => $over, 'of' => $of);
}

/** Average of the averages and the highest peak with its time: array(avg, peak, peak_at), nulls when there is no data. */
function ch_summary(array $points)
{
	$sum = 0.0;
	$n = 0;
	$peak = null;
	$peak_at = null;
	foreach ($points as $p) {
		if ($p[1] !== null) {
			$sum += $p[1];
			$n++;
		}
		$v = $p[2] !== null ? $p[2] : $p[1];
		if ($v !== null && ($peak === null || $v > $peak)) {
			$peak = $v;
			$peak_at = $p[0];
		}
	}
	return array('avg' => $n ? $sum / $n : null, 'peak' => $peak, 'peak_at' => $peak_at);
}

function ch_nice_max($m)
{
	if ($m <= 0) {
		return 1.0;
	}
	$base = pow(10, floor(log10($m)));
	foreach (array(1, 2, 5, 10) as $k) {
		if ($m <= $k * $base) {
			return (float)($k * $base);
		}
	}
	return (float)(10 * $base);
}

function ch_fmt_value($v, $unit)
{
	if ($v === null) {
		return '-';
	}
	if ($unit === '%') {
		return round($v, 1) . '%';
	}
	if ($unit === 'B/s') {
		foreach (array(array(1073741824, 'GB/s'), array(1048576, 'MB/s'), array(1024, 'KB/s')) as $s) {
			if ($v >= $s[0]) {
				return round($v / $s[0], 1) . ' ' . $s[1];
			}
		}
		return round($v) . ' B/s';
	}
	return (string)round($v, 2);
}

function ch_fmt_time($ts, $tz)
{
	$d = new DateTime('@' . (int)$ts);
	$d->setTimezone(new DateTimeZone($tz));
	return $d->format('M j g:i A');
}

/**
 * One chart as an SVG string. $series: list of array(label, color, width, points => list of [t, value|null]).
 * $o: title, unit ('%', 'B/s' or ''), ymax (null = automatic), limit (null or a number on the same scale), t_from, t_to,
 * tz, step (seconds between readings: a longer silence leaves a gap), width, height.
 */
function ch_svg(array $series, array $o)
{
	$have = false;
	$maxv = 0.0;
	foreach ($series as $s) {
		foreach ($s['points'] as $p) {
			if ($p[1] !== null) {
				$have = true;
				$maxv = max($maxv, $p[1]);
			}
		}
	}
	if (!$have) {
		return "<p class='ch-empty'>No readings in this range yet.</p>";
	}
	$W = (int)(isset($o['width']) ? $o['width'] : 640);
	$H = (int)(isset($o['height']) ? $o['height'] : 220);
	$L = 50; $R = 12; $T = 12; $B = 28;
	$pw = $W - $L - $R;
	$ph = $H - $T - $B;
	$unit = (string)(isset($o['unit']) ? $o['unit'] : '');
	$tz = (string)(isset($o['tz']) ? $o['tz'] : 'UTC');
	$limit = isset($o['limit']) ? $o['limit'] : null;
	$ymax = isset($o['ymax']) ? (float)$o['ymax'] : ch_nice_max(max($maxv, $limit !== null ? $limit : 0) * 1.05);
	$t0 = (int)$o['t_from'];
	$t1 = max($t0 + 1, (int)$o['t_to']);
	$step = max(1, (int)(isset($o['step']) ? $o['step'] : 3600));
	$f = function ($n) { return number_format($n, 1, '.', ''); };
	$x = function ($t) use ($L, $pw, $t0, $t1) { return $L + max(0, min(1, ($t - $t0) / ($t1 - $t0))) * $pw; };
	$y = function ($v) use ($T, $ph, $ymax) { return $T + $ph - max(0, min($v, $ymax)) / $ymax * $ph; };

	$title = htmlspecialchars((string)(isset($o['title']) ? $o['title'] : 'chart'), ENT_QUOTES);
	$svg = "<svg viewBox='0 0 $W $H' width='100%' xmlns='http://www.w3.org/2000/svg' role='img' aria-label='$title' style='max-width:{$W}px;display:block'>";
	for ($i = 0; $i <= 4; $i++) {
		$gv = $ymax * $i / 4;
		$gy = $f($y($gv));
		$svg .= "<line x1='$L' x2='" . ($W - $R) . "' y1='$gy' y2='$gy' stroke='#3a4350' stroke-width='1'/>";
		$svg .= "<text x='" . ($L - 6) . "' y='" . $f($y($gv) + 4) . "' text-anchor='end' font-size='11' fill='#9aa5b1'>" . htmlspecialchars(ch_fmt_value($gv, $unit)) . "</text>";
	}
	if ($limit !== null && $limit > 0 && $limit <= $ymax) {
		$ly = $f($y($limit));
		$svg .= "<line class='ch-limit' x1='$L' x2='" . ($W - $R) . "' y1='$ly' y2='$ly' stroke='#d9534f' stroke-width='1.2' stroke-dasharray='5 4'/>";
		$svg .= "<text x='" . ($W - $R - 2) . "' y='" . $f($y($limit) - 4) . "' text-anchor='end' font-size='11' fill='#d9534f'>limit " . htmlspecialchars(ch_fmt_value($limit, $unit)) . "</text>";
	}
	foreach (array(array($t0, 'start'), array(($t0 + $t1) / 2, 'middle'), array($t1, 'end')) as $xl) {
		$svg .= "<text x='" . $f($x($xl[0])) . "' y='" . ($H - 8) . "' text-anchor='{$xl[1]}' font-size='11' fill='#9aa5b1'>" . htmlspecialchars(ch_fmt_time((int)$xl[0], $tz)) . "</text>";
	}
	foreach ($series as $s) {
		$runs = array();
		$run = array();
		$prev = null;
		foreach ($s['points'] as $p) {
			if ($p[1] === null || ($prev !== null && $p[0] - $prev > 2.5 * $step)) {
				if ($run) { $runs[] = $run; }
				$run = array();
			}
			if ($p[1] !== null) {
				$run[] = $p;
				$prev = $p[0];
			} else {
				$prev = null;
			}
		}
		if ($run) { $runs[] = $run; }
		$color = htmlspecialchars((string)$s['color'], ENT_QUOTES);
		$w = (float)$s['width'];
		foreach ($runs as $r) {
			if (count($r) === 1) {
				$svg .= "<circle cx='" . $f($x($r[0][0])) . "' cy='" . $f($y($r[0][1])) . "' r='2.5' fill='$color'/>";
				continue;
			}
			$pts = array();
			foreach ($r as $p) {
				$pts[] = $f($x($p[0])) . ',' . $f($y($p[1]));
			}
			$svg .= "<polyline fill='none' stroke='$color' stroke-width='$w' stroke-linejoin='round' points='" . implode(' ', $pts) . "'/>";
		}
	}
	return $svg . '</svg>';
}

/** One titled chart with its legend and a line of numbers: average, peak and when, and how often a limit was passed. */
function ch_block($id, $title, array $series, array $o, array $points, $limit = null)
{
	$unit = isset($o['unit']) ? $o['unit'] : '';
	$tz = isset($o['tz']) ? $o['tz'] : 'UTC';
	$o['title'] = $title;
	if ($limit !== null) {
		$o['limit'] = $limit;
	}
	$html = "<div class='ch-box' id='" . htmlspecialchars($id, ENT_QUOTES) . "'><h3>" . htmlspecialchars($title) . "</h3>";
	$html .= ch_svg($series, $o);
	$legend = '';
	foreach ($series as $s) {
		$legend .= "<span><span style='color:" . htmlspecialchars($s['color'], ENT_QUOTES) . "'>&#9632;</span> " . htmlspecialchars($s['label']) . "</span> ";
	}
	$html .= "<div class='ch-legend'>" . $legend . "</div>";
	$sum = ch_summary($points);
	if ($sum['peak'] !== null) {
		$note = ($sum['avg'] !== null ? 'Average ' . ch_fmt_value($sum['avg'], $unit) . ', ' : '') . 'peak ' . ch_fmt_value($sum['peak'], $unit)
			. ' at ' . ch_fmt_time($sum['peak_at'], $tz) . '.';
		$note = htmlspecialchars($note);
		if ($limit !== null) {
			$p = ch_pressure($points, $limit);
			$note .= $p['over'] > 0
				? " <span class='ch-bad'>Over the limit in " . (int)$p['over'] . ' of ' . (int)$p['of'] . ' readings.</span>'
				: " <span class='ch-ok'>Never over the limit.</span>";
		}
		$html .= "<p class='ch-note'>" . $note . "</p>";
	}
	return $html . "</div>";
}

<?php
// Resource history charts: plain logic, no database. Run from anywhere:  php modules/status_history/tests/chart_lib_test.php
require_once dirname(__DIR__) . '/includes/chart_lib.php';
function ct_assert($ok, $m) { if (!$ok) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "PASS: $m\n"; }

/* ---------- ranges and limits ---------- */
ct_assert(array_keys(ch_ranges()) === array('30m', '1h', '6h', '24h', '5d', '10d', '30d', '3mo', '6mo') && ch_ranges()['24h']['source'] === 'sample' && ch_ranges()['5d']['source'] === 'hour' && ch_ranges()['30d']['source'] === 'day' && ch_clean_range('nope') === '24h' && ch_clean_range('') === '24h', 'ranges map to the requested source and unknown values fall back to 24 hours');
ct_assert(ch_limits(null) === array('ram' => 70, 'disk' => 85) && ch_limits(array('headroom_cpu_pct' => '60', 'headroom_ram_pct' => '60', 'headroom_disk_pct' => '101')) === array('ram' => 60, 'disk' => 85), 'RAM and disk limits come from the Game Catalog allowances, bad values fall back to the defaults, and CPU has no limit');

/* ---------- rows to points ---------- */
$hours = array(
	array('bucket_start' => 7200, 'samples' => 30, 'up_samples' => 30, 'cpu_avg' => '10.5', 'cpu_max' => '40', 'load_max' => '1.5', 'net_in_avg' => '1000', 'net_in_max' => '5000'),
	array('bucket_start' => 3600, 'samples' => 30, 'up_samples' => 15, 'cpu_avg' => null, 'cpu_max' => null, 'load_max' => null),
	array('bucket_start' => 10800, 'samples' => 0, 'up_samples' => 0, 'cpu_avg' => '', 'cpu_max' => '', 'load_max' => '2'),
);
$p = ch_points_from_rows($hours, 'hour', 'cpu');
ct_assert(array_column($p, 0) === array(3600, 7200, 10800), 'points are in time order');
ct_assert($p[1] === array(7200, 10.5, 40.0) && $p[0][1] === null && $p[2][1] === null, 'an hour gives its average and peak; a missing reading is null');
$u = ch_points_from_rows($hours, 'hour', 'up');
ct_assert($u[0][1] === 50.0 && $u[1][1] === 100.0 && $u[2][1] === null, 'availability is the share of up readings, and unknown when there were none');
$l = ch_points_from_rows($hours, 'hour', 'load');
ct_assert($l[1] === array(7200, null, 1.5), 'the rollups keep only the peak of the load');
$samples = array(array('sampled_at' => 100, 'is_up' => 1, 'cpu_pct' => '5', 'ram_pct' => '30', 'disk_pct' => '86', 'net_in_bytes_s' => '10', 'net_out_bytes_s' => '20', 'load1' => '0.5'),
	array('sampled_at' => 230, 'is_up' => 0, 'cpu_pct' => null, 'ram_pct' => null, 'disk_pct' => null, 'net_in_bytes_s' => null, 'net_out_bytes_s' => null, 'load1' => null));
ct_assert(ch_points_from_rows($samples, 'sample', 'disk') === array(array(100, 86.0, 86.0), array(230, null, null)), 'live readings are one value each');
ct_assert(ch_points_from_rows($samples, 'sample', 'up') === array(array(100, 100.0, 100.0), array(230, 0.0, 0.0)), 'a live reading is up (100) or down (0)');

/* ---------- series, pressure, summary ---------- */
ct_assert(count(ch_series_for($p, 'hour')) === 2 && ch_series_for($p, 'hour')[0]['label'] === 'average' && ch_series_for($p, 'hour')[1]['label'] === 'peak', 'rollups draw an average line and a peak line');
ct_assert(count(ch_series_for($l, 'hour')) === 1 && ch_series_for($l, 'hour')[0]['label'] === 'peak', 'with only peaks (load) there is just the peak line');
ct_assert(count(ch_series_for(ch_points_from_rows($samples, 'sample', 'cpu'), 'sample')) === 1, 'live readings draw one line');
ct_assert(ch_pressure($p, 30) === array('over' => 1, 'of' => 1) && ch_pressure($p, 50) === array('over' => 0, 'of' => 1), 'pressure counts readings whose peak passed the limit, ignoring missing ones');
$sum = ch_summary($p);
ct_assert($sum['avg'] === 10.5 && $sum['peak'] === 40.0 && $sum['peak_at'] === 7200, 'the summary has the average, the highest peak and when');
ct_assert(ch_summary(array()) === array('avg' => null, 'peak' => null, 'peak_at' => null), 'no data, no summary');

/* ---------- values ---------- */
ct_assert(ch_nice_max(0) === 1.0 && ch_nice_max(7.3) === 10.0 && ch_nice_max(1.2) === 2.0 && ch_nice_max(31) === 50.0 && ch_nice_max(100) === 100.0, 'automatic scales are 1, 2, 5 times a power of ten');
ct_assert(ch_fmt_value(12.34, '%') === '12.3%' && ch_fmt_value(null, '%') === '-' && ch_fmt_value(1536, 'B/s') === '1.5 KB/s' && ch_fmt_value(3 * 1048576, 'B/s') === '3 MB/s' && ch_fmt_value(12, 'B/s') === '12 B/s' && ch_fmt_value(0.456, '') === '0.46', 'values are shown with their unit');

/* ---------- the drawing ---------- */
$t1 = 1800000000; $t0 = $t1 - 6 * 3600;
$pts = array();
for ($i = 0; $i < 10; $i++) { $pts[] = array($t0 + $i * 3600 * 0.6, $i == 4 ? null : 10.0 + $i * 8, 20.0 + $i * 8); }
$o = array('t_from' => $t0, 't_to' => $t1, 'tz' => 'America/Chicago', 'step' => 3600 * 0.6, 'unit' => '%', 'ymax' => 100, 'title' => 'CPU <b>"x"</b>');
$svg = ch_svg(ch_series_for($pts, 'hour'), $o + array('limit' => 70));
ct_assert(strpos($svg, '<svg ') === 0 && substr($svg, -6) === '</svg>' && strpos($svg, 'viewBox=\'0 0 640 220\'') !== false, 'a chart is one SVG that scales to its box');
ct_assert(substr_count($svg, '<polyline') === 3, 'a missing reading leaves a gap: the average line is cut in two, the peak line is whole');
ct_assert(strpos($svg, 'ch-limit') !== false && strpos($svg, 'limit 70%') !== false && strpos($svg, 'stroke-dasharray') !== false, 'the limit is a dashed red line with its value');
ct_assert(strpos($svg, '<b>') === false && strpos($svg, '&lt;b&gt;') !== false, 'a title is text, never markup');
preg_match_all('/points=\'([^\']+)\'/', $svg, $m);
$inside = true;
foreach ($m[1] as $line) { foreach (explode(' ', $line) as $xy) { list($x, $y) = explode(',', $xy); if ($x < 0 || $x > 640 || $y < 0 || $y > 220) $inside = false; } }
ct_assert($inside, 'every point is inside the chart');
$gap = ch_svg(array(array('label' => 'a', 'color' => '#fff', 'width' => 2, 'points' => array(array($t0, 10.0), array($t0 + 600, 20.0), array($t0 + 9000, 30.0), array($t0 + 9600, 40.0)))), array('t_from' => $t0, 't_to' => $t1, 'tz' => 'UTC', 'step' => 600, 'unit' => '%', 'ymax' => 100));
ct_assert(substr_count($gap, '<polyline') === 2, 'a long silence between readings (a machine that was down) is a gap, not a line');
$one = ch_svg(array(array('label' => 'a', 'color' => '#fff', 'width' => 2, 'points' => array(array($t0 + 100, 10.0)))), array('t_from' => $t0, 't_to' => $t1, 'tz' => 'UTC', 'step' => 600, 'unit' => '%', 'ymax' => 100));
ct_assert(strpos($one, '<circle') !== false && strpos($one, '<polyline') === false, 'a single reading is a dot');
ct_assert(strpos(ch_svg(array(array('label' => 'a', 'color' => '#fff', 'width' => 2, 'points' => array(array($t0, null)))), $o), 'No readings in this range yet') !== false, 'no readings: a plain message, not an empty chart');
$auto = ch_svg(array(array('label' => 'in', 'color' => '#fff', 'width' => 2, 'points' => array(array($t0, 1000.0), array($t0 + 600, 3000000.0)))), array('t_from' => $t0, 't_to' => $t1, 'tz' => 'UTC', 'step' => 600, 'unit' => 'B/s'));
ct_assert(strpos($auto, 'MB/s') !== false, 'an automatic scale labels its axis with readable units');

$block = ch_block('disk', 'Disk', ch_series_for($pts, 'hour'), $o, $pts, 70);
ct_assert(strpos($block, "id='disk'") !== false && strpos($block, '<h3>Disk</h3>') !== false && strpos($block, 'Over the limit in') !== false && strpos($block, 'peak') !== false, 'a block has an anchor, a title, a legend and the numbers with the pressure');
$calm = ch_block('cpu', 'CPU', ch_series_for($pts, 'hour'), $o, $pts, 95);
ct_assert(strpos($calm, 'Never over the limit') !== false, 'a resource that stayed under its limit says so');
echo "All chart tests passed.\n";

<?php
// Measured usage is only a hint: idle, single, unknown and incomplete samples give no numbers, and measured numbers
// never change a requirement by themselves. Plain logic, no database. Run:  php modules/billing/tests/AllocationMeasuredTest.php

require_once __DIR__ . '/../includes/placement_estimate.php';
require_once __DIR__ . '/../includes/allocation_measured.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        echo 'FAIL: ' . $what . "\n";
    }
}

$now = 1800000000;

/** $count running samples with the given players and RAM (GB), on one instance. */
function make_samples(int $count, ?int $players, float $ramGb, int $at, string $instance = '7/1'): array
{
    $rows = array();
    for ($i = 0; $i < $count; $i++) {
        $rows[] = array('instance' => $instance, 'state' => 'RUNNING', 'players' => $players, 'ram_b' => (int)($ramGb * 1073741824),
            'cpu_cores' => 1.5, 'disk_b' => (int)(6.5 * 1073741824), 'sampled_at' => $at - $i);
    }
    return $rows;
}

// Samples with players are counted and give RAM numbers.
$good = measured_summarize(make_samples(40, 10, 4.0, $now - 3600));
check($good['active_samples'] === 40 && $good['max_players'] === 10, 'good data is counted');
check($good['ram_p95_b'] === (int)(4.0 * 1073741824), 'the P95 RAM is what was seen');
check(measured_gb_text($good['ram_p95_b']) === '4.0 GB', 'the hint is written in GB');

// Idle servers give no RAM numbers, however many samples there are.
$idle = measured_summarize(make_samples(500, 0, 1.0, $now - 3600));
check($idle['active_samples'] === 0 && $idle['idle_samples'] === 500 && $idle['ram_p95_b'] === 0, 'an idle server gives no numbers');

// Unknown player count: counted as unknown, no numbers kept.
$unknownPlayers = measured_summarize(make_samples(100, null, 1.0, $now - 60));
check($unknownPlayers['unknown_samples'] === 100 && $unknownPlayers['active_samples'] === 0 && $unknownPlayers['ram_p95_b'] === 0, 'unknown occupancy is unknown');

// Incomplete samples (no RAM) are unknown, and a stopped server is ignored.
$incomplete = make_samples(5, 4, 1.0, $now);
$incomplete[0]['ram_b'] = null;
$incomplete[1]['state'] = 'STOPPED';
$summary = measured_summarize($incomplete);
check($summary['unknown_samples'] === 1 && $summary['active_samples'] === 3, 'incomplete and stopped samples are not measured');

// Merging days keeps the larger peaks, adds counts and never lowers a P95.
$small = measured_summarize(make_samples(20, 5, 2.0, $now - 100, '7/1'));
$big = measured_summarize(make_samples(20, 12, 6.0, $now - 50, '8/2'));
$merged = measured_merge($small, $big);
check($merged['active_samples'] === 40 && $merged['max_players'] === 12 && count($merged['instances']) === 2, 'merge adds counts, keeps the most players and both instances');
check($merged['ram_p95_b'] === $big['ram_p95_b'], 'merged P95 is never lower than either part');

// The measured numbers never reach the requirement: the demand has no measured source and no measured mode.
$default = placement_effective_demand('dayz', 1, null, null);
$oldMode = placement_effective_demand('dayz', 1, array('mode' => 'measured', 'ram_base_mb' => 9000.0), null);
check($oldMode['ram_bytes'] === $default['ram_bytes'] && $oldMode['source'] !== 'measured', 'an old MEASURED mode row is read as the default');
check(!function_exists('measured_approve') && !function_exists('measured_review'), 'there is no approve measured requirements flow');

echo $failures === 0 ? "OK\n" : $failures . " failure(s)\n";
exit($failures === 0 ? 0 : 1);

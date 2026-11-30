<?php
// Measured requirements (spec section 18, test 26): unreliable data never replaces approved requirements.
// Plain logic, no database. Run:  php modules/billing/tests/AllocationMeasuredTest.php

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
$current = array('ram_base_mb' => 2048.0, 'ram_slot_mb' => 100.0, 'cpu_base' => 1.0, 'cpu_slot' => 0.05, 'disk_gb' => 10.0, 'staging_gb' => 2.5);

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

// Good data: 40 samples with 10 players, recent, known build and operating system.
$good = measured_summarize(make_samples(40, 10, 4.0, $now - 3600));
check($good['active_samples'] === 40 && $good['max_players'] === 10, 'good data is counted');
$review = measured_review($good, $current, '1.2.3', array('windows'), $now);
check($review['reliable'] === true && $review['recommended'] !== null, 'good data is reliable');
check(abs($review['recommended']['disk_gb'] - 6.5) < 0.05, 'disk comes from the measured install size');
check($review['recommended']['ram_base_mb'] === 3096.0, 'RAM base = P95 4096 MB minus 10 players x 100 MB');

// Idle servers never qualify, however many samples there are.
$idle = measured_summarize(make_samples(500, 0, 1.0, $now - 3600));
$review = measured_review($idle, $current, '1.2.3', array('linux'), $now);
check(!$review['reliable'] && $review['recommended'] === null, 'an idle server is not reliable');

// A single measurement does not qualify.
$single = measured_summarize(make_samples(1, 20, 1.0, $now - 60));
check(!measured_review($single, $current, '1.2.3', array('linux'), $now)['reliable'], 'one sample is not reliable');

// Unknown player count: counted as unknown, no numbers kept.
$unknownPlayers = measured_summarize(make_samples(100, null, 1.0, $now - 60));
check($unknownPlayers['unknown_samples'] === 100 && $unknownPlayers['active_samples'] === 0, 'unknown occupancy is unknown');
check(!measured_review($unknownPlayers, $current, '1.2.3', array('linux'), $now)['reliable'], 'unknown occupancy is not reliable');

// Incomplete samples (no RAM) are unknown, and a stopped server is ignored.
$incomplete = make_samples(5, 4, 1.0, $now);
$incomplete[0]['ram_b'] = null;
$incomplete[1]['state'] = 'STOPPED';
$summary = measured_summarize($incomplete);
check($summary['unknown_samples'] === 1 && $summary['active_samples'] === 3, 'incomplete and stopped samples are not measured');

// Unidentified build, unknown operating system, stale data: each alone makes it unreliable.
check(!measured_review($good, $current, '', array('windows'), $now)['reliable'], 'unknown build is not reliable');
check(!measured_review($good, $current, '1.2.3', array(), $now)['reliable'], 'unknown operating system is not reliable');
$stale = measured_summarize(make_samples(40, 10, 4.0, $now - 20 * 86400));
check(!measured_review($stale, $current, '1.2.3', array('linux'), $now)['reliable'], 'old data is not reliable');

// Merging days keeps the larger peaks, adds counts and never lowers a P95.
$small = measured_summarize(make_samples(20, 5, 2.0, $now - 100, '7/1'));
$big = measured_summarize(make_samples(20, 12, 6.0, $now - 50, '8/2'));
$merged = measured_merge($small, $big);
check($merged['active_samples'] === 40 && $merged['max_players'] === 12 && count($merged['instances']) === 2, 'merge adds counts, keeps the most players and both instances');
check($merged['ram_p95_b'] === $big['ram_p95_b'], 'merged P95 is never lower than either part');

// A new build flags an approved profile for review; no approval means nothing to review.
$approved = array('approved_at' => $now, 'approved_build' => '1.2.3', 'current_build' => '1.2.3');
check(!measured_needs_review($approved), 'same build: no review needed');
$approved['current_build'] = '1.3.0';
check(measured_needs_review($approved), 'new build flags the profile for review');
check(!measured_needs_review(array('approved_at' => 0, 'approved_build' => '', 'current_build' => '2')), 'no approval: nothing to review');
check(!measured_needs_review(null), 'no row: nothing to review');

// Build labels are validated.
check(measured_valid_build('1.2.3-beta_4') && measured_valid_build('') && !measured_valid_build('a b') && !measured_valid_build('x; DROP'), 'build validation');

// Only an approved MEASURED game uses the measured numbers; the default is kept until approval.
$numbers = array('ram_base_mb' => 9000.0, 'ram_slot_mb' => 100.0, 'cpu_base' => 2.0, 'cpu_slot' => 0.05, 'disk_gb' => 6.5, 'staging_gb' => 2.5);
$default = placement_effective_demand('dayz', 1, null, null, null);
$unapproved = placement_effective_demand('dayz', 1, array('mode' => 'measured'), null, null);
check($unapproved['ram_bytes'] === $default['ram_bytes'] && $unapproved['source'] !== 'measured', 'MEASURED without approval keeps the default');
$withMeasured = placement_effective_demand('dayz', 1, array('mode' => 'measured'), null, $numbers);
check($withMeasured['source'] === 'measured' && $withMeasured['ram_bytes'] > $default['ram_bytes'], 'approved measured numbers are used');
$notMeasuredMode = placement_effective_demand('dayz', 1, array('mode' => 'default'), null, $numbers);
check($notMeasuredMode['ram_bytes'] === $default['ram_bytes'], 'measured numbers are ignored unless the mode is MEASURED');

echo $failures === 0 ? "OK\n" : $failures . " failure(s)\n";
exit($failures === 0 ? 0 : 1);

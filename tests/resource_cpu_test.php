<?php
// CPU normalization (reference cores, host rating, estimate on a host). No database.
//   php tests/resource_cpu_test.php
require_once dirname(__DIR__) . '/includes/resource_model.php';
require_once dirname(__DIR__) . '/modules/billing/includes/placement_estimate.php';

function cpu_check($ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

// A real report of tools/host_benchmark.sh (KVM Xeon E-2236, 8 threads).
$game4 = json_decode(file_get_contents(dirname(__DIR__) . '/docs/benchmarks/game4-2026-11-29.json'), true);
$rating = resource_cpu_host_rating($game4);
cpu_check($rating['known'] && $rating['threads'] === 8 && $rating['virtualization'] === 'kvm', 'the game4 benchmark gives a known rating');
cpu_check(abs($rating['single_ratio'] - 625.05 / 600) < 0.0001, 'one thread is worth 625.05 / 600 reference cores');
cpu_check($rating['thread_ratio'] < $rating['single_ratio'], 'a thread is worth less when all threads are busy (hyperthreading)');
cpu_check(!$rating['contention_measured'] && $rating['contention'] > 0 && $rating['confidence'] === 'medium', 'a VPS without measured steal assumes contention and has medium confidence');
$measuredSteal = resource_cpu_host_rating($game4, 0.05);
cpu_check($measuredSteal['contention'] === 0.05 && $measuredSteal['confidence'] === 'high', 'a measured steal figure replaces the assumption and raises confidence');
$bare = $game4;
$bare['host']['virtualization'] = 'none';
cpu_check(resource_cpu_host_rating($bare)['contention'] === 0.0 && resource_cpu_host_rating($bare)['confidence'] === 'high', 'bare metal has no assumed contention');

// the same game on a slow host costs more CPU than on a fast one
$slow = $game4;
$slow['cpu']['single_thread_events_per_s'] = 300.0;
$slow['cpu']['all_threads_events_per_s'] = 1500.0;
$demand = placement_effective_demand('cstrike', 16);
$fast = resource_cpu_estimate($demand['cpu_cores'], 1.0, $rating);
$slower = resource_cpu_estimate($demand['cpu_cores'], 1.0, resource_cpu_host_rating($slow));
cpu_check($fast['known'] && $slower['host_percent'] > $fast['host_percent'], 'the same workload uses a larger share of a slower host');
cpu_check($slower['main_thread_percent'] > $fast['main_thread_percent'], 'the main thread of the slower host is busier');

// one-thread games are limited by the main thread, not by the number of cores
$busy = resource_cpu_estimate(2.0, 1.0, resource_cpu_host_rating($slow));
cpu_check($busy['main_thread_percent'] > 100 && resource_cpu_servers_that_fit(2.0, 1.0, resource_cpu_host_rating($slow), 70) === 0, 'a game that needs more than one slow thread fits 0 times however many cores there are');
$spread = resource_cpu_estimate(2.0, 0.3, resource_cpu_host_rating($slow));
cpu_check($spread['main_thread_percent'] < $busy['main_thread_percent'], 'a game with more parallel work loads the main thread less');
$double = resource_cpu_estimate(1.0, 1.0, $rating, 2.0);
$single = resource_cpu_estimate(1.0, 1.0, $rating, 1.0);
cpu_check(abs($double['host_percent'] - 2 * $single['host_percent']) < 0.02, 'double the tick rate doubles the CPU use');

// no benchmark: no numbers, no capacity, never unlimited
$none = resource_cpu_host_rating(array());
$noneEstimate = resource_cpu_estimate(1.0, 1.0, $none);
cpu_check(!$none['known'] && $none['confidence'] === 'none' && $noneEstimate['host_percent'] === null && $noneEstimate['confidence'] === 'none', 'a missing benchmark gives no rating and confidence none');
cpu_check(resource_cpu_servers_that_fit(1.0, 1.0, $none, 70) === 0, 'a missing benchmark fits 0 servers, not an unlimited number');
$broken = $game4;
$broken['cpu']['single_thread_events_per_s'] = 0;
cpu_check(!resource_cpu_host_rating($broken)['known'] && !resource_cpu_host_rating(array('cpu' => array('single_thread_events_per_s' => 'abc')))['known'], 'an unusable benchmark (zero or text) gives no rating');
cpu_check(resource_cpu_servers_that_fit(0.5, 0.9, $rating, 70) >= 1, 'a small game fits on the benchmarked host');

// measured CPU converts to reference cores and back to a comparable number
$units = resource_cpu_measured_to_reference(1.5, 1.0, $rating);
cpu_check($units !== null && abs($units - (1.0 * $rating['single_ratio'] + 0.5 * $rating['thread_ratio'])) < 0.0001, 'measured CPU becomes reference cores from the main thread and the rest');
cpu_check(resource_cpu_measured_to_reference(1.0, 1.0, $none) === null, 'a measurement from a host without a benchmark is not converted');

echo "All CPU normalization tests passed.\n";

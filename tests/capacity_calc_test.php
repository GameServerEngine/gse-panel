<?php
// Shared capacity calculation: the shared fixtures, mixed planning, current additional capacity (existing placement
// engine), machine from agent data. No database.   php tests/capacity_calc_test.php
require_once dirname(__DIR__) . '/includes/capacity_calc.php';
require_once dirname(__DIR__) . '/modules/billing/includes/placement_estimate.php';

function cap_check($ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

// 1. The fixtures (the website runs the same file with scripts/capacity-calc-test.mjs).
$fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/capacity_cases.json'), true);
$tolerance = $fixture['tolerance'];
foreach ($fixture['cases'] as $case) {
    $r = capacity_theoretical($case['input']);
    $e = $case['expected'];
    $name = $case['name'];
    cap_check($r['state'] === $e['state'], "$name: state {$e['state']}");
    cap_check($r['instances'] === $e['instances'], "$name: instances");
    cap_check($r['limiting'] === $e['limiting'], "$name: limiting resource");
    cap_check($r['counts'] === $e['counts'], "$name: counts per resource");
    cap_check(count($r['reasons']) === $e['reasons'], "$name: number of incompatibility reasons");
    foreach ($e['money'] as $key => $value) {
        $ok = is_numeric($value) ? abs($r['money'][$key] - $value) <= $tolerance['money'] : $r['money'][$key] === $value;
        cap_check($ok, "$name: money $key");
    }
}

// 2. Rules that must hold whatever the numbers are.
$profile = $fixture['cases'][0]['input']['profile'];
$machine = $fixture['cases'][0]['input']['machine'];
$one = capacity_theoretical(array('machine' => $machine, 'profile' => $profile, 'players' => 20));
$min = min(array_filter($one['counts'], 'is_int'));
cap_check($one['instances'] === $min && $one['counts'][$one['limiting']] === $min, 'the smallest resource count wins and is named');
$noRam = $machine;
unset($noRam['ram_mb']);
$partial = capacity_theoretical(array('machine' => $noRam, 'profile' => $profile, 'players' => 20));
cap_check($partial['state'] === 'partial' && $partial['counts']['ram'] === null && $partial['instances'] !== null, 'missing RAM gives a partial answer, not unlimited');
$cpuUnknown = capacity_theoretical(array('machine' => array('ram_mb' => 99999999, 'disk_gb' => 99999999, 'os' => 'linux'), 'profile' => $profile, 'players' => 20));
cap_check($cpuUnknown['state'] === 'partial' && $cpuUnknown['limiting'] !== 'cpu', 'an unknown CPU is never counted as unlimited CPU');

// 3. Mixed games on one machine.
$items = array(array('profile' => $profile, 'players' => 20, 'count' => 4), array('profile' => $profile, 'players' => 10, 'count' => 2));
$mixed = capacity_mixed($machine, $items);
cap_check($mixed['fits'] && $mixed['usage']['cpu'] > 0 && $mixed['limiting'] !== '', 'mixed: six servers fit on the big machine and a limiting resource is named');
$items[0]['count'] = 40;
cap_check(!capacity_mixed($machine, $items)['fits'], 'mixed: forty servers do not fit');

// 4. Current additional capacity uses the placement engine.
$now = time();
$sample = array('sampled_at' => $now, 'is_up' => 1, 'cores' => 16, 'cpu_pct' => 10.0, 'mem_total_b' => 64 * 1073741824,
    'mem_used_b' => 8 * 1073741824, 'disk_total_b' => 1000 * 1073741824, 'disk_used_b' => 100 * 1073741824);
$demand = placement_effective_demand('cs2', 20);
$limits = array('cpu' => 80, 'ram' => 90, 'disk' => 90, 'sources' => array('cpu' => 'global', 'ram' => 'global', 'disk' => 'global'));
$extra = capacity_current_additional($sample, $demand, array(), $limits, $now);
cap_check($extra['count'] > 0 && $extra['limiting'] !== '' && !$extra['stopped_at_cap'], 'current additional: some servers fit and the refusing resource is named');
$decisionAtCount = placement_allocation_decide($sample, $demand, array('ram_bytes' => $extra['count'] * $demand['ram_bytes'], 'disk_bytes' => $extra['count'] * $demand['disk_bytes'], 'cpu_cores' => $extra['count'] * $demand['cpu_cores']), $limits, $now);
cap_check(!$decisionAtCount['allowed'], 'current additional: the engine refuses one more than the count');
$stale = $sample;
$stale['sampled_at'] = $now - 99999;
cap_check(capacity_current_additional($stale, $demand, array(), $limits, $now)['count'] === 0, 'current additional: no fresh reading gives 0');

// 5. A machine from agent data. Without a benchmark the CPU speed stays unknown.
$agent = array('server_os' => 'linux');
$inventory = array('platform' => 'linux', 'architecture' => 'x86_64', 'memory' => array('total_mib' => 32768),
    'cpu' => array('logical_cpus_allowed' => 8), 'storage' => array('game_volume' => array('total_bytes' => 500 * 1073741824)));
$fromAgent = capacity_machine_from_agent($agent, null, $inventory, null);
cap_check($fromAgent['ram_mb'] === 32768.0 && $fromAgent['disk_gb'] === 500.0 && $fromAgent['cpu_threads'] === 8 && $fromAgent['arch'] === 'x86_64', 'machine from inventory');
cap_check(capacity_theoretical(array('machine' => $fromAgent, 'profile' => $profile, 'players' => 20))['state'] === 'partial', 'an agent without a benchmark gives a partial answer');
$bench = json_decode(file_get_contents(dirname(__DIR__) . '/docs/benchmarks/game4-2026-11-29.json'), true);
$withBench = capacity_machine_from_agent($agent, null, $inventory, $bench);
$light = array_merge($profile, array('cpu_base' => 0.25, 'cpu_slot' => 0.01));
$result = capacity_theoretical(array('machine' => $withBench, 'profile' => $light, 'players' => 20));
cap_check($withBench['verified'] && $result['state'] === 'estimated' && $result['instances'] > 0, 'an agent with a benchmark gives a number (profile is only a family guess: estimated)');
$fromSample = capacity_machine_from_agent($agent, array('cores' => 4, 'mem_total_b' => 8 * 1073741824, 'disk_total_b' => 100 * 1073741824), null, null);
cap_check($fromSample['ram_mb'] === 8192.0 && $fromSample['cpu_threads'] === 4, 'machine from the status sample when there is no inventory');
echo "All capacity tests passed.\n";

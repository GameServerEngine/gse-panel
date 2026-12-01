<?php
// Schema 2 uses CPU seconds per elapsed second and measured benchmark ratings.
// A calibration describes one execution envelope, including the actual game filesystem.
function resource_number($value): bool
{
    return is_numeric($value) && is_finite((float)$value) && $value >= 0;
}

function resource_fresh($timestamp, int $now, int $ttl): bool
{
    return resource_number($timestamp) && $timestamp > 0 && $timestamp <= $now && $now - $timestamp <= $ttl;
}

function resource_calibrated(array $c, array $host, int $now): bool
{
    if (($c['version'] ?? null) !== 2 || ($c['approved'] ?? false) !== true ||
        empty($c['method']) || empty($c['evidence']) || empty($c['fingerprint']) ||
        $c['fingerprint'] !== ($host['fingerprint'] ?? null) ||
        !resource_fresh($c['measured_at'] ?? null, $now, 30 * 86400)) {
        return false;
    }
    foreach (['single_floor','single_upper','aggregate_floor','aggregate_upper','effective_cpus','capacity_factor'] as $k) {
        if (!resource_number($c[$k] ?? null) || $c[$k] <= 0) return false;
    }
    return $c['single_floor'] <= $c['single_upper'] && $c['aggregate_floor'] <= $c['aggregate_upper']
        && $c['capacity_factor'] <= 1;
}

function resource_normalize(array $raw, array $c, array $host, int $now): array
{
    if (!resource_calibrated($c, $host, $now) || !resource_number($raw['cpu_seconds'] ?? null)
        || !resource_number($raw['elapsed'] ?? null) || $raw['elapsed'] <= 0
        || !resource_number($raw['thread_rate'] ?? null) || $raw['thread_rate'] > 1) return [];
    $rate = $raw['cpu_seconds'] / $raw['elapsed'];
    // A lightly threaded job can get the single-thread turbo rate. Charging the
    // larger source rate avoids discounting it by the SMT throughput average.
    $unit = max($c['single_upper'], $c['aggregate_upper'] / $c['effective_cpus']);
    return ['cpu_t' => $rate * $unit, 'cpu_s' => $raw['thread_rate'] * $c['single_upper']];
}

function resource_disk_need(array $profile, int $measuredFloor, int $verifiedShared = 0): ?float
{
    foreach (['install_bytes','staging_bytes','growth_bytes'] as $key) {
        if (!resource_number($profile[$key] ?? null)) return null;
    }
    if ($profile['install_bytes'] <= 0 || $profile['staging_bytes'] <= 0 || $verifiedShared < 0
        || $verifiedShared > $profile['install_bytes']) return null;
    return max($measuredFloor, $profile['install_bytes']) - $verifiedShared
        + $profile['staging_bytes'] + $profile['growth_bytes'];
}

function resource_metrics(): array
{
    return ['cpu_t','ram_bytes','disk_bytes','read_bps','write_bps','iops'];
}

// All quantities are for one instance at its highest approved slot count.
// The reason is internal. A missing quantity or unit is never treated as spare capacity.
function resource_decision(array $h, array $c, array $p, array $held, array $limits, int $slots, int $now): array
{
    $reject = static fn($why) => ['reason' => $why, 'demand' => []];
    if (!resource_fresh($h['sampled_at'] ?? null, $now, 180) || ($h['version'] ?? null) !== 2)
        return $reject('missing or stale host window');
    if (($h['purpose'] ?? '') !== 'public') return $reject('host reserved for profiling or disabled');
    if (!resource_calibrated($c, $h, $now)) return $reject('uncalibrated or changed host');
    foreach (['platform','volume','game_root'] as $k) {
        if (empty($h[$k]) || $h[$k] !== ($c[$k] ?? null)) return $reject('calibration mismatch: ' . $k);
    }
    if (($p['version'] ?? null) !== 2 || ($p['approved'] ?? false) !== true ||
        empty($p['build']) || empty($p['evidence']) || ($p['platform'] ?? '') !== $h['platform'] ||
        ($p['method'] ?? '') !== $c['method'] || ($p['game_key'] ?? '') !== $h['game_key'] ||
        !resource_fresh($p['sampled_at'] ?? null, $now, 30 * 86400) ||
        !resource_number($p['active_samples'] ?? null) || $p['active_samples'] < 30 ||
        !resource_number($p['idle_samples'] ?? null) || $p['idle_samples'] < 1 ||
        $slots < 1 || $slots > ($p['max_players_tested'] ?? 0)) return $reject('configuration lacks a representative approved profile');
    if (empty($h['release_build']) || $p['build'] !== $h['release_build'] ||
        !resource_fresh($h['release_checked_at'] ?? null, $now, 86400)) return $reject('unverified install build');
    if (($p['backend'] ?? '') !== 'native' || ($p['confidence'] ?? '') !== 'awaiting_workload_review' ||
        ($p['saturated_samples'] ?? null) !== 0) return $reject('unverified runtime or censored source load');
    if ($h['platform'] === 'linux' && (!resource_number($h['steal_fraction'] ?? null) ||
        !resource_number($c['max_steal_fraction'] ?? null) || $c['max_steal_fraction'] > 1 ||
        $h['steal_fraction'] > $c['max_steal_fraction'])) return $reject('unknown or excessive CPU steal');
    if (!resource_number($h['busy_cpus'] ?? null) || !resource_number($p['cpu_s'] ?? null) || $p['cpu_s'] <= 0)
        return $reject('unknown CPU demand or use');
    $factor = $c['capacity_factor'];
    if ($p['cpu_s'] > $c['single_floor'] * $factor * $limits['cpu'] / 100) return $reject('single-thread capacity');
    $need = $p;
    // Every billing install currently copies its own files. No shared-file credit.
    $need['disk_bytes'] = resource_disk_need($p, (int)($h['install_floor'] ?? 0));
    $total = ['cpu_t' => $c['aggregate_floor'] * $factor, 'ram_bytes' => $h['mem_total'] ?? null,
        'disk_bytes' => $h['disk_total'] ?? null];
    $used = ['cpu_t' => $total['cpu_t'] * $h['busy_cpus'] / $c['effective_cpus']];
    foreach (['ram_bytes'=>'mem_available', 'disk_bytes'=>'disk_available'] as $k=>$free) {
        if (!resource_number($total[$k]) || !resource_number($h[$free] ?? null) || $h[$free] > $total[$k])
            return $reject('unknown free ' . $k);
        $used[$k] = $total[$k] - $h[$free];
    }
    foreach (['read_bps','write_bps','iops'] as $k) {
        $total[$k] = $c[$k] ?? null;
        $used[$k] = $h[$k] ?? null;
    }
    if (!resource_number($c['latency_p99_ms'] ?? null) || $c['latency_p99_ms'] <= 0 ||
        !resource_number($p['latency_budget_ms'] ?? null) || $p['latency_budget_ms'] <= 0 ||
        $c['latency_p99_ms'] > $p['latency_budget_ms'] ||
        (isset($h['latency_ms']) && $h['latency_ms'] > $p['latency_budget_ms'])) return $reject('storage latency');
    $pct = ['cpu_t'=>$limits['cpu'], 'ram_bytes'=>$limits['ram'], 'disk_bytes'=>$limits['disk']];
    $demand = [];
    foreach (resource_metrics() as $k) {
        $budget = $pct[$k] ?? ($c['io_headroom_pct'] ?? 0);
        if (!resource_number($need[$k] ?? null) || !resource_number($total[$k]) || $total[$k] <= 0 ||
            !resource_number($used[$k]) || !resource_number($budget) || $budget <= 0 || $budget > 100 ||
            !resource_number($held[$k] ?? 0)) return $reject('unknown ' . $k);
        if ($used[$k] + $need[$k] + ($held[$k] ?? 0) > $total[$k] * $budget / 100) return $reject('insufficient ' . $k);
        $demand[$k] = $need[$k];
    }
    if ($demand['cpu_t'] <= 0 || $demand['ram_bytes'] <= 0) return $reject('empty operating envelope');
    return ['reason'=>'', 'demand'=>$demand];
}

function resource_host_window($json): array
{
    require_once __DIR__ . '/agent_inventory.php';
    $h = json_decode((string)$json, true);
    if (!is_array($h) || ($h['version'] ?? null) !== 2 || empty($h['inventory']) || empty($h['limits'])) return [];
    $i = $h['inventory'];
    if (empty($i['cpu']['model']) || empty($i['cpu']['logical_cpus_allowed']) || empty($h['volume']) ||
        ($i['platform'] ?? '') !== ($h['platform'] ?? null)) return [];
    $h['fingerprint'] = hash('sha256', json_encode(agent_inventory_ksort_recursive([
        agent_inventory_fingerprint($i), $i['cpu'], $h['limits'], $h['volume'], $h['game_root'], $i['kernel']
    ])));
    unset($h['inventory']);
    return $h;
}

function resource_players(?array $cache, int $now): ?int
{
    if (!$cache || !resource_fresh($cache['date_timestamp'] ?? null, $now, 60)) return null;
    $q = json_decode($cache['server_status_cache'] ?? '', true);
    if (($q['server']['gq_online'] ?? 0) == 1) $n = $q['server']['gq_numplayers'] ?? null;
    elseif (($q['b']['status'] ?? 0) == 1) $n = $q['s']['players'] ?? null;
    elseif (($q['status'] ?? '') === 'online') $n = $q['players'] ?? null;
    else return null;
    return filter_var($n, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]) === false ? null : (int)$n;
}

// Keep all raw counters and calibration evidence with the observation, even if
// the operator replaces the host calibration before history is aggregated.
function resource_observation(array $raw, array $host, array $cal, int $now, ?int $players): array
{
    if (($raw['version'] ?? null) !== 2) return [];
    $raw['platform'] = $host['platform'] ?? null;
    $raw['fingerprint'] = $host['fingerprint'] ?? null;
    $raw['source_calibration'] = $cal ?: null;
    $raw['players'] = $players;
    $raw['ram_kind'] = $raw['platform'] === 'windows' ? 'process_tree_working_set' : 'process_tree_rss';
    $raw['volume_read_bps'] = $host['read_bps'] ?? null;
    $raw['volume_write_bps'] = $host['write_bps'] ?? null;
    $raw['volume_iops'] = $host['iops'] ?? null;
    $raw['volume_latency_ms'] = $host['latency_ms'] ?? null;
    foreach (['read','write'] as $dir) {
        $bytes = $raw[$dir . '_bytes'] ?? null;
        $raw[$dir . '_bps'] = resource_number($bytes) && resource_number($raw['elapsed'] ?? null) && $raw['elapsed'] > 0
            ? $bytes / $raw['elapsed'] : null;
    }
    unset($raw['cpu_s'], $raw['cpu_t']);
    return $raw + resource_normalize($raw, $cal, $host, $now);
}

// Each input is a game_sample row. Unknown occupancy, changing trees and
// unidentified builds cannot qualify a public profile. Keep their counts visible.
function resource_profiles(iterable $rows, int $now): array
{
    $groups = [];
    foreach ($rows as $row) {
        $r = json_decode($row['resource_json'] ?? '', true);
        if (!is_array($r) || empty($row['home_id']) || empty($row['game_key']) || empty($r['build'])) continue;
        $identity = ['game_key'=>$row['game_key'], 'build'=>$r['build'], 'platform'=>$r['platform'],
            'backend'=>$r['backend'], 'method'=>$r['source_calibration']['method'] ?? ''];
        $key = json_encode($identity);
        if (!isset($groups[$key])) $groups[$key] = $identity + ['version'=>2, 'approved'=>false,
            'samples'=>0, 'idle_samples'=>0, 'active_samples'=>0, 'unknown_samples'=>0, 'saturated_samples'=>0,
            'instances'=>[], 'occupancy'=>[], 'sampled_at'=>0, 'install_bytes'=>null, 'peak'=>[], 'series'=>[]];
        unset($g);
        $g = &$groups[$key];
        $g['samples']++;
        if (!resource_fresh($row['sampled_at'], $now, 30 * 86400)) continue;
        if (resource_fresh($row['disk_at'] ?? null, $now, 86400) && resource_number($row['disk_b'] ?? null))
            $g['install_bytes'] = max($g['install_bytes'] ?? 0, $row['disk_b']);
        if ($row['state'] !== 'RUNNING') continue;
        $m = ['ram_bytes'=>$row['ram_b'], 'cpu_t'=>$r['cpu_t'] ?? null, 'cpu_s'=>$r['cpu_s'] ?? null,
            'iops'=>$r['volume_iops'] ?? null];
        foreach (['read_bps','write_bps'] as $k) {
            // Windows process transfers include pipe/network I/O. The volume
            // is a conservative bound even where per-process disk IOPS are hidden.
            $m[$k] = ($r['io_kind'] ?? '') === 'linux_storage_bytes' ? ($r[$k] ?? null) : ($r['volume_'.$k] ?? null);
        }
        if (!resource_number($r['players'] ?? null) || count(array_filter($m, 'resource_number')) !== count($m)) {
            $g['unknown_samples']++;
            continue;
        }
        $g['instances'][(int)$row['remote_server_id'] . '/' . (int)$row['home_id']] = true;
        $g['sampled_at'] = max($g['sampled_at'], (int)$row['sampled_at']);
        $g[$r['players'] > 0 ? 'active_samples' : 'idle_samples']++;
        $g['occupancy'][(int)$r['players']] = ($g['occupancy'][(int)$r['players']] ?? 0) + 1;
        if ($r['thread_rate'] >= .95) $g['saturated_samples']++;
        foreach ($m as $k=>$value) {
            $g['series'][$k][] = (float)$value;
            $g['peak'][$k] = max($g['peak'][$k] ?? 0, $value);
        }
        unset($g);
    }
    foreach ($groups as &$group) {
        $group['max_players_tested'] = 0;
        foreach ($group['occupancy'] as $n=>$count) {
            if ($count >= 30) $group['max_players_tested'] = max($group['max_players_tested'], $n);
        }
        $group['instances'] = array_keys($group['instances']);
        foreach ($group['series'] as $k=>$values) {
            sort($values, SORT_NUMERIC);
            $group['p95'][$k] = $values[(int)ceil(count($values) * .95) - 1];
            $group[$k] = $group['peak'][$k];
        }
        $group['confidence'] = $group['max_players_tested'] && $group['idle_samples'] && !$group['saturated_samples']
            ? 'awaiting_workload_review' : 'insufficient';
        unset($group['series']);
    }
    return array_values($groups);
}

// ---------------------------------------------------------------------------------------------
// CPU normalization. A CPU percentage means nothing across machines, so game CPU is kept in
// REFERENCE CORES: one reference core is one thread that scores resource_cpu_reference_events()
// in the sysbench "cpu, prime limit 20000" test of tools/host_benchmark.sh. The bundled game
// numbers (cpu_base, cpu_slot) are in reference cores. A host rating says how many reference
// cores one thread of that host is worth. A missing benchmark gives NO rating (never "unlimited").
// ---------------------------------------------------------------------------------------------

/** Single-thread sysbench events per second of one reference core. */
function resource_cpu_reference_events(): float
{
    return 600.0;
}

/**
 * Share of the host CPU that shared virtualization may take away when no steal figure was measured.
 * Bare metal loses nothing. Unknown virtualization counts as shared, the cautious choice.
 */
function resource_cpu_assumed_contention(string $virtualization): float
{
    $name = strtolower(trim($virtualization));
    if ($name === 'none' || $name === 'baremetal' || $name === 'bare metal') return 0.0;
    if (in_array($name, ['lxc', 'openvz', 'docker', 'container'], true)) return 0.25;
    return 0.15;
}

/**
 * The host rating from a benchmark report (the JSON of tools/host_benchmark.sh, schema gse-benchmark-v1).
 * $stealFraction is the measured CPU steal (0 to 1) or null when not measured.
 * Returns known (false when the benchmark is missing or unusable), single_ratio (reference cores one thread is worth
 * when only one thread runs), thread_ratio (the same with all threads busy, which includes the hyperthreading loss),
 * threads, cpu_model, virtualization, contention (0 to 1), contention_measured and confidence (none, medium, high).
 */
function resource_cpu_host_rating(array $benchmark, ?float $stealFraction = null): array
{
    $unknown = ['known' => false, 'single_ratio' => 0.0, 'thread_ratio' => 0.0, 'threads' => 0, 'cpu_model' => '',
        'virtualization' => '', 'contention' => 0.0, 'contention_measured' => false, 'confidence' => 'none'];
    $single = $benchmark['cpu']['single_thread_events_per_s'] ?? null;
    $all = $benchmark['cpu']['all_threads_events_per_s'] ?? null;
    $threads = $benchmark['host']['threads'] ?? ($benchmark['cpu']['threads'] ?? null);
    if (!resource_number($single) || $single <= 0 || !resource_number($all) || $all <= 0
        || !resource_number($threads) || $threads < 1) return $unknown;
    $virtualization = (string)($benchmark['host']['virtualization'] ?? '');
    $measured = $stealFraction !== null && $stealFraction >= 0 && $stealFraction <= 1;
    $bareMetal = resource_cpu_assumed_contention($virtualization) === 0.0;
    return [
        'known' => true,
        'single_ratio' => $single / resource_cpu_reference_events(),
        // Total throughput shared by all threads. This already contains the hyperthreading effect.
        'thread_ratio' => ($all / (int)$threads) / resource_cpu_reference_events(),
        'threads' => (int)$threads,
        'cpu_model' => (string)($benchmark['host']['cpu_model'] ?? ''),
        'virtualization' => $virtualization,
        'contention' => $measured ? (float)$stealFraction : resource_cpu_assumed_contention($virtualization),
        'contention_measured' => $measured,
        'confidence' => ($measured || $bareMetal) ? 'high' : 'medium',
    ];
}

/**
 * What a game workload costs on one host.
 * $referenceCores: the game's CPU need in reference cores (placement_effective_demand cpu_cores).
 * $mainThreadShare: share of that work on one thread (dataset main_thread, 0 to 1).
 * $tickFactor: 1.0 for the normal tick rate, 2.0 for a server run at double the usual tick rate.
 * Returns known, host_threads_used (busy thread equivalents on this host), host_percent (of all threads, after
 * contention), main_thread_percent (of one thread of the host: over 100 can never be run), confidence and reason.
 * Without a rating nothing is calculated: percentages are null.
 */
function resource_cpu_estimate(float $referenceCores, float $mainThreadShare, array $rating, float $tickFactor = 1.0): array
{
    if (empty($rating['known']) || $referenceCores < 0) {
        return ['known' => false, 'host_threads_used' => null, 'host_percent' => null, 'main_thread_percent' => null,
            'confidence' => 'none', 'reason' => 'no usable benchmark for this host'];
    }
    $share = min(1.0, max(0.0, $mainThreadShare));
    $work = $referenceCores * max(0.0, $tickFactor);
    $mainThreads = $work * $share / $rating['single_ratio'];
    $otherThreads = $work * (1.0 - $share) / $rating['thread_ratio'];
    $usable = 1.0 - min(0.95, $rating['contention']);
    $threadsUsed = ($mainThreads + $otherThreads) / $usable;
    return ['known' => true, 'host_threads_used' => round($threadsUsed, 4),
        'host_percent' => round($threadsUsed / $rating['threads'] * 100, 2),
        'main_thread_percent' => round($mainThreads / $usable * 100, 2),
        'confidence' => $rating['confidence'], 'reason' => ''];
}

/**
 * How many identical servers fit on a host before $limitPercent of the CPU is used (and no main thread passes 100%).
 * A host without a rating fits 0, never an unlimited number.
 */
function resource_cpu_servers_that_fit(float $referenceCores, float $mainThreadShare, array $rating, float $limitPercent, float $tickFactor = 1.0): int
{
    $one = resource_cpu_estimate($referenceCores, $mainThreadShare, $rating, $tickFactor);
    if (!$one['known'] || $one['host_percent'] <= 0 || $one['main_thread_percent'] > 100) return 0;
    return (int)floor($limitPercent / $one['host_percent']);
}

/**
 * Turn a CPU use MEASURED on a host into reference cores, so hosts can be compared.
 * $cpuCores: busy thread equivalents (game_sample cpu_cores). $mainThreadCores: the busiest thread's share of that.
 * Returns null when the host has no rating: such a sample must not be mixed with others.
 */
function resource_cpu_measured_to_reference(float $cpuCores, float $mainThreadCores, array $rating): ?float
{
    if (empty($rating['known']) || $cpuCores < 0 || $mainThreadCores < 0) return null;
    $main = min($mainThreadCores, $cpuCores);
    return round($main * $rating['single_ratio'] + ($cpuCores - $main) * $rating['thread_ratio'], 4);
}

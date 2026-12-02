<?php
/*
 * ONE capacity calculation for the panel's price assignment (this file) and the public website calculator
 * (website/assets/capacity-calc.js, the same rules in JavaScript). Spec sections 11, 12 and 26.
 * The rules are checked against shared fixtures: tests/fixtures/capacity_cases.json
 * (see docs/CAPACITY_CALCULATION.md for the rules and the rounding tolerance).
 *
 * THEORETICAL single-game capacity (capacity_theoretical) = how many servers of ONE game fit if the machine is
 * dedicated to that game. It is a plain calculation with no database.
 * CURRENT ADDITIONAL capacity (capacity_current_additional) is NOT calculated here: it calls the existing
 * placement engine (placement_allocation_decide) again and again, so there is only one decision engine.
 *
 * The rules, in order:
 *  1. Compatibility first: operating system, CPU architecture, minimum single-thread speed, runtime.
 *  2. Per resource: RAM, CPU, disk, disk I/O, network, ports. Each gives a number of servers, rounded down.
 *  3. The smallest number wins and its resource is the limiting resource.
 *  4. Usable amount of a resource = machine total x headroom% - operating system overhead. Taken once, never twice.
 *  5. Missing data never means "unlimited": RAM, CPU and disk are required. With some of them missing the answer
 *     is "partial" (an upper bound from the known ones). With none of them it is "insufficient".
 *     Disk I/O, network and ports only count when both the machine and the profile give a number.
 *
 * Machine (array): os (linux|windows|unknown), arch, ram_mb, disk_gb, cpu_threads, cpu_single_ratio,
 *   cpu_thread_ratio (optional), cpu_contention (0 to 1, optional), cpu_rating (a ready resource_cpu_host_rating
 *   result, used instead of the cpu_* fields), net_mbps, disk_iops, ports, runtimes (list), verified (true when the
 *   numbers come from the agent and a benchmark). Unknown numbers are null.
 * Profile (array): ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb, main_thread, os (list),
 *   arch (list), min_single_ratio, runtime, kbps_player, disk_iops, ports, level (manual, measured, researched,
 *   bundled, family or general).
 */
require_once __DIR__ . '/resource_model.php';
require_once __DIR__ . '/../modules/billing/includes/cost_model.php';

if (!function_exists('capacity_settings')) {
    /** Headroom (most percent of the machine that may be used) and operating system overhead. Each key can be overridden. */
    function capacity_settings(array $override = array()): array
    {
        $defaults = array(
            'headroom_ram_pct' => 90, 'headroom_cpu_pct' => 80, 'headroom_disk_pct' => 90, 'headroom_net_pct' => 80,
            'overhead_ram_mb' => 1024, 'overhead_disk_gb' => 20, 'overhead_cpu_pct' => 5,
        );
        return array_merge($defaults, $override);
    }
}

if (!function_exists('capacity_known')) {
    function capacity_known($value): bool
    {
        return $value !== null && $value !== '' && is_numeric($value);
    }
}

if (!function_exists('capacity_requirement')) {
    /** What ONE server needs, from a profile and the expected number of connected players. Same rule as the website. */
    function capacity_requirement(array $profile, int $players, float $tickFactor = 1.0): array
    {
        $players = max(0, $players);
        $kbps = capacity_known($profile['kbps_player'] ?? null) ? (float)$profile['kbps_player'] : 60.0;
        return array(
            'players' => $players,
            'ram_mb' => (float)$profile['ram_base_mb'] + (float)$profile['ram_slot_mb'] * $players,
            'cpu_ref_cores' => (float)$profile['cpu_base'] + (float)$profile['cpu_slot'] * $players,
            'main_thread' => (float)($profile['main_thread'] ?? 0.7),
            'tick_factor' => $tickFactor,
            'disk_gb' => (float)$profile['disk_gb'],
            'staging_gb' => (float)($profile['staging_gb'] ?? 0),
            'net_mbps' => $kbps * $players / 1000.0,
            'disk_iops' => capacity_known($profile['disk_iops'] ?? null) ? (float)$profile['disk_iops'] : null,
            'ports' => capacity_known($profile['ports'] ?? null) ? (float)$profile['ports'] : 2.0,
        );
    }
}

if (!function_exists('capacity_cpu_rating')) {
    /** The CPU rating of a machine: a ready rating, or one built from the typed threads and single-thread speed. */
    function capacity_cpu_rating(array $machine): array
    {
        if (!empty($machine['cpu_rating']) && is_array($machine['cpu_rating'])) {
            return $machine['cpu_rating'];
        }
        $threads = $machine['cpu_threads'] ?? null;
        $single = $machine['cpu_single_ratio'] ?? null;
        if (!capacity_known($threads) || $threads < 1 || !capacity_known($single) || $single <= 0) {
            return array('known' => false);
        }
        // With every thread busy a thread does about 75% of its single-thread work (hyperthreading), unless typed.
        $threadRatio = capacity_known($machine['cpu_thread_ratio'] ?? null) ? (float)$machine['cpu_thread_ratio'] : $single * 0.75;
        return array('known' => true, 'single_ratio' => (float)$single, 'thread_ratio' => $threadRatio, 'threads' => (int)$threads,
            'contention' => capacity_known($machine['cpu_contention'] ?? null) ? (float)$machine['cpu_contention'] : 0.0,
            'confidence' => !empty($machine['verified']) ? 'high' : 'medium');
    }
}

if (!function_exists('capacity_compatibility')) {
    /** Hard requirements first. Returns a list of plain-text reasons; an empty list means compatible. */
    function capacity_compatibility(array $machine, array $profile, array $rating): array
    {
        $reasons = array();
        $os = (string)($machine['os'] ?? 'unknown');
        $gameOs = (array)($profile['os'] ?? array());
        if ($os !== 'unknown' && $os !== '' && count($gameOs) > 0 && !in_array($os, $gameOs, true)) {
            $reasons[] = 'This game does not run on ' . $os . ' (it supports ' . implode(' and ', $gameOs) . ').';
        }
        $arch = (string)($machine['arch'] ?? '');
        $gameArch = (array)($profile['arch'] ?? array('x86_64'));
        if ($arch !== '' && count($gameArch) > 0 && !in_array($arch, $gameArch, true)) {
            $reasons[] = 'This game needs a ' . implode(' or ', $gameArch) . ' CPU, not ' . $arch . '.';
        }
        $minSingle = $profile['min_single_ratio'] ?? null;
        if (capacity_known($minSingle) && !empty($rating['known']) && $rating['single_ratio'] < (float)$minSingle) {
            $reasons[] = 'The CPU is too slow for one game thread (needs a single-thread speed of ' . $minSingle . ' or more).';
        }
        $runtime = (string)($profile['runtime'] ?? '');
        $runtimes = $machine['runtimes'] ?? null;
        if ($runtime !== '' && is_array($runtimes) && !in_array($runtime, $runtimes, true)) {
            $reasons[] = 'The machine does not have the required runtime: ' . $runtime . '.';
        }
        return $reasons;
    }
}

if (!function_exists('capacity_floor_count')) {
    /** Whole servers that fit in $usable when one needs $each. Null when $usable is unknown. */
    function capacity_floor_count(?float $usable, float $each): ?int
    {
        if ($usable === null) {
            return null;
        }
        if ($each <= 0) {
            return null; // this server needs none of it: the resource does not limit anything
        }
        return (int)max(0, floor($usable / $each + 1e-9));
    }
}

if (!function_exists('capacity_resource_counts')) {
    /** Servers that fit per resource: ram, cpu, disk, disk_io, network, ports. Null = no number (unknown or not limiting). */
    function capacity_resource_counts(array $machine, array $need, array $rating, array $s): array
    {
        $counts = array('ram' => null, 'cpu' => null, 'disk' => null, 'disk_io' => null, 'network' => null, 'ports' => null);
        if (capacity_known($machine['ram_mb'] ?? null)) {
            $usable = (float)$machine['ram_mb'] * $s['headroom_ram_pct'] / 100 - $s['overhead_ram_mb'];
            $counts['ram'] = capacity_floor_count(max(0.0, $usable), $need['ram_mb']);
        }
        if (!empty($rating['known'])) {
            $limit = max(0.0, $s['headroom_cpu_pct'] - $s['overhead_cpu_pct']);
            $counts['cpu'] = resource_cpu_servers_that_fit($need['cpu_ref_cores'], $need['main_thread'], $rating, $limit, $need['tick_factor']);
        }
        if (capacity_known($machine['disk_gb'] ?? null)) {
            // Installs and one staging area (used while one server installs or updates) must fit.
            $usable = (float)$machine['disk_gb'] * $s['headroom_disk_pct'] / 100 - $s['overhead_disk_gb'] - $need['staging_gb'];
            $counts['disk'] = capacity_floor_count(max(0.0, $usable), $need['disk_gb']);
        }
        if (capacity_known($machine['disk_iops'] ?? null) && $need['disk_iops'] !== null) {
            $counts['disk_io'] = capacity_floor_count((float)$machine['disk_iops'] * $s['headroom_disk_pct'] / 100, $need['disk_iops']);
        }
        if (capacity_known($machine['net_mbps'] ?? null)) {
            $counts['network'] = capacity_floor_count((float)$machine['net_mbps'] * $s['headroom_net_pct'] / 100, $need['net_mbps']);
        }
        if (capacity_known($machine['ports'] ?? null)) {
            $counts['ports'] = capacity_floor_count((float)$machine['ports'], $need['ports']);
        }
        return $counts;
    }
}

if (!function_exists('capacity_pick_limit')) {
    /** The smallest count and its resource. Returns array(count|null, resource|''). The first of equal counts wins. */
    function capacity_pick_limit(array $counts): array
    {
        $best = null;
        $name = '';
        foreach ($counts as $resource => $count) {
            if ($count !== null && ($best === null || $count < $best)) {
                $best = $count;
                $name = $resource;
            }
        }
        return array($best, $name);
    }
}

if (!function_exists('capacity_state')) {
    /** verified, estimated, partial or insufficient (incompatible is decided before). */
    function capacity_state(array $counts, array $machine, array $profile, array $rating): string
    {
        $required = array('ram', 'cpu', 'disk');
        $missing = 0;
        foreach ($required as $resource) {
            if ($counts[$resource] === null) {
                $missing++;
            }
        }
        if ($missing === 3) {
            return 'insufficient';
        }
        $minSingle = $profile['min_single_ratio'] ?? null;
        if ($missing > 0 || (capacity_known($minSingle) && empty($rating['known']))) {
            return 'partial';
        }
        $trusted = in_array($profile['level'] ?? 'general', array('manual', 'measured', 'researched'), true);
        return (!empty($machine['verified']) && $trusted) ? 'verified' : 'estimated';
    }
}

if (!function_exists('capacity_money')) {
    /**
     * Cost, price and margin for $instances servers. Private data: administrator pages only.
     * $in: monthly_cost (null = not configured), occupancy_pct, margin_pct (target), fee_pct, fixed_fee,
     * support_allowance, extra_cost, price (proposed monthly price per server, null = use the suggested one).
     * The rules live in modules/billing/includes/cost_model.php (spec section 13).
     * Returns the old keys plus status and message ('Cost Not Configured', 'Incompatible or insufficient capacity')
     * and the two margins: infrastructure_margin_pct and margin_pct (after fees and extra costs).
     */
    function capacity_money(?int $instances, array $in): array
    {
        $cost = $in['monthly_cost'] ?? null;
        $settings = $in + array('occupancy_pct' => 100, 'margin_pct' => 0);
        $price = isset($in['price']) && is_numeric($in['price']) ? (float)$in['price'] : null;
        $sum = cost_model_summary(capacity_known($cost) ? (float)$cost : null, $instances, $settings, $price);
        $margins = $sum['margins'];
        $empty = array('configured' => false, 'occupied' => null, 'cost_per_instance' => null, 'suggested_price' => null,
            'price' => null, 'revenue' => null, 'contribution' => null, 'margin_pct' => null,
            'infrastructure_margin_pct' => null, 'status' => $sum['status'], 'message' => $sum['message']);
        if ($margins === null) {
            return $empty;
        }
        $occupied = $sum['occupied'];
        return array('configured' => true, 'occupied' => round($occupied, 2), 'cost_per_instance' => round($sum['cost_per_instance'], 2),
            'suggested_price' => $sum['suggested_price'] === null ? null : round($sum['suggested_price'], 2), 'price' => round($sum['price'], 2),
            'revenue' => round($sum['price'] * $occupied, 2), 'contribution' => round($margins['contribution'] * $occupied, 2),
            'margin_pct' => round($margins['full_margin_pct'], 1), 'infrastructure_margin_pct' => round($margins['infrastructure_margin_pct'], 1),
            'status' => 'ok', 'message' => '');
    }
}

if (!function_exists('capacity_theoretical')) {
    /**
     * THEORETICAL single-game capacity. $input: machine, profile, players, tick_factor (optional), settings (optional),
     * money (optional, see capacity_money). Returns state, compatible, reasons, instances (null when not known),
     * limiting (ram, cpu, disk, disk_io, network, ports or ''), counts (per resource), per_instance, notes, money.
     */
    function capacity_theoretical(array $input): array
    {
        $machine = $input['machine'];
        $profile = $input['profile'];
        $s = capacity_settings($input['settings'] ?? array());
        $need = capacity_requirement($profile, (int)($input['players'] ?? 0), (float)($input['tick_factor'] ?? 1.0));
        $rating = capacity_cpu_rating($machine);
        $result = array('state' => 'insufficient', 'compatible' => true, 'reasons' => array(), 'instances' => null, 'limiting' => '',
            'counts' => array(), 'per_instance' => $need, 'notes' => array(), 'money' => capacity_money(null, array()));
        $reasons = capacity_compatibility($machine, $profile, $rating);
        if (count($reasons) > 0) {
            $result['state'] = 'incompatible';
            $result['compatible'] = false;
            $result['reasons'] = $reasons;
            return $result;
        }
        if ($need['players'] < 1) {
            $result['notes'][] = 'Enter the number of connected players.';
            return $result;
        }
        $counts = capacity_resource_counts($machine, $need, $rating, $s);
        list($instances, $limiting) = capacity_pick_limit($counts);
        $result['counts'] = $counts;
        $result['state'] = capacity_state($counts, $machine, $profile, $rating);
        $result['notes'] = capacity_notes($counts, $rating, $profile);
        if ($result['state'] !== 'insufficient') {
            $result['instances'] = $instances;
            $result['limiting'] = $limiting;
            $result['money'] = capacity_money($instances, $input['money'] ?? array());
        }
        return $result;
    }
}

if (!function_exists('capacity_notes')) {
    /** Plain-text reasons why an answer is partial. */
    function capacity_notes(array $counts, array $rating, array $profile): array
    {
        $labels = array('ram' => 'RAM', 'cpu' => 'CPU speed (threads and single-thread speed)', 'disk' => 'disk space');
        $notes = array();
        foreach ($labels as $resource => $label) {
            if ($counts[$resource] === null) {
                $notes[] = 'Missing: ' . $label . '. The number shown is an upper limit from the other resources.';
            }
        }
        if (capacity_known($profile['min_single_ratio'] ?? null) && empty($rating['known'])) {
            $notes[] = 'The minimum single-thread speed of this game could not be checked.';
        }
        return $notes;
    }
}

if (!function_exists('capacity_mixed')) {
    /**
     * Mixed-game planning on one machine. $items: list of array(profile, players, count, tick_factor optional).
     * Adds every server's need (RAM, CPU percent of the host, disk, network) and compares with the usable amount.
     * Returns fits (bool), usage (resource => percent of the usable amount), limiting (the busiest resource),
     * reasons (incompatible games) and state (as capacity_theoretical, for the machine data).
     */
    function capacity_mixed(array $machine, array $items, array $settings = array()): array
    {
        $s = capacity_settings($settings);
        $rating = capacity_cpu_rating($machine);
        $need = array('ram_mb' => 0.0, 'cpu_pct' => 0.0, 'disk_gb' => 0.0, 'net_mbps' => 0.0);
        $staging = 0.0;
        $reasons = array();
        $unknown = array();
        foreach ($items as $item) {
            $count = max(0, (int)$item['count']);
            $one = capacity_requirement($item['profile'], (int)$item['players'], (float)($item['tick_factor'] ?? 1.0));
            foreach (capacity_compatibility($machine, $item['profile'], $rating) as $reason) {
                $reasons[] = $reason;
            }
            $need['ram_mb'] += $one['ram_mb'] * $count;
            $need['disk_gb'] += $one['disk_gb'] * $count;
            $need['net_mbps'] += $one['net_mbps'] * $count;
            $staging = max($staging, $count > 0 ? $one['staging_gb'] : 0.0);
            $cpu = resource_cpu_estimate($one['cpu_ref_cores'], $one['main_thread'], $rating, $one['tick_factor']);
            if (!$cpu['known']) {
                $unknown['cpu'] = true;
            } elseif ($cpu['main_thread_percent'] > 100 && $count > 0) {
                $reasons[] = 'One game thread of ' . ($item['profile']['name'] ?? 'a game') . ' is more than this CPU can run.';
            } else {
                $need['cpu_pct'] += $cpu['host_percent'] * $count;
            }
        }
        $usable = array('ram' => null, 'cpu' => null, 'disk' => null, 'network' => null);
        $used = array('ram' => $need['ram_mb'], 'cpu' => $need['cpu_pct'], 'disk' => $need['disk_gb'] + $staging, 'network' => $need['net_mbps']);
        if (capacity_known($machine['ram_mb'] ?? null)) {
            $usable['ram'] = max(0.0, (float)$machine['ram_mb'] * $s['headroom_ram_pct'] / 100 - $s['overhead_ram_mb']);
        }
        if (!empty($rating['known'])) {
            $usable['cpu'] = max(0.0, $s['headroom_cpu_pct'] - $s['overhead_cpu_pct']);
        }
        if (capacity_known($machine['disk_gb'] ?? null)) {
            $usable['disk'] = max(0.0, (float)$machine['disk_gb'] * $s['headroom_disk_pct'] / 100 - $s['overhead_disk_gb']);
        }
        if (capacity_known($machine['net_mbps'] ?? null)) {
            $usable['network'] = (float)$machine['net_mbps'] * $s['headroom_net_pct'] / 100;
        }
        $usage = array();
        $limiting = '';
        $worst = -1.0;
        $fits = count($reasons) === 0;
        foreach ($usable as $resource => $amount) {
            if ($amount === null) {
                $usage[$resource] = null;
                if ($resource !== 'network') {
                    $fits = false; // RAM, CPU and disk must be known to say "it fits"
                }
                continue;
            }
            $usage[$resource] = $amount > 0 ? round($used[$resource] / $amount * 100, 1) : ($used[$resource] > 0 ? 999.0 : 0.0);
            if ($usage[$resource] > 100) {
                $fits = false;
            }
            if ($usage[$resource] > $worst) {
                $worst = $usage[$resource];
                $limiting = $resource;
            }
        }
        return array('fits' => $fits, 'usage' => $usage, 'limiting' => $limiting, 'reasons' => $reasons, 'complete' => count($unknown) === 0 && !in_array(null, $usable, true));
    }
}

if (!function_exists('capacity_current_additional')) {
    /**
     * CURRENT ADDITIONAL capacity: how many more of this game fit now while existing workloads and customer
     * commitments are kept. Uses the existing placement engine, one servers more at a time, until it refuses.
     * Arguments are those of placement_allocation_decide() ($demand is placement_effective_demand()).
     * Returns count, limiting (resource that refused the next one, or ''), reason (plain text of the refusal) and
     * stopped_at_cap (true when the loop reached $cap, so the real number may be higher).
     */
    function capacity_current_additional(?array $sample, array $demand, array $held, array $limits, int $now, ?array $committed = null, int $cap = 500): array
    {
        $count = 0;
        $first = placement_allocation_decide($sample, $demand, $held, $limits, $now, $committed);
        while ($first['allowed'] && $count < $cap) {
            $count++;
            $more = $held;
            foreach (array('ram_bytes', 'disk_bytes', 'cpu_cores') as $key) {
                $more[$key] = (float)($held[$key] ?? 0) + $count * (float)($demand[$key] ?? 0);
            }
            $first = placement_allocation_decide($sample, $demand, $more, $limits, $now, $committed);
        }
        $failure = $first['failures'][0] ?? array('resource' => '', 'text' => '');
        return array('count' => $count, 'limiting' => $failure['resource'], 'reason' => $failure['text'], 'stopped_at_cap' => $first['allowed']);
    }
}

if (!function_exists('capacity_profile_from_demand')) {
    /**
     * A profile for ONE server of a known size, from placement_effective_demand() (so administrator overrides and
     * approved measurements are included). The demand already holds the numbers for the player count, so the
     * per-player numbers are 0. $mainThread is the share of CPU work on one thread (dataset family),
     * $osList the game's supported operating systems.
     */
    function capacity_profile_from_demand(array $demand, float $mainThread, array $osList): array
    {
        return array('ram_base_mb' => $demand['ram_bytes'] / 1048576, 'ram_slot_mb' => 0, 'cpu_base' => $demand['cpu_cores'], 'cpu_slot' => 0,
            'disk_gb' => $demand['disk_bytes'] / 1073741824, 'staging_gb' => $demand['staging_bytes'] / 1073741824,
            'main_thread' => $mainThread, 'os' => $osList, 'arch' => array('x86_64'), 'level' => $demand['level'] ?? 'general');
    }
}

if (!function_exists('capacity_machine_from_agent')) {
    /**
     * A machine array from what the panel knows about one agent.
     * $agent: remote_servers row (server_os). $sample: latest status_sample row (cores, mem_total_b, disk_total_b) or null.
     * $inventory: parsed agent hardware inventory (schema 1) or null. $benchmark: host_benchmark.sh report or null.
     * The inventory wins over the sample. Without a benchmark the CPU speed is unknown (null): the calculation is partial
     * rather than guessing a speed. The 'verified' flag is true only with a benchmark.
     */
    function capacity_machine_from_agent(array $agent, ?array $sample, ?array $inventory, ?array $benchmark): array
    {
        $os = strtolower((string)($agent['server_os'] ?? ''));
        $os = ($os === 'linux' || $os === 'windows') ? $os : (string)($inventory['platform'] ?? 'unknown');
        $ramMb = $inventory['memory']['total_mib'] ?? (capacity_known($sample['mem_total_b'] ?? null) ? $sample['mem_total_b'] / 1048576 : null);
        $diskBytes = $inventory['storage']['game_volume']['total_bytes'] ?? ($sample['disk_total_b'] ?? null);
        $threads = $inventory['cpu']['logical_cpus_allowed'] ?? ($sample['cores'] ?? null);
        $machine = array('os' => $os, 'arch' => (string)($inventory['architecture'] ?? ''),
            'ram_mb' => capacity_known($ramMb) ? (float)$ramMb : null,
            'disk_gb' => capacity_known($diskBytes) ? round($diskBytes / 1073741824, 1) : null,
            'cpu_threads' => capacity_known($threads) ? (int)$threads : null, 'cpu_single_ratio' => null,
            'net_mbps' => null, 'disk_iops' => null, 'ports' => null, 'verified' => false);
        $rating = $benchmark === null ? array('known' => false) : resource_cpu_host_rating($benchmark);
        if (!empty($rating['known'])) {
            $machine['cpu_rating'] = $rating;
            $machine['verified'] = true;
        }
        return $machine;
    }
}

<?php
/*
 * THE allocation decision: can this game, with this many player slots, go on this machine?
 *
 * Everything that asks that question (storefront, Game Catalog, cart, order, provisioning) ends up in
 * placement_allocation_decide() below. It is plain logic with no database, so it is unit tested directly.
 *
 * What a game needs (placement_effective_demand), most trusted first, field by field:
 *   approved measured numbers (hook for phase 5) -> manual numbers an administrator typed ->
 *   the guess for the game's family -> the general fallback for a game of unknown family.
 *   Nothing is ever zero: an unknown game uses the general fallback.
 * What a machine may be used for (placement_resolve_limits), per resource, most specific first:
 *   game on this agent -> this agent -> this game -> global (billing_config '__global__').
 * Missing data is refused with its own reason code, apart from "full":
 *   no reading / old reading / machine not answering / a number missing (host_*, disk_unknown, ram_unknown, cpu_unknown)
 *   versus ram_limit, cpu_limit, disk_limit (allowance used up) and disk_physical (the disk is really full).
 * Disk is physical: install size plus staging space must fit in the free space, whatever the allowance says.
 */
// A reading older than this (30 minutes, three poll rounds) is "stale". Storefront and placement use the same value.
if (!defined('PLACEMENT_SAMPLE_FRESH_SECONDS')) {
    define('PLACEMENT_SAMPLE_FRESH_SECONDS', 1800);
}

if (!function_exists('placement_guess_families')) {
    /**
     * INITIAL GUESSES of what a game server needs, by kind of game. They are expectations, not measurements, and
     * exist so capacity is not oversold while there is no data. Per family: RAM in MB (base, then per player
     * slot), install size in GB, CPU cores (base, then per player slot). One place to edit.
     */
    function placement_guess_families(): array
    {
        return array(
            //               ram_mb  per_slot  disk_gb  cpu    per_slot
            'goldsrc'    => array(256,    8,      2.0,   0.25,  0.01),  // CS 1.6, DoD, Half-Life mods
            'quake3'     => array(256,    6,      2.0,   0.25,  0.01),  // Urban Terror, Quake 3 and friends
            'cod'        => array(512,   12,      4.0,   0.50,  0.02),  // Call of Duty 1 to 4
            'source'     => array(1024,  24,     15.0,   1.00,  0.03),  // CS:S, TF2, HL2DM, L4D, DoD:S, ...
            'garrysmod'  => array(1536,  32,      8.0,   1.00,  0.04),
            'csgo'       => array(1536,  24,     35.0,   1.00,  0.04),
            'cs2'        => array(3072,  40,     66.2,   2.00,  0.05),  // 71,106,011,864 bytes installed
            'minecraft'  => array(2048,  64,      2.0,   1.00,  0.05),
            'modpack'    => array(4096,  64,      4.0,   2.00,  0.05),  // Feed The Beast and other modpacks
            'arma2'      => array(2048,  30,      8.0,   1.50,  0.03),  // Arma 2, OA, CO, DayZ mod
            'arma3'      => array(4096,  40,     20.0,   2.00,  0.04),
            'dayz'       => array(6144,  40,     20.0,   2.00,  0.04),  // DayZ standalone
            'rust'       => array(6144,  30,     15.0,   2.00,  0.04),
            'ark'        => array(8192,  80,     60.0,   2.00,  0.05),  // ARK, Atlas
            'survival'   => array(4096,  70,     15.0,   2.00,  0.05),  // 7 Days to Die, Eco, Empyrion, Conan Exiles
            'light_misc' => array(1024,  16,      4.0,   1.00,  0.03),  // Battlefield 2, AvP, Assetto Corsa, FiveM, ...
            'voice'      => array(128,    0,      0.2,   0.10,  0.00),  // TeamSpeak, Mumble
        );
    }
}

if (!function_exists('placement_game_family')) {
    /** The family of a game key (platform suffixes like _win32 are ignored), or null when nothing is known. */
    function placement_game_family(string $gameKey): ?string
    {
        $k = preg_replace('/_(win|lin|linux)(32|64)?$/', '', strtolower($gameKey));
        $rules = array(
            'cs2' => '/^cs2$/',
            'csgo' => '/^csgo/',
            'garrysmod' => '/^garrysmod/',
            'goldsrc' => '/^(cstrike|czero|cspromod|cs16|cs2d|dod|hldm|hl1|tfc|valve|ricochet|svencoop|brainbread)$/',
            'quake3' => '/^(urban_terror|ut4|quake|q3|et|etqw|wolfet|nexuiz|xonotic|openarena|warsow|alienarena)/',
            'cod' => '/^(callofduty|cod)/',
            'source' => '/^(css|dods|hl2dm|tf2|l4d|left4dead|insurgency|doi|brainbread2|nmrih|zps|fof|synergy|dystopia|pvkii|hidden|ageofchivalry|bmdm|obsidian|cstrike_source)/',
            'modpack' => '/^(feedthebeast|ftb|tekkit)/',
            'minecraft' => '/^(minecraft|bukkit|spigot|craftbukkit|paper|mc)/',
            'arma3' => '/^arma3/',
            'arma2' => '/^(arma2|dayzmod|dayzepoch|arma2oa|arma2co)/',
            'dayz' => '/^dayz/',
            'rust' => '/^rust/',
            'ark' => '/^(ark|atlas)/',
            'survival' => '/^(7daystodie|eco|empyrion|conanexiles|valheim|colonysurvival|projectzomboid|unturned|stationeers)/',
            'voice' => '/^(ts3|teamspeak|mumble|ventrilo)/',
            'light_misc' => '/^(bf2|bfbc2|aliensvspredator|avp|assettocorsa|fivem|citadelfwf|bf1942|bfv)/',
        );
        foreach ($rules as $family => $regex) {
            if (preg_match($regex, $k)) {
                return $family;
            }
        }
        return null;
    }
}


if (!function_exists('placement_general_fallback')) {
    /**
     * What a game of unknown family is expected to need. Nonzero on purpose. An administrator can change
     * these in placement_requirements (row home_cfg_id 0); a field left empty there uses the number here.
     * Keys: ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb.
     */
    function placement_general_fallback(?array $generalRow = null): array
    {
        $out = array('ram_base_mb' => 2048, 'ram_slot_mb' => 32, 'cpu_base' => 1.0, 'cpu_slot' => 0.03,
            'disk_gb' => 10.0, 'staging_gb' => 2.5);
        foreach ($out as $field => $value) {
            if ($generalRow !== null && isset($generalRow[$field]) && is_numeric($generalRow[$field])) {
                $out[$field] = (float)$generalRow[$field];
            }
        }
        return $out;
    }
}

if (!function_exists('placement_family_requirement')) {
    /** The guess for a family as the same six fields as the general fallback. Staging space is a quarter of the install (at least 1 GB). */
    function placement_family_requirement(string $family): array
    {
        list($ramMb, $ramSlotMb, $diskGb, $cpu, $cpuSlot) = placement_guess_families()[$family];
        return array('ram_base_mb' => $ramMb, 'ram_slot_mb' => $ramSlotMb, 'cpu_base' => $cpu, 'cpu_slot' => $cpuSlot,
            'disk_gb' => $diskGb, 'staging_gb' => max(1.0, round($diskGb / 4, 1)));
    }
}

if (!function_exists('placement_effective_demand')) {
    /**
     * What a game server with $slots player slots is expected to need, and where each number came from.
     * $manualRow is the game's placement_requirements row (mode, ram_base_mb, ... ; an empty field inherits) or null.
     * $generalRow is the row for home_cfg_id 0 or null. $measured is the approved measured numbers (same six fields)
     * or null: phase 5 fills it in.
     * Returns ram_bytes, disk_bytes (installed), staging_bytes, cpu_cores, source (one word for the whole game:
     * guess:<family>, general, manual, measured or mixed) and sources (field => family:<name>, general, manual or measured).
     */
    function placement_effective_demand(string $gameKey, int $slots, ?array $manualRow = null, ?array $generalRow = null, ?array $measured = null): array
    {
        $family = placement_game_family($gameKey);
        if ($family === null) {
            $base = placement_general_fallback($generalRow);
            $baseSource = 'general';
        } else {
            $base = placement_family_requirement($family);
            $baseSource = 'family:' . $family;
        }
        $mode = (string)($manualRow['mode'] ?? 'default');
        $fields = array();
        $sources = array();
        foreach ($base as $field => $value) {
            $fields[$field] = $value;
            $sources[$field] = $baseSource;
            if ($mode === 'manual' && isset($manualRow[$field]) && is_numeric($manualRow[$field])) {
                $fields[$field] = (float)$manualRow[$field];
                $sources[$field] = 'manual';
            }
            if ($mode === 'measured' && $measured !== null && isset($measured[$field]) && is_numeric($measured[$field])) {
                $fields[$field] = (float)$measured[$field];
                $sources[$field] = 'measured';
            }
        }
        $slots = max(0, $slots);
        $diskBytes = (int)round($fields['disk_gb'] * 1073741824);
        if ($family === 'cs2' && $sources['disk_gb'] === $baseSource) {
            $diskBytes = 71106011864; // CS2: the measured install size in bytes
        }
        $distinct = array_values(array_unique($sources));
        if (count($distinct) > 1) {
            $source = 'mixed';
        } elseif ($distinct[0] === $baseSource) {
            $source = $family === null ? 'general' : 'guess:' . $family;
        } else {
            $source = $distinct[0];
        }
        return array(
            'ram_bytes' => (int)round(($fields['ram_base_mb'] + $fields['ram_slot_mb'] * $slots) * 1048576),
            'disk_bytes' => $diskBytes,
            'staging_bytes' => (int)round($fields['staging_gb'] * 1073741824),
            'cpu_cores' => round($fields['cpu_base'] + $fields['cpu_slot'] * $slots, 3),
            'source' => $source,
            'sources' => $sources,
        );
    }
}

if (!function_exists('placement_guess_demand')) {
    /** What a game server is expected to need with no manual or measured numbers. Kept for older callers. */
    function placement_guess_demand(string $gameKey, int $slots): array
    {
        return placement_effective_demand($gameKey, $slots);
    }
}

if (!function_exists('placement_resolve_limits')) {
    /**
     * The allowance (most percent in use after install) for each resource and where it came from.
     * $global is array(cpu, ram, disk). Each of $game, $agent, $gameOnAgent is null or an array with cpu, ram, disk
     * where null means Inherit. Per resource the most specific one set wins:
     * game on this agent, then this agent, then this game, then global.
     * Returns array(cpu, ram, disk, sources => array(cpu => 'global'|'game'|'agent'|'game_on_agent', ...)).
     * Disk is capped at 100 because the disk is a physical limit.
     */
    function placement_resolve_limits(array $global, ?array $game = null, ?array $agent = null, ?array $gameOnAgent = null): array
    {
        $out = array('sources' => array());
        $order = array('game_on_agent' => $gameOnAgent, 'agent' => $agent, 'game' => $game);
        foreach (array('cpu', 'ram', 'disk') as $resource) {
            $out[$resource] = (float)($global[$resource] ?? 100);
            $out['sources'][$resource] = 'global';
            foreach ($order as $scope => $row) {
                if ($row !== null && isset($row[$resource]) && is_numeric($row[$resource]) && $row[$resource] >= 1 && $row[$resource] <= 100) {
                    $out[$resource] = (float)$row[$resource];
                    $out['sources'][$resource] = $scope;
                    break;
                }
            }
        }
        $out['disk'] = min(100.0, $out['disk']);
        return $out;
    }
}

if (!function_exists('placement_allocation_decide')) {
    /**
     * THE decision. $sample is the machine's latest status sample (sampled_at, is_up, cores, cpu_pct, mem_total_b,
     * mem_used_b, disk_total_b, disk_used_b) or null. $demand comes from placement_effective_demand(), $held is what other
     * reserved orders on the machine need (ram_bytes, disk_bytes, cpu_cores), $limits is cpu/ram/disk percent
     * (plus 'sources', see placement_resolve_limits()). $committed is the extra
     * commitment of existing customer servers (placement_customer_commitments()), or null for none.
     *
     * Returns: allowed, reason_codes, reasons (human text), reason (the first one, '' when allowed), failures
     * (one per failed resource: resource, code, text), totals, current, reserved, committed, requested, projected_pct, pressure,
     * limits, limit_sources, requirement_source, requirement_sources, sampled_at, confidence
     * (fresh, stale, none or incomplete).
     */
    function placement_allocation_decide(?array $sample, array $demand, array $held, array $limits, int $now, ?array $committed = null): array
    {
        $num = function ($v) { return ($v !== null && $v !== '' && is_numeric($v)) ? (float)$v : null; };
        $decision = array(
            'allowed' => false, 'reason_codes' => array(), 'reasons' => array(), 'reason' => '', 'failures' => array(),
            'totals' => array('cpu_cores' => null, 'ram_bytes' => null, 'disk_bytes' => null),
            'current' => array('cpu_pct' => null, 'ram_bytes' => null, 'disk_bytes' => null),
            'reserved' => array('ram_bytes' => (float)($held['ram_bytes'] ?? 0), 'disk_bytes' => (float)($held['disk_bytes'] ?? 0),
                'cpu_cores' => (float)($held['cpu_cores'] ?? 0)),
            'committed' => array('ram_bytes' => (float)($committed['ram_bytes'] ?? 0), 'disk_bytes' => (float)($committed['disk_bytes'] ?? 0),
                'cpu_cores' => (float)($committed['cpu_cores'] ?? 0)), // existing customers, see placement_customer_commitments()
            'pressure' => null,
            'requested' => array('ram_bytes' => (float)($demand['ram_bytes'] ?? 0), 'disk_bytes' => (float)($demand['disk_bytes'] ?? 0),
                'staging_bytes' => (float)($demand['staging_bytes'] ?? 0), 'cpu_cores' => (float)($demand['cpu_cores'] ?? 0)),
            'projected_pct' => array('cpu' => null, 'ram' => null, 'disk' => null),
            'limits' => array('cpu' => (float)($limits['cpu'] ?? 100), 'ram' => (float)($limits['ram'] ?? 100),
                'disk' => min(100.0, (float)($limits['disk'] ?? 100))),
            'limit_sources' => $limits['sources'] ?? array('cpu' => 'global', 'ram' => 'global', 'disk' => 'global'),
            'requirement_source' => $demand['source'] ?? 'unknown',
            'requirement_sources' => $demand['sources'] ?? array(),
            'sampled_at' => null, 'confidence' => 'none',
        );
        $fail = function (string $resource, string $code, string $text) use (&$decision) {
            $decision['failures'][] = array('resource' => $resource, 'code' => $code, 'text' => $text);
            $decision['reason_codes'][] = $code;
            $decision['reasons'][] = $text;
        };
        $finish = function () use (&$decision) {
            // Pressure: how close the busiest resource gets to its allowance (1.0 = exactly at the allowance).
            foreach (array('cpu', 'ram', 'disk') as $name) {
                $projected = $decision['projected_pct'][$name];
                if ($projected !== null && $decision['limits'][$name] > 0) {
                    $decision['pressure'] = max((float)$decision['pressure'], round($projected / $decision['limits'][$name], 4));
                }
            }
            $decision['allowed'] = !$decision['failures'];
            $decision['reason'] = $decision['reasons'][0] ?? '';
            return $decision;
        };

        if ($sample === null) {
            $fail('host', 'host_no_data', 'no reading of the machine yet');
            return $finish();
        }
        $decision['sampled_at'] = (int)($sample['sampled_at'] ?? 0);
        $age = $now - $decision['sampled_at'];
        if ($decision['sampled_at'] <= 0 || $age < 0 || $age > PLACEMENT_SAMPLE_FRESH_SECONDS) {
            $decision['confidence'] = 'stale';
            $fail('host', 'host_stale_data', 'the machine has not reported recently');
            return $finish();
        }
        $decision['confidence'] = 'fresh';
        if (array_key_exists('is_up', $sample) && $sample['is_up'] !== null && (int)$sample['is_up'] !== 1) {
            $fail('host', 'host_not_answering', 'the machine is not answering');
            return $finish();
        }

        // RAM, in bytes. Used plus reserved plus the new game must stay inside the allowance.
        $total = $num($sample['mem_total_b'] ?? null);
        $used = $num($sample['mem_used_b'] ?? null);
        if ($total === null || $total <= 0 || $used === null) {
            $decision['confidence'] = 'incomplete';
            $fail('ram', 'ram_unknown', 'the machine did not report its RAM');
        } else {
            $after = $used + $decision['reserved']['ram_bytes'] + $decision['committed']['ram_bytes'] + $decision['requested']['ram_bytes'];
            $decision['totals']['ram_bytes'] = $total;
            $decision['current']['ram_bytes'] = $used;
            $decision['projected_pct']['ram'] = round(100 * $after / $total, 1);
            if ($after > $total * $decision['limits']['ram'] / 100) {
                $fail('ram', 'ram_limit', 'not enough RAM left');
            }
        }
        // Disk. Unknown or zero capacity never passes. Install plus staging must really fit; the allowance applies on top.
        $total = $num($sample['disk_total_b'] ?? null);
        $used = $num($sample['disk_used_b'] ?? null);
        if ($total === null || $total <= 0 || $used === null) {
            $decision['confidence'] = 'incomplete';
            $fail('disk', 'disk_unknown', 'the machine did not report its disk size');
        } else {
            $installed = $used + $decision['reserved']['disk_bytes'] + $decision['committed']['disk_bytes'] + $decision['requested']['disk_bytes'];
            $decision['totals']['disk_bytes'] = $total;
            $decision['current']['disk_bytes'] = $used;
            $decision['projected_pct']['disk'] = round(100 * $installed / $total, 1);
            if ($installed + $decision['requested']['staging_bytes'] > $total) {
                $fail('disk', 'disk_physical', 'not enough free disk space for the install and its staging space');
            } elseif ($installed > $total * $decision['limits']['disk'] / 100) {
                $fail('disk', 'disk_limit', 'not enough disk left within the allowance');
            }
        }
        // CPU: the machine's busy percent plus what the game and the reserved orders add, as a share of its cores.
        $cores = $num($sample['cores'] ?? null);
        $cpu = $num($sample['cpu_pct'] ?? null);
        if ($cores === null || $cores <= 0 || $cpu === null) {
            $decision['confidence'] = 'incomplete';
            $fail('cpu', 'cpu_unknown', 'the machine did not report its CPU');
        } else {
            $decision['totals']['cpu_cores'] = $cores;
            $decision['current']['cpu_pct'] = $cpu;
            $decision['projected_pct']['cpu'] = round($cpu + 100 * ($decision['reserved']['cpu_cores'] + $decision['committed']['cpu_cores'] + $decision['requested']['cpu_cores']) / $cores, 1);
            if ($decision['projected_pct']['cpu'] > $decision['limits']['cpu']) {
                $fail('cpu', 'cpu_limit', 'not enough CPU left');
            }
        }
        return $finish();
    }
}

if (!function_exists('placement_customer_commitments')) {
    /**
     * ACCOUNTING METHOD (see docs/plans/RESOURCE_ALLOCATION_ACCOUNTING.md).
     * The agent's report already holds everything physically in use now. Customers add two more things, counted once:
     *  1. A stopped customer server needs its full RAM and CPU when it starts again. Its disk is already in the report.
     *  2. A running customer server may grow to its slot count: only the part its full need exceeds what it uses now.
     * Reserved orders that are not installed yet (placement_hold) are counted separately as 'reserved', never here.
     * $homes: one entry per customer server on the machine: running (bool), ram_bytes and cpu_cores it uses now (reported),
     * demand (placement_effective_demand() for its game and slots). Returns ram_bytes, cpu_cores and disk_bytes (always 0).
     */
    function placement_customer_commitments(array $homes): array
    {
        $extra = array('ram_bytes' => 0.0, 'disk_bytes' => 0.0, 'cpu_cores' => 0.0);
        foreach ($homes as $home) {
            $needRam = (float)($home['demand']['ram_bytes'] ?? 0);
            $needCpu = (float)($home['demand']['cpu_cores'] ?? 0);
            if (empty($home['running'])) {
                $extra['ram_bytes'] += $needRam;
                $extra['cpu_cores'] += $needCpu;
                continue;
            }
            $extra['ram_bytes'] += max(0.0, $needRam - (float)($home['ram_bytes'] ?? 0));
            $extra['cpu_cores'] += max(0.0, $needCpu - (float)($home['cpu_cores'] ?? 0));
        }
        return $extra;
    }
}

if (!function_exists('placement_estimate_decide')) {
    /** The old plain-text form of the decision: '' when allowed, else the first reason. Kept for older callers and tests. */
    function placement_estimate_decide(?array $sample, array $demand, array $held, array $limits, int $now): string
    {
        return placement_allocation_decide($sample, $demand, $held, $limits, $now)['reason'];
    }
}

if (!function_exists('placement_refusal')) {
    /** Adds one more refusal (a reason code and text) to a decision. */
    function placement_refusal(array $decision, string $code, string $text): array
    {
        $decision['allowed'] = false;
        $decision['reason_codes'][] = $code;
        $decision['reasons'][] = $text;
        $decision['failures'][] = array('resource' => 'order', 'code' => $code, 'text' => $text);
        $decision['reason'] = $decision['reasons'][0];
        return $decision;
    }
}

if (!function_exists('placement_load_sample')) {
    /** The machine's newest status sample, or null. The one place the decision reads the machine from. */
    function placement_load_sample(mysqli $db, string $prefix, int $agentId): ?array
    {
        $res = $db->query("SELECT sampled_at, is_up, cores, cpu_pct, mem_total_b, mem_used_b, disk_total_b, disk_used_b
            FROM `{$prefix}status_sample` WHERE remote_server_id=$agentId ORDER BY sampled_at DESC LIMIT 1");
        return $res ? ($res->fetch_assoc() ?: null) : null;
    }
}

if (!function_exists('placement_load_limit_rows')) {
    /** The saved allowance overrides for one game on one agent: array(game, agent, game_on_agent), each null or array(cpu, ram, disk). */
    function placement_load_limit_rows(mysqli $db, string $prefix, int $agentId, int $homeCfgId): array
    {
        $rows = array('game' => null, 'agent' => null, 'game_on_agent' => null);
        try {
            // remote_server_id 0 means "every agent", home_cfg_id 0 means "every game"
            $res = $db->query("SELECT remote_server_id, home_cfg_id, cpu_pct, ram_pct, disk_pct FROM `{$prefix}placement_limits`
                WHERE remote_server_id IN (0, $agentId) AND home_cfg_id IN (0, $homeCfgId)");
            while ($res && ($row = $res->fetch_assoc())) {
                $onAgent = (int)$row['remote_server_id'] > 0;
                $onGame = (int)$row['home_cfg_id'] > 0;
                if ($onAgent || $onGame) {
                    $scope = $onAgent ? ($onGame ? 'game_on_agent' : 'agent') : 'game';
                    $rows[$scope] = array('cpu' => $row['cpu_pct'], 'ram' => $row['ram_pct'], 'disk' => $row['disk_pct']);
                }
            }
        } catch (Throwable $e) {
            // no overrides table yet: only the global allowances apply
        }
        return $rows;
    }
}

if (!function_exists('placement_load_limits')) {
    /** The allowances for one game on one agent: global, game, agent and game-on-agent rows combined. */
    function placement_load_limits(mysqli $db, string $prefix, int $agentId, int $homeCfgId): array
    {
        $rows = placement_load_limit_rows($db, $prefix, $agentId, $homeCfgId);
        return placement_resolve_limits(storefront_load_headroom($db, $prefix), $rows['game'], $rows['agent'], $rows['game_on_agent']);
    }
}

if (!function_exists('placement_load_requirement_rows')) {
    /** The saved requirement rows: array(game => the game's row or null, general => the fallback row (home_cfg_id 0) or null). */
    function placement_load_requirement_rows(mysqli $db, string $prefix, int $homeCfgId): array
    {
        $rows = array();
        try {
            $res = $db->query("SELECT home_cfg_id, mode, ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb
                FROM `{$prefix}placement_requirements` WHERE home_cfg_id IN (0, $homeCfgId)");
            while ($res && ($row = $res->fetch_assoc())) {
                $rows[(int)$row['home_cfg_id']] = $row;
            }
        } catch (Throwable $e) {
            // no requirements table yet: family guesses and the general fallback apply
        }
        return array('game' => $rows[$homeCfgId] ?? null, 'general' => $rows[0] ?? null);
    }
}

if (!function_exists('placement_load_measured_row')) {
    /** The approved measured numbers of a game (same six fields as a requirement row), or null when none are approved. */
    function placement_load_measured_row(mysqli $db, string $prefix, int $homeCfgId): ?array
    {
        try {
            $res = $db->query("SELECT ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb
                FROM `{$prefix}placement_measured` WHERE home_cfg_id = " . (int)$homeCfgId . ' AND approved_at > 0');
            return $res ? ($res->fetch_assoc() ?: null) : null;
        } catch (Throwable $e) {
            return null; // no measured table yet: nothing is approved
        }
    }
}

if (!function_exists('placement_load_demand')) {
    /** What the game needs: its requirement row, the general fallback row and the approved measured numbers. */
    function placement_load_demand(mysqli $db, string $prefix, int $homeCfgId, string $gameKey, int $slots): array
    {
        $rows = placement_load_requirement_rows($db, $prefix, $homeCfgId);
        $measured = placement_load_measured_row($db, $prefix, $homeCfgId);
        return placement_effective_demand($gameKey, $slots, $rows['game'], $rows['general'], $measured);
    }
}

if (!function_exists('placement_load_held')) {
    /**
     * What other reserved orders on the machine need. $invoiceId's own hold is skipped.
     * Returns array(held, error): error is '' or why the reservations cannot be trusted.
     */
    function placement_load_held(mysqli $db, string $prefix, int $agentId, int $offerId, int $slots, int $invoiceId, bool $lock): array
    {
        $held = array('ram_bytes' => 0, 'disk_bytes' => 0, 'cpu_cores' => 0.0);
        $res = $db->query("SELECT invoice_id,offer_id,slots,demand_json FROM `{$prefix}placement_hold`
            WHERE remote_server_id=$agentId AND expires_at >= UNIX_TIMESTAMP()" . ($lock ? ' FOR UPDATE' : ''));
        while ($row = $res->fetch_assoc()) {
            if ($invoiceId && (int)$row['invoice_id'] === $invoiceId) {
                if ((int)$row['offer_id'] !== $offerId || (int)$row['slots'] !== $slots) {
                    return array($held, 'reservation mismatch');
                }
                continue;
            }
            $d = json_decode((string)$row['demand_json'], true);
            foreach (array('ram_bytes', 'disk_bytes', 'cpu_cores') as $k) {
                if (is_array($d) && isset($d[$k]) && is_numeric($d[$k])) { // a hold in another format counts as 0
                    $held[$k] += (float)$d[$k];
                }
            }
        }
        return array($held, '');
    }
}

if (!function_exists('placement_load_commitments')) {
    /**
     * The extra commitment of the customer servers already on the machine (placement_customer_commitments()).
     * A server whose order still has a live reservation is skipped: the reservation already counts it.
     */
    function placement_load_commitments(mysqli $db, string $prefix, int $agentId): array
    {
        $fresh = time() - PLACEMENT_SAMPLE_FRESH_SECONDS;
        $res = $db->query("SELECT h.home_id, h.home_cfg_id, ch.game_key,
                COALESCE(NULLIF((SELECT MAX(gm.max_players) FROM `{$prefix}game_mods` gm WHERE gm.home_id=h.home_id), 0), NULLIF(h.billing_players, 0), 1) AS slots,
                gs.state, gs.ram_b, gs.cpu_cores
            FROM `{$prefix}server_homes` h
            JOIN `{$prefix}config_homes` ch ON ch.home_cfg_id=h.home_cfg_id
            LEFT JOIN `{$prefix}game_sample` gs ON gs.id=(SELECT MAX(g2.id) FROM `{$prefix}game_sample` g2
                WHERE g2.remote_server_id=h.remote_server_id AND g2.home_id=h.home_id AND g2.label='' AND g2.sampled_at >= $fresh)
            WHERE h.remote_server_id=$agentId AND h.billing_enabled=1 AND h.billing_suspended=0
              AND h.home_id NOT IN (SELECT bi.home_id FROM `{$prefix}billing_invoices` bi
                  JOIN `{$prefix}placement_hold` ph ON ph.invoice_id=bi.invoice_id
                  WHERE bi.home_id > 0 AND ph.expires_at >= UNIX_TIMESTAMP())");
        $homes = array();
        while ($res && ($row = $res->fetch_assoc())) {
            $homes[] = array(
                'running' => strtoupper((string)$row['state']) === 'RUNNING',
                'ram_bytes' => $row['ram_b'], 'cpu_cores' => $row['cpu_cores'],
                'demand' => placement_load_demand($db, $prefix, (int)$row['home_cfg_id'], (string)$row['game_key'], (int)$row['slots']),
            );
        }
        return placement_customer_commitments($homes);
    }
}

if (!function_exists('placement_estimate')) {
    /**
     * The database part: gathers the machine's reading, reservations, requirement and allowances, decides, and keeps the
     * reservation. Returns the decision array ('reason' is set when refused).
     */
    function placement_estimate(mysqli $db, string $prefix, array $o, int $slots, int $invoiceId, int $expires): array
    {
        $sid = (int)$o['remote_server_id'];
        $id = (int)$o['offer_id'];
        $sample = placement_load_sample($db, $prefix, $sid);
        list($held, $heldError) = placement_load_held($db, $prefix, $sid, $id, $slots, $invoiceId, $expires > 0);
        $demand = placement_load_demand($db, $prefix, (int)$o['home_cfg_id'], (string)($o['game_key'] ?? ''), $slots);
        $limits = placement_load_limits($db, $prefix, $sid, (int)$o['home_cfg_id']);
        $committed = placement_load_commitments($db, $prefix, $sid);
        $decision = placement_allocation_decide($sample, $demand, $held, $limits, time(), $committed);
        if ($heldError !== '') {
            return placement_refusal($decision, 'reservation_mismatch', $heldError);
        }
        if (!$decision['allowed'] || !$expires) {
            return $decision;
        }
        if ($invoiceId <= 0) {
            return placement_refusal($decision, 'reservation_failed', 'missing invoice');
        }
        $prior = $db->query("SELECT remote_server_id,offer_id,slots FROM `{$prefix}placement_hold`
            WHERE invoice_id=$invoiceId FOR UPDATE")->fetch_assoc();
        if ($prior && ((int)$prior['remote_server_id'] !== $sid || (int)$prior['offer_id'] !== $id || (int)$prior['slots'] !== $slots)) {
            return placement_refusal($decision, 'reservation_mismatch', 'invoice already bound to a different allocation');
        }
        $json = json_encode(array('mode' => 'estimate-v1', 'ram_bytes' => $demand['ram_bytes'], 'disk_bytes' => $demand['disk_bytes'],
            'cpu_cores' => $demand['cpu_cores'], 'source' => $demand['source']), JSON_THROW_ON_ERROR);
        $stmt = $db->prepare("INSERT INTO `{$prefix}placement_hold`
            (invoice_id,remote_server_id,offer_id,slots,expires_at,demand_json) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE expires_at=GREATEST(expires_at,VALUES(expires_at)),demand_json=VALUES(demand_json)");
        $stmt->bind_param('iiiiis', $invoiceId, $sid, $id, $slots, $expires, $json);
        return $stmt->execute() ? $decision : placement_refusal($decision, 'reservation_failed', 'reservation failed');
    }
}

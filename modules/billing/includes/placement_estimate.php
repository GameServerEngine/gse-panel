<?php
/*
 * THE allocation decision: can this game, with this many player slots, go on this machine?
 *
 * Everything that asks that question (storefront, Game Catalog, cart, order, provisioning) ends up in
 * placement_allocation_decide() below. It is plain logic with no database, so it is unit tested directly.
 *
 * ONLY RAM AND DISK DECIDE. The machine's CPU is read and shown, but it never makes a game unavailable.
 * What a game needs (placement_effective_demand), most trusted first, field by field:
 *   numbers an administrator saved -> researched or bundled numbers of the exact game -> the guess for the
 *   game's family -> the general fallback (all bundled numbers: data/game_resource_profiles.php).
 *   Nothing is ever zero: an unknown game uses the general fallback.
 * What a machine may be used for (placement_resolve_limits), per resource: this agent's allowance, else the global one
 * (billing_config '__global__').
 * Missing data is refused with its own reason code, apart from "full":
 *   no reading / old reading / machine not answering / a number missing (host_*, disk_unknown, ram_unknown)
 *   versus ram_limit, disk_limit (allowance used up) and disk_physical (the disk is really full).
 * Disk is physical: install size plus staging space must fit in the free space, whatever the allowance says.
 */
require_once __DIR__ . '/game_profiles.php';
// A reading older than this (30 minutes, three poll rounds) is "stale". Storefront and placement use the same value.
if (!defined('PLACEMENT_SAMPLE_FRESH_SECONDS')) {
    define('PLACEMENT_SAMPLE_FRESH_SECONDS', 1800);
}
if (!function_exists('placement_ram_mode')) { function placement_ram_mode(): string { return 'per_slot'; } }
if (!function_exists('placement_flat_ram_mb')) { function placement_flat_ram_mb(): int { return 8192; } }

if (!function_exists('placement_guess_families')) {
    /**
     * INITIAL GUESSES of what a game server needs, by kind of game: the 'families' of the bundled dataset
     * (data/game_resource_profiles.php, the one place to edit). They are expectations, not measurements, and exist so
     * capacity is not oversold while there is no data. Per family: ram_base_mb, ram_slot_mb, optional ram_max_mb,
     * disk_gb, cpu_base, cpu_slot.
     */
    function placement_guess_families(): array
    {
        return game_profiles_dataset()['families'];
    }
}

if (!function_exists('placement_game_family')) {
    /** The family of exactly this game key, or null when the game uses the general fallback (not listed, or listed as general). */
    function placement_game_family(string $gameKey): ?string
    {
        $family = game_profile_family_name($gameKey);
        return $family === 'general' ? null : $family;
    }
}


if (!function_exists('placement_general_fallback')) {
    /**
     * What a game of unknown family is expected to need. Nonzero on purpose. These are the bundled numbers of
     * data/game_resource_profiles.php; there is no saved setting for them.
     * Keys: ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb.
     */
    function placement_general_fallback(): array
    {
        $general = game_profiles_dataset()['general'];
        $out = array();
        foreach (placement_requirement_fields() as $field) {
            $out[$field] = (float)$general[$field];
        }
        return $out;
    }
}

if (!function_exists('placement_requirement_fields')) {
    /** The six numbers every requirement has. */
    function placement_requirement_fields(): array
    {
        return array('ram_base_mb', 'ram_slot_mb', 'cpu_base', 'cpu_slot', 'disk_gb', 'staging_gb');
    }
}

if (!function_exists('placement_family_requirement')) {
    /** The guess for a family as the same six fields as the general fallback. Staging space is a quarter of the install (at least 1 GB). */
    function placement_family_requirement(string $family): array
    {
        $f = placement_guess_families()[$family];
        return array('ram_base_mb' => $f['ram_base_mb'], 'ram_slot_mb' => $f['ram_slot_mb'], 'ram_max_mb' => $f['ram_max_mb'] ?? null, 'cpu_base' => $f['cpu_base'],
            'cpu_slot' => $f['cpu_slot'], 'disk_gb' => $f['disk_gb'], 'staging_gb' => max(1.0, round($f['disk_gb'] / 4, 1)));
    }
}

if (!function_exists('placement_base_requirement')) {
    /**
     * The numbers of a game before any administrator or measured numbers: the family (or general fallback) numbers,
     * with the game's own numbers from the dataset on top (a researched row beats a bundled estimate).
     * Returns fields, sources (field => family:<name>, general, bundled:<key> or researched:<key>),
     * base_source (family:<name> or general), family (or null), disk_bytes (exact install size or null),
     * level (researched, bundled, family or general: the most specific layer used) and evidence.
     */
    function placement_base_requirement(string $gameKey): array
    {
        $family = placement_game_family($gameKey);
        $fields = $family === null ? placement_general_fallback() : placement_family_requirement($family);
        $baseSource = $family === null ? 'general' : 'family:' . $family;
        $evidence = game_profile_evidence($gameKey);
        $row = game_profile_find($gameKey);
        $gameLevel = $evidence['class'] === 'researched' ? 'researched' : 'bundled';
        $sources = array();
        foreach ($fields as $field => $value) {
            $sources[$field] = $baseSource;
            if (isset($row[$field]) && is_numeric($row[$field])) {
                $fields[$field] = (float)$row[$field];
                $sources[$field] = $gameLevel . ':' . strtolower($gameKey);
            }
        }
        $diskBytes = null;
        if ($family !== null && $sources['disk_gb'] === $baseSource) {
            $diskBytes = placement_guess_families()[$family]['disk_bytes'] ?? null;
        }
        $level = $family === null ? 'general' : 'family';
        if (count(array_unique($sources)) > 1 || $sources['disk_gb'] !== $baseSource) {
            $level = $gameLevel;
        }
        return array('fields' => $fields, 'sources' => $sources, 'base_source' => $baseSource, 'family' => $family,
            'disk_bytes' => $diskBytes, 'level' => $level, 'evidence' => $evidence);
    }
}

if (!function_exists('placement_effective_demand')) {
    /**
     * What a game server with $slots player slots is expected to need, and where each number came from.
     * Precedence per field, most trusted first: administrator manual numbers, researched game numbers, bundled game
     * numbers, family numbers, general fallback.
     * $manualRow is the game's placement_requirements row (mode, ram_base_mb, ... ; an empty field inherits) or null.
     * Returns ram_bytes, ram_max_mb, disk_bytes (installed), staging_bytes, cpu_cores (information only), source (one word for the
     * whole game: guess:<family>, general, manual, bundled:<key>, researched:<key> or mixed), sources (field => the
     * same words per field), level (manual, researched, bundled, family or general: the most trusted layer
     * used) and evidence (class, source, date, confidence, samples, approval of the bundled numbers).
     */
    function placement_effective_demand(string $gameKey, int $slots, ?array $manualRow = null, ?string $ramMode = null): array
    {
        $base = placement_base_requirement($gameKey);
        $mode = (string)($manualRow['mode'] ?? 'default');
        $fields = $base['fields'];
        $sources = $base['sources'];
        $level = $base['level'];
        foreach ($fields as $field => $value) {
            if ($mode === 'manual' && isset($manualRow[$field]) && is_numeric($manualRow[$field])) {
                $fields[$field] = (float)$manualRow[$field];
                $sources[$field] = 'manual';
                $level = 'manual';
            }
        }
        $ramMaxMb = null;
        if (isset($base['fields']['ram_max_mb']) && is_numeric($base['fields']['ram_max_mb'])) {
            $ramMaxMb = (float)$base['fields']['ram_max_mb'];
        }
        if ($mode === 'manual' && isset($manualRow['ram_max_mb']) && $manualRow['ram_max_mb'] !== '' && is_numeric($manualRow['ram_max_mb'])) {
            $ramMaxMb = (float)$manualRow['ram_max_mb'];
            $sources['ram_max_mb'] = 'manual';
            $level = 'manual';
        }
        $ramMode = $ramMode ?? placement_ram_mode();
        if (!in_array($ramMode, array('flat', 'per_slot'), true)) $ramMode = placement_ram_mode();
        $slots = max(0, $slots);
        $diskBytes = (int)round($fields['disk_gb'] * 1073741824);
        if ($base['disk_bytes'] !== null && $sources['disk_gb'] === $base['base_source']) {
            $diskBytes = (int)$base['disk_bytes']; // a known exact install size (CS2)
        }
        $distinct = array_values(array_unique($sources));
        if (count($distinct) > 1) {
            $source = 'mixed';
        } elseif ($distinct[0] === $base['base_source']) {
            $source = $base['family'] === null ? 'general' : 'guess:' . $base['family'];
        } else {
            $source = $distinct[0];
        }
        $ramMb = (($mode === 'manual' || $ramMode === 'per_slot') ? ($fields['ram_base_mb'] + $fields['ram_slot_mb'] * $slots) : placement_flat_ram_mb());
        if (($mode === 'manual' || $ramMode === 'per_slot') && $ramMaxMb !== null) {
            $ramMb = min($ramMaxMb, $ramMb);
        }
        return array(
            'ram_bytes' => (int)round($ramMb * 1048576), 'ram_max_mb' => $ramMaxMb,
            'disk_bytes' => $diskBytes,
            'staging_bytes' => (int)round($fields['staging_gb'] * 1073741824),
            'cpu_cores' => round($fields['cpu_base'] + $fields['cpu_slot'] * $slots, 3),
            'source' => $source,
            'sources' => $sources,
            'level' => $level,
            'evidence' => $base['evidence'],
            'ram_mode' => $mode === 'manual' ? 'per_slot' : $ramMode,
            'flat_ram_mb' => placement_flat_ram_mb(),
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
     * The allowance (most percent in use after install) for RAM and disk and where it came from.
     * $global is array(ram, disk). $agent is null or this agent's row with ram and disk, where null means Inherit.
     * Per resource the agent's number wins, otherwise the global one.
     * Returns array(ram, disk, sources => array(ram => 'global'|'agent', disk => ...)).
     * Disk is capped at 100 because the disk is a physical limit.
     */
    function placement_resolve_limits(array $global, ?array $agent = null): array
    {
        $out = array('sources' => array());
        foreach (array('ram', 'disk') as $resource) {
            $out[$resource] = (float)($global[$resource] ?? 100);
            $out['sources'][$resource] = 'global';
            if ($agent !== null && isset($agent[$resource]) && is_numeric($agent[$resource]) && $agent[$resource] >= 1 && $agent[$resource] <= 100) {
                $out[$resource] = (float)$agent[$resource];
                $out['sources'][$resource] = 'agent';
            }
        }
        $out['disk'] = min(100.0, $out['disk']);
        return $out;
    }
}

if (!function_exists('placement_allocation_decide')) {
    /**
     * THE decision. $sample is the machine's latest status sample (sampled_at, is_up, cpu_pct, mem_total_b,
     * mem_used_b, disk_total_b, disk_used_b) or null. $demand comes from placement_effective_demand(), $held is what other
     * reserved orders on the machine need (ram_bytes, disk_bytes), $limits is ram/disk percent
     * (plus 'sources', see placement_resolve_limits()). $committed is the extra
     * commitment of existing customer servers (placement_customer_commitments()), or null for none.
     * Only RAM and disk are checked. The machine's CPU percent is copied to current.cpu_pct for display only.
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
            'totals' => array('ram_bytes' => null, 'disk_bytes' => null),
            'current' => array('cpu_pct' => null, 'ram_bytes' => null, 'disk_bytes' => null),
            'reserved' => array('ram_bytes' => (float)($held['ram_bytes'] ?? 0), 'disk_bytes' => (float)($held['disk_bytes'] ?? 0)),
            'committed' => array('ram_bytes' => (float)($committed['ram_bytes'] ?? 0), 'disk_bytes' => (float)($committed['disk_bytes'] ?? 0)), // existing customers, see placement_customer_commitments()
            'pressure' => null,
            'requested' => array('ram_bytes' => (float)($demand['ram_bytes'] ?? 0), 'disk_bytes' => (float)($demand['disk_bytes'] ?? 0),
                'staging_bytes' => (float)($demand['staging_bytes'] ?? 0)),
            'projected_pct' => array('ram' => null, 'disk' => null),
            'limits' => array('ram' => (float)($limits['ram'] ?? 100), 'disk' => min(100.0, (float)($limits['disk'] ?? 100))),
            'limit_sources' => $limits['sources'] ?? array('ram' => 'global', 'disk' => 'global'),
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
            foreach (array('ram', 'disk') as $name) {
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
        // CPU is only reported, never checked: a busy or unknown CPU does not change the answer.
        $decision['current']['cpu_pct'] = $num($sample['cpu_pct'] ?? null);
        return $finish();
    }
}

if (!function_exists('placement_customer_commitments')) {
    /**
     * ACCOUNTING METHOD (see docs/plans/RESOURCE_ALLOCATION_ACCOUNTING.md).
     * The agent's report already holds everything physically in use now. Customers add two more things, counted once:
     *  1. A stopped customer server needs its full RAM when it starts again. Its disk is already in the report.
     *  2. A running customer server may grow to its slot count: only the part its full need exceeds what it uses now.
     * Reserved orders that are not installed yet (placement_hold) are counted separately as 'reserved', never here.
     * $homes: one entry per customer server on the machine: running (bool), ram_bytes it uses now (reported),
     * demand (placement_effective_demand() for its game and slots). Returns ram_bytes and disk_bytes (always 0).
     */
    function placement_customer_commitments(array $homes): array
    {
        $extra = array('ram_bytes' => 0.0, 'disk_bytes' => 0.0);
        foreach ($homes as $home) {
            $needRam = (float)($home['demand']['ram_bytes'] ?? 0);
            if (empty($home['running'])) {
                $extra['ram_bytes'] += $needRam;
                continue;
            }
            $extra['ram_bytes'] += max(0.0, $needRam - (float)($home['ram_bytes'] ?? 0));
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

if (!function_exists('placement_load_limits')) {
    /** The allowances for one agent: its own RAM and disk percentages (placement_limits) on top of the global ones. */
    function placement_load_limits(mysqli $db, string $prefix, int $agentId): array
    {
        $agentRow = null;
        try {
            $res = $db->query("SELECT ram_pct, disk_pct FROM `{$prefix}placement_limits` WHERE remote_server_id = " . (int)$agentId);
            $row = $res ? $res->fetch_assoc() : null;
            if ($row) {
                $agentRow = array('ram' => $row['ram_pct'], 'disk' => $row['disk_pct']);
            }
        } catch (Throwable $e) {
            // no allowance table yet: only the global allowances apply
        }
        return placement_resolve_limits(storefront_load_headroom($db, $prefix), $agentRow);
    }
}

if (!function_exists('placement_load_requirement_row')) {
    /** The game's saved requirement row, or null when none is saved. */
    function placement_load_requirement_row(mysqli $db, string $prefix, int $homeCfgId): ?array
    {
        $row = null;
        try {
            $res = $db->query("SELECT home_cfg_id, mode, ram_base_mb, ram_slot_mb, ram_max_mb, cpu_base, cpu_slot, disk_gb, staging_gb
                FROM `{$prefix}placement_requirements` WHERE home_cfg_id = " . (int)$homeCfgId);
            $row = $res ? $res->fetch_assoc() : null;
        } catch (Throwable $e) {
            // no requirements table yet: family guesses and the general fallback apply
        }
        return $row ?: null;
    }
}

if (!function_exists('placement_load_demand')) {
    /** What the game needs: its saved requirement row on top of the bundled numbers. */
    function placement_load_demand(mysqli $db, string $prefix, int $homeCfgId, string $gameKey, int $slots): array
    {
        return placement_effective_demand($gameKey, $slots, placement_load_requirement_row($db, $prefix, $homeCfgId));
    }
}

if (!function_exists('placement_load_held')) {
    /**
     * What other reserved orders on the machine need. $invoiceId's own hold is skipped.
     * Returns array(held, error): error is '' or why the reservations cannot be trusted.
     */
    function placement_load_held(mysqli $db, string $prefix, int $agentId, int $offerId, int $slots, int $invoiceId, bool $lock): array
    {
        $held = array('ram_bytes' => 0, 'disk_bytes' => 0);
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
            foreach (array('ram_bytes', 'disk_bytes') as $k) {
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
                gs.state, gs.ram_b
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
                'ram_bytes' => $row['ram_b'],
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
        $limits = placement_load_limits($db, $prefix, $sid);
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
            'source' => $demand['source']), JSON_THROW_ON_ERROR);
        $stmt = $db->prepare("INSERT INTO `{$prefix}placement_hold`
            (invoice_id,remote_server_id,offer_id,slots,expires_at,demand_json) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE expires_at=GREATEST(expires_at,VALUES(expires_at)),demand_json=VALUES(demand_json)");
        $stmt->bind_param('iiiiis', $invoiceId, $sid, $id, $slots, $expires, $json);
        return $stmt->execute() ? $decision : placement_refusal($decision, 'reservation_failed', 'reservation failed');
    }
}

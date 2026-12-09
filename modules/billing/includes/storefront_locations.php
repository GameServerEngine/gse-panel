<?php
/**
 * Storefront location tree for the order page.
 *
 * Groups catalog offers under their city and region. Each city a game is sold in has a state:
 *   available    a machine in the city can take an order (the first such machine is used)
 *   disabled     the city is switched off in Game Catalog > Locations (shown red, "Unavailable")
 *   no_capacity  every machine in the city is out of room, not answering, or has installs off
 *                (shown red, "Unavailable")
 *   not_sold     the game has no enabled offer in the city (not shown at all)
 *
 * Capacity uses the newest status_sample of each agent (the status poller writes one every
 * 10 minutes; placement_estimate.php reads the same table) against the placement headroom on the
 * Game Catalog page. A machine whose OS the game does not support is blocked as well
 * (see catalog_os.php). This machine summary is diagnostic. Public offers also require a current
 * game-specific placement decision.
 */
// The storefront and the placement decision share one freshness rule: PLACEMENT_SAMPLE_FRESH_SECONDS (placement_estimate.php).
require_once __DIR__ . '/placement_estimate.php';

if (!function_exists('storefront_remote_server_has_column')) {
    function storefront_remote_server_has_column(mysqli $db, string $prefix, string $column): bool
    {
        $column = preg_replace('/[^A-Za-z0-9_]/', '', $column);
        $table = preg_replace('/[^A-Za-z0-9_]/', '', $prefix . 'remote_servers');
        try {
            $res = $db->query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$table}' AND COLUMN_NAME = '{$column}' LIMIT 1");
            return $res && $res->num_rows > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('storefront_place_offer')) {
    /**
     * Picks the machine for a customer inside one city: the offer with the lowest pressure ($pressure is offer id => number,
     * see placement_allocation_decide()). Equal pressure, or no pressure known, goes to the lowest offer id.
     */
    function storefront_place_offer(array $cityOffers, array $pressure = array())
    {
        $best = null;
        foreach ($cityOffers as $offer) {
            $id = (int)$offer['offer_id'];
            $score = (float)($pressure[$id] ?? 0);
            $bestId = $best === null ? 0 : (int)$best['offer_id'];
            $bestScore = (float)($pressure[$bestId] ?? 0);
            if ($best === null || $score < $bestScore || ($score == $bestScore && $id < $bestId)) {
                $best = $offer;
            }
        }
        return $best;
    }
}

if (!function_exists('storefront_agent_unavailable_reason')) {
    /**
     * Why one machine cannot take an order right now, or '' when it can. This is the machine-only part of the one
     * allocation decision (placement_allocation_decide) for a game that needs nothing: the same freshness, answering
     * and unknown-number rules, and a machine already over its allowance.
     * $agent keys: install_enabled and the newest status_sample columns (sampled_at, is_up, cpu_pct,
     * mem_total_b, mem_used_b, disk_total_b, disk_used_b). $headroom keys: ram, disk. CPU is never a reason.
     */
    function storefront_agent_unavailable_reason(array $agent, array $headroom, int $now): string
    {
        if ((int)($agent['install_enabled'] ?? 1) !== 1) {
            return 'Installs are turned off on this machine';
        }
        $sample = ($agent['sampled_at'] ?? null) === null ? null : $agent;
        $none = array('ram_bytes' => 0, 'disk_bytes' => 0, 'staging_bytes' => 0);
        return ucfirst(placement_allocation_decide($sample, $none, $none, $headroom, $now)['reason']);
    }
}

if (!function_exists('storefront_load_headroom')) {
    /** The global RAM and disk allowances (billing_config row '__global__'), not whichever row comes first. Defaults 70/85 when none are saved. */
    function storefront_load_headroom(mysqli $db, string $prefix): array
    {
        $out = array('ram' => 70, 'disk' => 85);
        try {
            $res = $db->query("SELECT headroom_ram_pct, headroom_disk_pct FROM `{$prefix}billing_config` WHERE game_key = '__global__' ORDER BY config_id ASC LIMIT 1");
            if ($res && ($row = $res->fetch_assoc())) {
                foreach (array('ram' => 'headroom_ram_pct', 'disk' => 'headroom_disk_pct') as $key => $col) {
                    $value = (int)($row[$col] ?? 0);
                    if ($value >= 1 && $value <= 100) {
                        $out[$key] = $value;
                    }
                }
            }
        } catch (Throwable $e) {
            // keep the defaults
        }
        return $out;
    }
}

if (!function_exists('storefront_agent_unavailable_reasons')) {
    /** Machines that cannot take an order right now, as agent id => reason. Others are not listed. */
    function storefront_agent_unavailable_reasons(mysqli $db, string $prefix, array $agentIds, ?int $now = null): array
    {
        $ids = array();
        foreach ($agentIds as $id) {
            if ((int)$id > 0) {
                $ids[(int)$id] = (int)$id;
            }
        }
        if (!$ids) {
            return array();
        }
        $now = $now === null ? time() : $now;
        $headroom = storefront_load_headroom($db, $prefix);
        $reasons = array_fill_keys($ids, 'No reading of the machine yet');
        try {
            $res = $db->query(
                "SELECT rs.remote_server_id, rs.install_enabled, " . (storefront_remote_server_has_column($db, $prefix, 'storefront_enabled') ? 'rs.storefront_enabled' : '1 AS storefront_enabled') . ", s.sampled_at, s.is_up, s.cpu_pct,
                        s.mem_total_b, s.mem_used_b, s.disk_total_b, s.disk_used_b
                 FROM `{$prefix}remote_servers` rs
                 LEFT JOIN `{$prefix}status_sample` s ON s.remote_server_id = rs.remote_server_id
                      AND s.sampled_at = (SELECT MAX(n.sampled_at) FROM `{$prefix}status_sample` n
                                          WHERE n.remote_server_id = rs.remote_server_id)
                WHERE rs.remote_server_id IN (" . implode(',', $ids) . ')'
            );
            while ($res && ($row = $res->fetch_assoc())) {
                unset($reasons[(int)$row['remote_server_id']]);
                $reason = storefront_agent_unavailable_reason($row, $headroom, $now);
                if ($reason !== '') {
                    $reasons[(int)$row['remote_server_id']] = $reason;
                }
            }
        } catch (Throwable $e) {
            return array_fill_keys($ids, 'Status lookup unavailable');
        }
        return $reasons;
    }
}

if (!function_exists('storefront_blocked_offers')) {
    /** Offers whose machine cannot take an order, as offer id => reason. */
    function storefront_blocked_offers(array $offers, array $agentReasons): array
    {
        $blocked = array();
        foreach ($offers as $offer) {
            $agentId = (int)($offer['remote_server_id'] ?? 0);
            if ($agentId > 0 && isset($agentReasons[$agentId])) {
                $blocked[(int)$offer['offer_id']] = $agentReasons[$agentId];
            }
        }
        return $blocked;
    }
}

if (!function_exists('storefront_location_state')) {
    /** State of one city for one game. Returns array(state, offer, reason). */
    function storefront_location_state(array $cityOffers, bool $cityEnabled, array $blocked, array $pressure = array()): array
    {
        if (!$cityOffers) {
            return array('state' => 'not_sold', 'offer' => null, 'reason' => '');
        }
        if (!$cityEnabled) {
            return array('state' => 'disabled', 'offer' => null, 'reason' => 'This location is switched off');
        }
        $open = array();
        $reason = '';
        foreach ($cityOffers as $offer) {
            $id = (int)$offer['offer_id'];
            if (isset($blocked[$id])) {
                if ($reason === '') {
                    $reason = (string)$blocked[$id];
                }
            } else {
                $open[] = $offer;
            }
        }
        $placed = storefront_place_offer($open, $pressure);
        if ($placed === null) {
            return array('state' => 'no_capacity', 'offer' => null, 'reason' => $reason);
        }
        return array('state' => 'available', 'offer' => $placed, 'reason' => '');
    }
}

if (!function_exists('storefront_build_location_groups')) {
    /**
     * $cities rows: location_id, name, region_name and optionally enabled and region_enabled.
     * $blocked is offer id => reason (see storefront_blocked_offers()); $pressure is offer id => pressure and picks the machine.
     * Each entry: location_id, name, offer (or null), state, reason.
     */
    function storefront_build_location_groups(array $offers, array $cities, array $blocked = array(), array $pressure = array())
    {
        // A remote server is the customer-facing location. Cities and regions only group and gate it.
        if (!empty($offers) && (!array_key_exists('region_name', reset($offers)) || !array_key_exists('city_enabled', reset($offers)))) {
            // Keep the pure helper compatible with pre-agent fixtures and legacy callers.
        } else {
        $groups = array();
        foreach ($offers as $offer) {
            $region = trim((string)($offer['region_name'] ?? '')) ?: 'Other';
            $enabled = (int)($offer['storefront_enabled'] ?? 1) === 1 && (int)($offer['city_enabled'] ?? 1) === 1
                && (($offer['region_enabled'] ?? null) === null || (int)$offer['region_enabled'] === 1);
            $state = storefront_location_state(array($offer), $enabled, $blocked, $pressure);
            $groups[$region]['region'] = $region;
            $groups[$region]['cities'][] = array('location_id' => (int)$offer['remote_server_id'], 'name' => (string)$offer['remote_server_name'], 'offer' => $state['offer'], 'state' => $state['state'], 'reason' => $state['reason']);
        }
        return array_values($groups);
        }
        /* Legacy city grouping below remains for callers passing legacy offer rows. */
        $cityIds = array();
        foreach ($cities as $city) {
            $cityIds[(int)$city['location_id']] = true;
        }

        $offersByCity = array();
        $unassigned = array();
        foreach ($offers as $offer) {
            $cid = (int)($offer['city_location_id'] ?? 0);
            if ($cid === 0) {
                $unassigned[] = $offer;
            } elseif (isset($cityIds[$cid])) {
                $offersByCity[$cid][] = $offer;
            }
        }

        $groups = array();
        foreach ($cities as $city) {
            $cid = (int)$city['location_id'];
            $region = trim((string)($city['region_name'] ?? '')) !== '' ? (string)$city['region_name'] : 'Other';
            $cityOn = !isset($city['enabled']) || (int)$city['enabled'] === 1;
            $regionOn = !isset($city['region_enabled']) || $city['region_enabled'] === null || (int)$city['region_enabled'] === 1;
            $state = storefront_location_state($offersByCity[$cid] ?? array(), $cityOn && $regionOn, $blocked, $pressure);
            $groups[$region]['region'] = $region;
            $groups[$region]['cities'][] = array(
                'location_id' => $cid,
                'name' => (string)$city['name'],
                'offer' => $state['offer'],
                'state' => $state['state'],
                'reason' => $state['reason'],
            );
        }
        if (!empty($unassigned)) {
            $state = storefront_location_state($unassigned, true, $blocked, $pressure);
            $groups['Other servers']['region'] = 'Other servers';
            $groups['Other servers']['cities'][] = array(
                'location_id' => 0,
                'name' => 'Other servers',
                'offer' => $state['offer'],
                'state' => $state['state'],
                'reason' => $state['reason'],
            );
        }
        return array_values($groups);
    }
}

if (!function_exists('storefront_visible_location_groups')) {
    /**
     * The groups the order page shows: a city where the game has no server (state not_sold) is left out, and so is a
     * region left with no city. Because the order page only passes servers with a matching OS, a location without
     * a matching-OS server is never listed.
     */
    function storefront_visible_location_groups(array $groups): array
    {
        $visible = array();
        foreach ($groups as $group) {
            $cities = array();
            foreach ($group['cities'] as $city) {
                if ($city['state'] !== 'not_sold') {
                    $cities[] = $city;
                }
            }
            if ($cities) {
                $group['cities'] = $cities;
                $visible[] = $group;
            }
        }
        return $visible;
    }
}

if (!function_exists('storefront_load_enabled_cities')) {
    function storefront_load_enabled_cities(mysqli $db, string $prefix)
    {
        $sql = "SELECT c.location_id, c.name, r.name AS region_name
                FROM `{$prefix}billing_locations` c
                LEFT JOIN `{$prefix}billing_locations` r
                       ON r.location_id = c.parent_id AND r.kind = 'region'
                WHERE c.kind = 'city' AND c.enabled = 1
                  AND (r.location_id IS NULL OR r.enabled = 1)
                ORDER BY region_name, c.name";
        $res = $db->query($sql);
        $rows = array();
        while ($res && ($row = $res->fetch_assoc())) {
            $rows[] = $row;
        }
        return $rows;
    }
}

if (!function_exists('storefront_load_cities')) {
    /** Every city, switched on or off, with its region. Disabled ones show as Unavailable on the order page. */
    function storefront_load_cities(mysqli $db, string $prefix)
    {
        $sql = "SELECT c.location_id, c.name, c.enabled, r.name AS region_name, r.enabled AS region_enabled
                FROM `{$prefix}billing_locations` c
                LEFT JOIN `{$prefix}billing_locations` r
                       ON r.location_id = c.parent_id AND r.kind = 'region'
                WHERE c.kind = 'city'
                ORDER BY region_name, c.name";
        $res = $db->query($sql);
        $rows = array();
        while ($res && ($row = $res->fetch_assoc())) {
            $rows[] = $row;
        }
        return $rows;
    }
}

/** Compatibility entry point, including callers which ask about the smallest configuration. */
function storefront_offer_is_orderable(mysqli $db, string $prefix, int $offerId, ?int $slots = null): bool
{
    require_once __DIR__ . '/configuration_quote.php';
    $o = catalog_load_offer_by_id($db, $prefix, $offerId);
    return $o && catalog_offer_os_reason($o) === '' && placement_evaluate($db, $prefix, $offerId, $slots ?? storefront_min_slots($db, $prefix, $o)) === '';
}

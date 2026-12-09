<?php
require_once __DIR__ . '/storefront_locations.php';
require_once __DIR__ . '/placement_estimate.php';
require_once __DIR__ . '/catalog_os.php';

function placement_offer(mysqli $db, string $prefix, int $id): ?array
{
    $storefront = storefront_remote_server_has_column($db, $prefix, 'storefront_enabled') ? 'rs.storefront_enabled' : '1';
    return $db->query("SELECT co.*, ch.game_key, ch.home_cfg_file, rs.location_id, rs.server_os, rs.enabled AS host_enabled,
            rs.install_enabled, {$storefront} AS storefront_enabled, c.enabled AS city_enabled, c.parent_id, r.enabled AS region_enabled
        FROM `{$prefix}catalog_offer` co
        JOIN `{$prefix}config_homes` ch USING (home_cfg_id)
        JOIN `{$prefix}remote_servers` rs USING (remote_server_id)
        LEFT JOIN `{$prefix}billing_locations` c ON c.location_id=rs.location_id AND c.kind='city'
        LEFT JOIN `{$prefix}billing_locations` r ON r.location_id=c.parent_id AND r.kind='region'
        WHERE co.offer_id=$id")->fetch_assoc() ?: null;
}

/**
 * Makes sure the machine has a placement_host row. The cart locks that row (the only InnoDB row that belongs to one
 * machine) so two customers cannot take the last room together. A machine nobody has benchmarked has no row yet:
 * it gets one with the purpose "bootstrap", which means "judge by the live readings and what the game needs".
 * A machine that already has a row is left exactly as it is.
 */
function placement_host_ensure(mysqli $db, string $prefix, int $agentId): void
{
    $db->query("INSERT IGNORE INTO `{$prefix}placement_host` (remote_server_id, purpose, calibration_json)
        VALUES (" . (int)$agentId . ", 'bootstrap', '{}')");
}

/** A decision that says no for one plain reason, in the same shape placement_allocation_decide() returns. */
function placement_refused(string $code, string $text): array
{
    return placement_refusal(array('allowed' => false, 'reason_codes' => array(), 'reasons' => array(), 'failures' => array()), $code, $text);
}

/**
 * THE decision for one offer and slot count: everything the storefront, cart, order and provisioning ask, in one place.
 * Returns the structured decision of placement_allocation_decide() ('allowed', 'reason_codes', 'reasons', 'reason', ...).
 * Writers must already have a transaction. Lock the host row even for the first hold.
 */
function placement_decision(mysqli $db, string $prefix, int $id, int $slots, int $invoiceId = 0,
    int $expires = 0, int $expectedHost = 0, int $expectedGame = 0): array
{
    try {
        $o = placement_offer($db, $prefix, $id);
        if (!$o || !$o['enabled'] || !$o['host_enabled'] || !$o['install_enabled'] || !$o['storefront_enabled'] ||
            ($o['location_id'] !== null && !$o['city_enabled']) || ($o['parent_id'] !== null && !$o['region_enabled']))
            return placement_refused('disabled', 'offer, machine or location disabled');
        $osReason = catalog_offer_os_reason($o);
        if ($osReason !== '') return placement_refused(catalog_agent_os((string)$o['server_os']) === 'unknown' ? 'os_unknown' : 'os_mismatch', $osReason);
        $sid = (int)$o['remote_server_id'];
        if (($expectedHost && $sid !== $expectedHost) || ($expectedGame && (int)$o['home_cfg_id'] !== $expectedGame))
            return placement_refused('order_mismatch', 'order no longer matches catalog host or game');
        if ($slots < max(1, (int)$o['slot_min_qty']) || $slots > (int)$o['slot_max_qty']) return placement_refused('slot_range', 'slot range');
        if ($o['pricing_mode'] === 'tiers' && !$db->query("SELECT 1 FROM `{$prefix}catalog_tier`
                WHERE offer_id=$id AND slot_count=$slots LIMIT 1")->num_rows) return placement_refused('slot_range', 'unknown tier');
        $lock = $expires ? ' FOR UPDATE' : '';
        $cal = $db->query("SELECT purpose, calibration_json FROM `{$prefix}placement_host`
            WHERE remote_server_id=$sid" . $lock)->fetch_assoc();
        // A machine nobody has benchmarked yet (no calibration, or the temporary bootstrap purpose) is judged by its live
        // readings and what the game is expected to need (placement_estimate.php). A calibrated public machine does the same
        // for a game that has no approved profile yet. Only a measured, exact profile uses the strict gates below.
        if (!$cal || $cal['purpose'] === 'bootstrap') {
            return placement_estimate($db, $prefix, $o, $slots, $invoiceId, $expires);
        }
        $prof = $db->query("SELECT profile_json,release_build,release_checked_at FROM `{$prefix}placement_profile` WHERE offer_id=$id")->fetch_assoc();
        if ($cal['purpose'] === 'public' && (!$prof || trim((string)($prof['profile_json'] ?? '')) === '')) {
            return placement_estimate($db, $prefix, $o, $slots, $invoiceId, $expires);
        }
        $sample = $db->query("SELECT sampled_at, resource_json FROM `{$prefix}status_sample`
            WHERE remote_server_id=$sid ORDER BY sampled_at DESC LIMIT 1")->fetch_assoc();
        $h = json_decode($sample['resource_json'] ?? '', true) ?: [];
        $h['purpose'] = $cal['purpose'];
        $h['sampled_at'] = $sample['sampled_at'] ?? null;
        $h['game_key'] = $o['game_key'];
        $h['install_floor'] = $o['game_key'] === 'cs2' ? 71106011864 : 0;
        $root = $GLOBALS['billing_runtime_site_config']['game_server_root'] ?? '/home/gameserver';
        if (rtrim($root, '/') !== ($h['game_root'] ?? '') || ($h['platform'] ?? '') !== $o['server_os'])
            return placement_refused('platform_mismatch', 'target filesystem or platform mismatch');
        $h['release_build'] = $prof['release_build'] ?? null;
        $h['release_checked_at'] = $prof['release_checked_at'] ?? null;
        $held = [];
        $res = $db->query("SELECT invoice_id,offer_id,slots,demand_json FROM `{$prefix}placement_hold`
            WHERE remote_server_id=$sid AND expires_at >= UNIX_TIMESTAMP()" . $lock);
        while ($row = $res->fetch_assoc()) {
            if ($invoiceId && (int)$row['invoice_id'] === $invoiceId) {
                if ((int)$row['offer_id'] !== $id || (int)$row['slots'] !== $slots) return placement_refused('reservation_mismatch', 'reservation mismatch');
                continue;
            }
            $d = json_decode($row['demand_json'], true);
            foreach (resource_metrics() as $k) {
                if (!resource_number($d[$k] ?? null)) return placement_refused('reservation_unreadable', 'unreadable reservation');
                $held[$k] = ($held[$k] ?? 0) + $d[$k];
            }
        }
        // The approved-profile check uses the same RAM and disk allowances as the estimate path.
        $limits = placement_load_limits($db, $prefix, $sid);
        $result = resource_decision($h, json_decode($cal['calibration_json'], true) ?: [],
            json_decode($prof['profile_json'] ?? '', true) ?: [], $held, $limits, $slots, time());
        if ($result['reason'] !== '') return placement_refused('approved_profile_refused', $result['reason']);
        if ($expires) {
            if ($invoiceId <= 0) return placement_refused('reservation_failed', 'missing invoice');
            $prior = $db->query("SELECT remote_server_id,offer_id,slots FROM `{$prefix}placement_hold`
                WHERE invoice_id=$invoiceId FOR UPDATE")->fetch_assoc();
            if ($prior && ((int)$prior['remote_server_id'] !== $sid || (int)$prior['offer_id'] !== $id ||
                (int)$prior['slots'] !== $slots)) return placement_refused('reservation_mismatch', 'invoice already bound to a different allocation');
            $demand = json_encode($result['demand'], JSON_THROW_ON_ERROR);
            $stmt = $db->prepare("INSERT INTO `{$prefix}placement_hold`
                (invoice_id,remote_server_id,offer_id,slots,expires_at,demand_json) VALUES (?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE expires_at=GREATEST(expires_at,VALUES(expires_at)),demand_json=VALUES(demand_json)");
            $stmt->bind_param('iiiiis', $invoiceId, $sid, $id, $slots, $expires, $demand);
            if (!$stmt->execute()) return placement_refused('reservation_failed', 'reservation failed');
        }
        return array('allowed' => true, 'reason_codes' => array(), 'reasons' => array(), 'reason' => '', 'failures' => array(),
            'limits' => $limits, 'requirement_source' => 'approved_profile');
    } catch (Throwable $e) {
        error_log('Placement lookup for offer ' . $id . ' failed: ' . $e->getMessage());
        return placement_refused('resource_data_unavailable', 'resource data unavailable');
    }
}

/** Compatibility wrapper for older callers: '' when the order may go ahead, else the reason in words. */
function placement_evaluate(mysqli $db, string $prefix, int $id, int $slots, int $invoiceId = 0,
    int $expires = 0, int $expectedHost = 0, int $expectedGame = 0): string
{
    return placement_decision($db, $prefix, $id, $slots, $invoiceId, $expires, $expectedHost, $expectedGame)['reason'];
}


function placement_invoice(mysqli $db, string $prefix, array $inv, int $expires): string
{
    if (($inv['invoice_kind'] ?? '') === 'service' || (int)($inv['home_id'] ?? 0) > 0) return '';
    $sid = (int)($inv['ip'] ?? 0);
    $snapshot = json_decode($inv['catalog_snapshot'] ?? '', true);
    $offer = (int)($snapshot['offer_id'] ?? 0) ?: (int)($inv['offer_id'] ?? 0);
    $game = (int)($inv['home_cfg_id'] ?? 0);
    if (!$game && $offer) {
        $row = $db->query("SELECT home_cfg_id FROM `{$prefix}catalog_offer` WHERE offer_id=$offer")->fetch_assoc();
        $game = (int)($row['home_cfg_id'] ?? 0);
    }
    if (!$game || !$sid) return 'unknown game or target on invoice';
    if (!$offer) {
        $old = $db->query("SELECT offer_id FROM `{$prefix}catalog_offer` WHERE home_cfg_id=$game
            AND remote_server_id=$sid AND enabled=1 LIMIT 1")->fetch_assoc();
        $offer = (int)($old['offer_id'] ?? 0);
    }
    return placement_evaluate($db, $prefix, $offer, (int)($inv['max_players'] ?? 0),
        (int)($inv['invoice_id'] ?? 0), $expires, $sid, $game);
}

function placement_reserve_invoices(mysqli $db, string $prefix, array $invoices, int $expires): bool
{
    if (!$invoices) return false;
    try {
        $db->begin_transaction();
        foreach ($invoices as $inv) {
            $why = placement_invoice($db, $prefix, $inv, $expires);
            if ($why !== '') throw new RuntimeException($why);
        }
        return $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        error_log('Placement reservation declined: ' . $e->getMessage());
        return false;
    }
}

/**
 * Ends the open-ended reservation made at provisioning. The reservation stays for one more report window so the next
 * agent report can show the new server, then it expires by itself. Without this a provisioned (or failed) order would
 * keep its reservation forever and be counted twice once the server is in the report.
 */
function placement_hold_finish(mysqli $db, string $prefix, int $invoiceId): void
{
    if ($invoiceId <= 0) return;
    $stmt = $db->prepare("UPDATE `{$prefix}placement_hold` SET expires_at = ? WHERE invoice_id = ? AND expires_at > ?");
    if (!$stmt) return;
    $until = time() + PLACEMENT_SAMPLE_FRESH_SECONDS;
    $stmt->bind_param('iii', $until, $invoiceId, $until);
    $stmt->execute();
}

<?php
require_once __DIR__ . '/storefront_locations.php';
/**
 * Database-facing helpers for the panel-owned game catalog
 * (DB_PREFIXcatalog_offer / DB_PREFIXcatalog_tier). Pure pricing math
 * lives in catalog_pricing.php; this file only loads rows.
 */

require_once __DIR__ . '/catalog_pricing.php';
require_once __DIR__ . '/catalog_games.php';
require_once __DIR__ . '/catalog_os.php';

if (!function_exists('catalog_load_enabled_games')) {
    /**
     * One row per game that has at least one enabled catalog_offer, with the
     * lowest monthly starting price across its enabled offers (for display on
     * the catalog grid). Mirrors the join shape serverlist.php used to build
     * from the old services list.
     */
    function catalog_load_enabled_games(mysqli $db, string $prefix): array
    {
        $hasDetails = catalog_storefront_has_game_details($db, $prefix);
        $detailColumns = $hasDetails
            ? "COALESCE(NULLIF(cg.display_name, ''), ch.game_name) AS display_name, COALESCE(cg.description, '') AS description, COALESCE(cg.img_url, '') AS img_url"
            : "ch.game_name AS display_name, '' AS description, '' AS img_url";
        $detailJoin = $hasDetails ? "LEFT JOIN `{$prefix}catalog_game` cg ON cg.home_cfg_id = ch.home_cfg_id" : '';
        $detailGroup = $hasDetails ? ', cg.display_name, cg.description, cg.img_url' : '';
        $sql = "SELECT ch.home_cfg_id, ch.game_name, ch.game_key, ch.home_cfg_file, {$detailColumns},
                       MIN(
                           CASE co.pricing_mode
                               WHEN 'per_slot' THEN co.per_slot_price_monthly
                               WHEN 'base_plus_extra' THEN co.base_price_monthly
                               ELSE (SELECT MIN(t.price_monthly) FROM `{$prefix}catalog_tier` t WHERE t.offer_id = co.offer_id)
                           END
                       ) AS starting_price_monthly,
                       MIN(co.slot_min_qty) AS slot_min_qty,
                       MAX(co.slot_max_qty) AS slot_max_qty
                FROM `{$prefix}catalog_offer` co
                INNER JOIN `{$prefix}config_homes` ch ON ch.home_cfg_id = co.home_cfg_id
                {$detailJoin}
                WHERE co.enabled = 1 AND NOT (co.slot_min_qty = 0 AND co.slot_max_qty = 0)
                GROUP BY ch.home_cfg_id, ch.game_name, ch.game_key, ch.home_cfg_file{$detailGroup}
                ORDER BY display_name";
        $res = $db->query($sql);
        $rows = [];
        while ($res && ($row = $res->fetch_assoc())) {
            $rows[] = $row;
        }
        return catalog_group_storefront_games($rows, catalog_list_images(game_image_directory()));
    }
}

if (!function_exists('catalog_storefront_has_game_details')) {
    /** True once migration 0008 has created the game details table. Lets the storefront work before it runs. */
    function catalog_storefront_has_game_details(mysqli $db, string $prefix): bool
    {
        $name = $db->real_escape_string($prefix . 'catalog_game');
        $res = $db->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$name}' LIMIT 1");
        return $res !== false && $res->num_rows > 0;
    }
}

if (!function_exists('catalog_load_game_details')) {
    /** The storefront name, description and picture for one game. Falls back to the game config name. */
    function catalog_load_game_details(mysqli $db, string $prefix, int $homeCfgId): array
    {
        $details = array('display_name' => '', 'description' => '', 'img_url' => '');
        if (!catalog_storefront_has_game_details($db, $prefix)) {
            return $details;
        }
        $res = $db->query("SELECT display_name, description, img_url FROM `{$prefix}catalog_game` WHERE home_cfg_id = " . (int)$homeCfgId . ' LIMIT 1');
        $row = $res ? $res->fetch_assoc() : null;
        return $row ? array_merge($details, $row) : $details;
    }
}

if (!function_exists('storefront_default_slots')) {
    /** Where the order page slider starts: half of the largest size, never below the smallest or above the largest. */
    function storefront_default_slots(int $minSlots, int $maxSlots): int
    {
        $half = (int)round($maxSlots / 2);
        return max($minSlots, min($maxSlots, $half));
    }
}

if (!function_exists('catalog_load_offers_for_game')) {
    /**
     * All enabled offers for one game that a customer can order, one row per server, with remote server name.
     * A server whose OS the game's XML does not support is left out, so the order page never lists it.
     */
    function catalog_load_offers_for_game(mysqli $db, string $prefix, int $homeCfgId): array
    {
        $homeCfgId = (int)$homeCfgId;
        $storefront = storefront_remote_server_has_column($db, $prefix, 'storefront_enabled') ? 'rs.storefront_enabled' : '1';
        $sql = "SELECT co.*, rs.remote_server_name, rs.server_os, rs.location_id AS city_location_id, {$storefront} AS storefront_enabled,
                       c.name AS city_name, c.enabled AS city_enabled, r.name AS region_name, r.enabled AS region_enabled, ch.home_cfg_file
                FROM `{$prefix}catalog_offer` co
                INNER JOIN `{$prefix}remote_servers` rs ON rs.remote_server_id = co.remote_server_id
                INNER JOIN `{$prefix}config_homes` ch ON ch.home_cfg_id = co.home_cfg_id
                LEFT JOIN `{$prefix}billing_locations` c ON c.location_id = rs.location_id AND c.kind = 'city'
                LEFT JOIN `{$prefix}billing_locations` r ON r.location_id = c.parent_id AND r.kind = 'region'
                WHERE co.enabled = 1 AND NOT (co.slot_min_qty = 0 AND co.slot_max_qty = 0) AND co.home_cfg_id = {$homeCfgId}
                ORDER BY rs.remote_server_name";
        $res = $db->query($sql);
        $rows = [];
        while ($res && ($row = $res->fetch_assoc())) {
            if (catalog_offer_os_reason($row) === '') {
                $rows[] = catalog_offer_apply_game_cap($row);
            }
        }
        return $rows;
    }
}

if (!function_exists('catalog_load_game_content')) {
    /**
     * Server content (addons) an admin has set up for a game, for the order page.
     * Each row: addon_id, name, type_label, description. Returns an empty list when there is none
     * or the addons table is not there.
     */
    function catalog_load_game_content(mysqli $db, string $prefix, int $homeCfgId): array
    {
        $rows = [];
        try {
            $res = $db->query(
                "SELECT * FROM `{$prefix}addons`
                 WHERE home_cfg_id = '" . (int)$homeCfgId . "' ORDER BY name, addon_id"
            );
            $seen = [];
            while ($res && ($row = $res->fetch_assoc())) {
                $key = strtolower(trim((string)$row['name']));
                if ($key === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $type = trim(str_replace(array('_', '-'), ' ', (string)$row['addon_type']));
                $rows[] = [
                    'addon_id' => (int)$row['addon_id'],
                    'name' => (string)$row['name'],
                    'type_label' => $type !== '' ? ucfirst(strtolower($type)) : 'Content',
                    'description' => trim(strip_tags((string)($row['description'] ?? ''))),
                    'requires' => array_values(array_filter(explode('|', (string)($row['requires_addons'] ?? '')), 'strlen')),
                    'os_support' => strtolower(trim((string)($row['bot_os_support'] ?? 'any'))),
                ];
            }
            // keep only requirements that are offered for this game
            $offered = [];
            foreach ($rows as $r) { $offered[strtolower($r['name'])] = $r['name']; }
            foreach ($rows as &$r) {
                $r['requires'] = array_values(array_filter(array_map(function ($n) use ($offered) {
                    return $offered[strtolower($n)] ?? '';
                }, $r['requires']), 'strlen'));
            }
            unset($r);
        } catch (Throwable $e) {
            return [];
        }
        return $rows;
    }
}

if (!function_exists('catalog_load_offer_by_id')) {
    function catalog_load_offer_by_id(mysqli $db, string $prefix, int $offerId): ?array
    {
        $offerId = (int)$offerId;
        $res = $db->query("SELECT co.*, rs.server_os, ch.home_cfg_file
            FROM `{$prefix}catalog_offer` co
            LEFT JOIN `{$prefix}remote_servers` rs ON rs.remote_server_id = co.remote_server_id
            LEFT JOIN `{$prefix}config_homes` ch ON ch.home_cfg_id = co.home_cfg_id
            WHERE co.offer_id = {$offerId} AND co.enabled = 1 AND NOT (co.slot_min_qty = 0 AND co.slot_max_qty = 0) LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
        return $row ? catalog_offer_apply_game_cap($row) : null;
    }
}

if (!function_exists('catalog_load_tiers_for_offer')) {
    function catalog_load_tiers_for_offer(mysqli $db, string $prefix, int $offerId): array
    {
        $offerId = (int)$offerId;
        $res = $db->query("SELECT * FROM `{$prefix}catalog_tier` WHERE offer_id = {$offerId}");
        $rows = [];
        while ($res && ($row = $res->fetch_assoc())) {
            $rows[] = $row;
        }
        return $rows;
    }
}

if (!function_exists('catalog_offer_display_price')) {
    /** Lowest achievable monthly unit price for an offer, used for catalog/card display. */
    function catalog_offer_display_price(array $offer, array $tiers = []): float
    {
        switch ((string)($offer['pricing_mode'] ?? 'per_slot')) {
            case 'tiers':
                $prices = array_map(static fn($t) => (float)($t['price_monthly'] ?? 0), $tiers);
                return !empty($prices) ? min($prices) : 0.0;
            case 'base_plus_extra':
                return (float)($offer['base_price_monthly'] ?? 0);
            default:
                $slotMin = max(1, (int)($offer['slot_min_qty'] ?? 1));
                return (float)($offer['per_slot_price_monthly'] ?? 0) * $slotMin;
        }
    }
}

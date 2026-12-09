<?php
/**
 * Database code for the Game Catalog admin page.
 * The plain helpers (reading the form, planning the import) are in catalog_games.php.
 *
 * Tables used:
 *   catalog_game                  name, description and picture of a game
 *   catalog_offer, catalog_tier   what is sold: one offer per game and agent, with its pricing
 */

require_once __DIR__ . '/catalog_games.php';
require_once __DIR__ . '/catalog_os.php';
require_once __DIR__ . '/storefront_locations.php';

/** Runs a SELECT and returns every row. */
function catalog_admin_rows(mysqli $db, string $sql): array
{
    $rows = array();
    $result = $db->query($sql);
    while ($result && ($row = $result->fetch_assoc())) {
        $rows[] = $row;
    }
    return $rows;
}

/** Runs one INSERT or UPDATE with bound values. Throws when it fails so the caller can roll back. */
function catalog_admin_run(mysqli $db, string $sql, string $types, array $values): void
{
    $stmt = $db->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException($db->error);
    }
    $stmt->bind_param($types, ...$values);
    if (!$stmt->execute()) {
        $error = $stmt->error;
        $stmt->close();
        throw new RuntimeException($error);
    }
    $stmt->close();
}

function catalog_admin_table_exists(mysqli $db, string $table): bool
{
    $name = $db->real_escape_string($table);
    $rows = catalog_admin_rows($db, "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$name}' LIMIT 1");
    return !empty($rows);
}

/** Every agent (remote server) a game could be sold on. */
function catalog_admin_agents(mysqli $db, string $prefix): array
{
    return catalog_admin_rows(
        $db,
        "SELECT rs.remote_server_id, rs.remote_server_name, rs.server_os, rs.install_enabled, rs.hardware_class, rs.location_id, " . (storefront_remote_server_has_column($db, $prefix, 'storefront_enabled') ? 'rs.storefront_enabled' : '1 AS storefront_enabled') . ", c.name AS city_name, c.enabled AS city_enabled,
                r.name AS region_name, r.enabled AS region_enabled
         FROM `{$prefix}remote_servers` rs
         LEFT JOIN `{$prefix}billing_locations` c ON c.location_id = rs.location_id AND c.kind = 'city'
         LEFT JOIN `{$prefix}billing_locations` r ON r.location_id = c.parent_id AND r.kind = 'region'
         ORDER BY rs.remote_server_name"
    );
}

/**
 * One row per game config for the list page, with how many agents it is published on
 * and its lowest monthly price. $status is '' (all), 'published' or 'draft'.
 */
function catalog_admin_game_list(mysqli $db, string $prefix, string $search, string $status): array
{
    $like = $db->real_escape_string('%' . $search . '%');
    $price = "CASE co.pricing_mode
                WHEN 'per_slot' THEN co.per_slot_price_monthly
                WHEN 'base_plus_extra' THEN co.base_price_monthly
                ELSE (SELECT MIN(t.price_monthly) FROM `{$prefix}catalog_tier` t WHERE t.offer_id = co.offer_id)
              END";
    $having = $status === 'published' ? 'HAVING published_agents > 0' : ($status === 'draft' ? 'HAVING published_agents = 0' : '');
    $sql = "SELECT ch.home_cfg_id, ch.game_name, ch.home_cfg_file, cg.display_name, COALESCE(cg.img_url, '') AS img_url,
                   COUNT(CASE WHEN co.enabled = 1 THEN 1 END) AS published_agents,
                   MIN(CASE WHEN co.enabled = 1 THEN {$price} END) AS from_price
            FROM `{$prefix}config_homes` ch
            LEFT JOIN `{$prefix}catalog_game` cg ON cg.home_cfg_id = ch.home_cfg_id
            LEFT JOIN `{$prefix}catalog_offer` co ON co.home_cfg_id = ch.home_cfg_id
            WHERE (ch.game_name LIKE '{$like}' OR cg.display_name LIKE '{$like}')
              AND ch.game_key NOT LIKE '%\\_mod\\_%'
            GROUP BY ch.home_cfg_id, ch.game_name, ch.home_cfg_file, cg.display_name, cg.img_url
            {$having}
            ORDER BY ch.game_name";

    return catalog_group_admin_games(catalog_admin_rows($db, $sql));
}

/** One game config with its storefront details, or null when the game does not exist. */
function catalog_admin_game(mysqli $db, string $prefix, int $homeCfgId): ?array
{
    $rows = catalog_admin_rows(
        $db,
        "SELECT ch.home_cfg_id, ch.game_name, ch.game_key, ch.home_cfg_file,
                COALESCE(cg.display_name, '') AS display_name,
                COALESCE(cg.description, '') AS description,
                COALESCE(cg.img_url, '') AS img_url
         FROM `{$prefix}config_homes` ch
         LEFT JOIN `{$prefix}catalog_game` cg ON cg.home_cfg_id = ch.home_cfg_id
         WHERE ch.home_cfg_id = {$homeCfgId} LIMIT 1"
    );
    $game = $rows[0] ?? null;
    if ($game !== null && $game['img_url'] === '') {
        $game['img_url'] = catalog_guess_image($game['home_cfg_file'], catalog_list_images(game_image_directory()));
    }
    return $game;
}

/** The game's offers keyed by agent id. */
function catalog_admin_offers(mysqli $db, string $prefix, int $homeCfgId): array
{
    $offers = array();
    foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}catalog_offer` WHERE home_cfg_id = {$homeCfgId}") as $row) {
        $offers[(int)$row['remote_server_id']] = $row;
    }
    return $offers;
}

/** Tier rows for some offers, as offer_id => tier_key => row. */
function catalog_admin_tiers(mysqli $db, string $prefix, array $offerIds): array
{
    $tiers = array();
    if (empty($offerIds)) {
        return $tiers;
    }
    $list = implode(',', array_map('intval', $offerIds));
    foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}catalog_tier` WHERE offer_id IN ({$list})") as $row) {
        $tiers[(int)$row['offer_id']][(string)$row['tier_key']] = $row;
    }
    return $tiers;
}

function catalog_admin_save_details(mysqli $db, string $prefix, int $homeCfgId, array $details): void
{
    catalog_admin_run(
        $db,
        "INSERT INTO `{$prefix}catalog_game` (home_cfg_id, display_name, description, img_url, updated_at)
         VALUES (?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE display_name = VALUES(display_name), description = VALUES(description),
                                 img_url = VALUES(img_url), updated_at = NOW()",
        'isss',
        array($homeCfgId, $details['display_name'], $details['description'], $details['img_url'])
    );
}

/** Creates or updates the offer for one game on one agent and publishes it. */
/**
 * Bring every stored offer's slot range down to its game's XML player cap. Offers made before the
 * cap existed (or before the XML changed) otherwise keep showing, and selling, the old range.
 * Returns the number of offers changed.
 */
function catalog_admin_clamp_offers_to_caps(mysqli $db, string $prefix): int
{
    $changed = 0;
    $rows = catalog_admin_rows($db, "SELECT co.offer_id, co.slot_min_qty, co.slot_max_qty, ch.home_cfg_file FROM `{$prefix}catalog_offer` co JOIN `{$prefix}config_homes` ch USING (home_cfg_id)");
    foreach ($rows as $row) {
        $cap = catalog_game_max_players((string)$row['home_cfg_file']);
        if ($cap <= 0 || ((int)$row['slot_max_qty'] <= $cap && (int)$row['slot_min_qty'] <= $cap)) {
            continue;
        }
        $max = min((int)$row['slot_max_qty'], $cap);
        $min = min((int)$row['slot_min_qty'], $max);
        catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET slot_min_qty = ?, slot_max_qty = ?, updated_at = NOW() WHERE offer_id = ?", 'iii', array($min, $max, (int)$row['offer_id']));
        $changed++;
    }
    return $changed;
}

function catalog_admin_publish_offer(mysqli $db, string $prefix, int $homeCfgId, int $agentId, array $s): void
{
    // A game's XML <max_user_amount> is the ceiling for what can be sold.
    $cfgRes = $db->query("SELECT home_cfg_file FROM `{$prefix}config_homes` WHERE home_cfg_id = " . (int)$homeCfgId);
    $cfgRow = $cfgRes ? $cfgRes->fetch_assoc() : null;
    $gameCap = catalog_game_max_players((string)($cfgRow['home_cfg_file'] ?? ''));
    if ($gameCap > 0) {
        $s['slot_max'] = min((int)$s['slot_max'], $gameCap);
        $s['slot_min'] = min((int)$s['slot_min'], (int)$s['slot_max']);
    }
    $slot = catalog_period_prices($s['per_slot_monthly']);
    $base = catalog_period_prices($s['base_monthly']);
    $extra = catalog_period_prices($s['extra_monthly']);
    catalog_admin_run(
        $db,
        "INSERT INTO `{$prefix}catalog_offer`
            (home_cfg_id, remote_server_id, enabled, pricing_mode, period_default, currency, slot_min_qty, slot_max_qty,
             per_slot_price_daily, per_slot_price_monthly, per_slot_price_year,
             base_slots, base_price_daily, base_price_monthly, base_price_year,
             extra_price_per_slot_daily, extra_price_per_slot_monthly, extra_price_per_slot_year, updated_at)
         VALUES (?, ?, 1, ?, ?, 'USD', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE
            enabled = 1, pricing_mode = VALUES(pricing_mode), period_default = VALUES(period_default),
            slot_min_qty = VALUES(slot_min_qty), slot_max_qty = VALUES(slot_max_qty),
            per_slot_price_daily = VALUES(per_slot_price_daily), per_slot_price_monthly = VALUES(per_slot_price_monthly),
            per_slot_price_year = VALUES(per_slot_price_year), base_slots = VALUES(base_slots),
            base_price_daily = VALUES(base_price_daily), base_price_monthly = VALUES(base_price_monthly),
            base_price_year = VALUES(base_price_year),
            extra_price_per_slot_daily = VALUES(extra_price_per_slot_daily),
            extra_price_per_slot_monthly = VALUES(extra_price_per_slot_monthly),
            extra_price_per_slot_year = VALUES(extra_price_per_slot_year), updated_at = NOW()",
        'iissiidddidddddd',
        array(
            $homeCfgId, $agentId, $s['mode'], $s['period'], $s['slot_min'], $s['slot_max'],
            $slot['daily'], $slot['monthly'], $slot['year'],
            $s['base_slots'], $base['daily'], $base['monthly'], $base['year'],
            $extra['daily'], $extra['monthly'], $extra['year'],
        )
    );
}

/** Stops selling a game on an agent. The row stays, so its pricing is kept if it is turned on again. */
function catalog_admin_unpublish_offer(mysqli $db, string $prefix, int $homeCfgId, int $agentId): void
{
    catalog_admin_run(
        $db,
        "UPDATE `{$prefix}catalog_offer` SET enabled = 0, updated_at = NOW() WHERE home_cfg_id = ? AND remote_server_id = ?",
        'ii',
        array($homeCfgId, $agentId)
    );
}

function catalog_admin_disable_os_mismatches(mysqli $db, string $prefix): int
{
    $count = 0;
    $rows = catalog_admin_rows($db, "SELECT co.offer_id, ch.home_cfg_file, rs.server_os FROM `{$prefix}catalog_offer` co JOIN `{$prefix}config_homes` ch USING (home_cfg_id) JOIN `{$prefix}remote_servers` rs USING (remote_server_id) WHERE co.enabled = 1");
    foreach ($rows as $row) {
        if (!catalog_os_matches(catalog_game_os_list((string)$row['home_cfg_file']), (string)$row['server_os'])) {
            catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET enabled = 0, updated_at = NOW() WHERE offer_id = ? AND enabled = 1", 'i', array((int)$row['offer_id']));
            $count++;
        }
    }
    return $count;
}

function catalog_admin_offer_is_os_mismatch(array $offer, array $gameOs, string $agentOs): bool
{
    return (int)($offer['enabled'] ?? 0) === 1 && !catalog_os_matches($gameOs, $agentOs);
}

/** Saves the four tiers of an offer. Used when the pricing mode is "tiers". */
function catalog_admin_save_tiers(mysqli $db, string $prefix, int $homeCfgId, int $agentId, array $tiers): void
{
    $rows = catalog_admin_rows(
        $db,
        "SELECT offer_id FROM `{$prefix}catalog_offer` WHERE home_cfg_id = {$homeCfgId} AND remote_server_id = {$agentId} LIMIT 1"
    );
    if (empty($rows)) {
        throw new RuntimeException('The offer was not found after saving it.');
    }
    $offerId = (int)$rows[0]['offer_id'];
    foreach ($tiers as $key => $tier) {
        $price = catalog_period_prices($tier['monthly']);
        catalog_admin_run(
            $db,
            "INSERT INTO `{$prefix}catalog_tier` (offer_id, tier_key, slot_count, price_daily, price_monthly, price_year)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE slot_count = VALUES(slot_count), price_daily = VALUES(price_daily),
                                     price_monthly = VALUES(price_monthly), price_year = VALUES(price_year)",
            'isiddd',
            array($offerId, $key, $tier['slot_count'], $price['daily'], $price['monthly'], $price['year'])
        );
    }
}

/**
 * The agents (id => server_os) a game may be sold on are the ones whose OS the game's XML supports.
 * Throws when a ticked agent is not one of them, so a forged form cannot sell a game on the wrong OS.
 */
function catalog_admin_require_matching_os(mysqli $db, string $prefix, int $homeCfgId, array $tickedAgentIds): void
{
    $gameOs = catalog_game_os_list((string)(catalog_admin_game($db, $prefix, $homeCfgId)['home_cfg_file'] ?? ''));
    $agentOs = array_column(catalog_admin_agents($db, $prefix), 'server_os', 'remote_server_id');
    foreach ($tickedAgentIds as $agentId) {
        if (!catalog_os_matches($gameOs, (string)($agentOs[$agentId] ?? ''))) {
            throw new RuntimeException('Agent #' . $agentId . ' is ' . ($agentOs[$agentId] ?? '?') . ' but the game needs ' . implode(' or ', $gameOs) . '. Untick it.');
        }
    }
}

/**
 * Saves a whole game: its details and its price on every ticked agent.
 * Agents that are not ticked stop selling the game. All or nothing.
 * Returns an empty string on success, or the error text.
 */
function catalog_admin_save_game(
    mysqli $db,
    string $prefix,
    int $homeCfgId,
    array $details,
    array $settings,
    array $tickedAgentIds,
    array $allAgentIds
): string {
    $db->begin_transaction();
    try {
        catalog_admin_save_details($db, $prefix, $homeCfgId, $details);
        catalog_admin_require_matching_os($db, $prefix, $homeCfgId, array_intersect($allAgentIds, $tickedAgentIds));
        foreach ($allAgentIds as $agentId) {
            if (in_array($agentId, $tickedAgentIds, true)) {
                catalog_admin_publish_offer($db, $prefix, $homeCfgId, $agentId, $settings);
                if ($settings['mode'] === 'tiers') {
                    catalog_admin_save_tiers($db, $prefix, $homeCfgId, $agentId, $settings['tiers']);
                }
            } else {
                catalog_admin_unpublish_offer($db, $prefix, $homeCfgId, $agentId);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return 'Nothing was saved: ' . $e->getMessage();
    }
    return '';
}

/**
 * Turns a game on for the ticked agents and off for the other agents, keeping each existing offer's price.
 * An agent that never sold the game gets the price settings of the game's existing offers.
 * Ticking an agent only allows selling there; the order page still checks RAM and disk. Throws on a wrong OS.
 * The caller starts and ends the transaction.
 */
function catalog_admin_set_servers(mysqli $db, string $prefix, int $homeCfgId, array $tickedAgentIds, array $allAgentIds): void
{
    catalog_admin_require_matching_os($db, $prefix, $homeCfgId, array_intersect($allAgentIds, $tickedAgentIds));
    $offers = catalog_admin_offers($db, $prefix, $homeCfgId);
    $settings = catalog_settings_from_offers($offers, catalog_admin_tiers($db, $prefix, array_column($offers, 'offer_id')));
    foreach ($allAgentIds as $agentId) {
        if (!in_array($agentId, $tickedAgentIds, true)) {
            catalog_admin_unpublish_offer($db, $prefix, $homeCfgId, $agentId);
        } elseif (isset($offers[$agentId])) {
            catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET enabled = 1, updated_at = NOW() WHERE home_cfg_id = ? AND remote_server_id = ?",
                'ii', array($homeCfgId, $agentId));
        } else {
            catalog_admin_publish_offer($db, $prefix, $homeCfgId, $agentId, $settings);
            if ($settings['mode'] === 'tiers') {
                catalog_admin_save_tiers($db, $prefix, $homeCfgId, $agentId, $settings['tiers']);
            }
        }
    }
}

/** Tables the Game Catalog page needs that are not in the database yet (a migration has not run). */
function catalog_admin_missing_tables(mysqli $db, string $prefix): array
{
    $needed = array(
        'config_homes', 'remote_servers', 'billing_locations',
        'catalog_offer', 'catalog_tier', 'catalog_game', 'placement_limits', 'placement_requirements',
    );
    $missing = array();
    foreach ($needed as $table) {
        if (!catalog_admin_table_exists($db, $prefix . $table)) {
            $missing[] = $prefix . $table;
        }
    }
    return $missing;
}

/** Saves the global RAM and disk allowances on the '__global__' billing_config row, creating it when there is none. Returns an error text or ''. */
function catalog_admin_save_headroom(mysqli $db, string $prefix, int $ram, int $disk): string
{
    try {
        $rows = catalog_admin_rows($db, "SELECT config_id FROM `{$prefix}billing_config` WHERE game_key = '__global__' ORDER BY config_id ASC LIMIT 1");
        if (!empty($rows)) {
            catalog_admin_run(
                $db,
                "UPDATE `{$prefix}billing_config` SET headroom_ram_pct = ?, headroom_disk_pct = ? WHERE config_id = ?",
                'iii',
                array($ram, $disk, (int)$rows[0]['config_id'])
            );
        } else {
            catalog_admin_run(
                $db,
                "INSERT INTO `{$prefix}billing_config` (game_key, headroom_ram_pct, headroom_disk_pct) VALUES ('__global__', ?, ?)",
                'ii',
                array($ram, $disk)
            );
        }
    } catch (Throwable $e) {
        return 'The allowances were not saved: ' . $e->getMessage();
    }
    return '';
}

/* ---------------------------------------------------------------------------
   Bulk grid on the Game Catalog list: prices and locations for many games at once
--------------------------------------------------------------------------- */

/** Every city with its region, for the locations bar. */
function catalog_admin_cities(mysqli $db, string $prefix): array
{
    return catalog_admin_rows(
        $db,
        "SELECT c.location_id, c.name, c.enabled, r.name AS region_name, r.enabled AS region_enabled
         FROM `{$prefix}billing_locations` c
         LEFT JOIN `{$prefix}billing_locations` r ON r.location_id = c.parent_id AND r.kind = 'region'
         WHERE c.kind = 'city'
         ORDER BY r.name, c.name"
    );
}

/**
 * The location columns of the grid. Each remote server is one column.
 * Each column: key (a<agent id>), label, region, city_id, agent_ids,
 * agent_os (agent id => server_os).
 */
function catalog_admin_grid_columns(array $agents): array
{
    $columns = array();
    foreach ($agents as $agent) {
        $cityId = (int)($agent['location_id'] ?? 0);
        $key = 'a' . (int)$agent['remote_server_id'];
        $columns[$key] = array(
                'key' => $key,
                'label' => (string)$agent['remote_server_name'],
                'region' => trim((string)($agent['region_name'] ?? '')),
                'city_id' => $cityId,
                'agent_ids' => array((int)$agent['remote_server_id']),
                'agent_os' => array((int)$agent['remote_server_id'] => (string)($agent['server_os'] ?? '')),
            );
    }
    $columns = array_values($columns);
    // Grouped by region (servers without a city last), then by name.
    usort($columns, function ($a, $b) {
        if ($a['region'] !== $b['region']) {
            if ($a['region'] === '') {
                return 1;
            }
            if ($b['region'] === '') {
                return -1;
            }
            return strcasecmp($a['region'], $b['region']);
        }
        return strcasecmp($a['label'], $b['label']);
    });
    return $columns;
}

/** The agent ids of one grid column whose OS the game supports. */
function catalog_admin_column_agents(array $column, array $gameOs): array
{
    $agents = array();
    foreach ($column['agent_ids'] as $agentId) {
        if (catalog_os_matches($gameOs, (string)($column['agent_os'][$agentId] ?? ''))) {
            $agents[] = $agentId;
        }
    }
    return $agents;
}

/** Offers for several games as home_cfg_id => agent id => row. */
function catalog_admin_offers_for_games(mysqli $db, string $prefix, array $homeCfgIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $homeCfgIds))));
    if (!$ids) {
        return array();
    }
    $out = array();
    foreach (catalog_admin_rows($db, "SELECT * FROM `{$prefix}catalog_offer` WHERE home_cfg_id IN (" . implode(',', $ids) . ')') as $row) {
        $out[(int)$row['home_cfg_id']][(int)$row['remote_server_id']] = $row;
    }
    return $out;
}

/**
 * What the grid shows for each game: its price per slot per month and which location columns it is sold in.
 * A price can be typed in the grid only when every offer of the game is priced per slot.
 * Returns array(games => rows, columns => columns).
 */
function catalog_admin_grid_data(mysqli $db, string $prefix, string $search, string $status): array
{
    $games = catalog_admin_game_list($db, $prefix, $search, $status);
    $columns = catalog_admin_grid_columns(catalog_admin_agents($db, $prefix));
    $offersByGame = catalog_admin_offers_for_games($db, $prefix, array_column($games, 'home_cfg_id'));

    $rows = array();
    $images = catalog_list_images(game_image_directory());
    foreach ($games as $game) {
        $home = (int)$game['home_cfg_id'];
        $offers = $offersByGame[$home] ?? array();
        $perSlot = true;
        $prices = array();
        $anyEnabled = false;
        foreach ($offers as $offer) {
            if ((string)$offer['pricing_mode'] !== 'per_slot') {
                $perSlot = false;
            }
        }
        foreach ($offers as $offer) {
            if ((int)$offer['enabled'] === 1) {
                $anyEnabled = true;
                $prices[] = round((float)$offer['per_slot_price_monthly'], 4);
            }
        }
        if (!$anyEnabled) {
            foreach ($offers as $offer) {
                $prices[] = round((float)$offer['per_slot_price_monthly'], 4);
            }
        }
        $prices = array_values(array_unique($prices));
        $on = array();
        $canAdd = array();
        $osReason = array();
        $osMismatch = array();
        $gameOs = catalog_game_os_list((string)$game['home_cfg_file']);
        foreach ($columns as $col) {
            $on[$col['key']] = false;
            $hasRow = false;
            if (!catalog_admin_column_agents($col, $gameOs)) {
                $osReason[$col['key']] = catalog_os_missing_reason($gameOs);
            }
            foreach ($col['agent_ids'] as $agentId) {
                if (isset($offers[$agentId]) && catalog_admin_offer_is_os_mismatch($offers[$agentId], $gameOs, (string)$col['agent_os'][$agentId])) {
                    $osMismatch[$col['key']] = true;
                }
            }
            foreach ($col['agent_ids'] as $agentId) {
                if (isset($offers[$agentId])) {
                    $hasRow = true;
                    if ((int)$offers[$agentId]['enabled'] === 1) {
                        $on[$col['key']] = true;
                    }
                }
            }
            $canAdd[$col['key']] = $perSlot || $hasRow;
        }
        $rows[] = array(
            'home_cfg_id' => $home,
            'name' => ($game['display_name'] !== null && $game['display_name'] !== '') ? (string)$game['display_name'] : (string)$game['game_name'],
            'config' => (string)$game['home_cfg_file'],
            'image_missing' => catalog_pick_image($game['img_url'] ?: catalog_guess_image($game['home_cfg_file'], $images), $images) === '',
            'price_editable' => $perSlot,
            'price' => count($prices) === 1 ? $prices[0] : null,
            'price_mixed' => count($prices) > 1,
            'on' => $on,
            'can_add' => $canAdd,
            'os_reason' => $osReason,
            'os_mismatch' => $osMismatch,
        );
    }
    return array('games' => $rows, 'columns' => $columns);
}

/**
 * Applies the whole grid in one go: prices, locations per game, and which cities are switched on.
 * $post holds games[] (the rows that were shown), price[<game>], loc[<game>][<column key>],
 * city_ids[] and city_enabled[<city id>]. Only the games that were shown are touched.
 * Returns array(changes => list of texts, errors => list of texts).
 */
function catalog_admin_apply_grid(mysqli $db, string $prefix, array $post): array
{
    $changes = array();
    $errors = array();
    $games = array();
    foreach ((array)($post['games'] ?? array()) as $id) {
        if ((int)$id > 0) {
            $games[(int)$id] = (int)$id;
        }
    }
    $columns = catalog_admin_grid_columns(catalog_admin_agents($db, $prefix));
    $names = array();
    $configFiles = array();
    if ($games) {
        foreach (catalog_admin_rows(
            $db,
            "SELECT ch.home_cfg_id, ch.home_cfg_file, COALESCE(NULLIF(cg.display_name, ''), ch.game_name) AS shown
             FROM `{$prefix}config_homes` ch
             LEFT JOIN `{$prefix}catalog_game` cg ON cg.home_cfg_id = ch.home_cfg_id
             WHERE ch.home_cfg_id IN (" . implode(',', $games) . ')'
        ) as $row) {
            $names[(int)$row['home_cfg_id']] = (string)$row['shown'];
            $configFiles[(int)$row['home_cfg_id']] = (string)$row['home_cfg_file'];
        }
    }
    $offersByGame = catalog_admin_offers_for_games($db, $prefix, array_keys($names));

    $priceGames = array();
    $added = array();
    $removed = array();
    $freeGames = array();
    $agentOff = array();
    $agentOn = array();

    $db->begin_transaction();
    try {
        foreach ($names as $home => $name) {
            $offers = $offersByGame[$home] ?? array();
            $perSlot = true;
            foreach ($offers as $offer) {
                if ((string)$offer['pricing_mode'] !== 'per_slot') {
                    $perSlot = false;
                }
            }

            // price
            $desired = null;
            $raw = isset($post['price'][$home]) ? trim((string)$post['price'][$home]) : '';
            if ($raw !== '') {
                if (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > 10000) {
                    $errors[] = $name . ': the price must be a number from 0 to 10000. This game was not changed.';
                    continue;
                }
                $desired = round((float)$raw, 4);
            }
            if ($desired !== null && $perSlot && $offers) {
                $differs = false;
                foreach ($offers as $offer) {
                    if (abs((float)$offer['per_slot_price_monthly'] - $desired) > 0.00005) {
                        $differs = true;
                    }
                }
                if ($differs) {
                    $p = catalog_period_prices((float)$desired);
                    catalog_admin_run(
                        $db,
                        "UPDATE `{$prefix}catalog_offer`
                         SET per_slot_price_daily = ?, per_slot_price_monthly = ?, per_slot_price_year = ?, updated_at = NOW()
                         WHERE home_cfg_id = ? AND pricing_mode = 'per_slot'",
                        'dddi',
                        array($p['daily'], $p['monthly'], $p['year'], $home)
                    );
                    $priceGames[] = $name;
                    if ($desired <= 0) {
                        $freeGames[] = $name;
                    }
                }
            } elseif ($desired !== null && !$perSlot) {
                $errors[] = $name . ': this game uses tier or base pricing, so change its price on the Edit page.';
            }

            // the price a new offer would start at
            $startPrice = $desired;
            if ($startPrice === null) {
                foreach ($offers as $offer) {
                    if ((int)$offer['enabled'] === 1) {
                        $startPrice = round((float)$offer['per_slot_price_monthly'], 4);
                        break;
                    }
                }
            }
            if ($startPrice === null && $offers) {
                $startPrice = round((float)reset($offers)['per_slot_price_monthly'], 4);
            }
            $template = $offers ? reset($offers) : null;

            // locations
            foreach ($columns as $col) {
                $want = !empty($post['loc'][$home][$col['key']]);
                $have = false;
                foreach ($col['agent_ids'] as $agentId) {
                    if (isset($offers[$agentId]) && (int)$offers[$agentId]['enabled'] === 1) $have = true;
                }
                if ($want && !$have) {
                    $done = 0;
                    $usable = catalog_admin_column_agents($col, catalog_game_os_list($configFiles[$home] ?? ''));
                    if (!$usable) {
                        $errors[] = $name . ': ' . catalog_os_missing_reason(catalog_game_os_list($configFiles[$home] ?? '')) . ' (' . $col['label'] . '). No offer was created.';
                    }
                    foreach ($usable as $agentId) {
                        if (isset($offers[$agentId])) {
                            catalog_admin_run(
                                $db,
                                "UPDATE `{$prefix}catalog_offer` SET enabled = 1, updated_at = NOW() WHERE home_cfg_id = ? AND remote_server_id = ?",
                                'ii',
                                array($home, $agentId)
                            );
                            $done++;
                        } elseif ($perSlot) {
                            if ($startPrice === null || $startPrice <= 0) {
                                $errors[] = $name . ': set a price above 0 before adding ' . $col['label'] . '.';
                                break;
                            }
                            catalog_admin_publish_offer($db, $prefix, $home, $agentId, array(
                                'mode' => 'per_slot',
                                'period' => $template ? (string)$template['period_default'] : 'monthly',
                                'slot_min' => $template ? max(1, (int)$template['slot_min_qty']) : 1,
                                'slot_max' => $template ? max(1, (int)$template['slot_max_qty']) : 100,
                                'per_slot_monthly' => (float)$startPrice,
                                'base_slots' => 0,
                                'base_monthly' => 0.0,
                                'extra_monthly' => 0.0,
                            ));
                            $done++;
                        } else {
                            $errors[] = $name . ': ' . $col['label'] . ' cannot be added here because the game uses tier or base pricing. Use the Edit page.';
                            break;
                        }
                    }
                    if ($done > 0) {
                        $added[$col['label']][] = $name;
                    }
                } elseif (!$want && $have) {
                    foreach ($col['agent_ids'] as $agentId) {
                        if (isset($offers[$agentId]) && (int)$offers[$agentId]['enabled'] === 1) {
                            catalog_admin_unpublish_offer($db, $prefix, $home, $agentId);
                        }
                    }
                    $removed[$col['label']][] = $name;
                }
            }
        }

        // storefront switches are per remote server; city and region switches remain on Locations.
        $agentIds = array();
        foreach ((array)($post['agent_ids'] ?? array()) as $id) {
            if ((int)$id > 0) {
                $agentIds[(int)$id] = (int)$id;
            }
        }
        if ($agentIds && storefront_remote_server_has_column($db, $prefix, 'storefront_enabled')) {
            foreach (catalog_admin_rows(
                $db,
                "SELECT remote_server_id, remote_server_name, storefront_enabled FROM `{$prefix}remote_servers`
                 WHERE remote_server_id IN (" . implode(',', $agentIds) . ')'
            ) as $agent) {
                $id = (int)$agent['remote_server_id'];
                $want = !empty($post['agent_enabled'][$id]) ? 1 : 0;
                if ($want !== (int)$agent['storefront_enabled']) {
                    catalog_admin_run($db, "UPDATE `{$prefix}remote_servers` SET storefront_enabled = ? WHERE remote_server_id = ?", 'ii', array($want, $id));
                    if ($want === 1) {
                        $agentOn[] = $agent['remote_server_name'];
                    } else {
                        $agentOff[] = $agent['remote_server_name'];
                    }
                }
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return array('changes' => array(), 'errors' => array('Nothing was saved: ' . $e->getMessage()));
    }

    if ($priceGames) {
        $changes[] = 'Price changed on ' . count($priceGames) . ' game(s): ' . implode(', ', array_slice($priceGames, 0, 12)) . (count($priceGames) > 12 ? ', and more' : '') . '.';
    }
    foreach ($freeGames as $name) {
        $errors[] = $name . ' is now priced at 0.00, so customers can order it for free.';
    }
    foreach ($added as $label => $list) {
        $changes[] = 'Added ' . $label . ' to ' . count($list) . ' game(s).';
    }
    foreach ($removed as $label => $list) {
        $changes[] = 'Removed ' . $label . ' from ' . count($list) . ' game(s).';
    }
    if ($agentOff) {
        $changes[] = 'Switched off: ' . implode(', ', $agentOff) . '. Customers see it as Unavailable.';
    }
    if ($agentOn) {
        $changes[] = 'Switched on: ' . implode(', ', $agentOn) . '.';
    }
    return array('changes' => $changes, 'errors' => $errors);
}

<?php
/**
 * Game Catalog bulk actions in the database: loads what the builders in bulk_actions.php need, shows the review,
 * and applies the ticked changes in ONE transaction after building them again from the current data.
 * No row of any other table is deleted: offers are switched off (enabled = 0), never removed. The only DELETEs are
 * the old rows of competitor_price (our own research copy) and a manual pricing-group assignment.
 */
require_once __DIR__ . '/bulk_actions.php';
require_once __DIR__ . '/price_assign_store.php';

/** Largest number of games Check Competitors researches in one go: every game is a request to the price site. */
const BULK_COMPETITOR_LIMIT = 25;

/** The bulk actions: key => button text. */
function bulk_action_names(): array
{
    return array(
        'assign_agents' => 'Assign All Agents',
        'remove_os' => 'Remove Unsupported OS',
        'evaluate' => 'Evaluate Resources',
        'assign_prices' => 'Assign Prices',
        'competitors' => 'Check Competitors',
        'enable_sale' => 'Enable Sale',
        'disable_sale' => 'Disable Sale',
    );
}

/** Every game id the Game Catalog knows (config_homes): "all records". */
function bulk_actions_all_ids(mysqli $db, string $prefix): array
{
    return array_map('intval', array_column(catalog_admin_rows($db, "SELECT home_cfg_id FROM `{$prefix}config_homes` WHERE game_key NOT LIKE '%\\_mod\\_%'"), 'home_cfg_id'));
}

/** Loads games for the builders in bulk_actions.php: home_cfg_id => game array. */
function bulk_actions_load_games(mysqli $db, string $prefix, array $ids): array
{
    $games = array();
    $offersByGame = catalog_admin_offers_for_games($db, $prefix, $ids);
    $offerIds = array();
    foreach ($offersByGame as $offers) {
        foreach ($offers as $offer) {
            $offerIds[] = (int)$offer['offer_id'];
        }
    }
    $tiers = catalog_admin_tiers($db, $prefix, $offerIds);
    foreach (price_assign_game_rows($db, $prefix, $ids) as $id => $row) {
        $offers = $offersByGame[$id] ?? array();
        foreach ($offers as $agentId => $offer) {
            $offers[$agentId]['tiers'] = $tiers[(int)$offer['offer_id']] ?? array();
        }
        $file = (string)$row['home_cfg_file'];
        $games[$id] = array(
            'home_cfg_id' => $id,
            'name' => (string)$row['shown'],
            'game_key' => (string)$row['game_key'],
            'config_ok' => $file !== '' && is_file(dirname(__DIR__, 2) . '/config_games/server_configs/' . basename($file)),
            'game_os' => catalog_game_os_list($file),
            'offers' => $offers,
        );
    }
    return $games;
}

/** The extra facts Evaluate Resources shows for each game: profile text, the group by hand, and the automatic group. */
function bulk_actions_evaluate_games(mysqli $db, string $prefix, array $games): array
{
    $groups = price_group_store_groups($db, $prefix);
    $assignments = price_group_store_assignments($db, $prefix);
    $manual = allocation_all_requirement_rows($db, $prefix);
    foreach ($games as $id => $game) {
        $key = $game['game_key'];
        $demand = placement_effective_demand($key, PRICE_GROUP_TYPICAL_SLOTS, $manual[$id] ?? null, 'per_slot');
        $groupDemand = price_group_demand_of_game($key, $manual[$id] ?? null);
        $auto = price_group_classify($groupDemand, $groups);
        $found = price_group_for_game($key, $groupDemand, $groups, $assignments);
        $games[$id]['profile_text'] = $demand['level'] . ' (' . $demand['source'] . '), ' . $demand['evidence']['class'] . ', confidence ' . $demand['evidence']['confidence'];
        $games[$id]['group_name'] = $found['group'] === null ? '(none)' : $found['group']['name'];
        $games[$id]['auto_group_name'] = $auto === null ? '(none)' : $auto['name'];
        $games[$id]['group_manual'] = $found['manual'];
    }
    return $games;
}

/** When each game's competitor research was last stored: home_cfg_id => 'YYYY-MM-DD'. */
function bulk_actions_last_checked(mysqli $db, string $prefix): array
{
    $out = array();
    foreach (catalog_admin_rows($db, "SELECT home_cfg_id, MAX(collected_at) AS at FROM `{$prefix}competitor_price` GROUP BY home_cfg_id") as $row) {
        $out[(int)$row['home_cfg_id']] = gmdate('Y-m-d', (int)$row['at']);
    }
    return $out;
}

/** The proposed changes of one bulk action over these games (in game order). */
function bulk_actions_changes(mysqli $db, string $prefix, string $action, array $ids, string $mode): array
{
    if ($action === 'assign_prices') {
        return price_assign_preview($db, $prefix, $ids, $mode);
    }
    $games = bulk_actions_load_games($db, $prefix, $ids);
    $agents = catalog_admin_agents($db, $prefix);
    if ($action === 'evaluate') {
        $games = bulk_actions_evaluate_games($db, $prefix, $games);
    }
    $indexGames = array();
    $last = array();
    if ($action === 'competitors') {
        $games = array_slice($games, 0, BULK_COMPETITOR_LIMIT, true);
        $indexGames = competitor_parse_index(competitor_fetch(COMPETITOR_INDEX_PATH));
        $last = bulk_actions_last_checked($db, $prefix);
    }
    $changes = array();
    foreach ($games as $id => $game) {
        $changes = array_merge($changes, bulk_actions_game_changes($action, $game, $agents, $indexGames, $last[$id] ?? ''));
    }
    return $changes;
}

/** The builder for one action and one game. */
function bulk_actions_game_changes(string $action, array $game, array $agents, array $indexGames, string $lastChecked): array
{
    if ($action === 'assign_agents') {
        return bulk_assign_agent_changes($game, $agents);
    }
    if ($action === 'remove_os') {
        return bulk_unsupported_os_changes($game, $agents);
    }
    if ($action === 'enable_sale') {
        return bulk_enable_sale_changes($game, $agents);
    }
    if ($action === 'disable_sale') {
        return bulk_disable_sale_changes($game, $agents);
    }
    if ($action === 'evaluate') {
        return bulk_evaluate_changes($game);
    }
    if ($action === 'competitors') {
        return bulk_competitor_changes($game, $lastChecked, 'competitor_fetch', $indexGames, gmdate('Y-m-d'));
    }
    return array();
}

/** Copies the template offer of the game to a new agent: same method, slots and prices, and the same tiers. */
function bulk_actions_copy_offer(mysqli $db, string $prefix, array $game, int $agentId): void
{
    $template = bulk_template_offer($game);
    if ($template === null) {
        throw new RuntimeException('The game is not on sale, so there is nothing to copy.');
    }
    $home = (int)$game['home_cfg_id'];
    catalog_admin_publish_offer($db, $prefix, $home, $agentId, array(
        'mode' => (string)$template['pricing_mode'],
        'period' => (string)$template['period_default'],
        'slot_min' => (int)$template['slot_min_qty'],
        'slot_max' => (int)$template['slot_max_qty'],
        'per_slot_monthly' => (float)$template['per_slot_price_monthly'],
        'base_slots' => (int)$template['base_slots'],
        'base_monthly' => (float)$template['base_price_monthly'],
        'extra_monthly' => (float)$template['extra_price_per_slot_monthly'],
    ));
    $tiers = array();
    foreach ($template['tiers'] as $key => $tier) {
        $tiers[$key] = array('slot_count' => (int)$tier['slot_count'], 'monthly' => (float)$tier['price_monthly']);
    }
    if ($tiers) {
        catalog_admin_save_tiers($db, $prefix, $home, $agentId, $tiers);
    }
}

/** Replaces the stored competitor research of a game with the new rows. These are our own research rows. */
function bulk_actions_store_competitors(mysqli $db, string $prefix, int $homeCfgId, array $rows): void
{
    catalog_admin_run($db, "DELETE FROM `{$prefix}competitor_price` WHERE home_cfg_id = ?", 'i', array($homeCfgId));
    foreach ($rows as $row) {
        catalog_admin_run(
            $db,
            "INSERT INTO `{$prefix}competitor_price` (home_cfg_id, provider, game, platform, configuration, slots_min, slots_max, ram_gb, location, price, currency, per, period, source, collected_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            'issssiidsdssssi',
            array($homeCfgId, substr($row['hoster'], 0, 100), substr($row['game'], 0, 100), substr($row['platform'], 0, 20), '', (int)$row['slots_min'], (int)$row['slots_max'],
                $row['ram_gb'], substr($row['location'], 0, 100), (float)$row['price'], substr($row['currency'], 0, 3), substr($row['per'], 0, 10), $row['period'], substr($row['source'], 0, 255), time())
        );
    }
}

/** Saves one validated change. Throws when it cannot be saved, so the whole batch is rolled back. */
function bulk_actions_write(mysqli $db, string $prefix, string $action, array $game, array $change): void
{
    $home = (int)$game['home_cfg_id'];
    $field = substr($change['key'], strpos($change['key'], '|') + 1);
    $agentId = bulk_agent_id_from_field($field);
    if ($action === 'assign_agents') {
        bulk_actions_copy_offer($db, $prefix, $game, $agentId);
    } elseif ($action === 'remove_os' || $action === 'disable_sale') {
        catalog_admin_unpublish_offer($db, $prefix, $home, $agentId);
    } elseif ($action === 'enable_sale') {
        catalog_admin_run($db, "UPDATE `{$prefix}catalog_offer` SET enabled = 1, updated_at = NOW() WHERE home_cfg_id = ? AND remote_server_id = ?", 'ii', array($home, $agentId));
    } elseif ($action === 'evaluate') {
        $error = price_group_store_assign($db, $prefix, $game['game_key'], 0);
        if ($error !== '') {
            throw new RuntimeException($error);
        }
    } elseif ($action === 'competitors') {
        bulk_actions_store_competitors($db, $prefix, $home, $change['payload'] ?? array());
    }
}

/**
 * The review page for a bulk action: the proposed changes with checkboxes. $scopeLabel says what was chosen.
 * $hidden is what the apply form posts back (csrf, action and the filter).
 */
function bulk_actions_render_review(mysqli $db, string $prefix, string $action, array $ids, string $mode, string $scopeLabel, array $hidden): string
{
    $names = bulk_action_names();
    $changes = bulk_actions_changes($db, $prefix, $action, $ids, $mode);
    $hidden['action'] = 'bulk_apply';
    $hidden['bulk_action'] = $action;
    $hidden['mode'] = $mode;
    $extra = $action === 'assign_prices' ? price_assign_extra_columns() : array();
    $title = '<h3>' . bulk_h($names[$action]) . ': review</h3>';
    if ($action === 'competitors' && count($ids) > BULK_COMPETITOR_LIMIT) {
        $title .= '<p class="cat-red">Only the first ' . BULK_COMPETITOR_LIMIT . ' games are researched in one go. Run it again for the rest.</p>';
        $ids = array_slice($ids, 0, BULK_COMPETITOR_LIMIT);
    }
    return $title . bulk_render_review($changes, $scopeLabel, $ids, $hidden, 'Apply the ticked changes', $extra);
}

/**
 * Applies the ticked changes of a posted review form. The changes are built AGAIN from the current data inside one
 * transaction (blocked, unchanged, unknown and stale ones are rejected), so nothing posted can bypass a restriction.
 * Returns array(applied => count, rejected => list of texts, error => text).
 */
function bulk_actions_apply(mysqli $db, string $prefix, string $action, array $post, string $admin): array
{
    if (!array_key_exists($action, bulk_action_names())) {
        return array('applied' => 0, 'rejected' => array(), 'error' => 'Unknown bulk action.');
    }
    if ($action === 'assign_prices') {
        return price_assign_apply($db, $prefix, $post, $admin);
    }
    $read = bulk_read_post($post);
    $result = array('applied' => 0, 'rejected' => array(), 'error' => '');
    if (!$read['ids']) {
        $result['error'] = 'No games were selected.';
        return $result;
    }
    try {
        $db->begin_transaction();
        $games = bulk_actions_load_games($db, $prefix, $read['ids']);
        if ($action === 'evaluate') {
            $games = bulk_actions_evaluate_games($db, $prefix, $games);
        }
        $fresh = bulk_actions_changes($db, $prefix, $action, $read['ids'], '');
        $checked = bulk_validate_selection($read['keys'], $read['seen'], $fresh);
        foreach ($checked['apply'] as $change) {
            bulk_actions_write($db, $prefix, $action, $games[$change['record_id']], $change);
            $result['applied']++;
        }
        foreach ($checked['rejected'] as $key => $why) {
            $result['rejected'][] = $key . ': ' . $why;
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return array('applied' => 0, 'rejected' => array(), 'error' => 'Nothing was saved: ' . $e->getMessage());
    }
    return $result;
}

/**
 * A new agent inherits the games that are on sale (spec section 19): for every game with an enabled offer, the same
 * association and pricing is created on the agent, when the rules of Assign All Agents allow it. Games that are
 * commercially disabled, unpriced, incompatible with the agent's OS, or an agent with installs switched off get nothing.
 * Existing rows are never changed. Returns how many offers were created.
 */
function catalog_inherit_new_agent(mysqli $db, string $prefix, int $agentId): int
{
    $agents = array();
    foreach (catalog_admin_agents($db, $prefix) as $agent) {
        if ((int)$agent['remote_server_id'] === $agentId) {
            $agents[] = $agent;
        }
    }
    if (!$agents) {
        return 0;
    }
    // A new agent takes only the games whose lowest class it meets; unclassified games wait for the hardware setup.
    require_once __DIR__ . '/hardware_class.php';
    $ids = array();
    foreach (hardware_class_game_map($db, $prefix) as $homeId => $minClass) {
        if (hardware_class_allows($agents[0]['hardware_class'] ?? null, $minClass)) {
            $ids[] = $homeId;
        }
    }
    $ids = array_column(catalog_admin_rows($db, "SELECT DISTINCT home_cfg_id FROM `{$prefix}catalog_offer` WHERE enabled = 1 AND home_cfg_id IN (" . implode(',', array_map('intval', $ids ?: array(0))) . ')'), 'home_cfg_id');
    $created = 0;
    try {
        $db->begin_transaction();
        foreach (bulk_actions_load_games($db, $prefix, $ids) as $game) {
            foreach (bulk_assign_agent_changes($game, $agents) as $change) {
                if ($change['status'] === 'will_change') {
                    bulk_actions_copy_offer($db, $prefix, $game, $agentId);
                    $created++;
                }
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollback();
        return 0;
    }
    return $created;
}

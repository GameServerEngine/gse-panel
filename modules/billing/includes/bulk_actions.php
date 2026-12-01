<?php
/**
 * Game Catalog bulk actions (spec sections 19 and 20). Pure functions: no database, no output.
 * Each builder returns bulk_change() rows for ONE game; bulk_review.php shows them and validates the ticked ones.
 *
 * Rules that hold for every builder:
 *   - Nothing is ever deleted: a game stops being sold by switching its offer off (the row stays, so the price is kept).
 *     Game XMLs, imported games, customer installs, customer files, orders and invoices are never touched.
 *   - Technical restrictions are checked here and again on the server when applying: an unsupported or unknown
 *     operating system, an agent with installs switched off, an unpriced game and a missing configuration are "blocked".
 *   - A disabled offer row is an administrator decision (an exclusion or a disabled game). It is never switched back on
 *     by an automatic step.
 *
 * A $game array holds: home_cfg_id, name, config_ok (bool), game_os (list of windows/linux, or 'invalid'),
 * offers (agent id => catalog_offer row with a 'tiers' list). An $agent array holds: remote_server_id, remote_server_name,
 * server_os, install_enabled.
 */
require_once __DIR__ . '/catalog_os.php';
require_once __DIR__ . '/bulk_review.php';
require_once __DIR__ . '/competitor_prices.php';

/** The field text of one agent row, for example "Sell on game4 (#12)". The agent id at the end is read back when saving. */
function bulk_agent_field(array $agent): string
{
    return 'Sell on ' . $agent['remote_server_name'] . ' (#' . (int)$agent['remote_server_id'] . ')';
}

/** The agent id at the end of a field text made by bulk_agent_field(), or 0. */
function bulk_agent_id_from_field(string $field): int
{
    return preg_match('/\(#(\d+)\)$/', $field, $m) ? (int)$m[1] : 0;
}

/** True when an offer has a price for its saved pricing method (a free offer would be ordered for nothing). */
function bulk_offer_priced(array $offer): bool
{
    $mode = (string)($offer['pricing_mode'] ?? 'per_slot');
    if ($mode === 'base_plus_extra') {
        return (float)($offer['base_price_monthly'] ?? 0) > 0;
    }
    if ($mode === 'tiers') {
        foreach (array('small', 'medium', 'large', 'full') as $tier) {
            if ((float)($offer['tiers'][$tier]['price_monthly'] ?? 0) <= 0) {
                return false;
            }
        }
        return true;
    }
    return (float)($offer['per_slot_price_monthly'] ?? 0) > 0;
}

/**
 * Why a game cannot be sold on an agent for a technical reason, or ''. This is the same OS rule the order page
 * uses (catalog_os.php): an unknown operating system stays unavailable, and a mismatch is refused.
 */
function bulk_technical_block(array $game, array $agent): string
{
    if (empty($game['config_ok'])) {
        return 'The game configuration has been removed; administrator review is required';
    }
    if (in_array('invalid', (array)$game['game_os'], true)) {
        return 'The game configuration cannot be parsed; administrator review is required';
    }
    if ((int)($agent['install_enabled'] ?? 1) !== 1) {
        return 'Installation is switched off on this agent';
    }
    $agentOs = catalog_agent_os((string)$agent['server_os']);
    if ($agentOs === 'unknown') {
        return 'The server\'s operating system is not known; it stays unavailable until verified';
    }
    if (!catalog_os_matches((array)$game['game_os'], (string)$agent['server_os'])) {
        return 'The game does not support ' . ucfirst($agentOs) . ' (it supports ' . implode(' and ', array_map('ucfirst', (array)$game['game_os'])) . ')';
    }
    return '';
}

/** The first enabled offer of a game (lowest agent id): the pattern new associations copy. Null when none is enabled. */
function bulk_template_offer(array $game): ?array
{
    $offers = $game['offers'];
    ksort($offers);
    foreach ($offers as $offer) {
        if ((int)$offer['enabled'] === 1) {
            return $offer;
        }
    }
    return null;
}

/**
 * Assign All Agents (and what a new agent inherits): one row for every agent that has no offer row for the game yet.
 * Only a game that is on sale somewhere is offered further. A game whose offers are all switched off is commercially
 * disabled and stays that way. An existing row, on or off, is left alone, so an administrator's exclusion is kept.
 * A game without a price is never made available.
 */
function bulk_assign_agent_changes(array $game, array $agents): array
{
    $id = (int)$game['home_cfg_id'];
    $template = bulk_template_offer($game);
    if ($template === null) {
        $why = $game['offers'] ? 'The game is commercially disabled; it is not reactivated here' : 'The game is not enabled for sale yet';
        return array(bulk_change($id, $game['name'], 'Agents', '', '', 'Needs an enabled offer to copy', 'none', $why));
    }
    $changes = array();
    foreach ($agents as $agent) {
        $field = bulk_agent_field($agent);
        $existing = $game['offers'][(int)$agent['remote_server_id']] ?? null;
        if ($existing !== null) {
            $state = (int)$existing['enabled'] === 1 ? 'on' : 'off';
            $why = $state === 'on' ? 'Already sold on this agent' : 'Kept off: an administrator switched it off';
            $changes[] = bulk_change($id, $game['name'], $field, $state, $state, $why, $state === 'off' ? 'protected' : 'none');
            continue;
        }
        $block = bulk_offer_priced($template) ? bulk_technical_block($game, $agent) : 'The game has no price, so it cannot be made available';
        $changes[] = bulk_change($id, $game['name'], $field, 'not offered', 'on', 'New association with the same pricing as the game\'s current offer', 'none', $block);
    }
    return $changes;
}

/**
 * Remove Unsupported OS: every offer that is on sale on an agent whose operating system the game does not support.
 * The offer is switched off, not deleted. An unknown agent operating system is shown as blocked: nothing is removed,
 * and the offer stays unavailable to customers until the OS is verified. Offers that fit are not listed.
 */
function bulk_unsupported_os_changes(array $game, array $agents): array
{
    $id = (int)$game['home_cfg_id'];
    $changes = array();
    foreach ($agents as $agent) {
        $offer = $game['offers'][(int)$agent['remote_server_id']] ?? null;
        if ($offer === null || in_array('invalid', (array)$game['game_os'], true) || empty($game['config_ok'])) {
            continue;
        }
        $agentOs = catalog_agent_os((string)$agent['server_os']);
        $on = (int)$offer['enabled'] === 1;
        $field = bulk_agent_field($agent);
        if ($agentOs === 'unknown') {
            $changes[] = bulk_change($id, $game['name'], $field, $on ? 'on' : 'off', 'off', 'Operating system unknown', 'none', 'The server\'s operating system is not known. The game stays unavailable until it is verified; nothing is removed.');
        } elseif (!catalog_os_matches((array)$game['game_os'], (string)$agent['server_os'])) {
            $reason = 'The game does not support ' . ucfirst($agentOs) . ' (it supports ' . implode(' and ', array_map('ucfirst', (array)$game['game_os'])) . ')';
            $changes[] = bulk_change($id, $game['name'], $field, $on ? 'on' : 'off', 'off', $reason);
        }
    }
    return $changes;
}

/**
 * Enable Sale: switches a commercially disabled game (no offer on) back on, on every agent that is technically fine.
 * A game that is already on sale is left as it is, so an agent an administrator excluded stays excluded; use the grid
 * to add a location. An unpriced game, an unsupported or unknown OS and an agent with installs off are blocked.
 */
function bulk_enable_sale_changes(array $game, array $agents): array
{
    $id = (int)$game['home_cfg_id'];
    $onSale = bulk_template_offer($game) !== null;
    $changes = array();
    foreach ($agents as $agent) {
        $offer = $game['offers'][(int)$agent['remote_server_id']] ?? null;
        if ($offer === null) {
            continue;
        }
        $field = bulk_agent_field($agent);
        if ((int)$offer['enabled'] === 1) {
            $changes[] = bulk_change($id, $game['name'], $field, 'on', 'on', 'Already on sale');
        } elseif ($onSale) {
            $changes[] = bulk_change($id, $game['name'], $field, 'off', 'off', 'Kept off: the game is on sale elsewhere, so this looks like an exclusion', 'protected');
        } else {
            $block = bulk_offer_priced($offer) ? bulk_technical_block($game, $agent) : 'The game has no price, so it cannot be put on sale';
            $changes[] = bulk_change($id, $game['name'], $field, 'off', 'on', 'The game is commercially disabled', 'none', $block);
        }
    }
    if (!$changes) {
        $changes[] = bulk_change($id, $game['name'], 'Sale', '', '', 'Nothing to enable', 'none', 'The game has no offers yet. Use Assign All Agents or the grid first');
    }
    return $changes;
}

/** Disable Sale: switches every offer of the game off. The rows, prices, orders, subscriptions and customer servers stay. */
function bulk_disable_sale_changes(array $game, array $agents): array
{
    $id = (int)$game['home_cfg_id'];
    $changes = array();
    foreach ($agents as $agent) {
        $offer = $game['offers'][(int)$agent['remote_server_id']] ?? null;
        if ($offer === null) {
            continue;
        }
        $on = (int)$offer['enabled'] === 1;
        $changes[] = bulk_change($id, $game['name'], bulk_agent_field($agent), $on ? 'on' : 'off', 'off', $on ? 'New orders stop; existing customers are not affected' : 'Already off');
    }
    return $changes;
}

/**
 * Evaluate Resources: shows how well each game's resource profile is known, and re-checks its pricing group.
 * The pricing group follows the effective profile. A group an administrator set by hand is kept unless the review
 * ticks the change back to automatic (it starts unticked). $game needs profile_text, group_name, auto_group_name, group_manual.
 */
function bulk_evaluate_changes(array $game): array
{
    $id = (int)$game['home_cfg_id'];
    $changes = array(bulk_change($id, $game['name'], 'Resource profile', $game['profile_text'], $game['profile_text'], 'Effective requirements used for placement and pricing groups'));
    if ($game['group_manual'] && $game['group_name'] !== $game['auto_group_name']) {
        $changes[] = bulk_change($id, $game['name'], 'Pricing group', 'Set by hand: ' . $game['group_name'], 'Automatic: ' . $game['auto_group_name'], 'The resource profile now says ' . $game['auto_group_name'], 'protected');
    } else {
        $text = ($game['group_manual'] ? 'Set by hand: ' : 'Automatic: ') . $game['group_name'];
        $changes[] = bulk_change($id, $game['name'], 'Pricing group', $text, $text, 'The group already matches the resource profile');
    }
    return $changes;
}

/**
 * Check Competitors for one game. $fetch is a function that takes a path on the price site and returns its page text
 * (competitor_fetch in production, a fixture in tests). A game is researched only when exactly ONE game on the price
 * site matches its name; a guess could compare a different game. The rows keep provider, game, platform, slots, RAM,
 * location, price, currency, period, source and date. Returns changes, each with 'payload' = the rows to store.
 */
function bulk_competitor_changes(array $game, string $lastChecked, callable $fetch, array $indexGames, string $today): array
{
    $id = (int)$game['home_cfg_id'];
    $field = 'Competitor research';
    $existing = $lastChecked === '' ? 'never checked' : 'checked ' . $lastChecked;
    $hits = competitor_find_games($indexGames, $game['name']);
    $exact = array();
    foreach ($hits as $hit) {
        if (strcasecmp($hit['name'], $game['name']) === 0) {
            $exact[] = $hit;
        }
    }
    $hits = count($exact) === 1 ? $exact : $hits;
    if (count($hits) !== 1) {
        $why = count($hits) === 0 ? 'No game on the price site matches this name' : count($hits) . ' games on the price site match this name; check it by hand on the game page';
        return array(bulk_change($id, $game['name'], $field, $existing, $existing, 'Not researched', 'none', $why));
    }
    $source = COMPETITOR_BASE_URL . '/en/gameserver/' . $hits[0]['slug'];
    $rows = competitor_parse_offers($fetch('/en/gameserver/' . $hits[0]['slug']), $hits[0]['slug'], $source, $today);
    if (!$rows) {
        return array(bulk_change($id, $game['name'], $field, $existing, $existing, 'No prices found on the price site', 'none'));
    }
    $range = competitor_range($rows);
    $text = count($rows) . ' offers, ' . $range['count'] . ' comparable' . ($range['count'] > 0 ? ', lowest ' . number_format($range['lowest'], 2) . ', typical ' . number_format($range['typical'], 2) : '');
    $change = bulk_change($id, $game['name'], $field, $existing, $text . ' (' . $today . ')', 'Information only: no price is changed from it');
    $change['payload'] = $rows;
    return array($change);
}

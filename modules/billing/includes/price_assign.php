<?php
/**
 * Assign Prices (spec sections 15 and 16). Pure functions: no database, no output.
 *
 * For each game this builds the proposed prices for ALL three pricing methods from the game's pricing group,
 * and compares them with what is saved. The saved pricing method (offer.pricing_mode) is never changed. Orders,
 * subscriptions and invoices are never read or written here. Prices of an order are worked out by the existing
 * catalog_calculate_price(); this file only calls it with the proposed numbers, it does not copy its formulas.
 *
 * PRIVATE DATA: estimated hosting cost and margin are for administrators only.
 *
 * A $game array holds:
 *   home_cfg_id, name, config_ok (bool), group (price_groups row), group_manual (bool), settings (cost_model_effective_values),
 *   offers: list of catalog_offer rows, each with a 'tiers' list (tier_key => array(slot_count, price_monthly)),
 *   last_assigned: field => the price Assign Prices last saved (empty when never), competitor: competitor_range() or null,
 *   cost_for: callable(array $offer, int $slots): ?float, the estimated monthly hosting cost of a server of that size,
 *   discount_pct: the largest period discount (order_period_discount_pct for 12 months).
 */
require_once __DIR__ . '/catalog_pricing.php';
require_once __DIR__ . '/price_groups.php';
require_once __DIR__ . '/cost_model.php';
require_once __DIR__ . '/bulk_review.php';

/** How existing values are treated. The first mode is the default: it never replaces a price that is already set. */
function price_assign_modes(): array
{
    return array(
        'missing' => 'Populate missing prices only',
        'inherited' => 'Update inherited and default prices',
        'custom' => 'Include existing manually customized prices',
    );
}

function price_assign_mode_name(string $mode): string
{
    return array_key_exists($mode, price_assign_modes()) ? $mode : 'missing';
}

/** The fields shown in the review: field key => label. Tier fields are tier_small ... tier_full. */
function price_assign_fields(): array
{
    return array(
        'per_slot' => 'Per-slot price',
        'base_slots' => 'Base plus extra: included slots',
        'base_price' => 'Base plus extra: base price',
        'extra_price' => 'Base plus extra: price per extra slot',
        'tier_small' => 'Tier Small price',
        'tier_medium' => 'Tier Medium price',
        'tier_large' => 'Tier Large price',
        'tier_full' => 'Tier Full price',
    );
}

/** The slot count of a typical order: PRICE_GROUP_TYPICAL_SLOTS, kept inside what the offer sells. */
function price_assign_typical_slots(int $slotMin, int $slotMax): int
{
    $min = max(1, $slotMin);
    $max = max($min, $slotMax);
    return max($min, min($max, PRICE_GROUP_TYPICAL_SLOTS));
}

/**
 * The per-slot price, aware of the fixed cost of a game (spec section 16). A group's own per-slot price is used
 * as it is. Otherwise the price is the formula price of a TYPICAL order divided by its slots, so a game that
 * needs 6 GB when empty and sells at most 10 slots is priced from a 10-slot order, not spread over 20 slots.
 * Returns array(price|null, source text).
 */
function price_assign_per_slot(array $group, int $slotMin, int $slotMax, array $settings): array
{
    if (($group['per_slot_price'] ?? null) !== null && $group['per_slot_price'] !== '') {
        return array((float)$group['per_slot_price'], 'Group override');
    }
    $typical = price_assign_typical_slots($slotMin, $slotMax);
    $total = price_group_formula_price($group, $typical, $settings);
    return array($total === null ? null : max(0.01, round($total / $typical, 2)), 'Formula at ' . $typical . ' slots');
}

/**
 * The proposed values of one offer (slot range and tier slot counts of that offer): field => value or null.
 * Also returns 'sources' (field => text).
 */
function price_assign_offer_values(array $offer, array $group, array $settings): array
{
    $min = max(1, (int)($offer['slot_min_qty'] ?? 1));
    $max = max($min, (int)($offer['slot_max_qty'] ?? 1));
    $effective = price_group_effective($group, $settings);
    list($perSlot, $perSlotSource) = price_assign_per_slot($group, $min, $max, $settings);

    $baseSlots = max($min, min($max, (int)($effective['base_slots']['value'] ?? 10)));
    $basePrice = $effective['base_price']['value'];
    $extra = $effective['extra_price']['value'];
    $baseSource = $effective['base_price']['source'];
    if ($effective['base_price']['source'] === 'Formula' && $baseSlots !== (int)$effective['base_slots']['value']) {
        // The included slots were moved to fit this offer's range, so the formula is worked out again for them.
        $price = price_group_formula_price($group, $baseSlots, $settings);
        $basePrice = $price === null ? null : round($price, 2);
    }
    $values = array('per_slot' => $perSlot, 'base_slots' => $baseSlots, 'base_price' => $basePrice, 'extra_price' => $extra);
    $sources = array('per_slot' => $perSlotSource, 'base_slots' => $effective['base_slots']['source'], 'base_price' => $baseSource, 'extra_price' => $effective['extra_price']['source']);
    $defaultSlots = catalog_default_tier_slots($max);
    foreach (array_keys(PRICE_GROUP_TIER_SLOTS) as $tier) {
        $slots = (int)($offer['tiers'][$tier]['slot_count'] ?? $defaultSlots[$tier]);
        $values['tier_' . $tier] = price_group_tier_price($group, $tier, max(1, $slots), $settings);
        $sources['tier_' . $tier] = ($group['tier_' . $tier] ?? null) !== null ? 'Group override' : 'Formula at ' . max(1, $slots) . ' slots';
    }
    return array('values' => $values, 'sources' => $sources);
}

/** The saved value of one field on one offer, as a number (0 when not set). */
function price_assign_existing(array $offer, string $field): float
{
    $columns = array('per_slot' => 'per_slot_price_monthly', 'base_slots' => 'base_slots', 'base_price' => 'base_price_monthly', 'extra_price' => 'extra_price_per_slot_monthly');
    if (isset($columns[$field])) {
        return (float)($offer[$columns[$field]] ?? 0);
    }
    return (float)($offer['tiers'][substr($field, 5)]['price_monthly'] ?? 0);
}

/**
 * Whether a saved value was set by hand.
 * none = not set. inherited = equal to the proposed value or to what Assign Prices saved last time (nothing was changed by hand).
 * protected = anything else: an administrator typed it.
 */
function price_assign_override_state(float $existing, ?float $proposed, ?float $lastAssigned): string
{
    if ($existing <= 0) {
        return 'none';
    }
    if (($proposed !== null && abs($existing - $proposed) < 0.005) || ($lastAssigned !== null && abs($existing - $lastAssigned) < 0.005)) {
        return 'inherited';
    }
    return 'protected';
}

/** A number for the review table. Zero means "not set". */
function price_assign_show(float $value, bool $isCount = false): string
{
    if ($value <= 0) {
        return '(not set)';
    }
    return $isCount ? (string)(int)$value : number_format($value, 2, '.', '');
}

/** Existing value of a field over all offers of the game: one value, or "mixed" when the offers differ. Also the override state. */
function price_assign_existing_over_offers(array $game, string $field, ?float $proposed): array
{
    $values = array();
    foreach ($game['offers'] as $offer) {
        $values[] = round(price_assign_existing($offer, $field), 4);
    }
    $isCount = $field === 'base_slots';
    $unique = array_values(array_unique($values));
    $last = isset($game['last_assigned'][$field]) ? (float)$game['last_assigned'][$field] : null;
    if (count($unique) === 1) {
        return array(price_assign_show($unique[0], $isCount), price_assign_override_state($unique[0], $proposed, $last), $unique[0]);
    }
    // Offers that differ: show the range and treat it as a hand-made difference unless all are unset or inherited.
    $set = array_filter($values, function ($v) {
        return $v > 0;
    });
    $text = 'mixed: ' . price_assign_show(min($values), $isCount) . ' to ' . price_assign_show(max($values), $isCount);
    $states = array();
    foreach ($set as $v) {
        $states[] = price_assign_override_state($v, $proposed, $last);
    }
    $state = in_array('protected', $states, true) ? 'protected' : 'inherited';
    return array($text, $state, null);
}

/**
 * The offer as it would be after the proposed values were saved: the proposed monthly prices (where a change is
 * applied) replace the saved ones. Used only to ask catalog_calculate_price what an order would cost.
 * Returns array(offer, tiers) in the form catalog_calculate_price() expects.
 */
function price_assign_priced_offer(array $offer, array $values): array
{
    $priced = $offer;
    $priced['per_slot_price_monthly'] = $values['per_slot'] ?? $offer['per_slot_price_monthly'] ?? 0;
    $priced['base_slots'] = $values['base_slots'] ?? $offer['base_slots'] ?? 0;
    $priced['base_price_monthly'] = $values['base_price'] ?? $offer['base_price_monthly'] ?? 0;
    $priced['extra_price_per_slot_monthly'] = $values['extra_price'] ?? $offer['extra_price_per_slot_monthly'] ?? 0;
    $tiers = array();
    $defaultSlots = catalog_default_tier_slots(max(1, (int)($offer['slot_max_qty'] ?? 1)));
    foreach (array_keys(PRICE_GROUP_TIER_SLOTS) as $tier) {
        $tiers[] = array(
            'tier_key' => $tier,
            'slot_count' => (int)($offer['tiers'][$tier]['slot_count'] ?? $defaultSlots[$tier]),
            'price_monthly' => $values['tier_' . $tier] ?? ($offer['tiers'][$tier]['price_monthly'] ?? 0),
        );
    }
    return array($priced, $tiers);
}

/**
 * Evaluates the minimum, typical and maximum order of an offer with the prices in $values, using the saved pricing
 * method of the offer. Revenue comes from the existing catalog_calculate_price(). Cost is the estimate for a server of
 * that size, or null when unknown. Returns a list of array(label, slots, revenue, discounted, cost, margin_pct, problem).
 */
function price_assign_orders(array $offer, array $values, callable $costFor, int $discountPct): array
{
    list($priced, $tiers) = price_assign_priced_offer($offer, $values);
    $min = max(1, (int)($offer['slot_min_qty'] ?? 1));
    $max = max($min, (int)($offer['slot_max_qty'] ?? 1));
    $sizes = array('Minimum order' => $min, 'Typical order' => price_assign_typical_slots($min, $max), 'Maximum order' => $max);
    $orders = array();
    $labels = array_keys($sizes);
    foreach ($labels as $index => $label) {
        $slots = $sizes[$label];
        $params = array('slots' => $slots);
        if ((string)($offer['pricing_mode'] ?? 'per_slot') === 'tiers') {
            // A tier order is a tier: smallest, medium and full stand for minimum, typical and maximum.
            $tier = array('small', 'medium', 'full')[$index];
            $params = array('tier_key' => $tier);
        }
        $price = catalog_calculate_price($priced, 'monthly', 1, $params, $tiers);
        if (isset($price['error'])) {
            $orders[] = array('label' => $label, 'slots' => $slots, 'revenue' => null, 'discounted' => null, 'cost' => null, 'margin_pct' => null, 'problem' => $price['error']);
            continue;
        }
        $slots = (int)$price['slots'];
        $revenue = (float)$price['unit_price'];
        $cost = $costFor($offer, $slots);
        $orders[] = array(
            'label' => $label,
            'slots' => $slots,
            'revenue' => $revenue,
            'discounted' => round($revenue * (100 - max(0, min(90, $discountPct))) / 100, 2),
            'cost' => $cost,
            'margin_pct' => ($cost !== null && $revenue > 0) ? round(($revenue - $cost) / $revenue * 100, 2) : null,
            'problem' => '',
        );
    }
    return $orders;
}

/**
 * Warnings for one game (spec sections 16 and 18). They never block anything: below-cost selling is allowed.
 * $orders is price_assign_orders(). Keeps "below target margin", "below cost" and "unknown cost" apart.
 */
function price_assign_warnings(array $orders, array $settings, ?array $competitor, ?float $perSlot): array
{
    $warnings = array();
    $target = (float)($settings['margin_pct'] ?? 0);
    $unknown = false;
    foreach ($orders as $order) {
        if ($order['problem'] !== '') {
            $warnings[] = $order['label'] . ' (' . $order['slots'] . ' slots) cannot be priced: ' . $order['problem'] . '.';
        } elseif ($order['cost'] === null) {
            $unknown = true;
        } elseif ($order['revenue'] < $order['cost']) {
            $warnings[] = 'Below estimated cost: ' . $order['label'] . ' (' . $order['slots'] . ' slots) brings ' . number_format($order['revenue'], 2) . ' against an estimated cost of ' . number_format($order['cost'], 2) . '.';
        } elseif ($order['discounted'] < $order['cost']) {
            $warnings[] = 'With the largest period discount the ' . strtolower($order['label']) . ' (' . $order['slots'] . ' slots) brings ' . number_format($order['discounted'], 2) . ', below the estimated cost of ' . number_format($order['cost'], 2) . '.';
        } elseif ($order['margin_pct'] < $target) {
            $warnings[] = 'Below target margin: ' . $order['label'] . ' (' . $order['slots'] . ' slots) is ' . $order['margin_pct'] . '% against a target of ' . $target . '%.';
        }
    }
    if ($unknown) {
        $warnings[] = 'Unknown cost: no agent cost or capacity is known for some sizes, so their margin cannot be shown.';
    }
    if ($competitor !== null && ($competitor['count'] ?? 0) > 0 && $perSlot !== null && $competitor['lowest'] !== null && $competitor['lowest'] < $perSlot) {
        $warnings[] = 'Information: a comparable competitor lists ' . number_format($competitor['lowest'], 2) . ' per slot, below our ' . number_format($perSlot, 2) . '. Nothing was lowered.';
    }
    return $warnings;
}

/** The text of the competitor range column. */
function price_assign_competitor_text(?array $competitor): string
{
    if ($competitor === null || ($competitor['count'] ?? 0) < 1) {
        return 'none checked';
    }
    return number_format($competitor['lowest'], 2) . ' to ' . number_format($competitor['highest'], 2) . ' (typical ' . number_format($competitor['typical'], 2) . ', ' . (int)$competitor['count'] . ' offers)';
}

/** Highest estimated cost over the game's offers for one order, null when no agent has a cost. Worst case is the honest one. */
function price_assign_game_cost(array $game, int $slots): ?float
{
    $worst = null;
    foreach ($game['offers'] as $offer) {
        $cost = ($game['cost_for'])($offer, $slots);
        if ($cost !== null && ($worst === null || $cost > $worst)) {
            $worst = $cost;
        }
    }
    return $worst;
}

/**
 * Does one field of the game change under this overwrite mode?
 * Returns array(include bool, text why not).
 */
function price_assign_mode_allows(string $mode, string $state): array
{
    if ($mode === 'custom' || $state === 'none') {
        return array(true, '');
    }
    if ($mode === 'inherited' && $state === 'inherited') {
        return array(true, '');
    }
    return array(false, $state === 'protected' ? 'Kept: a custom value (this mode does not replace it)' : 'Kept: a price is already set (this mode only fills missing prices)');
}

/** Why a game as a whole cannot be priced, or ''. */
function price_assign_game_block(array $game): string
{
    if (empty($game['config_ok'])) {
        return 'The game configuration has been removed; administrator review is required';
    }
    if (!$game['offers']) {
        return 'No agent is associated with this game yet. Use Assign All Agents first';
    }
    if ($game['group'] === null) {
        return 'There is no pricing group. Add one under Pricing groups';
    }
    return '';
}

/** One reason for a field that cannot be applied, or ''. $perOffer is the field value for every offer of the game. */
function price_assign_field_block(string $field, $value, array $game): string
{
    if ($value === null) {
        return 'No price can be worked out: check the margin and occupancy settings';
    }
    if ($field !== 'base_slots' && (float)$value <= 0) {
        return 'The price would be 0';
    }
    if ($field === 'base_slots') {
        foreach ($game['offers'] as $offer) {
            if ((int)$value > (int)$offer['slot_max_qty'] || (int)$value < (int)$offer['slot_min_qty']) {
                return 'The included slots are outside the slot range of one of the game\'s offers';
            }
        }
    }
    return '';
}

/**
 * All proposed changes of one game as bulk_change() rows. Values come from the game's FIRST offer (its slot range
 * and tier sizes) and are saved on all offers of the game, as the Game Catalog grid does for the price.
 * The saved pricing method is not part of the list: it is never changed here.
 */
function price_assign_changes(array $game, string $mode): array
{
    $mode = price_assign_mode_name($mode);
    $id = (int)$game['home_cfg_id'];
    $block = price_assign_game_block($game);
    if ($block !== '') {
        return array(bulk_change($id, $game['name'], 'Prices', '', '', 'No prices proposed', 'none', $block));
    }
    $template = $game['offers'][0];
    $made = price_assign_offer_values($template, $game['group'], $game['settings']);
    $values = $made['values'];
    $group = $game['group']['name'] . ($game['group_manual'] ? ' (set by hand)' : ' (from the resource profile)');
    $extra = price_assign_extra($game, $values);
    $changes = array();
    foreach (price_assign_fields() as $field => $label) {
        $proposed = $values[$field];
        list($existingText, $state) = price_assign_existing_over_offers($game, $field, $proposed === null ? null : (float)$proposed);
        $isCount = $field === 'base_slots';
        $proposedText = $proposed === null ? '(none)' : price_assign_show((float)$proposed, $isCount);
        list($include, $kept) = price_assign_mode_allows($mode, $state);
        $why = $made['sources'][$field] . ', pricing group ' . $group;
        $blocked = price_assign_field_block($field, $proposed, $game);
        if (!$include) {
            // Kept as it is: shown under Unchanged, with the reason.
            $change = bulk_change($id, $game['name'], $label, $existingText, $existingText, $kept, $state);
        } else {
            $change = bulk_change($id, $game['name'], $label, $existingText, $proposedText, $why, $state, $blocked);
        }
        $change['extra'] = $field === 'per_slot' ? $extra : array('group' => $game['group']['name']);
        $changes[] = $change;
    }
    return $changes;
}

/** The preview columns shown on the first row of a game: group, estimated cost, margin, competitor range and warnings. */
function price_assign_extra(array $game, array $values): array
{
    $template = $game['offers'][0];
    $discount = (int)($game['discount_pct'] ?? 0);
    $costFor = function (array $offer, int $slots) use ($game): ?float {
        return price_assign_game_cost($game, $slots);
    };
    $orders = price_assign_orders($template, $values, $costFor, $discount);
    $typical = $orders[1];
    $cost = $typical['cost'] === null ? 'cost not configured' : number_format($typical['cost'], 2) . ' (typical order, highest agent)';
    $margin = $typical['margin_pct'] === null ? 'unknown' : $typical['margin_pct'] . '% (target ' . (float)$game['settings']['margin_pct'] . '%)';
    return array(
        'group' => $game['group']['name'],
        'cost' => $cost,
        'margin' => $margin,
        'competitor' => price_assign_competitor_text($game['competitor'] ?? null),
        'warnings' => implode(' ', price_assign_warnings($orders, $game['settings'], $game['competitor'] ?? null, $values['per_slot'])),
    );
}

/** The extra columns of the Assign Prices review table. */
function price_assign_extra_columns(): array
{
    return array(
        array('label' => 'Pricing group', 'key' => 'group'),
        array('label' => 'Estimated hosting cost', 'key' => 'cost'),
        array('label' => 'Estimated margin', 'key' => 'margin'),
        array('label' => 'Competitor range (per slot)', 'key' => 'competitor'),
        array('label' => 'Warnings', 'key' => 'warnings'),
    );
}

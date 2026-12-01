<?php
/**
 * Pricing groups (spec section 14). Pure functions: no database, no output.
 *
 * A pricing group is a class of games with similar resource demand (Classic ... Intensive). Each group holds
 *   - a reference demand: RAM, CPU and disk at a typical order of PRICE_GROUP_TYPICAL_SLOTS slots. A game belongs
 *     to the first group whose reference demand covers the game's effective demand on every resource;
 *   - optional default prices for the three pricing methods and an optional margin override. A price left empty
 *     (null) is "inherited": it is worked out by the formula below, so it follows the margin and occupancy settings.
 *
 * The formula (the phase 4 cost model applied to a documented generic reference machine, see price_group_reference()):
 *   share of the machine = the largest of RAM, CPU and disk demand divided by what the machine has
 *   cost per occupied instance = machine cost x share / occupancy
 *   price = cost / (1 - margin)
 * It does not use our own agent costs, so the generic prices stay independent of our infrastructure. The agent-specific
 * cost and margin are shown next to them in Assign Prices. These are starting points an administrator edits, not market prices.
 */

const PRICE_GROUP_TYPICAL_SLOTS = 20;
// Slot counts the four tier prices of a group are for.
const PRICE_GROUP_TIER_SLOTS = array('small' => 10, 'medium' => 20, 'large' => 40, 'full' => 80);

/**
 * The generic reference machine used only to turn resource demand into a starting price.
 * It is NOT our hardware and NOT a market price: a large shared dedicated host of 256 GB RAM, 64 cores and
 * 8000 GB disk at 300 per month. (Game demand reserves whole cores, so a big host is the fair yardstick.)
 * Change the numbers here to move every inherited default price.
 */
function price_group_reference(): array
{
    return array('monthly_cost' => 300.0, 'ram_mb' => 262144.0, 'cpu_cores' => 64.0, 'disk_gb' => 8000.0);
}

/** The six starting groups. Reference demand: RAM base and per slot (MB), CPU cores base and per slot, disk (GB). */
function price_group_builtin_rows(): array
{
    return array(
        array('name' => 'Classic', 'ram_base_mb' => 256, 'ram_slot_mb' => 13, 'cpu_base' => 0.25, 'cpu_slot' => 0.0125, 'disk_gb' => 5),
        array('name' => 'Lightweight', 'ram_base_mb' => 768, 'ram_slot_mb' => 38, 'cpu_base' => 0.5, 'cpu_slot' => 0.025, 'disk_gb' => 10),
        array('name' => 'Standard', 'ram_base_mb' => 1536, 'ram_slot_mb' => 77, 'cpu_base' => 1.0, 'cpu_slot' => 0.05, 'disk_gb' => 40),
        array('name' => 'Advanced', 'ram_base_mb' => 3072, 'ram_slot_mb' => 154, 'cpu_base' => 1.5, 'cpu_slot' => 0.075, 'disk_gb' => 80),
        array('name' => 'Heavy', 'ram_base_mb' => 5120, 'ram_slot_mb' => 256, 'cpu_base' => 2.0, 'cpu_slot' => 0.1, 'disk_gb' => 100),
        array('name' => 'Intensive', 'ram_base_mb' => 8192, 'ram_slot_mb' => 512, 'cpu_base' => 3.0, 'cpu_slot' => 0.2, 'disk_gb' => 200),
    );
}

/** The price fields of a group, each with the label shown in the editor. */
function price_group_price_fields(): array
{
    return array(
        'per_slot_price' => 'Per slot, per month',
        'base_slots' => 'Base plus extra: included slots',
        'base_price' => 'Base plus extra: base price',
        'extra_price' => 'Base plus extra: price per extra slot',
        'tier_small' => 'Tier Small price',
        'tier_medium' => 'Tier Medium price',
        'tier_large' => 'Tier Large price',
        'tier_full' => 'Tier Full price',
    );
}

/** What a group's reference game needs for $slots slots: ram_mb, cpu, disk_gb. */
function price_group_demand(array $group, int $slots): array
{
    $slots = max(0, $slots);
    return array(
        'ram_mb' => (float)$group['ram_base_mb'] + (float)$group['ram_slot_mb'] * $slots,
        'cpu' => (float)$group['cpu_base'] + (float)$group['cpu_slot'] * $slots,
        'disk_gb' => (float)$group['disk_gb'],
    );
}

/**
 * The generic monthly cost of one occupied $slots-slot server of a group on the reference machine. Null when the
 * occupancy is not usable. $settings needs occupancy_pct (cost_model_effective_values()).
 */
function price_group_formula_cost(array $group, int $slots, array $settings): ?float
{
    $machine = price_group_reference();
    $need = price_group_demand($group, $slots);
    $share = max($need['ram_mb'] / $machine['ram_mb'], $need['cpu'] / $machine['cpu_cores'], $need['disk_gb'] / $machine['disk_gb']);
    // One whole machine is capacity 1, so the cost of this share is the machine cost times the share, spread over the occupancy.
    $cost = cost_model_cost_per_instance($machine['monthly_cost'] * $share, 1, (float)($settings['occupancy_pct'] ?? 0));
    return $cost['status'] === 'ok' ? $cost['cost'] : null;
}

/** The generic monthly price for $slots slots of a group: the formula cost with the target margin. Null when it cannot be worked out. */
function price_group_formula_price(array $group, int $slots, array $settings): ?float
{
    $cost = price_group_formula_cost($group, $slots, $settings);
    if ($cost === null) {
        return null;
    }
    $price = cost_model_price($cost, 0.0, (float)($settings['margin_pct'] ?? 0), 0.0);
    return $price['ok'] ? $price['price'] : null;
}

/** The formula prices of a group for all three methods, rounded to the cent (null when no price can be worked out). */
function price_group_defaults(array $group, array $settings): array
{
    $typical = price_group_formula_price($group, PRICE_GROUP_TYPICAL_SLOTS, $settings);
    $baseSlots = 10;
    $base = price_group_formula_price($group, $baseSlots, $settings);
    $larger = price_group_formula_price($group, $baseSlots + 30, $settings);
    $out = array(
        'per_slot_price' => $typical === null ? null : round($typical / PRICE_GROUP_TYPICAL_SLOTS, 2),
        'base_slots' => $baseSlots,
        'base_price' => $base === null ? null : round($base, 2),
        'extra_price' => ($base === null || $larger === null) ? null : round(($larger - $base) / 30, 2),
    );
    foreach (PRICE_GROUP_TIER_SLOTS as $tier => $slots) {
        $price = price_group_formula_price($group, $slots, $settings);
        $out['tier_' . $tier] = $price === null ? null : round($price, 2);
    }
    return $out;
}

/**
 * The prices a group really uses: the group's own value where it has one, else the formula value.
 * Returns field => array('value' => number|null, 'source' => 'Group override' or 'Formula').
 */
function price_group_effective(array $group, array $settings): array
{
    $formula = price_group_defaults($group, $settings);
    $out = array();
    foreach (price_group_price_fields() as $field => $label) {
        $own = $group[$field] ?? null;
        $hasOwn = $own !== null && $own !== '';
        $out[$field] = array('value' => $hasOwn ? (float)$own : $formula[$field], 'source' => $hasOwn ? 'Group override' : 'Formula');
    }
    return $out;
}

/**
 * A tier's monthly price for an offer whose tier holds $slots slots. When the group has no own tier price the
 * formula is used at that slot count (so a game's fixed costs are kept); an own tier price is scaled by slots.
 */
function price_group_tier_price(array $group, string $tier, int $slots, array $settings): ?float
{
    $own = $group['tier_' . $tier] ?? null;
    if ($own !== null && $own !== '') {
        return round((float)$own * $slots / PRICE_GROUP_TIER_SLOTS[$tier], 2);
    }
    $price = price_group_formula_price($group, $slots, $settings);
    return $price === null ? null : round($price, 2);
}

/** Groups in the order they are tried when classifying: smallest reference demand first. */
function price_group_sorted(array $groups): array
{
    usort($groups, function ($a, $b) {
        return ((int)$a['sort_order'] <=> (int)$b['sort_order']) ?: ((int)$a['group_id'] <=> (int)$b['group_id']);
    });
    return $groups;
}

/**
 * The group for a game's effective demand ($demand: ram_mb, cpu, disk_gb at the typical order).
 * The first group (smallest first) whose reference demand covers all three; the last group when none does.
 * Returns the group row, or null when there are no groups.
 */
function price_group_classify(array $demand, array $groups): ?array
{
    $sorted = price_group_sorted($groups);
    foreach ($sorted as $group) {
        $limit = price_group_demand($group, PRICE_GROUP_TYPICAL_SLOTS);
        if ($demand['ram_mb'] <= $limit['ram_mb'] && $demand['cpu'] <= $limit['cpu'] && $demand['disk_gb'] <= $limit['disk_gb']) {
            return $group;
        }
    }
    return $sorted ? $sorted[count($sorted) - 1] : null;
}

/** A game's effective demand at the typical order, as ram_mb, cpu and disk_gb (from placement_effective_demand()). */
function price_group_demand_of_game(string $gameKey, ?array $manualRow, ?array $generalRow, ?array $measuredRow): array
{
    $demand = placement_effective_demand($gameKey, PRICE_GROUP_TYPICAL_SLOTS, $manualRow, $generalRow, $measuredRow);
    return array(
        'ram_mb' => $demand['ram_bytes'] / 1048576,
        'cpu' => (float)$demand['cpu_cores'],
        'disk_gb' => $demand['disk_bytes'] / 1073741824,
    );
}

/**
 * The group of one game. $assignments is game key => group id (manual assignments).
 * Returns array('group' => row|null, 'manual' => bool). A manual assignment to a group that no longer exists is ignored.
 */
function price_group_for_game(string $gameKey, array $demand, array $groups, array $assignments): array
{
    $wanted = (int)($assignments[$gameKey] ?? 0);
    foreach ($groups as $group) {
        if ($wanted > 0 && (int)$group['group_id'] === $wanted) {
            return array('group' => $group, 'manual' => true);
        }
    }
    return array('group' => price_group_classify($demand, $groups), 'manual' => false);
}

/** Reads and checks one posted group row. Returns array('ok' => bool, 'values' => array, 'error' => text). */
function price_group_read_post(array $post): array
{
    $name = trim((string)($post['name'] ?? ''));
    if ($name === '' || strlen($name) > 60) {
        return array('ok' => false, 'values' => array(), 'error' => 'A group needs a name of up to 60 characters.');
    }
    $values = array('name' => $name);
    $limits = array('ram_base_mb' => 1000000, 'ram_slot_mb' => 100000, 'cpu_base' => 1000, 'cpu_slot' => 1000, 'disk_gb' => 100000);
    foreach ($limits as $field => $max) {
        $raw = trim((string)($post[$field] ?? ''));
        if ($raw === '' || !is_numeric($raw) || (float)$raw < 0 || (float)$raw > $max) {
            return array('ok' => false, 'values' => array(), 'error' => $name . ': ' . $field . ' must be a number from 0 to ' . $max . '.');
        }
        $values[$field] = (float)$raw;
    }
    foreach (array_merge(array('margin_pct' => 100), array_fill_keys(array_keys(price_group_price_fields()), 100000)) as $field => $max) {
        $raw = trim((string)($post[$field] ?? ''));
        if ($raw === '') {
            $values[$field] = null; // empty = inherited
        } elseif (!is_numeric($raw) || (float)$raw < 0 || (float)$raw > $max || ($field === 'margin_pct' && (float)$raw >= 100)) {
            return array('ok' => false, 'values' => array(), 'error' => $name . ': ' . $field . ' must be a number from 0 to ' . ($field === 'margin_pct' ? '99.99' : $max) . ', or empty to inherit.');
        } else {
            $values[$field] = (float)$raw;
        }
    }
    if ($values['base_slots'] !== null) {
        $values['base_slots'] = (int)round($values['base_slots']);
    }
    return array('ok' => true, 'values' => $values, 'error' => '');
}

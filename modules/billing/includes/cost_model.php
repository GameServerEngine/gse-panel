<?php
/*
 * Hosting cost, selling price and gross margin (spec sections 10 and 13). Pure functions: no database, no output.
 * All money is per month. Percent values are plain numbers (67 means 67%).
 * An unknown cost is null. It is never treated as zero.
 *
 * PRIVATE DATA: machine costs, margins and prices versus cost are for administrators only.
 * Never call these functions from a renter page, the storefront or a public export.
 */

/** Built-in defaults for the global financial settings. A null default means "not set". */
function cost_model_defaults(): array
{
    return array(
        'margin_pct' => 67.0,
        'occupancy_pct' => 75.0,
        'currency' => 'USD',
        'fee_pct' => 0.0,
        'fixed_fee' => 0.0,
        'support_allowance' => null,
        'extra_cost' => null,
    );
}

/** Label of each financial setting, in the order the forms show them. */
function cost_model_setting_labels(): array
{
    return array(
        'margin_pct' => 'Target gross margin (%)',
        'occupancy_pct' => 'Commercial occupancy (%)',
        'currency' => 'Currency',
        'fee_pct' => 'Payment processing fee (%)',
        'fixed_fee' => 'Fixed fee per transaction',
        'support_allowance' => 'Support allowance per customer per month',
        'extra_cost' => 'Backup or licensing expense per customer per month',
    );
}

/**
 * Finds the effective value of one setting and where it came from.
 * $layers is a list from the MOST specific to the least specific, for example
 * game-agent, game, pricing group, global. Each layer is array('source' => 'Game', 'values' => array(...)).
 * A missing or null value inherits from the next layer. The last step is the built-in default.
 * Returns array('value' => ..., 'source' => text).
 */
function cost_model_resolve(array $layers, string $field): array
{
    foreach ($layers as $layer) {
        $value = $layer['values'][$field] ?? null;
        if ($value !== null && $value !== '') {
            return array('value' => $value, 'source' => $layer['source']);
        }
    }
    $defaults = cost_model_defaults();
    $value = $defaults[$field] ?? null;
    return array('value' => $value, 'source' => $value === null ? 'Not set' : 'Built-in default');
}

/** The effective value and source of every financial setting. */
function cost_model_resolve_all(array $layers): array
{
    $out = array();
    foreach (cost_model_setting_labels() as $field => $label) {
        $out[$field] = cost_model_resolve($layers, $field);
    }
    return $out;
}

/** Only the values of cost_model_resolve_all(), as a plain array. */
function cost_model_effective_values(array $layers): array
{
    $values = array();
    foreach (cost_model_resolve_all($layers) as $field => $found) {
        $values[$field] = $found['value'];
    }
    return $values;
}

/**
 * Total monthly operating cost of one agent (admin-only).
 * $costs keys: monthly_cost, hardware_cost, licensing_cost, backup_cost, other_cost (null = unknown).
 * The total is unknown (null) while neither the machine or VM cost nor the hardware cost is known.
 * Other known parts are added. An unknown part adds nothing, but never makes the total zero.
 * The machine or VM cost already pays for the hardware under it: enter the allocated hardware cost only for
 * owned hardware, so the same infrastructure is not counted twice.
 */
function cost_model_agent_total(array $costs): ?float
{
    $monthly = $costs['monthly_cost'] ?? null;
    $hardware = $costs['hardware_cost'] ?? null;
    if ($monthly === null && $hardware === null) {
        return null;
    }
    $total = 0.0;
    foreach (array('monthly_cost', 'hardware_cost', 'licensing_cost', 'backup_cost', 'other_cost') as $key) {
        if (($costs[$key] ?? null) !== null) {
            $total += (float)$costs[$key];
        }
    }
    return $total;
}

/**
 * Cost of one OCCUPIED instance = monthly cost / (theoretical capacity x occupancy).
 * Returns array('status' => ok|cost_not_configured|insufficient_capacity|bad_occupancy,
 * 'cost' => float|null, 'occupied' => float|null, 'message' => text).
 */
function cost_model_cost_per_instance(?float $monthlyCost, ?int $capacity, ?float $occupancyPct): array
{
    $result = array('status' => 'ok', 'cost' => null, 'occupied' => null, 'message' => '');
    if ($monthlyCost === null || $monthlyCost < 0) {
        $result['status'] = 'cost_not_configured';
        $result['message'] = 'Cost Not Configured';
    } elseif ($capacity === null || $capacity < 1) {
        $result['status'] = 'insufficient_capacity';
        $result['message'] = 'Incompatible or insufficient capacity';
    } elseif ($occupancyPct === null || $occupancyPct <= 0 || $occupancyPct > 100) {
        $result['status'] = 'bad_occupancy';
        $result['message'] = 'Commercial occupancy must be above 0 and at most 100';
    } else {
        $result['occupied'] = $capacity * $occupancyPct / 100;
        $result['cost'] = $monthlyCost / $result['occupied'];
    }
    return $result;
}

/**
 * Selling price = (cost + fixed fees) / (1 - margin - fee rate). Percents, for example 67 and 2.9.
 * A denominator of zero or less is rejected (no price). Returns array('ok' => bool, 'price' => float|null, 'error' => text).
 */
function cost_model_price(float $cost, float $fixedFees, float $marginPct, float $feePct): array
{
    // Rounded so that 70 + 30 is exactly zero and not a tiny positive float.
    $denominator = round(1 - $marginPct / 100 - $feePct / 100, 9);
    if ($marginPct < 0 || $feePct < 0 || $denominator <= 0) {
        return array('ok' => false, 'price' => null, 'error' => 'Margin plus payment fee must be below 100%');
    }
    return array('ok' => true, 'price' => ($cost + $fixedFees) / $denominator, 'error' => '');
}

/** Markup (percent on cost) that gives a gross margin (percent of price). A 67% margin is a 203% markup. */
function cost_model_markup_pct(float $marginPct): ?float
{
    if ($marginPct < 0 || $marginPct >= 100) {
        return null;
    }
    return $marginPct / (100 - $marginPct) * 100;
}

/** Gross margin (percent of price) of a markup (percent on cost). */
function cost_model_margin_from_markup(float $markupPct): ?float
{
    return $markupPct < 0 ? null : $markupPct / (100 + $markupPct) * 100;
}

/** Fixed monthly extras per customer: fixed transaction fee, support allowance and backup or licensing expense. */
function cost_model_fixed_fees(array $settings): float
{
    return (float)($settings['fixed_fee'] ?? 0) + (float)($settings['support_allowance'] ?? 0) + (float)($settings['extra_cost'] ?? 0);
}

/**
 * The two margins the administrator must not mix up, for one instance sold at $price:
 * infrastructure_margin_pct = (price - infrastructure cost) / price
 * full_margin_pct = the same after the payment fee and the configured extra costs (gross contribution, not net profit).
 * Returns nulls when the price is not above zero.
 */
function cost_model_margins(float $price, float $infrastructureCost, array $settings): array
{
    if ($price <= 0) {
        return array('infrastructure_margin_pct' => null, 'full_margin_pct' => null, 'contribution' => null);
    }
    $fees = $price * (float)($settings['fee_pct'] ?? 0) / 100 + cost_model_fixed_fees($settings);
    $contribution = $price - $infrastructureCost - $fees;
    return array(
        'infrastructure_margin_pct' => ($price - $infrastructureCost) / $price * 100,
        'full_margin_pct' => $contribution / $price * 100,
        'contribution' => $contribution,
    );
}

/**
 * Everything the planner shows for one machine and one game, in one call.
 * $settings is cost_model_effective_values(). $price (optional) is a proposed price, else the suggested one.
 * Returns status, message, cost_per_instance, occupied, suggested_price, price, margins (see cost_model_margins).
 */
function cost_model_summary(?float $monthlyCost, ?int $capacity, array $settings, ?float $price = null): array
{
    $occupancy = isset($settings['occupancy_pct']) ? (float)$settings['occupancy_pct'] : null;
    $per = cost_model_cost_per_instance($monthlyCost, $capacity, $occupancy);
    $out = array('status' => $per['status'], 'message' => $per['message'], 'cost_per_instance' => $per['cost'], 'occupied' => $per['occupied'],
        'suggested_price' => null, 'price' => null, 'margins' => null);
    if ($per['status'] !== 'ok') {
        return $out;
    }
    $suggested = cost_model_price($per['cost'], cost_model_fixed_fees($settings), (float)($settings['margin_pct'] ?? 0), (float)($settings['fee_pct'] ?? 0));
    if ($suggested['ok']) {
        $out['suggested_price'] = $suggested['price'];
    } elseif ($price === null) {
        $out['status'] = 'bad_margin';
        $out['message'] = $suggested['error'];
        return $out;
    }
    $out['price'] = ($price !== null && $price > 0) ? $price : $out['suggested_price'];
    $out['margins'] = cost_model_margins($out['price'], $per['cost'], $settings);
    return $out;
}

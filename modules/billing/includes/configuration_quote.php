<?php
require_once __DIR__ . '/catalog_storefront.php';
require_once __DIR__ . '/placement_store.php';
require_once __DIR__ . '/catalog_os.php';

function storefront_quote(mysqli $db, string $prefix, array $offers, int $slots, array $cities): array
{
    $prices = [];
    $blocked = [];
    $pressure = [];
    $maxSlots = [];
    $locationReasons = [];
    foreach ($offers as $o) {
        $id = (int)$o['offer_id'];
        $tiers = $o['pricing_mode'] === 'tiers' ? catalog_load_tiers_for_offer($db, $prefix, $id) : [];
        $max = storefront_location_max_slots($db, $prefix, $o, $tiers);
        $maxSlots[$id] = $max;
        $min = storefront_min_slots($db, $prefix, $o);
        if ($max < $min || $max === 0) {
            $reason = placement_decision($db, $prefix, $id, max(1, $min))['reason'];
            $blocked[$id] = $reason !== '' ? $reason : 'Unavailable';
            $locationReasons[(int)$o['remote_server_id']] = $blocked[$id];
            $tierKey = '';
            $price = catalog_calculate_price($o, 'monthly', 1, ['slots' => $min, 'tier_key' => $tierKey], $tiers);
            if (!isset($price['error'])) {
                $prices[$id] = ['monthly' => $price['unit_price'], 'tier' => $tierKey, 'host' => (int)$o['remote_server_id'],
                    'min_slots' => $min, 'max_slots' => 0];
            }
            continue;
        }
        $pricedSlots = max($min, min($max, $slots));
        $tierKey = '';
        if ($o['pricing_mode'] === 'tiers') {
            $chosen = $min;
            foreach ($tiers as $t) if ((int)$t['slot_count'] <= $pricedSlots) { $chosen = (int)$t['slot_count']; $tierKey = (string)$t['tier_key']; }
            $pricedSlots = $chosen;
        }
        $price = catalog_calculate_price($o, 'monthly', 1, ['slots'=>$pricedSlots, 'tier_key'=>$tierKey], $tiers);
        if (isset($price['error'])) { $blocked[$id] = $price['error']; continue; }
        $prices[$id] = ['monthly'=>$price['unit_price'], 'tier'=>$tierKey, 'host'=>(int)$o['remote_server_id'], 'min_slots'=>$min, 'max_slots'=>$max];
        $decision = placement_decision($db, $prefix, $id, $max);
        $pressure[$id] = (float)($decision['pressure'] ?? 0);
    }
    $locations = [];
    foreach (storefront_build_location_groups($offers, $cities, $blocked, $pressure) as $group) {
        foreach ($group['cities'] as $city) {
            $offerId = (int)($city['offer']['offer_id'] ?? 0);
            $locations[$city['location_id']] = $offerId;
        }
    }
    $bestId = 0;
    foreach ($offers as $candidate) {
        $candidateId = (int)$candidate['offer_id'];
        $candidateMax = (int)($maxSlots[$candidateId] ?? 0);
        if ($candidateMax < storefront_min_slots_dummy($candidate)) continue;
        if ($bestId === 0 || $candidateMax > $maxSlots[$bestId]
            || ($candidateMax === $maxSlots[$bestId] && ((float)($pressure[$candidateId] ?? 0) < (float)($pressure[$bestId] ?? 0)
                || ((float)($pressure[$candidateId] ?? 0) === (float)($pressure[$bestId] ?? 0) && $candidateId < $bestId)))) {
            $bestId = $candidateId;
        }
    }
    return ['locations'=>$locations, 'prices'=>$prices, 'preview'=>$prices ? min(array_column($prices, 'monthly')) : null,
        'max_slots'=>$maxSlots, 'best_location'=>$bestId, 'best_max'=>$bestId ? (int)$maxSlots[$bestId] : 0,
        'location_reasons'=>$locationReasons];
}

function storefront_min_slots_dummy(array $o): int { return max(1, (int)($o['slot_min_qty'] ?? 1)); }

function storefront_location_max_slots(mysqli $db, string $prefix, array $offer, array $tiers = []): int
{
    $min = storefront_min_slots($db, $prefix, $offer);
    if ($min <= 0) return 0;
    if (($offer['pricing_mode'] ?? '') === 'tiers') {
        $best = 0;
        foreach ($tiers as $tier) {
            $n = (int)$tier['slot_count'];
            if ($n >= $min && $n <= (int)$offer['slot_max_qty'] && placement_decision($db, $prefix, (int)$offer['offer_id'], $n)['reason'] === '') $best = max($best, $n);
        }
        return $best;
    }
    $lo = $min; $hi = (int)$offer['slot_max_qty']; $best = 0;
    if (placement_decision($db, $prefix, (int)$offer['offer_id'], $lo)['reason'] !== '') return 0;
    while ($lo <= $hi) { $mid = (int)floor(($lo + $hi) / 2); if (placement_decision($db, $prefix, (int)$offer['offer_id'], $mid)['reason'] === '') { $best = $mid; $lo = $mid + 1; } else $hi = $mid - 1; }
    return $best;
}

function storefront_min_slots(mysqli $db, string $prefix, array $o): int
{
    if ($o['pricing_mode'] !== 'tiers') return max(1, (int)$o['slot_min_qty']);
    $tiers = catalog_load_tiers_for_offer($db, $prefix, (int)$o['offer_id']);
    return $tiers ? (int)min(array_column($tiers, 'slot_count')) : 0;
}

function storefront_available_variant(mysqli $db, string $prefix, array $ids): ?int
{
    foreach ($ids as $cfg) {
        foreach (catalog_load_offers_for_game($db, $prefix, (int)$cfg) as $o) {
            $slots = storefront_min_slots($db, $prefix, $o);
            if ($slots && placement_evaluate($db, $prefix, (int)$o['offer_id'], $slots) === '') return (int)$cfg;
        }
    }
    return null;
}

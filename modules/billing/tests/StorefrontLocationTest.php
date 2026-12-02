<?php
require_once __DIR__ . '/../includes/storefront_locations.php';

function storefrontExpect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('Expected: ' . $message);
    }
}

$offers = array(
    array('offer_id' => 1, 'city_location_id' => 10, 'remote_server_id' => 101, 'remote_server_name' => 'alpha'),
    array('offer_id' => 2, 'city_location_id' => 10, 'remote_server_id' => 102, 'remote_server_name' => 'beta'),
    array('offer_id' => 3, 'city_location_id' => 0, 'remote_server_id' => 103, 'remote_server_name' => 'loose'),
    array('offer_id' => 4, 'city_location_id' => 99, 'remote_server_id' => 104, 'remote_server_name' => 'hidden-city'),
    array('offer_id' => 5, 'city_location_id' => 12, 'remote_server_id' => 105, 'remote_server_name' => 'gamma'),
);
$cities = array(
    array('location_id' => 10, 'name' => 'Columbus', 'region_name' => 'Ohio'),
    array('location_id' => 11, 'name' => 'Dayton', 'region_name' => 'Ohio'),
    array('location_id' => 12, 'name' => 'Boise', 'region_name' => 'Idaho'),
);

// --- basic grouping: cities without an offer are not sold there, not "unavailable" ---
$groups = storefront_build_location_groups($offers, $cities);
$byRegion = array();
$allOfferIds = array();
foreach ($groups as $group) {
    $byRegion[$group['region']] = $group['cities'];
    foreach ($group['cities'] as $entry) {
        if ($entry['offer'] !== null) {
            $allOfferIds[] = $entry['offer']['offer_id'];
        }
    }
}
storefrontExpect(count($groups) === 3, 'Ohio, Idaho and Other servers groups');
storefrontExpect(count($byRegion['Ohio']) === 2, 'Ohio lists two cities');
storefrontExpect($byRegion['Ohio'][0]['offer']['offer_id'] === 1, 'Columbus places on its first machine');
storefrontExpect($byRegion['Ohio'][0]['state'] === 'available', 'Columbus is available');
storefrontExpect($byRegion['Ohio'][1]['offer'] === null && $byRegion['Ohio'][1]['state'] === 'not_sold', 'Dayton has no offer for this game, so it is not sold there');
storefrontExpect($byRegion['Idaho'][0]['offer']['offer_id'] === 5, 'Boise places on its machine');
storefrontExpect($byRegion['Other servers'][0]['offer']['offer_id'] === 3, 'machine without a city goes to Other servers');
storefrontExpect(!in_array(4, $allOfferIds, true), 'machine in an unknown city is hidden');
storefrontExpect(storefront_place_offer(array()) === null, 'empty city has no placement');

// --- a switched-off city is shown as disabled, even though the game is sold there ---
$off = $cities;
$off[0]['enabled'] = 0;
$groups = storefront_build_location_groups($offers, $off);
$columbus = $groups[0]['cities'][0];
storefrontExpect($columbus['state'] === 'disabled' && $columbus['offer'] === null, 'a disabled city is listed as disabled with no offer');
storefrontExpect($columbus['reason'] !== '', 'a disabled city has a reason');

// --- a switched-off region disables its cities ---
$regionOff = $cities;
$regionOff[2]['region_enabled'] = 0;
$groups = storefront_build_location_groups($offers, $regionOff);
$idaho = null;
foreach ($groups as $g) { if ($g['region'] === 'Idaho') { $idaho = $g['cities'][0]; } }
storefrontExpect($idaho['state'] === 'disabled', 'a disabled region disables its cities');

// --- capacity: blocked machines are skipped, and a city with none left is out of capacity ---
$blocked = storefront_blocked_offers($offers, array(101 => 'No spare capacity (ram use is over 70%)'));
storefrontExpect($blocked === array(1 => 'No spare capacity (ram use is over 70%)'), 'blocked offers are keyed by offer id');
$groups = storefront_build_location_groups($offers, $cities, $blocked);
storefrontExpect($groups[0]['cities'][0]['offer']['offer_id'] === 2, 'Columbus falls back to its second machine');
$blocked = storefront_blocked_offers($offers, array(101 => 'full', 102 => 'not responding'));
$groups = storefront_build_location_groups($offers, $cities, $blocked);
storefrontExpect($groups[0]['cities'][0]['state'] === 'no_capacity' && $groups[0]['cities'][0]['offer'] === null, 'Columbus is out of capacity when every machine is blocked');
storefrontExpect($groups[0]['cities'][0]['reason'] === 'full', 'the first reason is kept');

// --- the machine rule (the machine-only part of the one allocation decision) ---
$now = 1000000;
$GB = 1073741824;
$headroom = array('ram' => 70, 'disk' => 85);
$fresh = array('install_enabled' => 1, 'sampled_at' => $now - 60, 'is_up' => 1, 'cores' => 8, 'cpu_pct' => '10.00',
    'mem_total_b' => 16 * $GB, 'mem_used_b' => 8 * $GB, 'disk_total_b' => 500 * $GB, 'disk_used_b' => 200 * $GB);
storefrontExpect(storefront_agent_unavailable_reason($fresh, $headroom, $now) === '', 'a healthy machine is available');
storefrontExpect(storefront_agent_unavailable_reason(array('install_enabled' => 0) + $fresh, $headroom, $now) !== '', 'installs off blocks');
storefrontExpect(storefront_agent_unavailable_reason(array('mem_used_b' => (int)(11.3 * $GB)) + $fresh, $headroom, $now) !== '', 'ram over headroom blocks');
storefrontExpect(storefront_agent_unavailable_reason(array('mem_used_b' => (int)(11.2 * $GB)) + $fresh, $headroom, $now) === '', 'at headroom is allowed');
storefrontExpect(storefront_agent_unavailable_reason(array('disk_used_b' => 450 * $GB) + $fresh, $headroom, $now) !== '', 'disk over headroom blocks');
storefrontExpect(storefront_agent_unavailable_reason(array('is_up' => 0) + $fresh, $headroom, $now) === 'The machine is not answering', 'a fresh sample with is_up=0 is not answering');
storefrontExpect(storefront_agent_unavailable_reason(array('sampled_at' => $now - 1801) + $fresh, $headroom, $now) === 'The machine has not reported recently', 'a sample older than 30 minutes is stale');
storefrontExpect(storefront_agent_unavailable_reason(array('sampled_at' => $now - 1700) + $fresh, $headroom, $now) === '', 'a sample under 30 minutes old counts');
storefrontExpect(storefront_agent_unavailable_reason(array('sampled_at' => null) + $fresh, $headroom, $now) === 'No reading of the machine yet', 'no sample is its own reason');
storefrontExpect(storefront_agent_unavailable_reason(array('disk_total_b' => 0, 'disk_used_b' => 0) + $fresh, $headroom, $now) === 'The machine did not report its disk size', 'disk 0 of 0 is not unlimited disk');
storefrontExpect(storefront_agent_unavailable_reason(array('mem_total_b' => null) + $fresh, $headroom, $now) !== '', 'a missing RAM total blocks');
storefrontExpect(storefront_agent_unavailable_reason(array('cpu_pct' => '99.50') + $fresh, $headroom, $now) === '', 'a busy CPU never blocks: only RAM and disk decide');
storefrontExpect(storefront_agent_unavailable_reason(array('cpu_pct' => '', 'cores' => null) + $fresh, $headroom, $now) === '', 'an unknown CPU never blocks');

// --- the order page lists only locations where the game has a server (the offers it gets already match the game's OS) ---
$groups = storefront_visible_location_groups(storefront_build_location_groups($offers, $cities));
$names = array();
foreach ($groups as $group) {
    foreach ($group['cities'] as $city) {
        $names[] = $city['name'];
    }
}
storefrontExpect($names === array('Columbus', 'Boise', 'Other servers'), 'a city without a server for the game is not listed, and neither is an empty region');
$allOut = storefront_visible_location_groups(storefront_build_location_groups(array(), $cities));
storefrontExpect($allOut === array(), 'with no matching server anywhere no location is listed');
$full = storefront_visible_location_groups(storefront_build_location_groups($offers, $cities, storefront_blocked_offers($offers, array(105 => 'not enough RAM left'))));
$boise = null;
foreach ($full as $group) {
    foreach ($group['cities'] as $city) {
        if ($city['name'] === 'Boise') {
            $boise = $city;
        }
    }
}
storefrontExpect($boise !== null && $boise['state'] === 'no_capacity' && $boise['offer'] === null, 'a location whose matching server lacks RAM or disk is still listed, as unavailable');

echo 'StorefrontLocationTest passed' . PHP_EOL;

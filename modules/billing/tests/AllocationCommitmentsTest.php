<?php
// Customer commitments and host choice (spec sections 15 and 16; acceptance tests 27, 28, 30, 31 and 39).
// Plain logic, no database. Run:  php modules/billing/tests/AllocationCommitmentsTest.php

require_once __DIR__ . '/../includes/placement_estimate.php';
require_once __DIR__ . '/../includes/storefront_locations.php';

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    if (!$ok) {
        $failures++;
        echo 'FAIL: ' . $what . "\n";
    }
}

$GB = 1073741824;
$now = 1800000000;
$limits = array('cpu' => 70, 'ram' => 85, 'disk' => 85);
// A 20 GB machine with 9.8 GB in use, 8 cores at 10 percent, a 500 GB disk with 100 GB used.
function make_sample(int $now, float $ramUsedGb = 9.8, float $diskUsedGb = 100): array
{
    $gb = 1073741824;
    return array('sampled_at' => $now - 60, 'is_up' => 1, 'cores' => 8, 'cpu_pct' => 10,
        'mem_total_b' => 20 * $gb, 'mem_used_b' => (int)($ramUsedGb * $gb), 'disk_total_b' => 500 * $gb, 'disk_used_b' => (int)($diskUsedGb * $gb));
}
$none = array('ram_bytes' => 0, 'disk_bytes' => 0, 'cpu_cores' => 0);
$small = array('ram_bytes' => 2 * $GB, 'disk_bytes' => 10 * $GB, 'staging_bytes' => 0, 'cpu_cores' => 1.0, 'source' => 'manual');

// --- Test 27: commitments are counted once ---
// A stopped server needs its whole RAM and CPU. Its disk is already in the report, so disk stays 0.
$stopped = placement_customer_commitments(array(
    array('running' => false, 'demand' => array('ram_bytes' => 4 * $GB, 'cpu_cores' => 2.0)),
));
check($stopped['ram_bytes'] == 4 * $GB && $stopped['cpu_cores'] == 2.0 && $stopped['disk_bytes'] == 0, 'a stopped server needs its full RAM and CPU, no extra disk');

// A running server that already uses all it may need adds nothing (the report has it).
$full = placement_customer_commitments(array(
    array('running' => true, 'ram_bytes' => 4 * $GB, 'cpu_cores' => 2.0, 'demand' => array('ram_bytes' => 4 * $GB, 'cpu_cores' => 2.0)),
));
check($full['ram_bytes'] == 0 && $full['cpu_cores'] == 0, 'a running server is not counted twice');

// A running server using 3 of 4 GB can still grow by 1 GB; using more than its estimate never counts negative.
$grow = placement_customer_commitments(array(
    array('running' => true, 'ram_bytes' => 3 * $GB, 'cpu_cores' => 0.5, 'demand' => array('ram_bytes' => 4 * $GB, 'cpu_cores' => 2.0)),
    array('running' => true, 'ram_bytes' => 9 * $GB, 'cpu_cores' => 5.0, 'demand' => array('ram_bytes' => 4 * $GB, 'cpu_cores' => 2.0)),
));
check($grow['ram_bytes'] == 1 * $GB && abs($grow['cpu_cores'] - 1.5) < 0.0001, 'a running server adds only its growth room');
check(placement_customer_commitments(array()) == $none + array(), 'no customer servers means no commitment');

// The commitment changes the decision: 10.2 GB are free up to the 85 percent allowance (17 GB minus 9.8 GB = 7.2 GB).
$withoutCommit = placement_allocation_decide(make_sample($now), $small, $none, $limits, $now);
check($withoutCommit['allowed'], 'a small game fits an empty machine');
$bigStopped = array('ram_bytes' => 6 * $GB, 'disk_bytes' => 0, 'cpu_cores' => 1.0);
$withCommit = placement_allocation_decide(make_sample($now), $small, $none, $limits, $now, $bigStopped);
check(!$withCommit['allowed'] && in_array('ram_limit', $withCommit['reason_codes'], true), 'stopped customer servers can use up the RAM allowance');
check($withCommit['committed']['ram_bytes'] == 6 * $GB, 'the decision reports the commitment');
check($withCommit['reserved']['ram_bytes'] == 0, 'the commitment is not mixed into reservations');

// --- Test 28: reservations stop a second order from taking the same room ---
$demandA = array('ram_bytes' => 3 * $GB, 'disk_bytes' => 10 * $GB, 'staging_bytes' => 0, 'cpu_cores' => 1.0, 'source' => 'manual');
$first = placement_allocation_decide(make_sample($now), $demandA, $none, $limits, $now);
check($first['allowed'], 'first order fits');
$held = array('ram_bytes' => 3 * $GB, 'disk_bytes' => 10 * $GB, 'cpu_cores' => 1.0);
$second = placement_allocation_decide(make_sample($now), $demandA, $held, $limits, $now);
check($second['allowed'], 'second order fits beside the first (15.8 GB of 17 allowed)') ;
$held2 = array('ram_bytes' => 6 * $GB, 'disk_bytes' => 20 * $GB, 'cpu_cores' => 2.0);
$third = placement_allocation_decide(make_sample($now), $demandA, $held2, $limits, $now);
check(!$third['allowed'], 'a third order is refused once earlier reservations use the room');

// --- Test 30: a location stays available when one machine passes ---
$offers = array(array('offer_id' => 11, 'remote_server_id' => 1), array('offer_id' => 12, 'remote_server_id' => 2));
$state = storefront_location_state($offers, true, array(11 => 'not enough RAM left'));
check($state['state'] === 'available' && (int)$state['offer']['offer_id'] === 12, 'one full machine does not close the location');
$state = storefront_location_state($offers, true, array(11 => 'not enough RAM left', 12 => 'the machine is not answering'));
check($state['state'] === 'no_capacity', 'the location closes only when every machine refuses');

// --- Section 15: lowest pressure wins, ties go to the lowest offer id, other locations are never mixed in ---
$quiet = placement_allocation_decide(make_sample($now, 4.0), $small, $none, $limits, $now);
$busy = placement_allocation_decide(make_sample($now, 12.0), $small, $none, $limits, $now);
check($quiet['pressure'] !== null && $quiet['pressure'] < $busy['pressure'], 'a busier machine has higher pressure');
$pressure = array(11 => $busy['pressure'], 12 => $quiet['pressure']);
$picked = storefront_place_offer($offers, $pressure);
check((int)$picked['offer_id'] === 12, 'the machine with the lowest pressure is chosen');
$tie = storefront_place_offer(array($offers[1], $offers[0]), array(11 => 0.5, 12 => 0.5));
check((int)$tie['offer_id'] === 11, 'equal pressure goes to the lowest offer id');
check(storefront_place_offer($offers) !== null && (int)storefront_place_offer($offers)['offer_id'] === 11, 'no pressure known still gives a stable choice');
// The most constrained resource sets the pressure: a machine short of disk is pressured even with idle RAM.
$diskTight = placement_allocation_decide(make_sample($now, 4.0, 400), $small, $none, $limits, $now);
check($diskTight['pressure'] > $quiet['pressure'] && $diskTight['projected_pct']['disk'] > $diskTight['projected_pct']['ram'], 'pressure follows the most constrained resource');
// Another location is never searched: the picker only sees the offers it is handed (one city).
$city = storefront_build_location_groups(
    array(array('offer_id' => 11, 'city_location_id' => 1), array('offer_id' => 12, 'city_location_id' => 1), array('offer_id' => 13, 'city_location_id' => 2)),
    array(array('location_id' => 1, 'name' => 'Dallas', 'region_name' => 'Texas'), array('location_id' => 2, 'name' => 'Newark', 'region_name' => 'NJ')),
    array(11 => 'full', 12 => 'full'), array());
check($city[0]['cities'][0]['state'] === 'no_capacity', 'a full city is not moved to another location');

// --- Test 31: every caller reads the same decision (unknown disk never passes, as on the dashboard) ---
$noDisk = make_sample($now);
$noDisk['disk_total_b'] = 0;
$d = placement_allocation_decide($noDisk, $small, $none, $limits, $now);
check(!$d['allowed'] && in_array('disk_unknown', $d['reason_codes'], true), 'missing disk size never counts as unlimited');
check(storefront_agent_unavailable_reason(array_merge($noDisk, array('install_enabled' => 1)), $limits, $now) !== '', 'the storefront machine check refuses the same machine');

// --- Test 39: the smallest order decides general availability; bigger orders are judged on their own ---
$oneSlot = placement_effective_demand('dayz', 1);
$manySlots = placement_effective_demand('dayz', 120);
$smallDecision = placement_allocation_decide(make_sample($now), $oneSlot, $none, $limits, $now);
$bigDecision = placement_allocation_decide(make_sample($now), $manySlots, $none, $limits, $now);
check($smallDecision['allowed'], 'the minimum order is available');
check(!$bigDecision['allowed'] && in_array('ram_limit', $bigDecision['reason_codes'], true), 'a large order is refused for its own size');
check($smallDecision['allowed'], 'a large order being refused leaves the minimum order available');

echo $failures === 0 ? "OK\n" : $failures . " failure(s)\n";
exit($failures === 0 ? 0 : 1);

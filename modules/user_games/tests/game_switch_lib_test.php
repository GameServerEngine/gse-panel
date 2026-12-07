<?php
// Run with: php modules/user_games/tests/game_switch_lib_test.php
require_once __DIR__ . '/../game_switch_lib.php';

$failures = 0;
function check($label, $actual, $expected, &$failures)
{
    if ($actual === $expected) { echo "ok   $label\n"; return; }
    $failures++;
    echo "FAIL $label: expected " . var_export($expected, TRUE) . ' got ' . var_export($actual, TRUE) . "\n";
}

$now = 1000000;
$day = 86400;
check('same price keeps the end', game_switch_new_end_ts($now, $now + 30 * $day, 1.0, 1.0), $now + 30 * $day, $failures);
check('double price halves the days', game_switch_new_end_ts($now, $now + 30 * $day, 1.0, 2.0), $now + 15 * $day, $failures);
check('half price doubles the days', game_switch_new_end_ts($now, $now + 30 * $day, 0.5, 0.25), $now + 60 * $day, $failures);
check('10 days 0.40 -> 0.25', game_switch_new_end_ts($now, $now + 10 * $day, 0.4, 0.25), $now + 16 * $day, $failures);
check('free old order keeps the end', game_switch_new_end_ts($now, $now + 5 * $day, 0.0, 2.0), $now + 5 * $day, $failures);
check('free new game keeps the end', game_switch_new_end_ts($now, $now + 5 * $day, 2.0, 0.0), $now + 5 * $day, $failures);
check('expired term unchanged', game_switch_new_end_ts($now, $now - 10, 1.0, 2.0), $now - 10, $failures);

$gb = 1048576;
check('admin requirement used', game_switch_needed_kb(10, 2, 999999999999), (int)ceil((12 * 1.2 + 5) * $gb), $failures);
check('measured size used', game_switch_needed_kb(NULL, NULL, 10 * 1073741824), (int)ceil((10 * 1.2 + 5) * $gb), $failures);
check('default size used', game_switch_needed_kb(0, 0, 0), (int)ceil((20 * 1.2 + 5) * $gb), $failures);

check('no recent switch', game_switch_customer_wait(array(), $now), 0, $failures);
check('switch 1 hour ago waits 23 hours', game_switch_customer_wait(array($now - 3600), $now), 82800, $failures);
check('switch 25 hours ago allowed', game_switch_customer_wait(array($now - 90000), $now), 0, $failures);

check('slots clamped up', game_switch_clamp_slots(2, 4, 32), 4, $failures);
check('slots clamped down', game_switch_clamp_slots(64, 4, 32), 32, $failures);
check('slots kept', game_switch_clamp_slots(12, 1, 32), 12, $failures);

check('period monthly', game_switch_catalog_period('month'), 'monthly', $failures);
check('period daily', game_switch_catalog_period('daily'), 'daily', $failures);
check('period yearly', game_switch_catalog_period('year'), 'yearly', $failures);

check('span days', game_switch_span_text(3 * $day + 4 * 3600), '3 days 4 hours', $failures);
check('span hours', game_switch_span_text(5 * 3600), '5 hours', $failures);
check('span negative', game_switch_span_text(-2 * $day), '-2 days', $failures);

echo $failures ? "\n$failures FAILED\n" : "\nall passed\n";
exit($failures ? 1 : 0);

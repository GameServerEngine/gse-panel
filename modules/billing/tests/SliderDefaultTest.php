<?php
// The order page slider starts at half of the largest size (storefront_default_slots).
// Run: php modules/billing/tests/SliderDefaultTest.php
require_once __DIR__ . '/../includes/catalog_storefront.php';

$cases = array(
    array(5, 64, 32, 'half of 64'),
    array(1, 100, 50, 'half of 100'),
    array(1, 15, 8, 'half of 15 rounds up'),
    array(40, 64, 40, 'never below the smallest size'),
    array(10, 10, 10, 'one size only'),
    array(1, 1, 1, 'single slot'),
);
$failed = 0;
foreach ($cases as list($min, $max, $want, $label)) {
    $got = storefront_default_slots($min, $max);
    if ($got !== $want) {
        echo "FAIL $label: min $min max $max gave $got, wanted $want\n";
        $failed++;
    }
}
if ($failed > 0) {
    exit(1);
}
echo "SliderDefaultTest passed\n";

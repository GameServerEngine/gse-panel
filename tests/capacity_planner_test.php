<?php
// The Resource Planner capacity page: output of the basic result and the comparison table. No database.
//   php tests/capacity_planner_test.php   (run from the panel root: the page uses paths relative to it)
chdir(dirname(__DIR__));
require_once 'modules/administration/resource_planner.php';

function plan_check($ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: $label\n");
        exit(1);
    }
    echo "PASS: $label\n";
}

$fixture = json_decode(file_get_contents('tests/fixtures/capacity_cases.json'), true);
$input = $fixture['cases'][16]['input']; // the money case
$result = capacity_theoretical($input);

ob_start();
planner_cap_render_basic('Test machine', $result, array('count' => 3, 'limiting' => 'ram', 'reason' => 'not enough RAM left', 'stopped_at_cap' => false));
$html = ob_get_clean();
foreach (array('Estimated game instance capacity', 'Limiting resource', 'Per-instance requirements', 'Monthly cost per occupied instance',
    'Suggested monthly selling price', 'Expected revenue per month', 'Estimated gross contribution', 'Estimated gross margin', 'Data confidence',
    'Current additional capacity') as $label) {
    plan_check(strpos($html, $label) !== false, "basic output shows: $label");
}
plan_check(strpos($html, 'cost not configured') === false, 'with a cost there is no "cost not configured"');

unset($input['money']['monthly_cost']);
ob_start();
planner_cap_render_basic('No cost', capacity_theoretical($input), null);
$html = ob_get_clean();
plan_check(substr_count($html, 'cost not configured') === 5, 'without a cost the five money lines read "cost not configured"');
plan_check(strpos($html, 'Current additional capacity') === false, 'a custom machine shows no current additional capacity');

$cases = array_values(array_filter($fixture['cases'], function ($c) { return strpos($c['name'], 'incompatible') === 0; }));
ob_start();
planner_cap_render_basic('Wrong OS', capacity_theoretical($cases[0]['input']), null);
$html = ob_get_clean();
plan_check(strpos($html, 'Incompatible hardware') !== false && strpos($html, 'does not run on') !== false, 'an incompatible machine says why');
plan_check(planner_cap_agent_cost(5) === null, 'the cost hook returns null until phase 4');
echo "All planner page tests passed.\n";

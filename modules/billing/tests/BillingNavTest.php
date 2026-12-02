<?php
require_once dirname(__DIR__) . '/includes/billing_nav.php';
require_once dirname(__DIR__) . '/includes/setup_wizard.php';

$fail = 0;
function nav_check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $label . "\n";
    if (!$ok) { $fail++; }
}

$groups = billing_admin_groups();
nav_check('there are five groups', count($groups) === 5);

// Every tab key of the old single row of eleven tabs still opens something.
$old = array('invoices', 'orders', 'payments', 'cancellations', 'game_catalog', 'locations', 'order_options',
             'website', 'services', 'coupons', 'config');
$missing = array();
foreach ($old as $key) {
    if (billing_admin_find($key) === null) { $missing[] = $key; }
}
nav_check('every old tab key still resolves', $missing === array());

$seen = array();
$dupes = 0;
$missingFiles = array();
foreach ($groups as $group) {
    nav_check('group ' . $group['label'] . ' has at most five visible sub-tabs',
        count(array_filter($group['tabs'], function ($t) { return empty($t[2]); })) <= 5);
    foreach ($group['tabs'] as $key => $tab) {
        if (isset($seen[$key])) { $dupes++; }
        $seen[$key] = true;
        if (!is_file(dirname(__DIR__) . '/' . $tab[1])) { $missingFiles[] = $tab[1]; }
    }
}
nav_check('no sub-tab key is used twice', $dupes === 0);
nav_check('every sub-tab file exists', $missingFiles === array());
nav_check('the catalog opens on the price grid', billing_admin_default_section('billing') === 'game_catalog');
nav_check('billing_operations still opens Invoices', billing_admin_default_section('billing_operations') === 'invoices');
nav_check('billing_setup still opens the payment gateways', billing_admin_default_section('billing_setup') === 'config');
nav_check('an unknown key does not resolve', billing_admin_find('nonsense') === null);
nav_check('the setup wizard is hidden from the sub-tab row', billing_admin_find('setup')['hidden'] === true);

$none = array('agents' => 0, 'agents_classified' => 0, 'games_classified' => 0, 'offers_enabled' => 0);
nav_check('nothing configured: no step is done', setup_wizard_steps($none) === array('classes' => false, 'prices' => false));
$part = array('agents' => 3, 'agents_classified' => 2, 'games_classified' => 5, 'offers_enabled' => 4);
nav_check('one agent still unclassified: classes not done, prices done', setup_wizard_steps($part) === array('classes' => false, 'prices' => true));
$all = array('agents' => 3, 'agents_classified' => 3, 'games_classified' => 5, 'offers_enabled' => 4);
nav_check('all agents classified and a game classified: classes done', setup_wizard_steps($all)['classes'] === true);
nav_check('all agents classified but no game classified: classes not done',
    setup_wizard_steps(array('agents' => 2, 'agents_classified' => 2, 'games_classified' => 0, 'offers_enabled' => 1))['classes'] === false);

nav_check('Services is a hidden tab under Extras', billing_admin_find('services')['hidden'] === true && billing_admin_find('services')['parent'] === 'order_options');
nav_check('Extras and Services share one page', billing_admin_find('services')['file'] === 'admin_extras.php' && billing_admin_find('order_options')['file'] === 'admin_extras.php');

echo $fail ? "Billing navigation tests FAILED.\n" : "All billing navigation tests passed.\n";
exit($fail ? 1 : 0);

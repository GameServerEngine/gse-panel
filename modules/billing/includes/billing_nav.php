<?php
/**
 * Layout of the Billing administration page: five groups, each with sub-tabs.
 *
 * panel_admin.php draws the navigation from this list. Every sub-tab key is also the value of &s= in the
 * address, and the keys are the ones the old single row of tabs used, so saved links keep working.
 * A tab marked hidden is reached by a link of its own and is not shown in the sub-tab row. A hidden tab may name a
 * parent tab, which is the one shown as active while the hidden tab is open.
 */
if (!function_exists('billing_admin_groups')) {
    function billing_admin_groups(): array
    {
        return array(
            'money' => array('label' => 'Money', 'tabs' => array(
                'invoices' => array('Invoices', 'admin_invoices.php'),
                'orders' => array('Orders', 'admin_orders.php'),
                'payments' => array('Payments', 'admin_payments.php'),
                'cancellations' => array('Cancellations', 'admin_cancellations.php'),
                'coupons' => array('Coupons', 'admin_coupons.php'),
            )),
            'catalog' => array('label' => 'Catalog', 'tabs' => array(
                'game_catalog' => array('Price grid', 'admin_catalog.php'),
                'pricing_groups' => array('Pricing groups', 'admin_catalog.php'),
                'order_options' => array('Extras', 'admin_extras.php'),
                'services' => array('Services', 'admin_extras.php', true, 'order_options'),
            )),
            'hardware' => array('label' => 'Hardware', 'tabs' => array(
                'hw_classes' => array('Agent and game classes', 'admin_catalog.php'),
                'allocation' => array('Allocation review', 'admin_catalog.php'),
                'costs' => array('Costs', 'admin_catalog.php'),
                'setup' => array('Setup wizard', 'admin_catalog.php', true),
                'game_tests' => array('Game tests', 'admin_gametests.php'),
            )),
            'storefront' => array('label' => 'Storefront', 'tabs' => array(
                'locations' => array('Locations', 'admin_locations.php'),
                'collections' => array('Collections', 'admin_collections.php'),
                'website' => array('Website', 'admin_website.php'),
            )),
            'settings' => array('label' => 'Settings', 'tabs' => array(
                'config' => array('Payment gateways', 'admin_config.php'),
                'config_schedule' => array('Billing schedule', 'admin_config.php'),
                'config_refunds' => array('Refund policies', 'admin_config.php'),
                'config_protection' => array('Order protection', 'admin_config.php'),
                'config_diagnostics' => array('Diagnostics', 'admin_config.php'),
            )),
        );
    }
}

if (!function_exists('billing_admin_find')) {
    /** The group, label, file and hidden flag of a sub-tab key, or null when the key is unknown. */
    function billing_admin_find(string $key): ?array
    {
        foreach (billing_admin_groups() as $groupKey => $group) {
            if (isset($group['tabs'][$key])) {
                $tab = $group['tabs'][$key];
                return array('group' => $groupKey, 'label' => $tab[0], 'file' => $tab[1], 'hidden' => !empty($tab[2]),
                    'parent' => (string)($tab[3] ?? ''));
            }
        }
        return null;
    }
}

if (!function_exists('billing_admin_default_section')) {
    /** The sub-tab shown when the address has no &s=. The two older page keys keep their old landing tab. */
    function billing_admin_default_section(string $page): string
    {
        if ($page === 'billing_operations') {
            return 'invoices';
        }
        return $page === 'billing_setup' ? 'config' : 'game_catalog';
    }
}

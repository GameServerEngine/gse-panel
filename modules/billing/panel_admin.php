<?php
/**
 * Panel dispatcher for the Billing administration page (Administration > Billing).
 *
 * Five groups, each with its own sub-tabs (layout in includes/billing_nav.php):
 *   Money      Invoices, Orders, Payments, Cancellations, Coupons
 *   Catalog    Price grid, Pricing groups, Extras (one-time order options and Services)
 *   Hardware   Agent and game classes, Allocation review, Costs (and the one-time Setup wizard)
 *   Storefront Locations, Website
 *   Settings   Payment gateways, Billing schedule, Refund policies, Diagnostics
 * The sub-tab is chosen with &s=<key>. The Catalog price grid opens first. The older page keys billing_setup and
 * billing_operations still open this page (on Payment gateways and Invoices) so saved links keep working.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/billing_nav.php';
require_once __DIR__ . '/includes/setup_wizard.php';

if (!function_exists('exec_module')) {
    function exec_module(): void
    {
        $groups = billing_admin_groups();

        $page = (string)($_GET['p'] ?? '');
        if (!in_array($page, array('billing', 'billing_setup', 'billing_operations'), true)) {
            echo '<div class="failure">Invalid billing admin page.</div>';
            return;
        }

        $selected = (string)($_GET['s'] ?? '');
        $section = $selected !== '' ? $selected : billing_admin_default_section($page);
        $found = billing_admin_find($section);

        // The setup wizard link shows only until its steps are done; Hardware > Agent and game classes always links to it.
        $wizardOpen = false;
        try {
            global $table_prefix;
            $wizardDb = function_exists('billing_get_db') ? billing_get_db() : null;
            if ($wizardDb instanceof mysqli) {
                $wizardSteps = setup_wizard_steps(setup_wizard_counts($wizardDb, (string)($table_prefix ?? '')));
                $wizardOpen = in_array(false, $wizardSteps, true);
            }
        } catch (Throwable $e) {
            $wizardOpen = false;
        }

        $link = function (string $key): string {
            return 'home.php?m=billing&amp;p=billing&amp;s=' . rawurlencode($key);
        };

        echo '<style>'
            . '.billing-admin-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 10px}'
            . '.billing-admin-subtabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 18px;padding-left:4px}'
            . '.billing-admin-tab{display:inline-block;padding:8px 16px;border:1px solid #3a5a7a;border-radius:6px;background:transparent;color:#cfe3f5;text-decoration:none}'
            . '.billing-admin-subtab{display:inline-block;padding:4px 12px;border:1px solid transparent;border-bottom:2px solid #3a5a7a;color:#cfe3f5;text-decoration:none}'
            . '.billing-admin-tab:hover,.billing-admin-subtab:hover{background:#243a52}'
            . '.billing-admin-tab.is-active{background:#1f6fc2;border-color:#1f6fc2;color:#fff}'
            . '.billing-admin-subtab.is-active{border-bottom-color:#1f6fc2;color:#fff;font-weight:600}'
            . '.billing-admin-setup{margin-left:auto;border-color:#c9a227}'
            . '</style>';

        echo '<nav class="billing-admin-tabs" aria-label="Billing administration">';
        foreach ($groups as $groupKey => $group) {
            $firstKey = '';
            foreach ($group['tabs'] as $tabKey => $tab) {
                if (empty($tab[2])) {
                    $firstKey = $tabKey;
                    break;
                }
            }
            $isActive = $found !== null && $found['group'] === $groupKey;
            echo '<a class="billing-admin-tab' . ($isActive ? ' is-active' : '') . '"'
                . ($isActive ? ' aria-current="page"' : '')
                . ' href="' . $link($firstKey) . '">' . htmlspecialchars($group['label'], ENT_QUOTES, 'UTF-8') . '</a>';
        }
        if ($wizardOpen) {
            echo '<a class="billing-admin-tab billing-admin-setup' . ($section === 'setup' ? ' is-active' : '') . '" href="'
                . $link('setup') . '">Setup wizard</a>';
        }
        echo '</nav>';

        if ($found !== null) {
            $activeKey = $found['parent'] !== '' ? $found['parent'] : $section;
            echo '<nav class="billing-admin-subtabs" aria-label="' . htmlspecialchars($groups[$found['group']]['label'], ENT_QUOTES, 'UTF-8') . '">';
            foreach ($groups[$found['group']]['tabs'] as $tabKey => $tab) {
                if (!empty($tab[2])) {
                    continue;
                }
                $isActive = $tabKey === $activeKey;
                echo '<a class="billing-admin-subtab' . ($isActive ? ' is-active' : '') . '"'
                    . ($isActive ? ' aria-current="page"' : '')
                    . ' href="' . $link($tabKey) . '">' . htmlspecialchars($tab[0], ENT_QUOTES, 'UTF-8') . '</a>';
            }
            echo '</nav>';
        }

        if ($found === null) {
            echo '<div class="failure">Unknown billing admin section.</div>';
            return;
        }

        $file = $found['file'];
        include __DIR__ . '/' . $file;

        if ($file === 'admin_orders.php' && function_exists('billing_admin_orders_exec')) {
            billing_admin_orders_exec();
        }
        if ($file === 'admin_catalog.php') {
            billing_admin_catalog_render();
        }
    }
}

<?php
/*
 * The Game Catalog bulk bar: administrator and CSRF checks come before any bulk action, and the server works out
 * the scope itself. Source checks only (no database).
 * Run: php modules/billing/tests/BulkSecurityTest.php
 */
$failures = 0;
function bs_check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

$page = (string)file_get_contents(__DIR__ . '/../admin_catalog.php');
$post = (string)file_get_contents(__DIR__ . '/../includes/bulk_post.php');
$store = (string)file_get_contents(__DIR__ . '/../includes/bulk_actions_store.php');

// administrator check comes before the post handler
$adminCheck = strpos($page, "strtolower((string)(\$_SESSION['users_role'] ?? '')) !== 'admin'");
$handlerCall = strpos($page, 'cat_handle_post($db, $prefix);');
bs_check($adminCheck !== false && $handlerCall !== false && $adminCheck < $handlerCall, 'the administrator check comes before any post is handled');

// CSRF check comes before every action, including the bulk ones and the group forms
$csrf = strpos($page, 'billing_action_validate_csrf($_POST[\'csrf\']');
$bulk = strpos($page, "\$action === 'bulk_apply'");
$group = strpos($page, "'save_price_group'");
bs_check($csrf !== false && $bulk !== false && $group !== false && $csrf < $bulk && $csrf < $group, 'the CSRF check comes before bulk and pricing group actions');

// every form made by the new screens carries the token
$view = (string)file_get_contents(__DIR__ . '/../includes/bulk_view.php');
bs_check(substr_count($view, 'name="csrf"') === 3, 'the bulk bar, group forms and game group form post the CSRF token');

// the scope is recomputed on the server from the database, not trusted from the browser
bs_check(strpos($post, 'catalog_admin_game_list') !== false && strpos($post, 'bulk_actions_all_ids') !== false && strpos($post, 'bulk_resolve_scope') !== false, 'the scope is worked out on the server');

// applying builds the changes again inside a transaction
bs_check(strpos($store, 'begin_transaction') !== false && strpos($store, 'bulk_validate_selection') !== false && strpos($store, 'rollback') !== false, 'bulk apply validates again inside a transaction and rolls back on failure');
$assign = (string)file_get_contents(__DIR__ . '/../includes/price_assign_store.php');
bs_check(strpos($assign, 'begin_transaction') !== false && strpos($assign, 'bulk_validate_selection') !== false && strpos($assign, 'rollback') !== false, 'Assign Prices validates again inside a transaction and rolls back on failure');

// the pricing group handlers only run for the listed actions
bs_check(strpos($page, "in_array(\$action, array('save_price_group', 'restore_price_group', 'delete_price_group', 'assign_game_group'), true)") !== false, 'only known pricing group actions are dispatched');

exit($failures ? 1 : 0);

<?php
/*
 * Bulk selection and review rules (spec section 3). No database.
 * Run: php modules/billing/tests/BulkReviewTest.php
 */
require_once __DIR__ . '/../includes/bulk_review.php';

$failures = 0;
function bulk_check(bool $ok, string $name): void
{
    global $failures;
    echo ($ok ? 'PASS: ' : 'FAIL: ') . $name . "\n";
    if (!$ok) {
        $failures++;
    }
}

// ---- selection scope never widens
$page = array(1, 2, 3);
$filtered = array(1, 2, 3, 4, 5);
$all = array(1, 2, 3, 4, 5, 6, 7);
bulk_check(bulk_resolve_scope('selected', array(2, 99), $page, $filtered, $all) === array(2), 'selected keeps only the ticked rows that exist');
bulk_check(bulk_resolve_scope('page', array(), $page, $filtered, $all) === array(1, 2, 3), 'page scope = this page only');
bulk_check(bulk_resolve_scope('filtered', array(), $page, $filtered, $all) === array(1, 2, 3, 4, 5), 'filtered scope = all matching');
bulk_check(bulk_resolve_scope('all', array(), $page, $filtered, $all) === $all, 'all scope = every record');
bulk_check(bulk_resolve_scope('everything', array(4), $page, $filtered, $all) === array(4), 'an unknown scope falls back to the ticked rows');
bulk_check(bulk_resolve_scope('page', array(), array(1, 500), $filtered, $all) === array(1), 'a scope cannot reach a record that does not exist');
bulk_check(strpos(bulk_scope_label('filtered', 5), 'matching the current filters') !== false && strpos(bulk_scope_label('all', 1), '1 game)') !== false, 'scope label names the scope and the count');

// ---- change status and defaults
$will = bulk_change(1, 'Rust', 'Per-slot price', '0.50', '0.90', 'group Heavy', 'inherited');
$same = bulk_change(1, 'Rust', 'Base price', '5.00', '5.00', 'group Heavy', 'inherited');
$custom = bulk_change(2, 'Minecraft', 'Per-slot price', '0.40', '0.30', 'group Lightweight', 'protected');
$blocked = bulk_change(3, 'Arma', 'Enable sale', 'off', 'on', 'x', 'none', 'No Linux agent');
bulk_check($will['status'] === 'will_change' && $will['checked'], 'a changed default value is ticked');
bulk_check($same['status'] === 'unchanged' && !$same['checked'], 'an unchanged value is not ticked');
bulk_check($custom['status'] === 'will_change' && !$custom['checked'], 'a protected (custom) value is unticked by default');
bulk_check($blocked['status'] === 'blocked' && !$blocked['checked'], 'a blocked change is not ticked');
$groups = bulk_group_by_status(array($will, $same, $custom, $blocked));
bulk_check(count($groups['will_change']) === 2 && count($groups['unchanged']) === 1 && count($groups['blocked']) === 1, 'changes are grouped will change / unchanged / blocked');

// ---- server-side validation
$fresh = array($will, $same, $custom, $blocked);
$seen = array();
foreach ($fresh as $c) {
    $seen[$c['key']] = bulk_fingerprint($c);
}
$result = bulk_validate_selection(array($will['key'], $custom['key']), $seen, $fresh);
bulk_check(count($result['apply']) === 2, 'ticked changes that are still valid are applied (a protected one only when ticked)');

$result = bulk_validate_selection(array($blocked['key']), $seen, $fresh);
bulk_check($result['apply'] === array() && strpos($result['rejected'][$blocked['key']], 'Blocked') === 0, 'a blocked change is rejected even when posted ticked');

$result = bulk_validate_selection(array($same['key']), $seen, $fresh);
bulk_check($result['apply'] === array(), 'an unchanged change is not applied');

$result = bulk_validate_selection(array('9|Per-slot price'), $seen, $fresh);
bulk_check($result['apply'] === array() && isset($result['rejected']['9|Per-slot price']), 'a key that was never proposed is rejected');

$result = bulk_validate_selection(array($will['key']), array(), $fresh);
bulk_check($result['apply'] === array(), 'a change without a review fingerprint is rejected');

// stale: the existing value changed after the preview
$later = bulk_change(1, 'Rust', 'Per-slot price', '0.70', '0.90', 'group Heavy', 'inherited');
$result = bulk_validate_selection(array($will['key']), $seen, array($later));
bulk_check($result['apply'] === array() && strpos($result['rejected'][$will['key']], 'stale') !== false, 'a stale change (existing value changed since the preview) is rejected');

// stale: the proposed value changed too
$newProposal = bulk_change(1, 'Rust', 'Per-slot price', '0.50', '1.20', 'group Heavy', 'inherited');
$result = bulk_validate_selection(array($will['key']), $seen, array($newProposal));
bulk_check($result['apply'] === array(), 'a changed proposal is rejected as stale');

// ---- posted form is read safely
$read = bulk_read_post(array('bulk_change' => array('1|a', array('x')), 'bulk_seen' => array('1|a' => 'abc', '2|b' => array('x')), 'bulk_ids' => array('3', '0', 'x', '3')));
bulk_check($read['keys'] === array('1|a') && $read['seen'] === array('1|a' => 'abc') && $read['ids'] === array(3), 'posted keys, fingerprints and ids are read as plain values');

// ---- the page: checkboxes, parent boxes, escaping, protected unticked
$html = bulk_render_review(array($will, $custom, $blocked, $same), 'Scope: test (2 games)', array(1, 2), array('action' => 'x', 'csrf' => 'tok'), 'Apply');
bulk_check(strpos($html, 'data-bulk-parent="1"') !== false && strpos($html, 'data-bulk="none"') !== false && strpos($html, 'data-bulk="all"') !== false, 'review has parent checkboxes, select all and select none');
bulk_check(substr_count($html, 'name="bulk_change[]"') === 2, 'only will-change rows have a checkbox');
bulk_check(preg_match('/value="2\|Per-slot price"[^>]*checked/', $html) === 0 && preg_match('/value="1\|Per-slot price"[^>]*checked/', $html) === 1, 'the custom price is unticked, the default is ticked');
bulk_check(strpos($html, 'No Linux agent') !== false && strpos($html, 'Custom value') !== false, 'blocked reason and override status are shown');
$xss = bulk_render_review(array(bulk_change(1, '<script>alert(1)</script>', 'f', 'a', 'b', 'r')), 'x', array(1), array(), 'Apply');
bulk_check(strpos($xss, '<script>alert(1)') === false, 'game names are escaped');

exit($failures ? 1 : 0);

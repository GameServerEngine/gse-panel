<?php
/**
 * Bulk selection and review for the Game Catalog (spec section 3).
 *
 * Every bulk action works the same way:
 *   1. The administrator picks records: checked rows, this page, everything matching the filters, or all records.
 *   2. The server builds a list of proposed changes (bulk_change) and shows them for review.
 *   3. The administrator ticks or unticks single changes, or a whole record at once.
 *   4. When the form is posted the server builds the proposed changes AGAIN from the current data and
 *      bulk_validate_selection() decides which ticked changes may be applied. Changes that are blocked, unchanged,
 *      no longer proposed, or whose existing value changed since the preview (stale) are rejected.
 *
 * Nothing here touches the database, so it can be tested alone. Ticking a box never overrides a technical
 * restriction: a blocked change is never applied, whatever was posted.
 */

/** The ways to choose records. The first one is the default and never selects more than the ticked rows. */
function bulk_scopes(): array
{
    return array(
        'selected' => 'Only the rows I ticked',
        'page' => 'All games on this page',
        'filtered' => 'All games matching the current filters',
        'all' => 'All games',
    );
}

/** Unknown scope names fall back to "selected", so a bad value can never widen the selection. */
function bulk_scope_name(string $scope): string
{
    return array_key_exists($scope, bulk_scopes()) ? $scope : 'selected';
}

/**
 * The record ids a scope means. Every list holds integer ids.
 * "selected" keeps only ticked ids that really exist (are in $allIds); the others are the lists as given.
 */
function bulk_resolve_scope(string $scope, array $checkedIds, array $pageIds, array $filteredIds, array $allIds): array
{
    $scope = bulk_scope_name($scope);
    $all = array_map('intval', $allIds);
    if ($scope === 'page') {
        $ids = array_map('intval', $pageIds);
    } elseif ($scope === 'filtered') {
        $ids = array_map('intval', $filteredIds);
    } elseif ($scope === 'all') {
        $ids = $all;
    } else {
        $ids = array_map('intval', $checkedIds);
    }
    // A scope can never reach a record that does not exist.
    return array_values(array_unique(array_intersect($ids, $all)));
}

/** One line of text for the review page, for example "Scope: all games matching the current filters (12 games)". */
function bulk_scope_label(string $scope, int $count): string
{
    $scope = bulk_scope_name($scope);
    return 'Scope: ' . strtolower(bulk_scopes()[$scope]) . ' (' . $count . ' ' . ($count === 1 ? 'game' : 'games') . ')';
}

/**
 * One proposed change.
 * $override is 'none' (nothing set by hand), 'inherited' (a default that can be refreshed) or 'protected' (set by the administrator).
 * $blockedReason is a text when a technical or other restriction stops the change, else ''.
 * status is blocked, unchanged or will_change. A protected change starts unticked.
 */
function bulk_change(int $recordId, string $recordLabel, string $field, string $existing, string $proposed, string $reason, string $override = 'none', string $blockedReason = ''): array
{
    if ($blockedReason !== '') {
        $status = 'blocked';
    } elseif ($existing === $proposed) {
        $status = 'unchanged';
    } else {
        $status = 'will_change';
    }
    return array(
        'key' => $recordId . '|' . $field,
        'record_id' => $recordId,
        'record' => $recordLabel,
        'field' => $field,
        'existing' => $existing,
        'proposed' => $proposed,
        'reason' => $reason,
        'override' => $override,
        'status' => $status,
        'blocked_reason' => $blockedReason,
        'checked' => $status === 'will_change' && $override !== 'protected',
    );
}

/** Splits changes into will_change, unchanged and blocked, keeping their order. */
function bulk_group_by_status(array $changes): array
{
    $groups = array('will_change' => array(), 'unchanged' => array(), 'blocked' => array());
    foreach ($changes as $change) {
        $groups[$change['status']][] = $change;
    }
    return $groups;
}

/** Changes of one record grouped by record id, for the parent checkboxes. */
function bulk_group_by_record(array $changes): array
{
    $records = array();
    foreach ($changes as $change) {
        $records[$change['record_id']][] = $change;
    }
    return $records;
}

/** A short code of what the administrator saw, so a change made in the meantime can be noticed. */
function bulk_fingerprint(array $change): string
{
    return substr(hash('sha256', $change['existing'] . "\n" . $change['proposed']), 0, 16);
}

/**
 * Decides what may be applied.
 * $postedKeys are the keys of the ticked boxes. $seen is key => fingerprint of what the review page showed.
 * $fresh is the list of changes built again from the current data (bulk_change rows).
 * Returns apply (changes to make), and rejected (key => reason) for everything else that was ticked.
 */
function bulk_validate_selection(array $postedKeys, array $seen, array $fresh): array
{
    $byKey = array();
    foreach ($fresh as $change) {
        $byKey[$change['key']] = $change;
    }
    $apply = array();
    $rejected = array();
    foreach (array_unique($postedKeys) as $key) {
        $key = (string)$key;
        if (!isset($byKey[$key])) {
            $rejected[$key] = 'No longer proposed. Review again.';
            continue;
        }
        $change = $byKey[$key];
        if ($change['status'] === 'blocked') {
            $rejected[$key] = 'Blocked: ' . $change['blocked_reason'];
        } elseif ($change['status'] === 'unchanged') {
            $rejected[$key] = 'Nothing to change.';
        } elseif (!isset($seen[$key]) || $seen[$key] !== bulk_fingerprint($change)) {
            $rejected[$key] = 'Changed since the review page was shown (stale). Review again.';
        } else {
            $apply[] = $change;
        }
    }
    return array('apply' => $apply, 'rejected' => $rejected);
}

/** The ticked keys and the fingerprints read from a posted review form. */
function bulk_read_post(array $post): array
{
    $keys = array();
    foreach ((array)($post['bulk_change'] ?? array()) as $key) {
        if (is_string($key)) {
            $keys[] = $key;
        }
    }
    $seen = array();
    foreach ((array)($post['bulk_seen'] ?? array()) as $key => $value) {
        if (is_string($value)) {
            $seen[(string)$key] = $value;
        }
    }
    $ids = array();
    foreach ((array)($post['bulk_ids'] ?? array()) as $id) {
        if ((int)$id > 0) {
            $ids[] = (int)$id;
        }
    }
    return array('keys' => $keys, 'seen' => $seen, 'ids' => array_values(array_unique($ids)));
}

function bulk_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** The override column text. */
function bulk_override_text(string $override): string
{
    $names = array('protected' => 'Custom value (kept unless you tick it)', 'inherited' => 'Default value', 'none' => 'Not set');
    return $names[$override] ?? $names['none'];
}

/**
 * The review page as HTML: a form with the preview table and the three groups.
 * $hidden is the extra hidden fields to post back (name => value), such as action, csrf and the overwrite mode.
 * $extraColumns is a list of array('label' => ..., 'key' => ...) shown from each change's 'extra' array.
 */
function bulk_render_review(array $changes, string $scopeLabel, array $recordIds, array $hidden, string $applyLabel, array $extraColumns = array()): string
{
    $groups = bulk_group_by_status($changes);
    $html = '<form method="post" action="" class="bulk-review"><p><strong>' . bulk_h($scopeLabel) . '</strong></p>';
    foreach ($hidden as $name => $value) {
        $html .= '<input type="hidden" name="' . bulk_h($name) . '" value="' . bulk_h($value) . '">';
    }
    foreach ($recordIds as $id) {
        $html .= '<input type="hidden" name="bulk_ids[]" value="' . (int)$id . '">';
    }
    $html .= '<p><button type="button" class="cat-button" data-bulk="all">Select all</button> '
        . '<button type="button" class="cat-button" data-bulk="none">Select none</button> '
        . '<span class="bulk-count cat-muted"></span></p>';
    $titles = array('will_change' => 'Will change', 'blocked' => 'Blocked (cannot be applied)', 'unchanged' => 'Unchanged');
    foreach (array('will_change', 'blocked', 'unchanged') as $status) {
        $html .= '<h4>' . bulk_h($titles[$status]) . ' (' . count($groups[$status]) . ')</h4>';
        if ($groups[$status]) {
            $html .= bulk_render_table($groups[$status], $status, $extraColumns);
        }
    }
    $html .= '<p><button type="submit" class="cat-button cat-primary">' . bulk_h($applyLabel) . '</button> '
        . '<a class="cat-button" href="">Cancel</a></p></form>' . bulk_review_script();
    return $html;
}

/** One table of changes. Only "will change" rows have checkboxes. */
function bulk_render_table(array $changes, string $status, array $extraColumns): string
{
    $html = '<table class="cat-table"><thead><tr><th></th><th>Game</th><th>Field</th><th>Existing</th><th>Proposed</th>';
    foreach ($extraColumns as $column) {
        $html .= '<th>' . bulk_h($column['label']) . '</th>';
    }
    $html .= '<th>Reason</th><th>Existing override</th></tr></thead><tbody>';
    foreach (bulk_group_by_record($changes) as $recordId => $rows) {
        if ($status === 'will_change') {
            $html .= '<tr class="bulk-parent"><td><input type="checkbox" data-bulk-parent="' . (int)$recordId . '"></td><td colspan="' . (5 + count($extraColumns)) . '"><strong>'
                . bulk_h($rows[0]['record']) . '</strong></td></tr>';
        }
        foreach ($rows as $row) {
            $html .= '<tr>';
            if ($status === 'will_change') {
                $html .= '<td><input type="checkbox" name="bulk_change[]" value="' . bulk_h($row['key']) . '" data-bulk-record="' . (int)$recordId . '"'
                    . ($row['checked'] ? ' checked' : '') . '><input type="hidden" name="bulk_seen[' . bulk_h($row['key']) . ']" value="' . bulk_h(bulk_fingerprint($row)) . '"></td>';
            } else {
                $html .= '<td></td>';
            }
            $html .= '<td>' . bulk_h($row['record']) . '</td><td>' . bulk_h($row['field']) . '</td><td>' . bulk_h($row['existing']) . '</td><td>' . bulk_h($row['proposed']) . '</td>';
            foreach ($extraColumns as $column) {
                $html .= '<td>' . bulk_h($row['extra'][$column['key']] ?? '') . '</td>';
            }
            $reason = $row['status'] === 'blocked' ? $row['blocked_reason'] : $row['reason'];
            $html .= '<td>' . bulk_h($reason) . '</td><td>' . bulk_h(bulk_override_text($row['override'])) . '</td></tr>';
        }
    }
    return $html . '</tbody></table>';
}

/** Select all, select none, parent checkboxes and the selection count. Plain JavaScript, no libraries. */
function bulk_review_script(): string
{
    return '<script>(function () {
  document.querySelectorAll("form.bulk-review").forEach(function (form) {
    var boxes = function () { return form.querySelectorAll("input[name=\'bulk_change[]\']"); };
    var count = function () {
      var ticked = 0;
      boxes().forEach(function (b) { if (b.checked) { ticked++; } });
      form.querySelector(".bulk-count").textContent = ticked + " of " + boxes().length + " changes ticked";
    };
    var setAll = function (on) { boxes().forEach(function (b) { b.checked = on; }); form.querySelectorAll("[data-bulk-parent]").forEach(function (p) { p.checked = on; }); count(); };
    form.querySelector("[data-bulk=all]").addEventListener("click", function () { setAll(true); });
    form.querySelector("[data-bulk=none]").addEventListener("click", function () { setAll(false); });
    form.addEventListener("change", function (event) {
      var parent = event.target.getAttribute("data-bulk-parent");
      if (parent !== null) {
        form.querySelectorAll("[data-bulk-record=\'" + parent + "\']").forEach(function (b) { b.checked = event.target.checked; });
      }
      count();
    });
    count();
  });
})();</script>';
}

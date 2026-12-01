<?php
/**
 * Game Catalog screens for bulk actions and pricing groups (administrators only; the prices and margins are private).
 * The rules are in bulk_review.php, bulk_actions.php, price_groups.php and price_assign.php; this file only draws forms.
 */
require_once __DIR__ . '/bulk_actions_store.php';

/**
 * The bulk bar above the game grid: choose what the games are, then press an action.
 * The ticked rows of the grid are copied into this form when a button is pressed (see the script).
 * $pageIds are the games shown on this page. The server works out "matching the filters" and "all games" again itself.
 */
function bulk_view_render_bar(string $csrf, string $search, string $status, array $pageIds): void
{
    echo '<form method="post" action="" id="cat-bulk-form" class="cat-box"><strong>Bulk actions</strong>';
    echo '<input type="hidden" name="csrf" value="' . bulk_h($csrf) . '"><input type="hidden" name="action" value="bulk_preview">';
    echo '<input type="hidden" name="q" value="' . bulk_h($search) . '"><input type="hidden" name="status" value="' . bulk_h($status) . '">';
    foreach ($pageIds as $id) {
        echo '<input type="hidden" name="page_ids[]" value="' . (int)$id . '">';
    }
    echo '<p>Games: ';
    foreach (bulk_scopes() as $key => $label) {
        echo '<label style="margin-right:12px;"><input type="radio" name="scope" value="' . bulk_h($key) . '"' . ($key === 'selected' ? ' checked' : '') . '> ' . bulk_h($label) . '</label>';
    }
    echo '<span id="cat-bulk-selected" class="cat-muted"></span></p>';
    echo '<p>Assign Prices: <select name="mode" class="cat-input">';
    foreach (price_assign_modes() as $key => $label) {
        echo '<option value="' . bulk_h($key) . '">' . bulk_h($label) . '</option>';
    }
    echo '</select></p><p>';
    foreach (bulk_action_names() as $key => $label) {
        echo '<button type="submit" name="bulk_action" value="' . bulk_h($key) . '" class="cat-button">' . bulk_h($label) . '</button> ';
    }
    echo '<span class="cat-muted">Every action shows what it will change first. Nothing is saved until you apply the ticked changes. '
        . 'Save Changes is the Save all changes button of the grid.</span></p></form>';
    echo '<script>(function () {
  var form = document.getElementById("cat-bulk-form"), grid = document.getElementById("cat-grid-form");
  if (!form || !grid) { return; }
  var label = document.getElementById("cat-bulk-selected");
  function rows() { return Array.prototype.filter.call(grid.querySelectorAll("tbody tr[data-home]"), function (r) { return r.querySelector(".cat-row-select").checked; }); }
  function count() { label.textContent = " (" + rows().length + " ticked in the grid, " + grid.querySelectorAll("tbody tr[data-home]").length + " shown)"; }
  grid.addEventListener("change", count);
  form.addEventListener("submit", function () {
    form.querySelectorAll("input[name=\'checked[]\']").forEach(function (e) { e.remove(); });
    rows().forEach(function (r) { var i = document.createElement("input"); i.type = "hidden"; i.name = "checked[]"; i.value = r.getAttribute("data-home"); form.appendChild(i); });
  });
  count();
})();</script>';
}

/** The review of a bulk action, shown at the top of the page after pressing its button. */
function bulk_view_render_review(string $html): void
{
    echo '<div class="cat-box">' . $html . '</div>';
}

/** One input of a group form. A placeholder shows the inherited (formula) value for the empty price fields. */
function bulk_view_group_input(string $name, $value, string $placeholder = '', string $width = '90px'): string
{
    return '<input type="text" class="cat-input" style="width:' . $width . ';" name="' . bulk_h($name) . '" value="' . bulk_h($value === null ? '' : $value) . '" placeholder="' . bulk_h($placeholder) . '">';
}

/** The pricing groups: edit thresholds, default prices and margin; restore inherited defaults; delete; add a group. */
function bulk_view_render_groups(mysqli $db, string $prefix, string $csrf): void
{
    $groups = price_group_store_groups($db, $prefix);
    $machine = price_group_reference();
    echo '<details class="cat-box"><summary><strong>Pricing groups</strong> (default prices by resource demand; private)</summary>';
    echo '<p class="cat-muted">Games are put in a group by their effective resource profile: the first group whose reference demand (at a typical '
        . PRICE_GROUP_TYPICAL_SLOTS . '-slot order) covers the game on RAM, CPU and disk. An empty price is inherited: it is worked out from a generic reference machine ('
        . (int)$machine['ram_mb'] / 1024 . ' GB RAM, ' . (int)$machine['cpu_cores'] . ' cores, ' . (int)$machine['disk_gb'] . ' GB disk at ' . number_format($machine['monthly_cost'], 2)
        . ' per month; not our hardware and not a market price) with the target margin and occupancy below. Type a price to override the formula. '
        . 'Assign Prices shows each game\'s own cost and margin next to these defaults.</p>';
    foreach ($groups as $group) {
        $settings = cost_model_effective_values(cost_store_layers($db, $prefix, '', price_group_layer($group)));
        bulk_view_render_group_form($group, price_group_defaults($group, $settings), $csrf);
    }
    bulk_view_render_group_form(null, array(), $csrf);
    echo '</details>';
}

/** One group's form: a row of reference-demand fields, the margin and the eight prices. $group null = a new group. */
function bulk_view_render_group_form(?array $group, array $defaults, string $csrf): void
{
    $g = $group ?? array('group_id' => 0, 'name' => '', 'ram_base_mb' => '', 'ram_slot_mb' => '', 'cpu_base' => '', 'cpu_slot' => '', 'disk_gb' => '', 'margin_pct' => null);
    echo '<form method="post" action="" style="margin:8px 0;padding:8px;border:1px solid #ccc;">';
    echo '<input type="hidden" name="csrf" value="' . bulk_h($csrf) . '"><input type="hidden" name="group_id" value="' . (int)$g['group_id'] . '">';
    echo '<strong>' . ($group === null ? 'New group' : bulk_h($g['name'])) . '</strong> Name ' . bulk_view_group_input('name', $g['name'], 'Name', '130px');
    echo ' Reference demand: RAM base MB ' . bulk_view_group_input('ram_base_mb', $g['ram_base_mb']) . ' per slot ' . bulk_view_group_input('ram_slot_mb', $g['ram_slot_mb'], '', '60px')
        . ' CPU base ' . bulk_view_group_input('cpu_base', $g['cpu_base'], '', '60px') . ' per slot ' . bulk_view_group_input('cpu_slot', $g['cpu_slot'], '', '60px')
        . ' Disk GB ' . bulk_view_group_input('disk_gb', $g['disk_gb'], '', '60px');
    echo '<br>Margin override % ' . bulk_view_group_input('margin_pct', $g['margin_pct'], 'inherit', '60px');
    foreach (price_group_price_fields() as $field => $label) {
        $inherited = $defaults[$field] ?? null;
        echo ' ' . bulk_h($label) . ' ' . bulk_view_group_input($field, $g[$field] ?? null, $inherited === null ? 'inherit' : 'inherit ' . $inherited, '70px');
    }
    echo '<br><button type="submit" name="action" value="save_price_group" class="cat-button">' . ($group === null ? 'Add group' : 'Save group') . '</button>';
    if ($group !== null) {
        echo ' <button type="submit" name="action" value="restore_price_group" class="cat-button">Restore inherited defaults</button>';
        echo ' <button type="submit" name="action" value="delete_price_group" class="cat-button" onclick="return confirm(\'Delete this group? Games set to it go back to automatic.\');">Delete group</button>';
    }
    echo '</form>';
}

/** On a game's page: which pricing group the game is in, and a way to put it in another one or back to automatic. */
function bulk_view_render_game_group(mysqli $db, string $prefix, string $csrf, array $game): void
{
    $groups = price_group_store_groups($db, $prefix);
    $assignments = price_group_store_assignments($db, $prefix);
    $key = (string)$game['game_key'];
    $demand = price_group_demand_of_game($key, allocation_all_requirement_rows($db, $prefix)[(int)$game['home_cfg_id']] ?? null,
        allocation_all_requirement_rows($db, $prefix)[0] ?? null, allocation_all_measured_rows($db, $prefix)[(int)$game['home_cfg_id']] ?? null);
    $found = price_group_for_game($key, $demand, $groups, $assignments);
    echo '<form method="post" action="" class="cat-box"><strong>Pricing group</strong> ';
    echo '<input type="hidden" name="csrf" value="' . bulk_h($csrf) . '"><input type="hidden" name="action" value="assign_game_group"><input type="hidden" name="home_cfg_id" value="' . (int)$game['home_cfg_id'] . '">';
    echo '<select name="group_id" class="cat-input"><option value="0">Automatic (from the resource profile)</option>';
    foreach ($groups as $group) {
        echo '<option value="' . (int)$group['group_id'] . '"' . (($assignments[$key] ?? 0) === (int)$group['group_id'] ? ' selected' : '') . '>' . bulk_h($group['name']) . '</option>';
    }
    echo '</select> <button type="submit" class="cat-button">Save group</button> <span class="cat-muted">Now: '
        . bulk_h($found['group'] === null ? 'none' : $found['group']['name']) . ($found['manual'] ? ' (set by hand)' : ' (from the resource profile)') . '</span></form>';
}

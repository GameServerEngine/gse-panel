<?php
/*
 * Financial settings form for Billing > Game Catalog (administrators only; private data).
 * One form shape for the global defaults and for one game's overrides.
 * Each box shows what is saved at this level; the text beside it shows the effective value and where it comes from.
 * An empty box inherits from the next level.
 */
require_once __DIR__ . '/cost_store.php';

/** Text for an effective value: "67 (Global setting)". */
function cost_view_effective_text(array $found): string
{
    $value = $found['value'] === null ? 'not set' : (string)$found['value'];
    return $value . ' (' . $found['source'] . ')';
}

/**
 * Draws the form. $scope is 'global' or 'game'. For a game, $gameKey is the game key and $homeCfgId its id.
 * Posts action = save_financial_global or save_financial_game.
 */
function cost_view_render_form(mysqli $db, string $prefix, string $csrf, string $scope, string $gameKey = '', int $homeCfgId = 0): void
{
    $storeKey = $scope === 'game' ? $gameKey : '__global__';
    $own = cost_store_settings($db, $prefix, $storeKey);
    $effective = cost_model_resolve_all(cost_store_layers($db, $prefix, $scope === 'game' ? $gameKey : ''));
    $title = $scope === 'game' ? 'Financial overrides for this game (private)' : 'Financial settings (private)';
    ?>
    <details class="cat-box" id="financial-<?php echo cat_h($scope); ?>">
      <summary><strong><?php echo cat_h($title); ?></strong></summary>
      <p class="cat-muted">Administrators only. These numbers never reach renters, the storefront or public exports.
         <?php echo $scope === 'game' ? 'An empty box inherits the global setting.' : 'Empty optional boxes mean none. Pricing group overrides arrive with the pricing groups.'; ?>
         Gross margin is a share of the price, not a markup on cost. Gross contribution is not net profit.</p>
      <form method="post" action="<?php echo cat_url($scope === 'game' ? array('home_cfg_id' => $homeCfgId) : array()); ?>">
        <input type="hidden" name="csrf" value="<?php echo cat_h($csrf); ?>">
        <input type="hidden" name="home_cfg_id" value="<?php echo (int)$homeCfgId; ?>">
        <table class="cat-table">
          <tr><th>Setting</th><th>Saved here</th><th>Effective value (source)</th></tr>
          <?php foreach (cost_model_setting_labels() as $field => $label) { ?>
          <tr>
            <td><?php echo cat_h($label); ?></td>
            <td><input type="text" name="fin_<?php echo $field; ?>" size="8" value="<?php echo cat_h($own[$field] === null ? '' : (string)$own[$field]); ?>"></td>
            <td><?php echo cat_h(cost_view_effective_text($effective[$field])); ?></td>
          </tr>
          <?php } ?>
        </table>
        <p style="margin-top:12px"><button type="submit" name="action" value="save_financial_<?php echo cat_h($scope); ?>" class="cat-button">Save</button></p>
      </form>
    </details>
    <?php
}

/**
 * Remote Agents edit page: the private cost form of one agent and its total. Administrators only.
 * Posts save_costs with the page's placement_csrf token.
 */
function cost_view_render_agent_form(mysqli $db, string $prefix, int $agentId, string $csrf, string $action): void
{
    $costs = cost_store_agent_costs($db, $prefix, $agentId);
    $total = cost_model_agent_total($costs);
    $h = function ($text) { return htmlspecialchars((string)$text); };
    echo '<h2>Costs (private)</h2>';
    echo '<p class="info">Administrators only. Never shown to renters. An empty box means unknown, not zero. '
        . 'The machine or VM cost already pays for the hardware under it: fill in the allocated hardware cost only for hardware you own.</p>';
    echo '<form method="post" action="' . $h($action) . '"><input type="hidden" name="save_costs" value="1">';
    echo '<input type="hidden" name="placement_csrf" value="' . $h($csrf) . '"><table style="width:auto;">';
    foreach (cost_store_agent_fields() as $field => $label) {
        echo '<tr><td>' . $h($label) . '</td><td><input type="text" size="10" name="cost_' . $field . '" value="' . $h($costs[$field] === null ? '' : $costs[$field]) . '"></td></tr>';
    }
    echo '<tr><td>Currency (empty: the global currency)</td><td><input type="text" size="5" name="cost_currency" value="' . $h($costs['currency']) . '"></td></tr>';
    echo '<tr><td>Commercial occupancy override (%)</td><td><input type="text" size="5" name="cost_occupancy" value="' . $h($costs['occupancy_pct'] === null ? '' : $costs['occupancy_pct']) . '"></td></tr>';
    echo '<tr><td><strong>Total monthly operating cost</strong></td><td>' . ($total === null ? 'Cost Not Configured' : $h(number_format($total, 2))) . '</td></tr>';
    echo '</table><input type="submit" value="Save costs"></form>';
}

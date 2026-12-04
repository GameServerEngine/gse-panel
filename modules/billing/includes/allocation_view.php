<?php
/**
 * The resource allocation parts of the Game Catalog list page (HTML only):
 *   the review table (games that do not fit a server they are ticked on) and the RAM and disk allowances.
 * The numbers come from allocation_review.php and allocation_admin.php. cat_h() and cat_url() come from admin_catalog.php.
 */
require_once __DIR__ . '/allocation_review.php';

/** "41%" for the grey CPU note, or '' when the CPU is not known. CPU is information only and never decides. */
function alloc_cpu_note($percent): string
{
    return $percent === null ? '' : 'CPU seen: ' . round((float)$percent) . '%';
}

/** One server tick box of a review row, with why it does not fit (red) and the CPU seen (grey). */
function alloc_render_server_box(int $homeCfgId, array $server): void
{
    ?>
    <label style="display:block; margin:2px 0">
      <input type="checkbox" name="servers[<?php echo $homeCfgId; ?>][]" value="<?php echo (int)$server['agent_id']; ?>" <?php echo $server['ticked'] ? 'checked' : ''; ?>>
      <?php echo cat_h($server['name']); ?>
      <?php if ($server['location'] !== '') { ?><span class="cat-muted">(<?php echo cat_h($server['location']); ?>)</span><?php } ?>
      <?php if ($server['ticked'] && $server['reason'] !== '') { ?><span class="cat-red">Unavailable: <?php echo cat_h($server['reason']); ?></span><?php } ?>
      <?php if (alloc_cpu_note($server['cpu_seen']) !== '') { ?><span class="cat-muted"><?php echo cat_h(alloc_cpu_note($server['cpu_seen'])); ?></span><?php } ?>
    </label>
    <?php
}

/** One row of the review table. */
function alloc_render_review_row(array $row): void
{
    $home = (int)$row['home_cfg_id'];
    ?>
    <tr>
      <td><input type="checkbox" name="selected[]" value="<?php echo $home; ?>" class="alloc-pick"></td>
      <td><a href="<?php echo cat_url(array('home_cfg_id' => $home)); ?>"><?php echo cat_h($row['game_name']); ?></a>
          <?php if ($row['guess']) { ?><small class="cat-muted" title="No numbers saved yet: these are the expected numbers for this kind of game">guess</small><?php } ?></td>
      <td>
        <input type="text" name="ram[<?php echo $home; ?>]" value="<?php echo cat_h(number_format($row['ram_gb'], 2, '.', '')); ?>" size="7">
        <input type="hidden" name="ram_base_mb[<?php echo $home; ?>]" value="<?php echo cat_h((string)($row['ram_base_mb'] ?? 0)); ?>">
        <label>Max RAM (MB) <input type="number" min="0" step="1" name="ram_max_mb[<?php echo $home; ?>]" value="<?php echo cat_h((string)($row['ram_max_mb'] ?? '')); ?>" size="7"></label>
        <?php if (isset($row['ram_hint'])) { ?><small class="cat-muted"><?php echo cat_h($row['ram_hint']); ?></small><?php } ?>
        <?php if ($row['seen_ram'] !== '') { ?><small class="cat-muted">seen: <?php echo cat_h($row['seen_ram']); ?></small><?php } ?>
      </td>
      <td><input type="text" name="disk[<?php echo $home; ?>]" value="<?php echo cat_h(number_format($row['disk_gb'], 1, '.', '')); ?>" size="7"></td>
      <td><?php foreach ($row['servers'] as $server) { alloc_render_server_box($home, $server); } ?>
          <?php if (!$row['servers']) { ?><span class="cat-muted">No server runs this game's operating system.</span><?php } ?></td>
      <td><button type="submit" name="accept_one" value="<?php echo $home; ?>" class="cat-button" title="Accept this row">&#10003;</button></td>
    </tr>
    <?php
}

/** The review table. Empty when every sold game has saved numbers and every ticked server has room (or the restriction was accepted). */
function alloc_render_review(mysqli $db, string $prefix, string $csrf): void
{
    $rows = allocation_review_rows($db, $prefix, time());
    ?>
    <div class="cat-box" id="allocation-review">
      <h3>Review</h3>
      <?php if (!$rows) { ?>
        <p>Nothing to review. Every game that is sold has saved numbers and fits the servers it is ticked on.</p>
      <?php } else { ?>
        <p class="cat-muted">These games do not fit a server they are ticked on, or have no saved numbers yet (marked "guess"). Check the RAM and disk each game needs, tick the servers it may be sold on
           (a ticked server that does not fit stays Unavailable until there is room), then accept the row with the check mark.
           Only RAM and disk decide; the CPU is shown for information.</p>
        <form method="post" action="<?php echo cat_url(); ?>">
          <input type="hidden" name="csrf" value="<?php echo cat_h($csrf); ?>">
          <?php /* Pressing Enter in a box would use the first button of the form; this one does nothing, so no row is accepted by accident. */ ?>
          <button type="submit" name="action" value="review_nothing" hidden></button>
          <table class="cat-table">
            <tr>
              <th><input type="checkbox" id="alloc-pick-all" title="Select all"></th>
              <th>Game</th><th>RAM (GB)</th><th>Disk (GB)</th><th>Servers</th><th></th>
            </tr>
            <?php foreach ($rows as $row) { alloc_render_review_row($row); } ?>
          </table>
          <p><button type="submit" name="action" value="accept_selected" class="cat-button">Accept selected</button></p>
        </form>
        <script>
        document.getElementById('alloc-pick-all').addEventListener('change', function () {
            document.querySelectorAll('.alloc-pick').forEach(function (box) { box.checked = this.checked; }, this);
        });
        </script>
      <?php } ?>
    </div>
    <?php
}

/** The RAM and disk allowances: one global pair and one pair per agent (empty = use the global one). */
function alloc_render_allowances(mysqli $db, string $prefix, string $csrf, array $agents): void
{
    $global = storefront_load_headroom($db, $prefix);
    $limitRows = allocation_all_limit_rows($db, $prefix);
    ?>
    <details class="cat-box" id="allocation-allowances">
      <summary><strong>Allowances</strong>: how full a server may get</summary>
      <form method="post" action="<?php echo cat_url(); ?>">
        <input type="hidden" name="csrf" value="<?php echo cat_h($csrf); ?>">
        <input type="hidden" name="action" value="save_allowances">
        <p class="cat-muted">The most of a server's RAM and disk that may be in use after a game is installed. Only RAM and disk are limited.
           Disk is also a hard limit: the install and its staging space must physically fit, whatever the allowance says.
           A server with empty boxes uses the global numbers.</p>
        <p>Global default: RAM <input type="number" min="1" max="100" name="headroom_ram_pct" value="<?php echo (int)$global['ram']; ?>" class="cat-number"> %
           Disk <input type="number" min="1" max="100" name="headroom_disk_pct" value="<?php echo (int)$global['disk']; ?>" class="cat-number"> %</p>
        <table class="cat-table">
          <tr><th>Server</th><th>Location</th><th>RAM %</th><th>Disk %</th><th></th></tr>
          <?php foreach ($agents as $agent) {
              $agentId = (int)$agent['remote_server_id'];
              $own = $limitRows[$agentId] ?? array('ram' => null, 'disk' => null); ?>
          <tr>
            <td><?php echo cat_h($agent['remote_server_name']); ?></td>
            <td><?php echo cat_h((string)($agent['city_name'] ?? '')); ?></td>
            <td><input type="number" min="1" max="100" name="agent<?php echo $agentId; ?>_ram" value="<?php echo cat_h((string)($own['ram'] ?? '')); ?>"
                       placeholder="<?php echo (int)$global['ram']; ?>" class="cat-number"></td>
            <td><input type="number" min="1" max="100" name="agent<?php echo $agentId; ?>_disk" value="<?php echo cat_h((string)($own['disk'] ?? '')); ?>"
                       placeholder="<?php echo (int)$global['disk']; ?>" class="cat-number"></td>
            <td><a href="?m=status_history&amp;p=chart&amp;rhost_id=<?php echo $agentId; ?>&amp;range=24h">Resource history</a></td>
          </tr>
          <?php } ?>
        </table>
        <p style="margin-top:12px"><button type="submit" class="cat-button">Save allowances</button></p>
      </form>
    </details>
    <?php
}

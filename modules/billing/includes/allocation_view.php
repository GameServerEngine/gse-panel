<?php
/**
 * The resource allocation parts of the Game Catalog page (HTML only).
 * The numbers come from allocation_admin.php. cat_h() and cat_url() come from admin_catalog.php.
 *
 *   List page:  A dashboard, B global defaults, C remote agent allowances.
 *   Game page:  D this game's requirements and allowance, E this game on each agent (with a preview).
 */
require_once __DIR__ . '/allocation_admin.php';
require_once __DIR__ . '/allocation_measured.php';

const ALLOCATION_LIMIT_SOURCE_TEXT = array(
    'global' => 'global default', 'game' => 'this game', 'agent' => 'this agent', 'game_on_agent' => 'this game on this agent');

/** Where a requirement number came from, in words. */
function alloc_source_text(string $source): string
{
    if (strpos($source, 'family:') === 0) {
        return 'game family ' . substr($source, 7);
    }
    if (strpos($source, 'guess:') === 0) {
        return 'game family ' . substr($source, 6);
    }
    if (strpos($source, 'bundled:') === 0) {
        return 'bundled estimate for ' . substr($source, 8);
    }
    if (strpos($source, 'researched:') === 0) {
        return 'researched profile for ' . substr($source, 11);
    }
    $words = array('general' =>'general fallback', 'manual' => 'set by an administrator', 'measured' => 'approved measurement',
        'mixed' => 'mixed sources');
    return $words[$source] ?? $source;
}

/** A slider with a number box and an Inherit box. $value null = Inherit. $inherited is what Inherit gives. */
function alloc_slider(string $name, ?int $value, bool $canInherit, int $inherited, string $inheritedFrom): void
{
    $shown = $value === null ? $inherited : $value;
    ?>
    <span class="cat-slider">
      <input type="range" min="1" max="100" value="<?php echo $shown; ?>" <?php echo $value === null && $canInherit ? 'disabled' : ''; ?>
             oninput="this.nextElementSibling.value = this.value">
      <input type="number" min="1" max="100" class="cat-number" name="<?php echo cat_h($name); ?>" value="<?php echo $shown; ?>"
             <?php echo $value === null && $canInherit ? 'disabled' : ''; ?> oninput="this.previousElementSibling.value = this.value"> %
      <?php if ($canInherit) { ?>
        <label><input type="checkbox" name="<?php echo cat_h($name); ?>_inherit" value="1" <?php echo $value === null ? 'checked' : ''; ?>
               onchange="var box = this.parentNode.parentNode; box.querySelectorAll('input[type=range], input[type=number]').forEach(function (i) { i.disabled = this.checked; }, this)">
          Inherit (<?php echo $inherited; ?>% from <?php echo cat_h($inheritedFrom); ?>)</label>
      <?php } ?>
    </span>
    <?php
}

/** The three allowance sliders for one scope. $values is array(cpu, ram, disk) with null = Inherit. */
function alloc_limit_sliders(string $field, array $values, bool $canInherit, array $inherited): void
{
    foreach (ALLOCATION_RESOURCES as $key => $label) {
        $from = $inherited['sources'][$key] ?? 'global';
        echo '<div>' . cat_h($label) . ' ';
        alloc_slider($field . '_' . $key, $values[$key] === null ? null : (int)$values[$key], $canInherit, (int)$inherited[$key],
            ALLOCATION_LIMIT_SOURCE_TEXT[$from] ?? $from);
        echo '</div>';
    }
}

/** The requirement boxes. $row is the saved row (or empty). A blank box uses the default, shown as the placeholder. */
function alloc_requirement_boxes(string $field, ?array $row, string $gameKey, bool $withMode, ?array $generalRow): void
{
    $default = placement_effective_demand($gameKey, 0, null, $generalRow, null);
    $family = placement_game_family($gameKey);
    $base = placement_base_requirement($gameKey, $generalRow)['fields'];
    $mode = (string)($row['mode'] ?? 'default');
    ?>
    <table class="cat-form">
      <?php if ($withMode) { ?>
      <tr><th>Mode</th><td>
        <select name="<?php echo $field; ?>_mode">
          <option value="default" <?php echo $mode === 'default' ? 'selected' : ''; ?>>DEFAULT: family or general fallback numbers</option>
          <option value="manual" <?php echo $mode === 'manual' ? 'selected' : ''; ?>>MANUAL: the numbers below</option>
          <option value="measured" <?php echo $mode === 'measured' ? 'selected' : ''; ?>>MEASURED: the approved measurements below (defaults apply until you approve some)</option>
        </select>
        <span class="cat-muted"><?php echo cat_h('Default source: ' . alloc_source_text($default['source'] === 'general' || $family === null ? 'general' : $default['source'])); ?></span>
      </td></tr>
      <?php } ?>
      <?php foreach (ALLOCATION_REQUIREMENT_FIELDS as $key => $label) {
          $saved = $row[$key] ?? null; ?>
      <tr><th><?php echo cat_h($label); ?></th><td>
        <input type="number" step="any" min="0" class="cat-number" name="<?php echo $field . '_' . $key; ?>"
               value="<?php echo $saved === null ? '' : cat_h(rtrim(rtrim((string)$saved, '0'), '.')); ?>"
               placeholder="<?php echo cat_h((string)$base[$key]); ?>">
        <span class="cat-muted">blank = default <?php echo cat_h((string)$base[$key]); ?></span>
      </td></tr>
      <?php } ?>
    </table>
    <?php
}

/* ---------------------------------------------------------------------------
   Result tables
--------------------------------------------------------------------------- */

/** One short line: "Available" or "Unavailable: not enough RAM left". */
function alloc_result_text(array $decision): string
{
    return $decision['allowed'] ? 'Available' : 'Unavailable: ' . implode('; ', $decision['reasons']);
}

/** Which resources failed, as a text like "RAM, Disk". */
function alloc_failed_names(array $decision): string
{
    $names = array();
    foreach ($decision['failures'] as $failure) {
        $names[$failure['resource']] = ALLOCATION_RESOURCES[$failure['resource']] ?? 'Machine';
    }
    return implode(', ', $names);
}

/** The RAM, CPU and disk working for one decision, as in the spec's example. */
/** The review state in words: available, pending review, or accepted with who and when. */
function alloc_review_text(bool $allowed, ?array $alert): string
{
    if ($allowed || $alert === null) {
        return $allowed ? 'not needed' : 'pending review';
    }
    if ($alert['state'] === 'accepted') {
        $note = $alert['review_note'] !== '' ? ' (' . $alert['review_note'] . ')' : '';
        return 'accepted ' . allocation_central_time((int)$alert['reviewed_at']) . $note . '. The game stays unavailable';
    }
    return 'pending review';
}

function alloc_render_calculation(array $decision): void
{
    $failed = array();
    foreach ($decision['failures'] as $failure) {
        $failed[$failure['resource']] = $failure['text'];
    }
    $rows = array();
    $totalRam = $decision['totals']['ram_bytes'];
    $totalDisk = $decision['totals']['disk_bytes'];
    $cores = $decision['totals']['cpu_cores'];
    $rows['ram'] = array(allocation_gb($totalRam), allocation_gb($decision['current']['ram_bytes']), allocation_gb($decision['reserved']['ram_bytes']),
        allocation_gb($decision['requested']['ram_bytes']),
        $totalRam === null ? 'unknown' : allocation_gb($decision['current']['ram_bytes'] + $decision['reserved']['ram_bytes'] + $decision['requested']['ram_bytes']),
        $totalRam === null ? null : $totalRam);
    $rows['disk'] = array(allocation_gb($totalDisk), allocation_gb($decision['current']['disk_bytes']), allocation_gb($decision['reserved']['disk_bytes']),
        allocation_gb($decision['requested']['disk_bytes']) . ' + ' . allocation_gb($decision['requested']['staging_bytes']) . ' staging',
        $totalDisk === null ? 'unknown' : allocation_gb($decision['current']['disk_bytes'] + $decision['reserved']['disk_bytes'] + $decision['requested']['disk_bytes']),
        $totalDisk === null ? null : $totalDisk);
    $rows['cpu'] = array($cores === null ? 'unknown' : $cores . ' cores',
        $decision['current']['cpu_pct'] === null ? 'unknown' : $decision['current']['cpu_pct'] . '% busy',
        $decision['reserved']['cpu_cores'] . ' cores', $decision['requested']['cpu_cores'] . ' cores', '', null);
    ?>
    <table class="cat-table">
      <tr><th>Resource</th><th>Total</th><th>In use now</th><th>Reserved</th><th>This game needs</th><th>In use after</th>
          <th>Used after</th><th>Allowance</th><th>Room left</th><th>Result</th></tr>
      <?php foreach (ALLOCATION_RESOURCES as $key => $label) {
          $projected = $decision['projected_pct'][$key];
          $limit = $decision['limits'][$key];
          $source = $decision['limit_sources'][$key] ?? 'global';
          $left = 'unknown';
          if ($projected !== null) {
              $left = round($limit - $projected, 1) . ' points';
              if ($rows[$key][5] !== null) {
                  $left = allocation_gb(max(0, $rows[$key][5] * $limit / 100 - $rows[$key][5] * $projected / 100)) . ' (' . round($limit - $projected, 1) . ' points)';
              }
          } ?>
      <tr>
        <td><?php echo cat_h($label); ?></td>
        <td><?php echo cat_h($rows[$key][0]); ?></td><td><?php echo cat_h($rows[$key][1]); ?></td><td><?php echo cat_h($rows[$key][2]); ?></td>
        <td><?php echo cat_h($rows[$key][3]); ?></td><td><?php echo cat_h($rows[$key][4]); ?></td>
        <td><?php echo $projected === null ? 'unknown' : cat_h($projected . '%'); ?></td>
        <td><?php echo cat_h($limit . '%'); ?> <span class="cat-muted">(<?php echo cat_h(ALLOCATION_LIMIT_SOURCE_TEXT[$source] ?? $source); ?>)</span></td>
        <td><?php echo cat_h($left); ?></td>
        <td class="<?php echo isset($failed[$key]) ? 'cat-red' : 'cat-ok'; ?>"><?php echo cat_h($failed[$key] ?? 'OK'); ?></td>
      </tr>
      <?php } ?>
    </table>
    <p class="cat-muted">Requirement source: <?php echo cat_h(alloc_source_text($decision['requirement_source'])); ?>.
       Machine reading taken <?php echo cat_h(allocation_central_time((int)$decision['sampled_at'])); ?> (US Central), confidence: <?php echo cat_h($decision['confidence']); ?>.</p>
    <?php
}

/* ---------------------------------------------------------------------------
   A. Dashboard
--------------------------------------------------------------------------- */

/** The dashboard filters from the address. */
function alloc_read_filters(): array
{
    $resource = (string)($_GET['f_resource'] ?? '');
    $status = (string)($_GET['f_status'] ?? 'pending');
    return array(
        'game' => trim((string)($_GET['f_game'] ?? '')),
        'agent' => (int)($_GET['f_agent'] ?? 0),
        'location' => trim((string)($_GET['f_location'] ?? '')),
        'resource' => isset(ALLOCATION_RESOURCES[$resource]) || $resource === 'host' ? $resource : '',
        'status' => in_array($status, array('available', 'accepted'), true) ? $status : 'pending',
    );
}

function alloc_render_dashboard(mysqli $db, string $prefix, array $agents): void
{
    $pairs = allocation_add_review_state($db, $prefix, allocation_pairs($db, $prefix));
    $summary = allocation_summary($pairs);
    $filters = alloc_read_filters();
    $rows = allocation_filter_pairs($pairs, $filters);
    $cities = array_values(array_unique(array_filter(array_map(function ($agent) { return (string)($agent['city_name'] ?? ''); }, $agents))));
    ?>
    <details class="cat-box" id="allocation-dashboard" <?php echo $summary['pending_review'] > 0 || isset($_GET['f_status']) ? 'open' : ''; ?>>
      <summary><strong>A. Resource allocation dashboard</strong>
        <?php if ($summary['pending_review'] > 0) { ?><span class="cat-red"> &mdash; <?php echo (int)$summary['pending_review']; ?> restriction(s) to review</span><?php } ?></summary>
      <table class="cat-table" style="max-width:560px; margin-top:10px">
        <tr><td>Games available for installation</td><td><?php echo (int)$summary['available']; ?></td></tr>
        <tr><td>Games restricted by resources</td><td><?php echo (int)$summary['restricted']; ?></td></tr>
        <tr><td>Restrictions needing review</td><td><?php echo (int)$summary['pending_review']; ?></td></tr>
        <tr><td>Restrictions reviewed and accepted</td><td><?php echo (int)$summary['accepted']; ?> </td></tr>
        <tr><td>Agents with missing, old or incomplete readings</td><td><?php echo (int)$summary['bad_agents']; ?></td></tr>
        <tr><td>Games using default estimates</td><td><?php echo (int)$summary['default_games']; ?></td></tr>
        <tr><td>Games using administrator-set requirements</td><td><?php echo (int)$summary['manual_games']; ?></td></tr>
        <tr><td>Games using approved measured requirements</td><td><?php echo (int)$summary['measured_games']; ?></td></tr>
      </table>
      <form method="get" action="home.php" style="margin-top:12px">
        <input type="hidden" name="m" value="billing"><input type="hidden" name="p" value="billing"><input type="hidden" name="s" value="game_catalog">
        Game <input type="text" name="f_game" value="<?php echo cat_h($filters['game']); ?>" class="cat-input">
        Agent <select name="f_agent"><option value="0">All</option>
          <?php foreach ($agents as $agent) { ?>
            <option value="<?php echo (int)$agent['remote_server_id']; ?>" <?php echo $filters['agent'] === (int)$agent['remote_server_id'] ? 'selected' : ''; ?>><?php echo cat_h($agent['remote_server_name']); ?></option>
          <?php } ?></select>
        Location <select name="f_location"><option value="">All</option>
          <?php foreach ($cities as $city) { ?>
            <option <?php echo $filters['location'] === $city ? 'selected' : ''; ?>><?php echo cat_h($city); ?></option>
          <?php } ?></select>
        Resource <select name="f_resource"><option value="">All</option>
          <?php foreach (ALLOCATION_RESOURCES as $key => $label) { ?>
            <option value="<?php echo $key; ?>" <?php echo $filters['resource'] === $key ? 'selected' : ''; ?>><?php echo cat_h($label); ?></option>
          <?php } ?>
          <option value="host" <?php echo $filters['resource'] === 'host' ? 'selected' : ''; ?>>Machine reading</option></select>
        Show <select name="f_status">
          <option value="pending" <?php echo $filters['status'] === 'pending' ? 'selected' : ''; ?>>Restrictions (pending review)</option>
          <option value="accepted" <?php echo $filters['status'] === 'accepted' ? 'selected' : ''; ?>>Restrictions (accepted)</option>
          <option value="available" <?php echo $filters['status'] === 'available' ? 'selected' : ''; ?>>Available</option></select>
        <button type="submit" class="cat-button">Filter</button>
      </form>
      <?php alloc_render_restriction_table($rows); ?>
    </details>
    <?php
}

function alloc_render_restriction_table(array $rows): void
{
    if (!$rows) {
        echo '<p>Nothing matches.</p>';
        return;
    }
    ?>
    <table class="cat-table" style="margin-top:10px">
      <tr><th>Game</th><th>Location</th><th>Remote agent</th><th>Reason</th><th>Required</th><th>Available</th>
          <th>Projected use</th><th>Allowance</th><th>Review status</th><th></th></tr>
      <?php foreach ($rows as $pair) {
          $d = $pair['decision']; ?>
      <tr>
        <td><?php echo cat_h($pair['game_name']); ?></td>
        <td><?php echo cat_h($pair['location']); ?></td>
        <td><?php echo cat_h($pair['agent_name']); ?></td>
        <td><?php echo cat_h($d['allowed'] ? 'Available' : implode('; ', $d['reasons'])); ?></td>
        <td>RAM <?php echo cat_h(allocation_gb($d['requested']['ram_bytes'])); ?>, CPU <?php echo cat_h((string)$d['requested']['cpu_cores']); ?>,
            disk <?php echo cat_h(allocation_gb($d['requested']['disk_bytes'])); ?></td>
        <td>RAM <?php echo cat_h(allocation_gb($d['totals']['ram_bytes'] === null ? null : $d['totals']['ram_bytes'] - $d['current']['ram_bytes'] - $d['reserved']['ram_bytes'])); ?>,
            disk <?php echo cat_h(allocation_gb($d['totals']['disk_bytes'] === null ? null : $d['totals']['disk_bytes'] - $d['current']['disk_bytes'] - $d['reserved']['disk_bytes'])); ?></td>
        <td><?php foreach (ALLOCATION_RESOURCES as $key => $label) {
            echo cat_h($label . ' ' . ($d['projected_pct'][$key] === null ? '?' : $d['projected_pct'][$key] . '%')) . '<br>';
        } ?></td>
        <td><?php foreach (ALLOCATION_RESOURCES as $key => $label) {
            echo cat_h($label . ' ' . $d['limits'][$key] . '%') . '<br>';
        } ?></td>
        <td><?php echo $d['allowed'] ? 'Available' : (($pair['review'] ?? '') === 'accepted' ? 'Accepted restriction' : '<strong class="cat-red">Pending review</strong>'); ?></td>
        <td><a href="<?php echo cat_url(array('home_cfg_id' => $pair['home_cfg_id'], 'agent' => $pair['agent_id'])); ?>#agent-<?php echo (int)$pair['agent_id']; ?>">Review</a></td>
      </tr>
      <?php } ?>
    </table>
    <?php
}

/* ---------------------------------------------------------------------------
   B and C. Global defaults and agent allowances
--------------------------------------------------------------------------- */

/** What changing the global or agent settings would do: how many games are open now and after, and which results flip. */
function alloc_render_impact(array $before, array $after): void
{
    $flips = array();
    foreach ($before as $index => $pair) {
        $was = $pair['decision']['allowed'];
        $will = $after[$index]['decision']['allowed'];
        if ($was !== $will) {
            $flips[] = $pair['game_name'] . ' on ' . $pair['agent_name'] . ': ' . ($was ? 'available' : 'unavailable') . ' becomes ' . ($will ? 'available' : 'unavailable');
        }
    }
    ?>
    <div class="cat-flash-ok" style="background:rgba(255,193,7,0.22); color:inherit; border-color:#d9a400">
      <strong>Preview (nothing is saved yet).</strong>
      Available now: <?php echo count(array_filter(array_column(array_column($before, 'decision'), 'allowed'))); ?> of <?php echo count($before); ?>.
      With these settings: <?php echo count(array_filter(array_column(array_column($after, 'decision'), 'allowed'))); ?> of <?php echo count($after); ?>.
      <?php if ($flips) { ?><ul><?php foreach ($flips as $text) { echo '<li>' . cat_h($text) . '</li>'; } ?></ul>
      <?php } else { ?>No game changes between available and unavailable.<?php } ?>
    </div>
    <?php
}

function alloc_render_global_and_agents(mysqli $db, string $prefix, string $csrf, array $agents): void
{
    $global = storefront_load_headroom($db, $prefix);
    $limitRows = allocation_all_limit_rows($db, $prefix);
    $requirementRows = allocation_all_requirement_rows($db, $prefix);
    $agentIds = array_map(function ($agent) { return (int)$agent['remote_server_id']; }, $agents);
    $previewing = ($_POST['action'] ?? '') === 'preview_global';
    $changes = null;
    if ($previewing) {
        list($changes, $error) = allocation_global_changes($_POST, $agentIds);
        if ($error !== '') {
            cat_set_flash('err', array($error));
            $changes = null;
        }
    }
    $before = $changes === null ? array() : allocation_pairs($db, $prefix);
    $after = $changes === null ? array() : allocation_pairs($db, $prefix, $changes);
    if ($changes !== null) {
        allocation_apply_changes($changes, $limitRows, $requirementRows, $global); // the form shows what was typed
    }
    ?>
    <details class="cat-box" id="allocation-global" <?php echo $previewing ? 'open' : ''; ?>>
      <summary><strong>B. Global defaults</strong> and <strong>C. Remote agent allowances</strong></summary>
      <?php if ($changes !== null) { alloc_render_impact($before, $after); } ?>
      <form method="post" action="<?php echo cat_url(); ?>">
        <input type="hidden" name="csrf" value="<?php echo cat_h($csrf); ?>">
        <h3>B. Global allowances</h3>
        <p class="cat-muted">The most of an agent that may be in use after an install. Everything inherits these unless a game, an agent or a game on an agent sets its own.
           Disk is also a hard limit: the install and its staging space must physically fit, whatever the allowance says.</p>
        <?php
        foreach (ALLOCATION_RESOURCES as $key => $label) {
            echo '<div>' . cat_h($label) . ' ';
            alloc_slider('global_' . $key, (int)$global[$key], false, (int)$global[$key], 'global');
            echo '</div>';
        }
        ?>
        <h3>B. Fallback requirement for games of unknown family</h3>
        <p class="cat-muted">Used when a game matches no known game family. A blank box keeps the built-in number shown in grey. Games of a known family use that family's numbers
           (shown under "D" on each game's page).</p>
        <?php alloc_requirement_boxes('fallback', $requirementRows[0] ?? null, '', false, $requirementRows[0] ?? null); ?>
        <h3>C. Remote agent allowances</h3>
        <p class="cat-muted">Override the global allowance for every game on one agent. Inherit leaves the global number in charge.</p>
        <table class="cat-table">
          <tr><th>Agent</th><th>Location</th><th>Allowances</th></tr>
          <?php foreach ($agents as $agent) {
              $agentId = (int)$agent['remote_server_id'];
              $inherited = placement_resolve_limits($global); ?>
          <tr><td><?php echo cat_h($agent['remote_server_name']); ?></td><td><?php echo cat_h((string)($agent['city_name'] ?? '')); ?></td><td>
            <?php alloc_limit_sliders('agent' . $agentId, $limitRows[$agentId . ':0'] ?? array('cpu' => null, 'ram' => null, 'disk' => null), true, $inherited); ?>
            <a href="?m=status_history&amp;p=chart&amp;rhost_id=<?php echo $agentId; ?>&amp;range=24h">Resource history</a>
          </td></tr>
          <?php } ?>
        </table>
        <p style="margin-top:12px">
          <button type="submit" name="action" value="preview_global" class="cat-button">Preview</button>
          <button type="submit" name="action" value="save_global" class="cat-button">Save</button>
        </p>
      </form>
    </details>
    <?php
}

/* ---------------------------------------------------------------------------
   D and E. One game
--------------------------------------------------------------------------- */

function alloc_render_game(mysqli $db, string $prefix, string $csrf, array $game): void
{
    $homeCfgId = (int)$game['home_cfg_id'];
    $gameKey = (string)($game['game_key'] ?? '');
    $agents = catalog_admin_agents($db, $prefix);
    $agentIds = array_map(function ($agent) { return (int)$agent['remote_server_id']; }, $agents);
    $global = storefront_load_headroom($db, $prefix);
    $limitRows = allocation_all_limit_rows($db, $prefix);
    $requirementRows = allocation_all_requirement_rows($db, $prefix);

    $previewing = ($_POST['action'] ?? '') === 'preview_allocation' && (int)($_POST['home_cfg_id'] ?? 0) === $homeCfgId;
    $changes = null;
    if ($previewing) {
        list($changes, $error) = allocation_game_changes($_POST, $homeCfgId, $agentIds);
        if ($error !== '') {
            cat_set_flash('err', array($error));
            $changes = null;
        }
    }
    $current = allocation_pairs($db, $prefix, array(), $homeCfgId);
    $proposed = $changes === null ? array() : allocation_pairs($db, $prefix, $changes, $homeCfgId);
    if ($changes !== null) {
        allocation_apply_changes($changes, $limitRows, $requirementRows, $global); // the form shows what was typed
    }
    $general = $requirementRows[0] ?? null;
    $mine = $requirementRows[$homeCfgId] ?? null;
    $demand = placement_effective_demand($gameKey, 1, $mine, $general, null);
    $none = array('cpu' => null, 'ram' => null, 'disk' => null);
    $focusAgent = (int)($_GET['agent'] ?? 0);
    $openAlerts = allocation_alert_open_for_game($db, $prefix, $homeCfgId);
    ?>
    <h3 id="allocation">Resource allocation for this game</h3>
    <?php if ($changes !== null) { alloc_render_impact($current, $proposed); } ?>
    <form method="post" action="<?php echo cat_url(array('home_cfg_id' => $homeCfgId)); ?>">
      <input type="hidden" name="csrf" value="<?php echo cat_h($csrf); ?>">
      <input type="hidden" name="home_cfg_id" value="<?php echo $homeCfgId; ?>">
      <div class="cat-box">
        <h3>D. Requirements for <?php echo cat_h($game['game_name']); ?></h3>
        <p>Currently using: <strong><?php echo cat_h(alloc_source_text($demand['source'])); ?></strong>
           (for 1 slot: RAM <?php echo cat_h(number_format($demand['ram_bytes'] / 1073741824, 2)); ?> GB,
           CPU <?php echo cat_h((string)$demand['cpu_cores']); ?> cores, disk <?php echo cat_h(number_format($demand['disk_bytes'] / 1073741824, 1)); ?> GB
           plus <?php echo cat_h(number_format($demand['staging_bytes'] / 1073741824, 1)); ?> GB staging).
           Each number's source: <?php
           $parts = array();
           foreach (ALLOCATION_REQUIREMENT_FIELDS as $key => $label) {
               $parts[] = $label . ' = ' . alloc_source_text($demand['sources'][$key]);
           }
           echo cat_h(implode('; ', $parts)); ?>.</p>
        <p class="cat-muted">Measured data is reviewed below the form. Raw measurements never replace these numbers by themselves.</p>
        <?php alloc_requirement_boxes('req', $mine, $gameKey, true, $general); ?>
        <h4>Allowance for this game on every agent</h4>
        <?php alloc_limit_sliders('game', $limitRows['0:' . $homeCfgId] ?? $none, true, placement_resolve_limits($global)); ?>
      </div>
      <div class="cat-box">
        <h3>E. This game on each agent</h3>
        <?php foreach ($current as $index => $pair) {
            $agentId = $pair['agent_id'];
            $inherited = placement_resolve_limits($global, $limitRows['0:' . $homeCfgId] ?? null, $limitRows[$agentId . ':0'] ?? null);
            $shown = $changes === null ? $pair : $proposed[$index]; ?>
        <details id="agent-<?php echo $agentId; ?>" <?php echo $focusAgent === $agentId || $previewing ? 'open' : ''; ?> style="margin-bottom:10px">
          <summary><strong><?php echo cat_h($pair['agent_name']); ?></strong> <?php echo cat_h($pair['location'] !== '' ? '(' . $pair['location'] . ')' : ''); ?>
            &mdash; now: <span class="<?php echo $pair['decision']['allowed'] ? 'cat-ok' : 'cat-red'; ?>"><?php echo cat_h($pair['os_reason'] !== '' ? $pair['os_reason'] : alloc_result_text($pair['decision'])); ?></span>
            <?php if ($changes !== null && $pair['os_reason'] === '') { ?>
              &rarr; with changes: <span class="<?php echo $shown['decision']['allowed'] ? 'cat-ok' : 'cat-red'; ?>"><?php echo cat_h(alloc_result_text($shown['decision'])); ?></span>
            <?php } ?></summary>
          <?php if ($pair['os_reason'] !== '') { ?>
            <p>This game cannot run on this agent: <?php echo cat_h($pair['os_reason']); ?>. Allowances do not apply.</p>
          <?php } else { ?>
            <p class="cat-muted">Checked for <?php echo (int)$pair['slots']; ?> player slot(s), the smallest order.
               Causes now: <?php echo cat_h($pair['decision']['allowed'] ? 'none' : alloc_failed_names($pair['decision'])); ?>.
               Review status: <?php echo cat_h(alloc_review_text($pair['decision']['allowed'], $openAlerts[$agentId] ?? null)); ?>.</p>
            <?php if (!$pair['decision']['allowed'] && ($openAlerts[$agentId]['state'] ?? '') === 'pending') { ?>
              <p><input type="text" name="review_note_<?php echo $agentId; ?>" maxlength="500" class="cat-wide" placeholder="Optional note: why the restriction is right">
                 <button type="submit" name="accept_agent" value="<?php echo $agentId; ?>" class="cat-button"
                         onclick="return confirm('Accept this restriction? The game stays unavailable on this agent.')">Accept restriction</button></p>
            <?php } ?>
            <?php alloc_render_calculation($shown['decision']); ?>
            <h4>Allowance for this game on this agent</h4>
            <?php alloc_limit_sliders('pair' . $agentId, $limitRows[$agentId . ':' . $homeCfgId] ?? $none, true, $inherited); ?>
            <p><a href="?m=status_history&amp;p=chart&amp;rhost_id=<?php echo $agentId; ?>&amp;range=24h">Resource history for this agent</a></p>
          <?php } ?>
        </details>
        <?php } ?>
      </div>
      <p>
        <button type="submit" name="action" value="preview_allocation" class="cat-button">Preview</button>
        <button type="submit" name="action" value="save_allocation" class="cat-button">Save requirements and allowances</button>
        <button type="submit" name="action" value="reset_requirements" class="cat-button"
                onclick="return confirm('Put this game back on the default requirements?')">Reset requirements to defaults</button>
      </p>
    </form>
    <?php
    alloc_render_measured($db, $prefix, $csrf, $game, measured_current_fields($gameKey, $mine, $general));
}

/** One line of figures: "RAM 4.20 GB peak, 3.90 GB P95". */
function alloc_measured_figures(array $figures): string
{
    return sprintf('RAM %s GB peak, %s GB P95; CPU %s cores peak, %s cores P95; install %s GB',
        number_format($figures['ram_peak_b'] / 1073741824, 2), number_format($figures['ram_p95_b'] / 1073741824, 2),
        $figures['cpu_peak'], $figures['cpu_p95'], number_format($figures['install_b'] / 1073741824, 1));
}

/** Review of measured requirements: figures beside the current numbers, a recommendation, and the build and approve buttons. */
function alloc_render_measured(mysqli $db, string $prefix, string $csrf, array $game, array $current): void
{
    $homeCfgId = (int)$game['home_cfg_id'];
    $review = measured_review_game($db, $prefix, $homeCfgId, (string)($game['game_key'] ?? ''), $current, time());
    $figures = $review['figures'];
    $profile = $review['profile'];
    ?>
    <div class="cat-box" id="measured">
      <h3>F. Measured requirements</h3>
      <?php if ($review['needs_review']) { ?>
        <p class="cat-red"><strong>Needs review:</strong> the approved numbers are for build <?php echo cat_h($profile['approved_build']); ?>,
           but build <?php echo cat_h($profile['current_build'] !== '' ? $profile['current_build'] : '(not set)'); ?> is installed now.
           The approved numbers stay in use until you approve again.</p>
      <?php } ?>
      <p>Installed build: <strong><?php echo cat_h($figures['build'] !== '' ? $figures['build'] : 'not set'); ?></strong>.
         Last 30 days for this build: <?php echo (int)$figures['active_samples']; ?> samples with players (most players seen: <?php echo (int)$figures['max_players']; ?>),
         <?php echo (int)$figures['idle_samples']; ?> idle, <?php echo (int)$figures['unknown_samples']; ?> unknown or incomplete;
         <?php echo count($figures['instances']); ?> game server(s) measured; operating system: <?php echo cat_h($figures['platforms'] ? implode(', ', $figures['platforms']) : 'unknown'); ?>;
         newest sample: <?php echo $figures['last_sample_at'] ? cat_h(allocation_central_time($figures['last_sample_at'])) : 'none'; ?>.</p>
      <?php if ($figures['active_samples'] > 0) { ?>
        <p>Measured: <?php echo cat_h(alloc_measured_figures($figures)); ?>.</p>
      <?php } ?>
      <p>Confidence: <strong><?php echo $review['reliable'] ? 'reliable' : 'not reliable'; ?></strong>.
         <?php echo cat_h(implode(' ', $review['problems'])); ?></p>
      <?php if ($review['recommended'] !== null) { $r = $review['recommended']; ?>
        <table class="cat-table">
          <tr><th></th><th>RAM base MB</th><th>RAM per slot MB</th><th>CPU base cores</th><th>CPU per slot cores</th><th>Disk GB</th><th>Staging GB</th></tr>
          <tr><td>Current</td><?php foreach ($current as $value) { echo '<td>' . cat_h((string)$value) . '</td>'; } ?></tr>
          <tr><td>Recommended</td><?php foreach ($r as $value) { echo '<td>' . cat_h((string)$value) . '</td>'; } ?></tr>
        </table>
      <?php } ?>
      <form method="post" action="<?php echo cat_url(array('home_cfg_id' => $homeCfgId)); ?>#measured" style="margin-top:10px">
        <input type="hidden" name="csrf" value="<?php echo cat_h($csrf); ?>">
        <input type="hidden" name="home_cfg_id" value="<?php echo $homeCfgId; ?>">
        Installed game build: <input type="text" name="game_build" maxlength="64" value="<?php echo cat_h((string)($profile['current_build'] ?? '')); ?>">
        <button type="submit" name="action" value="save_build" class="cat-button">Save build</button>
        <button type="submit" name="action" value="approve_measured" class="cat-button" <?php echo $review['reliable'] ? '' : 'disabled'; ?>
                onclick="return confirm('Approve these measured requirements and switch this game to MEASURED?')">Approve measured requirements</button>
        <span class="cat-muted">Measurements are only collected and matched while a build is set.</span>
      </form>
    </div>
    <?php
}

<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php
// Session and login setup must run before any HTML is sent.
require_once(__DIR__ . '/includes/login_required.php');
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/configuration_quote.php');
require_once(__DIR__ . '/includes/featured_recency.php');
require_once __DIR__ . '/includes/brand.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Server - <?php echo billing_brand_e('name'); ?></title>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
    <style>
        /* Order-only rules. Page, button, form and panel styles come from css/header.css. */
        .order-layout { display: flex; gap: 24px; align-items: flex-start; flex-wrap: wrap; }
        .order-media { flex: 0 1 420px; max-width: 100%; }
        .order-media img { width: 100%; height: auto; aspect-ratio: 460 / 215; object-fit: contain; background: #0b0f14; border-radius: var(--radius); display: block; }
        .order-media-title { margin: 10px 0 6px; text-align: center; }
        .order-media-desc { color: var(--muted); max-width: 100%; word-break: break-word; }
        .order-form-card { flex: 1 1 500px; max-width: 100%; }
        .order-form-table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .order-form-table td { padding: 8px 6px; vertical-align: middle; }
        .order-form-table td:first-child { width: 34%; }
        .order-form-table tr + tr { border-top: 1px solid var(--line, #ddd); }
        .order-form-table .order-section-label { color: #a65700; font-size: 0.8rem; font-weight: 900; letter-spacing: 0.08em; text-transform: uppercase; vertical-align: top; padding-top: 14px; }
        .order-form-table input[type="text"],
        .order-form-table input[type="number"],
        .order-form-table select,
        .order-form-table textarea { width: 100%; min-height: 40px; }
        .order-form-table input[type="radio"] { margin-right: 8px; }
        .location-option { margin-bottom: 8px; }
        .location-unavailable { color: var(--muted, #777); }
        .content-panel { border: 1px solid var(--orange-strong, #f5a04a); border-radius: var(--radius); background: #fff8ec; padding: 0; }
        .content-panel-head { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; padding: 8px 12px; cursor: pointer; list-style: none; }
        .content-panel-head::-webkit-details-marker { display: none; }
        .content-panel-head::after { content: "\25BE"; margin-left: auto; color: #8a6a3a; }
        .content-panel[open] > .content-panel-head::after { content: "\25B4"; }
        .content-panel-sel { color: #7a5a2a; font-size: 0.9rem; }
        .content-panel-body { padding: 0 12px 10px; }
        .content-scroll { max-height: 320px; overflow-y: auto; margin-top: 6px; padding-right: 4px; }
        .content-filter { width: 100%; box-sizing: border-box; padding: 6px 8px; margin-top: 6px; }
        .content-panel-badge { background: var(--orange-strong, #f5a04a); color: #101215; font-weight: 850; padding: 2px 8px; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.04em; }
        .content-list { margin: 8px 0 0; padding: 0; list-style: none; }
        .content-list li { margin-bottom: 6px; padding: 6px 10px; background: #fff; border: 1px solid var(--line, #ddd); }
        .content-list li.content-forced { border-color: var(--orange-strong, #f5a04a); }
        .content-list label { cursor: pointer; display: block; }
        .content-list input[type="checkbox"] { width: 18px; height: 18px; margin-right: 8px; vertical-align: middle; }
        .content-tag { color: var(--muted); font-size: 0.8rem; border: 1px solid var(--line, #ddd); padding: 0 6px; }
        .content-requires { margin: 4px 0 0 28px; font-size: 0.85rem; font-weight: 650; color: #8a4b00; }
        .content-desc { margin: 2px 0 0 28px; font-size: 0.9rem; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; cursor: pointer; }
        .content-desc.open { display: block; }
        .content-note { margin: 8px 0 0; }
        .content-os-note { color: #8a4b00; font-size: 0.8rem; font-weight: 650; }
        .content-list li.content-unavailable { opacity: 0.55; }
        .content-list li.content-unavailable label { cursor: not-allowed; }
        .content-dialog { position: fixed; inset: 0; z-index: 1000; display: flex; align-items: center; justify-content: center; background: rgba(0, 0, 0, 0.55); }
        .content-dialog[hidden] { display: none; }
        .content-dialog-box { width: calc(100% - 32px); max-width: 440px; padding: 20px; background: #fff; border-radius: var(--radius, 6px); }
        .content-dialog-box ul { margin: 8px 0 16px; padding-left: 20px; }
        .order-pick { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin-bottom: 10px; }
        .order-pick select, .order-form-table .order-pick input[type="number"] { width: auto; min-width: 90px; }
        .order-toggle { display: inline-flex; flex-wrap: wrap; gap: 6px; }
        .order-toggle button { min-height: 40px; padding: 0 14px; border: 1px solid var(--line, #444); border-radius: var(--radius); background: transparent; color: inherit; font: inherit; cursor: pointer; }
        .order-toggle button.active { background: var(--orange-strong); border-color: var(--orange-strong); color: #101215; font-weight: 850; }
        .order-pricing { line-height: 1.5; word-break: break-word; }
        .order-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .order-actions .gsw-btn, .order-actions .gsw-btn-secondary { flex: 0 0 auto; }
        .tier-option { display: inline-block; margin: 0 10px 8px 0; }
        .offer-pricing-fields { display: none; }
        .offer-pricing-fields.offer-pricing-active { display: block; }
        @media (max-width: 768px) {
            .order-layout { gap: 12px; }
            .order-media { flex: 1 1 100%; }
            .order-form-card { flex: 1 1 100%; padding: 10px; }
            .order-form-table,
            .order-form-table tbody,
            .order-form-table tr,
            .order-form-table td { display: block; width: 100%; }
            .order-form-table td:first-child { width: 100%; padding-bottom: 2px; }
            .order-form-table td { padding: 6px 4px; }
            .order-actions .gsw-btn,
            .order-actions .gsw-btn-secondary { flex: 1 1 140px; }
        }
    </style>
</head>
<body>
<?php

/*
This is the "order gameserver" page. It lists the enabled catalog locations for one game and has
the "Add to Cart" button. The game is selected from the serverlist page by a GET of home_cfg_id.
When the user clicks "Add to Cart", the next page is add_to_cart.php.

Every price shown here is informational only — add_to_cart.php recomputes the authoritative total
on the server from the live catalog offer before creating the invoice. The browser never sets a
price; it only sends offer_id, period, quantity, and (depending on pricing mode) slots or a tier key.
*/

/** @var string $table_prefix Table prefix for database tables */

$db = billing_get_db();
if (!($db instanceof mysqli)) {
    die("Connection failed.");
}

include(__DIR__ . '/includes/top.php');
include(__DIR__ . '/includes/menu.php');

function order_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function order_price_is_free($value): bool
{
    return ((int) round(((float)$value) * 100)) === 0;
}

$homeCfgId = (int)($_REQUEST['home_cfg_id'] ?? 0);
$orderErrorMessage = isset($_GET['error_message']) ? trim((string)$_GET['error_message']) : '';

if ($homeCfgId <= 0) {
    // Fall back to listing every game with at least one enabled offer.
    $games = catalog_load_enabled_games($db, $table_prefix);
    ?>
    <div class="order-shell">
      <div class="clearfix">
      <?php foreach ($games as $g): ?>
        <div class="float-left p-30-20 order-catalog-item">
          <?php echo order_e($g['display_name']); ?><br>
          <a href="order.php?home_cfg_id=<?php echo (int)$g['home_cfg_id']; ?>" class="gsw-btn">Order Now</a>
        </div>
      <?php endforeach; ?>
      </div>
    </div>
    <?php
    billing_maybe_close_db($db);
    include(__DIR__ . '/includes/footer.php');
    echo '</body></html>';
    exit;
}

$offers = catalog_load_offers_for_game($db, $table_prefix, $homeCfgId);

$gameRes = $db->query("SELECT game_name, game_key, home_cfg_file FROM {$table_prefix}config_homes WHERE home_cfg_id = " . (int)$homeCfgId . " LIMIT 1");
$gameRow = $gameRes ? $gameRes->fetch_assoc() : null;

if (!$gameRow || empty($offers)) {
    error_log("billing order.php: home_cfg_id={$homeCfgId} not found or has no enabled catalog offers");
    echo "<p class='error'>The requested game could not be found or is no longer available.</p>";
    echo "<p><a href='serverlist.php'>Back to server list</a></p>";
    billing_maybe_close_db($db);
    include(__DIR__ . '/includes/footer.php');
    echo '</body></html>';
    exit;
}

$gameDetails = catalog_load_game_details($db, $table_prefix, $homeCfgId);
$displayName = $gameDetails['display_name'] !== '' ? $gameDetails['display_name'] : (string)$gameRow['game_name'];
billing_featured_record_view($db, $table_prefix, billing_product_game_identity($gameRow));
$picture = $gameDetails['img_url'];
if ($picture === '') {
    $picture = catalog_guess_image((string)($gameRow['home_cfg_file'] ?? ''), catalog_list_images(game_image_directory()));
}
$imgSrc = billing_image_url($picture);
if ($imgSrc === '') { $imgSrc = panel_asset_url('images/map_none.png'); }

$is_logged_in = (isset($_SESSION['website_user_id']) && !empty($_SESSION['website_user_id'])) || (isset($_SESSION['website_username']) && !empty($_SESSION['website_username']));

$cities = storefront_load_cities($db, $table_prefix);
$requestedRegion = strtolower(trim((string)($_GET['region'] ?? '')));
$regionNames = array();
foreach ($cities as $city) {
    $regionName = trim((string)($city['region_name'] ?? '')) ?: 'Other';
    $regionNames[strtolower(preg_replace('/[^a-z0-9]+/i', '-', $regionName))] = $regionName;
}
if ($requestedRegion !== '' && !isset($regionNames[$requestedRegion])) {
    $orderErrorMessage = 'That location region is not available. Choose a region from the catalog again.';
    $requestedRegion = '';
}
$minimums = array_filter(array_map(fn($o) => storefront_min_slots($db, $table_prefix, $o), $offers));
$minSlots = $minimums ? min($minimums) : 1;
$maxSlots = max(array_column($offers, 'slot_max_qty'));
require_once __DIR__ . '/includes/order_options.php';
require_once __DIR__ . '/includes/order_content.php';
// The operating system of each offer's agent, so the form can switch off content that does not run on it.
$offerOs = array();
foreach ($offers as $offerRow) {
    $offerOs[(int)$offerRow['offer_id']] = order_content_os((string)($offerRow['server_os'] ?? ''));
}
$periodDiscounts = order_period_discounts($db, $table_prefix);
$defaultSlots = storefront_default_slots($minSlots, $maxSlots);
$quote = storefront_quote($db, $table_prefix, $offers, $defaultSlots, $cities);
$bestMax = (int)($quote['best_max'] ?? 0);
if ($bestMax > 0) {
    $maxSlots = $bestMax;
    $defaultSlots = max($minSlots, min($maxSlots, $defaultSlots));
    $quote = storefront_quote($db, $table_prefix, $offers, $defaultSlots, $cities);
}
$locationGroups = storefront_visible_location_groups(storefront_build_location_groups($offers, $cities));
if ($requestedRegion !== '') {
    $locationGroups = array_values(array_filter($locationGroups, function ($group) use ($requestedRegion) {
        return strtolower(preg_replace('/[^a-z0-9]+/i', '-', (string)$group['region'])) === $requestedRegion;
    }));
    if (!$locationGroups) {
        $orderErrorMessage = 'This game is not sold in the selected region. Choose another region.';
    }
}
?>
<div class="order-shell">
<div class="order-layout">
<div class="order-media decorative-bottom">
<img src="<?php echo order_e($imgSrc); ?>" alt="<?php echo order_e($displayName); ?>"
     onerror="this.style.visibility='hidden'; this.onerror=null;">
<center class="order-media-title"><b><?php echo order_e($displayName); ?></b></center>
<?php if ($gameDetails['description'] !== ''): ?><p class="order-media-desc"><?php echo order_e($gameDetails['description']); ?></p><?php endif; ?>
</div>
<div class="order-form-card">
<?php if ($orderErrorMessage !== ''): ?>
<p class="error"><?php echo order_e($orderErrorMessage); ?></p>
<?php endif; ?>
<form id="configuration" method="post" action="add_to_cart.php">
<table class="order-form-table">
    <input type="hidden" name="home_cfg_id" value="<?php echo (int)$homeCfgId; ?>">
    <input type="hidden" name="remote_control_password" value="">
    <input type="hidden" name="ftp_password" value="">

    <input type="hidden" name="tier_key" id="submitTierKey" value="">
    <input type="hidden" name="period" id="submitPeriod" value="monthly">
<tr>
<td class="order-section-label">Game Server Name</td>
<td align="left">
<input type="text" name="home_name" size="40" value="<?php echo order_e($displayName); ?>">
</td>
</tr>
<?php
require_once __DIR__ . '/includes/subdomain_bridge.php';
$sdCtx = billing_sd_load($db, $table_prefix);
if ($sdCtx):
    $sdDomains = sd_all_domains($sdCtx[1]);
    $sdSharedDomains = sd_domains($sdCtx[1]);
    $sdNodeDomains = sd_node_domains($sdCtx[1]);
    $sdName = isset($_GET['sd_name']) ? preg_replace('/[^a-z0-9-]/', '', strtolower((string)$_GET['sd_name'])) : '';
?>
<tr>
<td class="order-section-label">Free Server Address</td>
<td align="left">
<input type="text" id="sd_name" name="sd_name" maxlength="32" value="<?php echo order_e($sdName); ?>" autocomplete="off" placeholder="my-server (optional)" style="width:55%;display:inline-block;">
<select id="sd_domain" name="sd_domain" style="width:40%;display:inline-block;">
<?php foreach ($sdDomains as $sdD): ?>
<option value="<?php echo order_e($sdD); ?>" data-node="<?php echo in_array($sdD, $sdSharedDomains, true) ? 0 : (int)array_search($sdD, $sdNodeDomains, true); ?>">.<?php echo order_e($sdD); ?></option>
<?php endforeach; ?>
</select>
<div id="sd_status" style="min-height:1.4em;margin-top:4px;"></div>
<?php echo sd_live_check_js('subdomain_check.php?home_cfg_id=' . (int)$homeCfgId, 'sd_name', 'sd_domain', 'sd_status'); ?>
</td>
</tr>
<?php endif; ?>
<tr>
  <td class="order-section-label">Location</td>
  <td align="left">
<?php
$first = true;
foreach ($locationGroups as $group): ?>
  <div class="location-region"><b><?php echo order_e($group['region']); ?></b></div>
  <?php foreach ($group['cities'] as $city):
      $cid = (int)$city['location_id'];
      $id = (int)($quote['locations'][$cid] ?? 0);
      $locationMax = $id ? (int)($quote['max_slots'][$id] ?? 0) : 0;
  ?>
  <label class="location-option<?php if (!$id) echo ' location-unavailable'; ?>" style="display:block">
    <input type="radio" name="offer_id" data-city="<?php echo $cid; ?>" value="<?php echo $id; ?>"
       data-os="<?php echo $id ? order_e($offerOs[$id] ?? '') : ''; ?>" required <?php if (!$id) echo 'disabled'; elseif ($id === (int)$quote['best_location']) { echo 'checked'; $first = false; } ?>>
    <?php echo order_e($city['name']); ?> <?php if ($id): ?><span>&mdash; Max Players <?php echo $locationMax; ?></span><?php else: ?><span>&mdash; Unavailable</span><?php endif; ?>
  </label>
  <?php endforeach; ?>
<?php endforeach; ?>
  </td>
</tr>
<?php $gameContent = catalog_load_game_content($db, $table_prefix, (int)$homeCfgId); ?>
<?php if (!empty($gameContent)): ?>
<tr>
  <td class="order-section-label">Server content</td>
  <td align="left">
    <details class="content-panel" id="contentPanel">
      <summary class="content-panel-head">
        <span class="content-panel-badge">Mods &amp; extras</span>
        <b><?php echo count($gameContent); ?> available</b>
        <span class="content-panel-sel" id="contentSel">none selected</span>
      </summary>
      <div class="content-panel-body">
<?php if (count($gameContent) > 8): ?>
      <input type="search" class="content-filter" id="contentFilter" placeholder="Filter <?php echo count($gameContent); ?> items" aria-label="Filter server content">
<?php endif; ?>
      <div class="content-scroll">
      <ul class="content-list">
<?php foreach ($gameContent as $contentItem): ?>
        <li>
          <label>
            <input type="checkbox" name="content[]" value="<?php echo (int)$contentItem['addon_id']; ?>" class="content-input"
                   data-name="<?php echo order_e($contentItem['name']); ?>"
                   data-os-support="<?php echo order_e($contentItem['os_support']); ?>"
                   data-requires="<?php echo order_e(json_encode($contentItem['requires'])); ?>">
            <b><?php echo order_e($contentItem['name']); ?></b> <span class="content-tag"><?php echo order_e($contentItem['type_label']); ?></span> <span class="content-os-note"></span>
          </label>
<?php if (!empty($contentItem['requires'])): ?>
          <div class="content-requires">Requires: <?php echo order_e(implode(', ', $contentItem['requires'])); ?> (added automatically)</div>
<?php endif; ?>
<?php if ($contentItem['description'] !== ''): ?>
          <div class="muted content-desc" title="Click to show all"><?php echo order_e($contentItem['description']); ?></div>
<?php endif; ?>
        </li>
<?php endforeach; ?>
      </ul>
      </div>
      <p class="muted content-note">Tick what you want on your server. Anything it needs is ticked for you. Items that do not run on the location's operating system are switched off.</p>
      </div>
    </details>
    <div class="content-dialog" id="contentDialog" role="alertdialog" aria-modal="true" aria-labelledby="contentDialogTitle" hidden>
      <div class="content-dialog-box">
        <h3 id="contentDialogTitle">Server content changed</h3>
        <p id="contentDialogText"></p>
        <ul id="contentDialogList"></ul>
        <button type="button" id="contentDialogOk">OK</button>
      </div>
    </div>
    <script>
    (function () {
      var boxes = Array.prototype.slice.call(document.querySelectorAll('.content-input'));
      var byName = {};
      boxes.forEach(function (b) { byName[b.getAttribute('data-name')] = b; });
      function reqs(b) { try { return JSON.parse(b.getAttribute('data-requires') || '[]'); } catch (e) { return []; } }
      function needed() {
        var n = {};
        boxes.forEach(function (b) { if (b.checked) reqs(b).forEach(function (r) { n[r] = true; }); });
        return n;
      }
      function refresh() {
        var n = needed();
        boxes.forEach(function (b) {
          var forced = !!n[b.getAttribute('data-name')];
          if (forced) { b.checked = true; }
          b.disabled = b.getAttribute('data-os-ok') === '0';
          b.parentNode.parentNode.classList.toggle('content-forced', forced);
          b.title = forced ? 'Needed by another item you selected' : '';
        });
        var on = boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.getAttribute('data-name'); });
        var sel = document.getElementById('contentSel');
        if (sel) { sel.textContent = on.length ? on.length + ' selected: ' + on.join(', ') : 'none selected'; }
      }
      var filt = document.getElementById('contentFilter');
      if (filt) { filt.addEventListener('input', function () {
        var q = filt.value.toLowerCase();
        boxes.forEach(function (b) { b.parentNode.parentNode.style.display = (b.parentNode.parentNode.textContent.toLowerCase().indexOf(q) >= 0) ? '' : 'none'; });
      }); }
      Array.prototype.forEach.call(document.querySelectorAll('.content-desc'), function (d) { d.addEventListener('click', function () { d.classList.toggle('open'); }); });
      boxes.forEach(function (b) {
        b.addEventListener('change', function () {
          if (!b.checked && needed()[b.getAttribute('data-name')]) { b.checked = true; }   // cannot untick what a ticked item needs
          refresh();
        });
      });
      // The location chosen decides the operating system. Content that does not run on it is unticked and switched off,
      // and the customer is told what was removed. The server checks again when the order is placed.
      var radios = Array.prototype.slice.call(document.querySelectorAll('input[name="offer_id"]'));
      var dialog = document.getElementById('contentDialog');
      function currentOs() {
        var on = radios.filter(function (r) { return r.checked; })[0];
        return on ? (on.getAttribute('data-os') || '') : '';
      }
      function osOk(b, os) {
        var s = (b.getAttribute('data-os-support') || 'any').toLowerCase();
        return !os || s === 'any' || s === '' || s === os || (os === 'windows' && s === 'win');
      }
      function why(b) {
        var s = (b.getAttribute('data-os-support') || 'any').toLowerCase();
        if (s === 'windows' || s === 'win') { return 'Windows only'; }
        if (s === 'linux') { return 'Linux only'; }
        return 'needs ' + reqs(b).filter(function (r) { return byName[r] && byName[r].getAttribute('data-os-ok') === '0'; }).join(', ');
      }
      function applyOs() {
        var os = currentOs();
        var removed = [];
        boxes.forEach(function (b) { b.setAttribute('data-os-ok', osOk(b, os) ? '1' : '0'); });
        var again = true;
        while (again) {
          again = false;
          boxes.forEach(function (b) {
            if (b.getAttribute('data-os-ok') === '1' && reqs(b).some(function (r) { return byName[r] && byName[r].getAttribute('data-os-ok') === '0'; })) {
              b.setAttribute('data-os-ok', '0');
              again = true;
            }
          });
        }
        boxes.forEach(function (b) {
          var ok = b.getAttribute('data-os-ok') === '1';
          var li = b.parentNode.parentNode;
          li.classList.toggle('content-unavailable', !ok);
          li.querySelector('.content-os-note').textContent = ok ? '' : why(b);
          if (!ok && b.checked) { b.checked = false; removed.push(b.getAttribute('data-name') + ' (' + why(b) + ')'); }
        });
        refresh();
        if (removed.length && dialog) {
          document.getElementById('contentDialogText').textContent = 'The location you chose runs ' + (os === 'windows' ? 'Windows' : 'Linux') + ', so these were removed from Server content:';
          var list = document.getElementById('contentDialogList');
          list.textContent = '';
          removed.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; list.appendChild(li); });
          dialog.hidden = false;
          document.getElementById('contentDialogOk').focus();
        }
      }
      if (dialog) {
        var closeDialog = function () { dialog.hidden = true; };
        document.getElementById('contentDialogOk').addEventListener('click', closeDialog);
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !dialog.hidden) { closeDialog(); } });
      }
      radios.forEach(function (r) { r.addEventListener('change', applyOs); });
      applyOs();
    })();
    </script>
  </td>
</tr>
<?php endif; ?>
<tr>
  <td class="order-section-label">Configure</td>
  <td align="left">
     <div class="order-pick">
       <b>Player slots</b>
       <input type="range" id="slotRange" name="slots" min="<?php echo $minSlots; ?>" max="<?php echo $quote['best_max'] ?: $maxSlots; ?>" value="<?php echo $defaultSlots; ?>" required aria-label="Player slots">
       <output id="slotValue" for="slotRange"><?php echo $defaultSlots; ?></output>
       <span class="muted">(<span id="slotMin"><?php echo $minSlots; ?></span>–<span id="slotMax"><?php echo $quote['best_max'] ?: $maxSlots; ?></span>)</span>
     </div>
     <div class="order-pick">
       <b>Months</b>
       <input type="hidden" name="qty" value="1">
       <div class="order-toggle" id="monthToggle">
<?php foreach (array(1, 3, 6, 12) as $m): ?>
         <button type="button" data-months="<?php echo $m; ?>"<?php echo $m === 1 ? ' class="active"' : ''; ?>><?php echo $m; ?> <?php echo $m === 1 ? 'month' : 'months'; ?><?php echo !empty($periodDiscounts[$m]) ? ' -' . (int)$periodDiscounts[$m] . '%' : ''; ?></button>
<?php endforeach; ?>
       </div>
     </div>

<p class="order-pricing" id="orderPricingSummary">Duration: <span id="invoiceDuration">1 month</span><br>
<span id="totalPrice">Calculating price…</span></p>
 <input type="hidden" name="invoice_duration" value="month" />
  </td>
</tr>

<?php
require_once __DIR__ . '/includes/order_options.php';
$orderOptions = order_options_active($db, $table_prefix);
if ($orderOptions):
?>
<tr>
<td class="order-section-label">Extras</td>
<td align="left">
<?php foreach ($orderOptions as $opt): ?>
<div class="order-option" style="margin-bottom:8px;">
<label><input type="checkbox" name="options[]" value="<?php echo (int)$opt['option_id']; ?>" class="order-option-input" data-price="<?php echo number_format($opt['price'], 2, '.', ''); ?>"> <b><?php echo order_e($opt['title']); ?></b> &mdash; $<?php echo number_format($opt['price'], 2); ?> one time</label>
<?php if ($opt['description'] !== ''): ?><div class="muted" style="margin-left:22px;"><?php echo order_e($opt['description']); ?></div><?php endif; ?>
</div>
<?php endforeach; ?>
</td>
</tr>
<?php endif; ?>
<tr>
<td align="left" colspan="2">
<div class="order-actions">
<?php if ($is_logged_in): ?>
<button type="submit" name="add_to_cart" disabled class="gsw-btn">Add to Cart</button>
<?php else: ?>
<span class="login-placeholder">Please <a href="login.php">login</a> to order</span>
<?php endif; ?>
<a class="gsw-btn-secondary" href="serverlist.php">Back to List</a>
</div>
</td>
</tr>
</table>
</form>
</div>
</div>
</div>
<script src="configuration.js"></script>
<script>initConfiguration(document.getElementById('configuration'), <?php echo json_encode($quote, JSON_HEX_TAG); ?>, <?php echo json_encode($periodDiscounts); ?>);</script>
<?php
billing_maybe_close_db($db);
?>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>

<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/configuration_quote.php');
require_once(__DIR__ . '/includes/catalog_storefront.php');
require_once(__DIR__ . '/includes/catalog_collections.php');

function billing_service_price_is_free($value): bool
{
    return ((int) round(((float)$value) * 100)) === 0;
}

function billing_detect_variant_label(array $row): string
{
    $haystack = strtolower(trim((string)($row['home_cfg_file'] ?? $row['game_key'] ?? '')));
    if ($haystack === '') {
        return '';
    }
    if (preg_match('/(?:^|[_\-])(win|windows)(?:[_\-]|$)/i', $haystack)) {
        return 'Windows';
    }
    if (preg_match('/(?:^|[_\-])linux(?:[_\-]|$)/i', $haystack)) {
        return 'Linux';
    }
    return '';
}

function billing_serverlist_e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function billing_serverlist_name_size(string $name): string
{
    // Longer names get a smaller font so they fit in at most two lines.
    $len = function_exists('mb_strlen') ? mb_strlen($name) : strlen($name);
    if ($len <= 16) {
        return 'gsw-name-short';
    }
    return $len <= 30 ? 'gsw-name-medium' : 'gsw-name-long';
}

function billing_serverlist_excerpt(string $value): string
{
    $value = trim(strip_tags(str_replace('<br>', ' ', $value)));
    $value = preg_replace('/\s+/', ' ', $value);
    if ($value === '') {
        return ''; // no comment unless the catalog has something to say
    }
    return strlen($value) > 170 ? rtrim(substr($value, 0, 167)) . '...' : $value;
}

$gameRows = [];
$storefrontRegions = [];
$catalogError = '';
$storefrontCollections = [];
$db = billing_get_db();

if ($db instanceof mysqli) {
    try {
        $gameRows = catalog_load_enabled_games($db, $table_prefix);
        $cities = storefront_load_cities($db, $table_prefix);
        $cityRegions = [];
        foreach ($cities as $city) {
            $cityRegions[(int)$city['location_id']] = trim((string)($city['region_name'] ?? '')) ?: 'Other';
        }
        foreach ($gameRows as &$gameRow) {
            $regions = [];
            $offers = catalog_load_offers_for_game($db, $table_prefix, (int)$gameRow['home_cfg_id']);
            foreach ($offers as $offer) {
                $cityId = (int)($offer['city_location_id'] ?? 0);
                $regions[$cityRegions[$cityId] ?? 'Other'] = true;
            }
            $gameRow['regions'] = array_keys($regions);
            foreach ($gameRow['regions'] as $region) { $storefrontRegions[$region] = true; }
        }
        unset($gameRow);
        try {
            $storefrontCollections = array_values(array_filter(collections_load($db, $table_prefix), function ($c) { return !empty($c['games']); }));
        } catch (Throwable $e) {
            $storefrontCollections = [];
        }
    } catch (Throwable $e) {
        $catalogError = 'The catalog could not be loaded from the current billing schema.';
    }
} else {
    $catalogError = 'The game-server catalog is temporarily unavailable because the storefront database is not configured in this environment.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Game Server Catalog - <?php echo billing_brand_e('name'); ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo billing_serverlist_e(billing_url('images/brand/favicon-32x32.png')); ?>">
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php include(__DIR__ . '/includes/top.php'); ?>
<?php include(__DIR__ . '/includes/menu.php'); ?>

<main class="gsw-section" aria-labelledby="catalog-title">
  <p class="gsw-section-eyebrow">Game Server Catalog</p>
  <h1 class="gsw-section-title" id="catalog-title">Browse available game servers.</h1>
  <p class="gsw-section-copy">Choose a supported title, compare slot and price details, and configure the server that fits your community.</p>

  <?php if ($catalogError !== ''): ?>
    <section class="gsw-callout-panel mt-20">
      <h2>Catalog Unavailable</h2>
      <p><?php echo billing_serverlist_e($catalogError); ?></p>
      <div class="gsw-cta-row">
        <a class="gsw-btn-secondary" href="<?php echo billing_serverlist_e(billing_url('support.php')); ?>">Contact Support</a>
        <a class="gsw-btn-secondary" href="<?php echo billing_serverlist_e(billing_url('docs.php')); ?>">Browse Documentation</a>
      </div>
    </section>
  <?php elseif (empty($gameRows)): ?>
    <section class="gsw-callout-panel mt-20">
      <h2>No Published Services</h2>
      <p>No enabled game-server products are currently published in the billing catalog.</p>
    </section>
  <?php else: ?>
    <div class="gsw-catalog-toolbar">
      <label class="gsw-catalog-search">
        <span class="muted">Search games</span>
        <input type="search" id="catalog-search" placeholder="For example: Rust" autocomplete="off">
      </label>
      <?php /* Nothing ticked in a drop-down shows every game. js/catalog_filter.js opens the lists and writes the button text. */ ?>
<?php if (!empty($storefrontRegions)): ?>
      <div class="gsw-multi">
        <button type="button" class="gsw-multi-btn" data-label="Location" aria-haspopup="true" aria-expanded="false" aria-controls="filter-menu-region">Location: Any</button>
        <div class="gsw-multi-menu" id="filter-menu-region" role="group" aria-label="Location" hidden>
<?php foreach (array_keys($storefrontRegions) as $region): $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $region)); ?>
          <label class="gsw-multi-opt"><input type="checkbox" class="catalog-filter-box" data-group="region" value="<?php echo billing_serverlist_e($slug); ?>"> <?php echo billing_serverlist_e($region); ?></label>
<?php endforeach; ?>
        </div>
      </div>
<?php endif; ?>
<?php if (!empty($storefrontCollections)): ?>
      <div class="gsw-multi">
        <button type="button" class="gsw-multi-btn" data-label="Collections" aria-haspopup="true" aria-expanded="false" aria-controls="filter-menu-collection">Collections: Any</button>
        <div class="gsw-multi-menu" id="filter-menu-collection" role="group" aria-label="Collections" hidden>
<?php foreach ($storefrontCollections as $col): ?>
          <label class="gsw-multi-opt"><input type="checkbox" class="catalog-filter-box" data-group="collection" value="<?php echo (int)$col['collection_id']; ?>"> <?php echo billing_serverlist_e($col['name']); ?></label>
<?php endforeach; ?>
        </div>
      </div>
<?php endif; ?>
    </div>
    <p class="muted" id="catalog-empty" hidden>No game matches your search.</p>
    <section class="gsw-catalog-grid" id="catalog-grid" aria-label="Available game servers">
      <?php foreach ($gameRows as $row): ?>
        <?php
          $availableCfg = storefront_available_variant($db, $table_prefix, $row['variant_ids']);
          $serviceDisplayName = (string)($row['display_name'] ?? $row['game_name'] ?? 'Game Server');
          $startingPrice = $row['starting_price_monthly'] ?? null;
          $priceLabel = ($startingPrice === null)
              ? 'See pricing options'
              : (billing_service_price_is_free($startingPrice) ? 'Free setup option' : 'From $' . number_format((float)$startingPrice, 2) . ' monthly');
          $slots = '';
          if (!empty($row['slot_min_qty']) || !empty($row['slot_max_qty'])) {
              $slots = (int)($row['slot_min_qty'] ?? 0) . '-' . (int)($row['slot_max_qty'] ?? 0) . ' slots';
          }
        ?>
        <article class="gsw-catalog-card" data-name="<?php echo billing_serverlist_e(strtolower($serviceDisplayName)); ?>" data-collections="<?php echo billing_serverlist_e(implode('|', array_map(function ($c) use ($row) { return in_array((int)$row['home_cfg_id'], $c['games'], true) ? (string)$c['collection_id'] : ''; }, $storefrontCollections))); ?>" data-regions="<?php echo billing_serverlist_e(implode('|', array_map(function ($region) { return strtolower(preg_replace('/[^a-z0-9]+/i', '-', $region)); }, $row['regions'] ?? []))); ?>">
          <?php if (!empty($row['img_url'])): ?>
            <img class="gsw-catalog-card-image" src="<?php echo billing_serverlist_e(game_image_url((string)$row['img_url'])); ?>" alt="" loading="lazy">
          <?php endif; ?>
          <h2 class="gsw-catalog-name <?php echo billing_serverlist_name_size($serviceDisplayName); ?>"><?php echo billing_serverlist_e($serviceDisplayName); ?></h2>
          <?php
            $cardCfg = (int)($availableCfg ?? $row['home_cfg_id']);
            $cardContent = function_exists('catalog_load_game_content') ? catalog_load_game_content($db, $table_prefix, $cardCfg) : [];
          ?>
          <p class="gsw-catalog-note"><?php if (!empty($cardContent)): ?><b>Mods available</b> for this game<?php endif; ?></p>
          <div class="gsw-catalog-foot">
            <?php if ($availableCfg === null): ?><span class="muted">Unavailable</span><?php endif; ?>
            <div class="gsw-catalog-meta" aria-label="Server details">
              <?php if ($slots !== ''): ?><span><?php echo billing_serverlist_e($slots); ?></span><?php endif; ?>
              <span class="gsw-chip-price"><?php echo billing_serverlist_e($priceLabel); ?></span>
            </div>
            <div class="gsw-card-actions">
              <a data-order-link href="<?php echo billing_serverlist_e(billing_url('order.php?home_cfg_id=' . urlencode((string)($availableCfg ?? $row['home_cfg_id'])))); ?>" class="gsw-btn">Configure Server</a>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>
</main>

<?php billing_maybe_close_db($db); ?>
<?php include(__DIR__ . '/includes/footer.php'); ?>
<script src="<?php echo billing_serverlist_e(billing_url('js/catalog_filter.js') . '?v=' . (int)@filemtime(__DIR__ . '/js/catalog_filter.js')); ?>" defer></script>
</body>
</html>

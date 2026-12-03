<?php
require_once __DIR__ . '/../includes/catalog_games.php';

if (!function_exists('assertCatalogSame')) {
    function assertCatalogSame($expected, $actual, string $message): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
        }
    }
}

// --- text and picture cleaning ---
assertCatalogSame('Rust Server', catalog_clean_text('  Rust <b>Server</b> ', 255), 'tags are removed and spaces trimmed');
assertCatalogSame('abc', catalog_clean_text('abcdef', 3), 'text is cut to the maximum length');
assertCatalogSame('valheim.jpg', catalog_pick_image('valheim.jpg', ['valheim.jpg', 'rust.jpg']), 'a listed picture is accepted');
assertCatalogSame('', catalog_pick_image('../../etc/passwd', ['valheim.jpg']), 'a path is refused');
assertCatalogSame('', catalog_pick_image('other.jpg', ['valheim.jpg']), 'an unlisted picture is refused');

// --- daily and yearly prices come from the monthly price ---
$prices = catalog_period_prices(30.0);
assertCatalogSame(1.0, $prices['daily'], 'daily is monthly divided by 30');
assertCatalogSame(30.0, $prices['monthly'], 'monthly is unchanged');
assertCatalogSame(360.0, $prices['year'], 'yearly is monthly times 12');

// --- reading the form ---
$settings = catalog_read_settings([
    'pricing_mode' => 'per_slot',
    'period_default' => 'monthly',
    'slot_min_qty' => 2,
    'slot_max_qty' => 20,
    'per_slot_price_monthly' => '1.50',
]);
assertCatalogSame('per_slot', $settings['mode'], 'mode is read');
assertCatalogSame(1.5, $settings['per_slot_monthly'], 'per slot price is read');
assertCatalogSame(false, catalog_settings_are_free($settings), 'a priced game is not free');

$badMode = catalog_read_settings(['pricing_mode' => 'nonsense']);
assertCatalogSame('per_slot', $badMode['mode'], 'an unknown mode falls back to per_slot');

$free = catalog_read_settings(['pricing_mode' => 'per_slot', 'per_slot_price_monthly' => '0']);
assertCatalogSame(true, catalog_settings_are_free($free), 'a zero price is free');

// --- global allowance form (RAM and disk only) ---
assertCatalogSame(['ram' => 60, 'disk' => 85], catalog_read_headroom(['headroom_ram_pct' => ' 60 ', 'headroom_disk_pct' => '85']), 'valid allowances are read');
assertCatalogSame(['ram' => 60, 'disk' => 85], catalog_read_headroom(['headroom_cpu_pct' => '999', 'headroom_ram_pct' => '60', 'headroom_disk_pct' => '85']), 'a CPU value is ignored');
assertCatalogSame(null, catalog_read_headroom(['headroom_ram_pct' => '0', 'headroom_disk_pct' => '85']), 'zero is refused');
assertCatalogSame(null, catalog_read_headroom(['headroom_ram_pct' => '101', 'headroom_disk_pct' => '85']), 'over 100 is refused');
assertCatalogSame(null, catalog_read_headroom(['headroom_ram_pct' => '5.5', 'headroom_disk_pct' => '85']), 'a decimal is refused');
assertCatalogSame(null, catalog_read_headroom(['headroom_ram_pct' => '60']), 'a missing value is refused');

// --- one row per game config file ---
assertCatalogSame('7daystodie.jpg', catalog_guess_image('7daystodie.xml', ['7dtd.jpg', '7daystodie.jpg']), 'a picture named after the config file is found');
assertCatalogSame('', catalog_guess_image('arkse.xml', ['7daystodie.jpg']), 'no picture for an unrelated config');
$adminGroups = catalog_group_admin_games(array(
    array('home_cfg_id' => 1, 'home_cfg_file' => 'a.xml', 'game_name' => 'A', 'published_agents' => 0, 'from_price' => null),
    array('home_cfg_id' => 2, 'home_cfg_file' => 'a.xml', 'game_name' => 'A', 'published_agents' => 2, 'from_price' => 5.0),
    array('home_cfg_id' => 3, 'home_cfg_file' => 'b.xml', 'game_name' => 'B', 'published_agents' => 0, 'from_price' => null),
));
assertCatalogSame(2, count($adminGroups), 'admin list has one row per config file');
assertCatalogSame(2, (int)$adminGroups[0]['home_cfg_id'], 'the variant with agents is the row shown');
assertCatalogSame(2, (int)$adminGroups[0]['published_agents'], 'agent counts are added up');
assertCatalogSame(5.0, $adminGroups[0]['from_price'], 'the lowest price is kept');
assertCatalogSame(array(1, 2), $adminGroups[0]['variant_ids'], 'every variant id is kept');
$storeGroups = catalog_group_storefront_games(array(
    array('home_cfg_id' => 4, 'home_cfg_file' => 'c.xml', 'game_name' => 'C', 'starting_price_monthly' => 10.0, 'slot_min_qty' => 1, 'slot_max_qty' => 8, 'img_url' => ''),
    array('home_cfg_id' => 5, 'home_cfg_file' => 'c.xml', 'game_name' => 'C', 'starting_price_monthly' => 7.5, 'slot_min_qty' => 2, 'slot_max_qty' => 16, 'img_url' => 'c.jpg'),
), array('c.jpg'));
assertCatalogSame(1, count($storeGroups), 'storefront has one card per config file');
assertCatalogSame(5, (int)$storeGroups[0]['home_cfg_id'], 'the card links to the cheapest variant');
assertCatalogSame(7.5, $storeGroups[0]['starting_price_monthly'], 'the card shows the lowest price');
assertCatalogSame(1, (int)$storeGroups[0]['slot_min_qty'], 'slot range covers every variant (min)');
assertCatalogSame(16, (int)$storeGroups[0]['slot_max_qty'], 'slot range covers every variant (max)');
assertCatalogSame('c.jpg', $storeGroups[0]['img_url'], 'the chosen picture is kept');

echo "CatalogGamesTest passed\n";

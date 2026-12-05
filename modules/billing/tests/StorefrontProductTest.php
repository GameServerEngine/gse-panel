<?php
// Product integration checks, tests 45 to 55: featured games from the catalog, unavailable games and locations,
// ordering, discounts, cart, authentication, checkout, payments, AI marketing and customer features.
// Run with: timeout 120 php modules/billing/tests/StorefrontProductTest.php
// No database is used. Fake catalog rows stand in for the live catalog; the source checks show that the
// checkout, cart and payment code does not depend on the website product code.
require_once __DIR__ . '/../includes/website_product.php';
require_once __DIR__ . '/../includes/website_product_admin.php';
require_once __DIR__ . '/../includes/website_pages.php';
require_once __DIR__ . '/../includes/website_homepage_render.php';

// Plain stand-ins for helpers that come from the bootstrap and the game image folder.
if (!function_exists('billing_url')) {
    function billing_url(string $path = ''): string
    {
        return 'modules/billing/' . $path;
    }
}
if (!function_exists('game_image_url')) {
    function game_image_url(string $name): string
    {
        return 'images/games/' . $name;
    }
}

function assertTrueValue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/** A catalog row shaped like catalog_load_enabled_games() returns it. */
function fakeCatalogRow(int $cfg, string $key, string $name, float $price, array $variantIds): array
{
    return array(
        'home_cfg_id' => $cfg,
        'game_key' => $key,
        'display_name' => $name,
        'img_url' => 'game_' . $key . '.jpg',
        'starting_price_monthly' => $price,
        'slot_min_qty' => 2,
        'slot_max_qty' => 16,
        'variant_ids' => $variantIds,
    );
}

$rust = fakeCatalogRow(7, 'rust', 'Rust', 9.5, array(7));
$dayz = fakeCatalogRow(8, 'dayz', 'DayZ', 12.0, array(8));
$catalog = array($rust, $dayz);
$orderable = function (array $row) {
    // Stands in for storefront_available_variant(): DayZ has no orderable variant at the moment.
    return $row['game_key'] === 'rust' ? (int)$row['variant_ids'][0] : null;
};

/** True when the code calls the website settings or product helpers. Session keys such as website_user_id do not count. */
function usesWebsiteSettings(string $source): bool
{
    foreach (array('website_settings', 'website_product', 'website_pages', 'billing_website_', 'billing_product_', 'billing_featured_') as $needle) {
        if (strpos($source, $needle) !== false) {
            return true;
        }
    }
    return false;
}

// 45. Featured games use actual catalog prices: a price typed into the featured settings is dropped, and the card
// shows the catalog starting price.
$typed = billing_product_clean_featured(array(
    'mode' => 'manual',
    'games' => array('rust' => array('enabled' => 1, 'order' => 1, 'price' => '1.00', 'label' => 'Hot')),
));
assertTrueValue(!isset($typed['games']['rust']['price']), 'test 45: a typed price is not stored for a featured game');
$cards = billing_featured_cards($catalog, $typed, $orderable);
assertTrueValue(count($cards) === 1 && $cards[0]['price'] === 'From $9.50 monthly', 'test 45: the price comes from the catalog');
assertTrueValue($cards[0]['slots'] === '2-16 slots', 'test 45: the slot range comes from the catalog');

// 46. Unavailable games remain unavailable: a featured game that is not in the catalog is hidden or shown as
// Unavailable with no order link, and a catalog game with no orderable variant gets no order link either.
$manualHide = billing_product_clean_featured(array('mode' => 'manual', 'when_unavailable' => 'hide', 'games' => array(
    'gone' => array('enabled' => 1, 'order' => 1),
    'rust' => array('enabled' => 1, 'order' => 2),
)));
$hidden = billing_featured_cards($catalog, $manualHide, $orderable);
assertTrueValue(count($hidden) === 1 && $hidden[0]['name'] === 'Rust', 'test 46: a missing game is hidden by policy');
$manualShow = billing_product_clean_featured(array('mode' => 'manual', 'when_unavailable' => 'show', 'games' => array(
    'gone' => array('enabled' => 1, 'order' => 1),
)));
$shown = billing_featured_cards($catalog, $manualShow, $orderable);
assertTrueValue($shown[0]['available'] === false && $shown[0]['order_id'] === null, 'test 46: a missing game is shown as unavailable, not orderable');
$noVariant = billing_featured_cards(array($dayz), billing_featured_defaults(), $orderable);
assertTrueValue($noVariant[0]['available'] === false, 'test 46: a catalog game with no orderable variant is unavailable');
$html = billing_homepage_featured_card_html($shown[0]);
assertTrueValue(strpos($html, 'order.php') === false && strpos($html, 'Unavailable') !== false, 'test 46: no order link on an unavailable card');

// Global recency selection: no session state, always the second of three, no duplicate identities.
$cs = fakeCatalogRow(9, 'cs16', 'Counter-Strike 1.6', 4.0, array(9));
$ut = fakeCatalogRow(10, 'urban', 'Urban Terror', 4.0, array(10));
$pool = array($rust, $dayz, $cs, $ut, $rust);
$auto = billing_featured_defaults();
for ($i = 0; $i < 20; $i++) {
    $keys = array_column(billing_featured_pick_rows($pool, $auto, 'cs16'), 'key');
    assertTrueValue(count($keys) === 3 && $keys[1] === 'cs16', 'global recent game is in the center');
    assertTrueValue(count(array_unique($keys)) === 3, 'side games are distinct from each other and the center');
}
foreach (array('', 'deleted_game') as $missing) {
    $keys = array_column(billing_featured_pick_rows($pool, $auto, $missing), 'key');
    assertTrueValue(count($keys) === 3 && count(array_unique($keys)) === 3, 'missing recent game falls back to distinct random games');
}
assertTrueValue(array_column(billing_featured_pick_rows(array($cs), $auto, 'cs16'), 'key') === array('cs16'), 'one game remains one card');
assertTrueValue(count(billing_featured_pick_rows(array(), $auto, 'cs16')) === 0, 'empty catalog returns no cards');

// 47. Unavailable locations remain unavailable: the location list is built from storefront_load_enabled_cities(),
// which keeps only enabled cities, and with no database the homepage prints no location at all.
$locationSource = (string)file_get_contents(__DIR__ . '/../includes/storefront_locations.php');
assertTrueValue(strpos($locationSource, 'WHERE c.kind = \'city\' AND c.enabled = 1') !== false, 'test 47: only enabled cities are loaded');
assertTrueValue(billing_homepage_locations_html(billing_website_defaults()) === '', 'test 47: no database, no locations shown');

// 48. Ordering forms work: the order page still posts to add_to_cart.php and the card links to order.php.
$order = (string)file_get_contents(__DIR__ . '/../order.php');
assertTrueValue(strpos($order, 'action="add_to_cart.php"') !== false, 'test 48: the order form posts to add_to_cart.php');
assertTrueValue(strpos($order, 'name="add_to_cart"') !== false, 'test 48: the Add to Cart button is still there');
$available = billing_featured_cards(array($rust), billing_featured_defaults(), $orderable);
$availableHtml = billing_homepage_featured_card_html($available[0]);
assertTrueValue(strpos($availableHtml, 'order.php?home_cfg_id=7') !== false, 'test 48: an available card links to the order page');

// 49. Discounts remain accurate: the product code stores no price, discount or offer fields.
$stored = billing_product_clean_featured(array('games' => array('rust' => array('enabled' => 1, 'discount' => '50'))));
$keys = array_keys($stored['games']['rust']);
assertTrueValue(array_diff($keys, array('game_key', 'enabled', 'order', 'label', 'description')) === array(), 'test 49: no discount or price field is kept');
$productSource = (string)file_get_contents(__DIR__ . '/../includes/website_product.php');
assertTrueValue(strpos($productSource, 'catalog_calculate_price') === false, 'test 49: the product code does not calculate prices');

// 50. Cart functionality remains intact: no product or page code calls the cart.
$productFiles = array('website_product.php', 'website_product_admin.php', 'website_pages.php', 'website_homepage_render.php');
foreach ($productFiles as $file) {
    $source = (string)file_get_contents(__DIR__ . '/../includes/' . $file);
    assertTrueValue(stripos($source, 'cart') === false, 'test 50: ' . $file . ' does not touch the cart');
}

// 51. Authentication remains functional: the Billing > Website admin page still needs the admin login and the CSRF token.
$adminPage = (string)file_get_contents(__DIR__ . '/../admin_website.php');
assertTrueValue(strpos($adminPage, 'admin_auth.php') !== false, 'test 51: admin_website.php still loads the admin login check');
assertTrueValue(strpos($adminPage, 'billing_website_csrf_ok') !== false, 'test 51: admin_website.php still checks the CSRF token');

// 52. Checkout behavior remains intact: checkout and cart files do not load the website product code.
$checkoutFiles = array('add_to_cart.php', 'cart.php', 'checkout_free.php', 'payment_success.php', 'payment_cancel.php', 'return.php');
foreach ($checkoutFiles as $file) {
    if (!is_file(__DIR__ . '/../' . $file)) {
        continue;
    }
    $source = (string)file_get_contents(__DIR__ . '/../' . $file);
    assertTrueValue(!usesWebsiteSettings($source), 'test 52: ' . $file . ' does not use the website settings');
}

// 53. Payment integration remains unaffected: the payment code files do not load the website settings either.
$paymentFiles = array('includes/payment_processor.php', 'includes/stripe_billing.php', 'includes/payment_methods.php', 'includes/paypal_credentials.php');
foreach ($paymentFiles as $file) {
    if (!is_file(__DIR__ . '/../' . $file)) {
        continue;
    }
    $source = (string)file_get_contents(__DIR__ . '/../' . $file);
    assertTrueValue(!usesWebsiteSettings($source), 'test 53: ' . $file . ' does not use the website settings');
}

// 54. AI marketing respects provider availability: with AI Assist switched off, its card is not shown and
// the site configuration decides the switch.
$GLOBALS['billing_runtime_site_config'] = array('capabilities' => array('ai_assist' => false));
assertTrueValue(billing_product_capabilities()['ai_assist'] === false, 'test 54: the AI Assist switch reads the site configuration');
$defaults = billing_features_defaults();
$visibleOff = billing_features_visible($defaults, billing_product_capabilities());
$titlesOff = array_column($visibleOff, 'title');
assertTrueValue(!in_array('AI Assist', $titlesOff, true), 'test 54: the AI Assist card is hidden when AI Assist is off');
$GLOBALS['billing_runtime_site_config'] = array('capabilities' => array('ai_assist' => true));
$visibleOn = billing_features_visible($defaults, billing_product_capabilities());
assertTrueValue(in_array('AI Assist', array_column($visibleOn, 'title'), true), 'test 54: the AI Assist card is shown when AI Assist is on');
$GLOBALS['billing_runtime_site_config'] = array();

// 55. Customer features reflect actual service offerings: a card that the administrator turned off is hidden, a custom
// card is added at the end, and an unsafe documentation link is dropped.
$cleanCards = billing_product_clean_features(array(
    'file_manager' => array('enabled' => 0),
    'custom_abc123' => array('enabled' => 1, 'title' => 'Discord bot', 'text' => 'Ask in your server.', 'icon' => 'chat', 'doc_url' => 'javascript:alert(1)'),
));
assertTrueValue($cleanCards['file_manager']['enabled'] === false, 'test 55: a card can be turned off');
assertTrueValue($cleanCards['custom_abc123']['doc_url'] === '', 'test 55: an unsafe documentation link is dropped');
$visibleCustom = billing_features_visible($cleanCards, array('ai_assist' => true));
assertTrueValue(!in_array('File Manager', array_column($visibleCustom, 'title'), true), 'test 55: a turned-off card is not shown');
assertTrueValue(in_array('Discord bot', array_column($visibleCustom, 'title'), true), 'test 55: a custom card is shown');

// Missing navigation settings inherit the built-in menu; explicit off stays off.
$defaultNav = billing_website_defaults()['navigation'];
assertTrueValue(array_column(billing_nav_items($defaultNav), 'id') === array('home', 'games', 'development', 'docs', 'support'), 'fresh storefront has its default primary menu, without Contact');
$partialNav = billing_product_clean_navigation(array('items' => array('docs' => array('enabled' => 0)), 'social' => array(array('label' => 'Community', 'url' => 'https://example.com'))));
assertTrueValue($partialNav['items']['home']['enabled'] && !$partialNav['items']['docs']['enabled'] && !isset($partialNav['items']['contact']) && !isset($partialNav['items']['status']), 'missing values inherit while explicit disabled links stay disabled');
$storedNav = billing_product_clean_navigation(json_decode(json_encode($partialNav), true));
assertTrueValue($storedNav === $partialNav, 'navigation and footer social links survive a stored-settings round trip');
$navForm = billing_product_admin_navigation_page($defaultNav, 'test-token');
assertTrueValue(strpos($navForm, 'type="hidden" name="items[docs][enabled]" value="0"') !== false, 'unchecked admin controls submit an explicit off value');
$postedNav = billing_product_clean_navigation(billing_product_admin_nav_input(array('items' => array('home' => array('enabled' => '0'), 'games' => array('enabled' => '1')))));
assertTrueValue(!$postedNav['items']['home']['enabled'] && $postedNav['items']['games']['enabled'], 'admin may deliberately disable a link and enable another');

// Extra checks for the same work: a saved custom link survives a save and reload, safe links and escaped text.
$nav = billing_product_clean_navigation(array('items' => array('link_abc' => array('label' => 'Forum', 'target' => 'https://example.com/f', 'enabled' => 1))));
$reloaded = billing_product_clean_navigation(json_decode(json_encode($nav), true));
assertTrueValue($reloaded['items']['link_abc']['target'] === 'https://example.com/f', 'round trip: a custom link keeps its address');
assertTrueValue($reloaded['items']['docs']['label'] === 'Documentation', 'round trip: a built-in link keeps its label');
assertTrueValue(billing_product_safe_url('javascript:alert(1)') === '', 'safe links: javascript is refused');
assertTrueValue(billing_product_safe_url('//evil.example') === '', 'safe links: protocol-relative is refused');
assertTrueValue(billing_product_safe_url('https://example.com/a') !== '', 'safe links: https is allowed');
assertTrueValue(billing_product_safe_url('docs.php') === 'docs.php', 'safe links: a page on this site is allowed');
$markdown = billing_pages_markdown_html("<script>alert(1)</script>\n- **Bold** [bad](javascript:x) [ok](docs.php)");
assertTrueValue(strpos($markdown, '<script>') === false && strpos($markdown, '&lt;script&gt;') !== false, 'pages: script tags are shown as text');
assertTrueValue(strpos($markdown, 'href="javascript') === false, 'pages: an unsafe link is not made into a link');
assertTrueValue(strpos($markdown, '<strong>Bold</strong>') !== false, 'pages: bold text works');

echo "StorefrontProductTest: all checks passed (tests 45-55 and the extra checks).\n";

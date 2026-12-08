<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/content.php');
require_once(__DIR__ . '/includes/website_homepage_render.php');

// Features page: every customer feature card that is on in Billing > Website > Customer Features.
// The homepage tools section links here ("See All Features").
$published = billing_website_published();
// Feature cards start switched off until an admin turns them on. Until any are on,
// show every built-in card the panel supports so this page is never empty.
if (billing_features_visible($published['features'] ?? array(), billing_product_capabilities()) === array()) {
    $fallback = array();
    foreach (billing_features_defaults() as $id => $card) {
        $card['enabled'] = true;
        $fallback[$id] = $card;
    }
    $published['features'] = $fallback;
}
$featuresHtml = billing_homepage_features_html($published);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Features - <?php echo billing_brand_e('name'); ?></title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo billing_homepage_e(billing_url('images/brand/favicon-32x32.png')); ?>">
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php include(__DIR__ . '/includes/top.php'); include(__DIR__ . '/includes/menu.php'); ?>
<main class="container-wide pad-40">
  <h1>Features</h1>
  <p class="muted">What comes with every game server.</p>
  <?php echo $featuresHtml; ?>
  <div class="gsw-hero-actions">
    <a class="gsw-btn" href="<?php echo billing_homepage_e(billing_url('serverlist.php')); ?>">Find Your Game Server</a>
  </div>
</main>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>

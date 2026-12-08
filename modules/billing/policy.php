<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php require_once(__DIR__ . '/billing_bootstrap.php'); require_once(__DIR__ . '/includes/session_bridge.php'); ?>
<?php
// Policy pages that have no built-in page: ?p=refund or ?p=acceptable_use. The text comes from
// Billing > Website > Legal Pages. Until it is written, the page says it is not available.
// The refund page always starts with the refund and performance terms written from the policies
// chosen in Billing > Settings, then adds the administrator's own text.
require_once __DIR__ . '/includes/website_pages.php';
require_once __DIR__ . '/includes/policy_store.php';
$billingPolicies = array(
    'refund' => 'Refund Policy',
    'acceptable_use' => 'Acceptable Use Policy',
);
$billingKey = (string)($_GET['p'] ?? '');
if (!isset($billingPolicies[$billingKey])) {
    $billingKey = '';
}
$billingTitle = $billingKey === '' ? 'Policy' : $billingPolicies[$billingKey];
$billingHtml = $billingKey === '' ? '' : billing_pages_markdown_html(billing_pages_published_text($billingKey));
if ($billingKey === 'refund') {
    $billingHtml = policy_text_html(policy_store_current()) . $billingHtml;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo billing_pages_e($billingTitle); ?> - <?php echo billing_brand_e('name'); ?></title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo billing_pages_e(billing_url('images/brand/favicon-32x32.png')); ?>">
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php include(__DIR__ . '/includes/top.php'); include(__DIR__ . '/includes/menu.php'); ?>
<main class="container-wide pad-40">
<?php if ($billingHtml === ''): ?>
  <h1>Page not available</h1>
  <p>This page has not been written yet.</p>
<?php else: ?>
  <p class="gsw-section-eyebrow"><?php echo billing_brand_e('name'); ?></p>
  <h1><?php echo billing_pages_e($billingTitle); ?></h1>
  <?php echo $billingHtml; ?>
<?php endif; ?>
</main>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>

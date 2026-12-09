<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php require_once __DIR__ . '/includes/content.php'; ?>
<?php require_once(__DIR__ . '/billing_bootstrap.php'); require_once(__DIR__ . '/includes/session_bridge.php'); ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Company - <?php echo billing_brand_e('name'); ?></title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo htmlspecialchars(billing_url('images/brand/favicon-32x32.png'), ENT_QUOTES, 'UTF-8'); ?>">
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php include(__DIR__ . '/includes/top.php'); include(__DIR__ . '/includes/menu.php'); ?>
<main class="container-wide pad-40">
  <p class="gsw-section-eyebrow">Company</p>
  <h1>Company</h1>
  <p><?php echo billing_text_e('company.intro'); ?></p>
  <?php
    // Text written in Billing > Website > Company & Contact. Empty means the page keeps its built-in content.
    require_once __DIR__ . '/includes/website_pages.php';
    $billingAbout = billing_pages_markdown_html(billing_pages_published_text('about'));
    $billingContact = billing_pages_markdown_html(billing_pages_published_text('contact'));
    $billingSupport = billing_pages_markdown_html(billing_pages_published_text('support'));
  ?>
  <?php if ($billingAbout !== ''): ?>
  <section class="panel"><h2>About us</h2><?php echo $billingAbout; ?></section>
  <?php endif; ?>

  <section class="panel">
    <h2>Contact</h2>
    <?php echo $billingContact; ?>
    <p>Questions? <a href="<?php echo htmlspecialchars(billing_url('support.php') . '#contact', ENT_QUOTES, 'UTF-8'); ?>">Contact us on the Support page</a>.</p>
  </section>
  <?php if ($billingSupport !== ''): ?>
  <section class="panel"><h2>Support</h2><?php echo $billingSupport; ?></section>
  <?php endif; ?>
</main>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>

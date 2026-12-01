<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/content.php');
require_once(__DIR__ . '/includes/website_homepage_render.php');

// The home page is drawn from the published website settings (Billing > Website > Homepage).
$published = billing_website_published();
$homepage = $published['homepage'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="<?php echo billing_text_e('home.meta_description'); ?>">
    <title><?php echo billing_brand_e('name'); ?> - <?php echo billing_text_e('home.title_suffix'); ?></title>
    <link rel="icon" type="image/png" sizes="16x16" href="<?php echo billing_homepage_e(billing_url('images/brand/favicon-16x16.png')); ?>">
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo billing_homepage_e(billing_url('images/brand/favicon-32x32.png')); ?>">
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body <?php echo billing_homepage_body_attributes($homepage['animation']); ?>>
<?php include(__DIR__ . '/includes/top.php'); ?>
<?php $GLOBALS['gsw_defer_content_open'] = true; include(__DIR__ . '/includes/menu.php'); ?>

<?php echo billing_homepage_hero_html($homepage['hero'], $homepage['animation'], $published); ?>

<?php billing_open_content(); ?>
<main class="gsw-home">
<?php echo billing_homepage_sections_html($homepage, $published); ?>
</main>

<?php include(__DIR__ . '/includes/footer.php'); ?>
<script src="<?php echo billing_homepage_e(billing_url('js/homepage_motion.js')); ?>" defer></script>
</body>
</html>

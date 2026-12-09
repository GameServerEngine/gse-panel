<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php
// Public sitemap of the storefront pages. Lists only public pages (see includes/website_seo.php).
// Empty when search engine indexing is turned off in Billing > Website > SEO.
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/website_settings.php');

header('Content-Type: application/xml; charset=UTF-8');
echo billing_seo_sitemap_xml(billing_website_published());

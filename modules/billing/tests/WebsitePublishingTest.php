<?php
// Website publishing, SEO and the preview switch, without a database: the revision limit, restoring one section,
// the sitemap, canonical links, noindex, the placeholder check and the setup steps.
// Run with: timeout 120 php modules/billing/tests/WebsitePublishingTest.php
// The publish, revision and restore steps that write to MySQL are in WebsiteStorageMysqlTest.php.
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/website_settings.php';
require_once __DIR__ . '/../includes/website_setup_admin.php';

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function assertTrueValue($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Revision limit: 5 to 100 is kept as given; anything else gives 20.
assertSameValue(5, billing_publishing_clean(array('revisions_keep' => 5))['revisions_keep'], 'the lowest limit is 5');
assertSameValue(100, billing_publishing_clean(array('revisions_keep' => 100))['revisions_keep'], 'the highest limit is 100');
assertSameValue(20, billing_publishing_clean(array('revisions_keep' => 4))['revisions_keep'], 'a limit below 5 gives 20');
assertSameValue(20, billing_publishing_clean(array('revisions_keep' => 101))['revisions_keep'], 'a limit above 100 gives 20');

// A document saved before SEO and the revision limit existed reads with the defaults for the new keys.
$old = billing_website_read_body(json_encode(array('schema' => 1, 'general' => array('site_name' => 'Old name'))));
assertSameValue('Old name', $old['general']['site_name'], 'an older document keeps its text');
assertSameValue('index', $old['seo']['indexing'], 'an older document gets the SEO defaults');
assertSameValue(20, $old['publishing']['revisions_keep'], 'an older document gets the revision limit default');

// Restoring one section changes only that section.
$draft = billing_website_defaults();
$draft['general']['site_name'] = 'Acme';
$draft['seo']['description'] = 'Custom description';
$restored = billing_website_restore_section($draft, 'seo');
assertSameValue('', $restored['seo']['description'], 'the SEO section goes back to its default');
assertSameValue('Acme', $restored['general']['site_name'], 'other sections are kept when one is restored');
assertSameValue($draft, billing_website_restore_section($draft, 'no_such_section'), 'an unknown section changes nothing');
assertSameValue($draft, billing_website_restore_section($draft, 'schema'), 'the schema number cannot be restored');

// Sitemap: public pages on the configured domain only; a legal page appears only when its text is written.
$settings = billing_website_defaults();
$settings['general']['website_url'] = 'https://shop.example.test/';
$settings['pages']['terms'] = 'Terms text';
$settings['pages']['privacy'] = '';
$xml = billing_seo_sitemap_xml($settings);
assertTrueValue(strpos($xml, '<loc>https://shop.example.test/</loc>') !== false, 'the homepage is listed on the configured domain');
assertTrueValue(strpos($xml, '<loc>https://shop.example.test/tos.php</loc>') !== false, 'a legal page with text is listed');
assertTrueValue(strpos($xml, 'privacy.php') === false, 'a legal page without text is not listed');
foreach (array('cart', 'checkout', 'order', 'my_account', 'login', 'register', 'admin', 'panel', 'invoice', 'payment') as $word) {
    assertTrueValue(stripos($xml, $word) === false, 'the sitemap does not list ' . $word);
}
$settings['seo']['indexing'] = 'noindex';
assertTrueValue(strpos(billing_seo_sitemap_xml($settings), '<loc>') === false, 'noindex gives an empty sitemap');

// Canonical links use the configured domain, and are left out when no domain is set.
assertSameValue('https://shop.example.test/company.php', billing_seo_canonical_url(array('website_url' => 'https://shop.example.test/'), 'company.php'), 'the canonical link uses the configured domain');
assertSameValue('', billing_seo_canonical_url(array('website_url' => ''), 'company.php'), 'no canonical link without a domain');

// Head tags: escaped text, canonical, and noindex only when asked for (or when indexing is off).
$settings = billing_website_defaults();
$settings['general']['website_url'] = 'https://shop.example.test';
$head = billing_seo_head_html($settings, 'home', '', 'Rent "fast" servers', false);
assertTrueValue(strpos($head, '<link rel="canonical" href="https://shop.example.test/">') !== false, 'the homepage canonical uses the domain');
assertTrueValue(strpos($head, '&quot;fast&quot;') !== false, 'the description is escaped');
assertTrueValue(strpos($head, 'robots') === false, 'no robots tag while indexing is allowed');
assertTrueValue(strpos(billing_seo_head_html($settings, 'home', '', 'x', true), 'noindex') !== false, 'the draft preview is noindex');
$settings['seo']['indexing'] = 'noindex';
assertTrueValue(strpos(billing_seo_head_html($settings, 'home', '', 'x', false), 'noindex') !== false, 'indexing turned off gives noindex');

// Titles: the homepage uses the site title; a page override wins; other pages keep their own fallback.
$settings = billing_website_defaults();
assertSameValue('Fallback', billing_seo_title($settings, 'home', 'Fallback'), 'no SEO title gives the fallback');
$settings['seo']['site_title'] = 'Acme Hosting';
assertSameValue('Acme Hosting', billing_seo_title($settings, 'home', 'Fallback'), 'the homepage uses the site title');
assertSameValue('Other', billing_seo_title($settings, 'company', 'Other'), 'the site title does not change other pages');
$settings['seo']['pages'] = array('company' => array('title' => 'About Acme', 'description' => ''));
assertSameValue('About Acme', billing_seo_title($settings, 'company', 'Other'), 'a page override wins');

// Placeholders: every text value is collected with a readable path, and an unknown token is found.
$texts = array();
billing_website_collect_text(array('pages' => array('about' => 'Hi {name} {bogus}'), 'images' => array('logo' => 'x')), '', $texts);
assertSameValue('pages > about', array_keys($texts)[0], 'the collected label is a readable path');
assertSameValue(array('bogus'), billing_placeholder_unknown($texts['pages > about']), 'an unknown placeholder is found');

// A fresh install must be able to publish: every bundled default text uses only known placeholders.
$defaultTexts = array();
billing_website_collect_text(array_diff_key(billing_website_defaults(), array('images' => true, 'theme' => true)), '', $defaultTexts);
foreach ($defaultTexts as $label => $text) {
    assertSameValue(array(), billing_placeholder_unknown($text), 'the bundled default text uses only known placeholders: ' . $label);
}

// Setup steps: seven steps, nothing done on a new install, the review step has no done state.
$steps = billing_setup_steps(billing_website_defaults(), false);
assertSameValue(7, count($steps), 'the setup has seven steps');
assertSameValue(false, $steps[0][1], 'a new install has no company step done');
assertSameValue(null, $steps[4][1], 'customer features is a review step');
assertSameValue(true, billing_setup_steps(billing_website_defaults(), true)[6][1], 'the publish step is done once a website is published');

// The preview switch: once set, the storefront readers see the draft (no database is needed).
$draft = billing_website_defaults();
$draft['general']['site_name'] = 'Draft name';
billing_website_use_for_preview($draft);
assertSameValue('Draft name', billing_website_published()['general']['site_name'], 'the storefront reads the draft during a preview');

echo "WebsitePublishingTest OK\n";

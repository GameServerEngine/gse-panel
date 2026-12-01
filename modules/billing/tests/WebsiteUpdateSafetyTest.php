<?php
// Website customization and updates (tests 56 to 60), without a database: settings live in the database and in uploads/,
// never in files a panel or module update replaces; new bundled defaults do not overwrite a published value; and the
// bundled content profiles still load.
// Run with: timeout 120 php modules/billing/tests/WebsiteUpdateSafetyTest.php
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/website_settings.php';
require_once __DIR__ . '/../includes/website_media.php';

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

// Tests 56 and 57: the website's text, theme, homepage and SEO settings are stored in the two website tables.
// No website code writes to the protected configuration files.
$module = file_get_contents(__DIR__ . '/../module.php');
assertTrueValue(strpos($module, 'billing_website_documents') !== false, 'the draft and published settings have a table');
assertTrueValue(strpos($module, 'billing_website_revisions') !== false, 'the revisions have a table');
foreach (glob(__DIR__ . '/../includes/website_*.php') as $file) {
    $code = file_get_contents($file);
    assertTrueValue(strpos($code, 'site_config.local') === false, basename($file) . ' does not write the local site configuration');
    assertTrueValue(strpos($code, 'config.inc.php') === false, basename($file) . ' does not write config.inc.php');
}

// Test 58: uploaded media is in uploads/website, a folder the updater keeps.
assertTrueValue(strpos(billing_media_dir(), 'uploads' . DIRECTORY_SEPARATOR . 'website') !== false, 'media is stored under uploads/website');
$updateSafety = file_get_contents(__DIR__ . '/../../update/update_safety.php');
assertTrueValue(strpos($updateSafety, "'uploads/'") !== false, 'the updater keeps the uploads folder');

// Test 59: a new bundled default does not overwrite a published value. Published content wins over the default.
$default = array('home' => array('hero' => array('title' => 'New bundled title', 'sub' => 'Bundled sub')));
$published = array('home' => array('hero' => array('title' => 'Owner title')));
$merged = billing_content_stack(array($default, array(), array(), $published));
assertSameValue('Owner title', $merged['home']['hero']['title'], 'the owner text is kept after a default changes');
assertSameValue('Bundled sub', $merged['home']['hero']['sub'], 'a default the owner did not change is used');

// A document saved before the newer keys existed keeps its text and gets the defaults for the new keys.
$saved = billing_website_read_body(json_encode(array('schema' => 1, 'general' => array('tagline' => 'Owner tagline'))));
assertSameValue('Owner tagline', $saved['general']['tagline'], 'the owner tagline survives the new defaults');
assertSameValue('index', $saved['seo']['indexing'], 'new keys get their defaults');

// Test 60: the bundled content profiles still load and give text.
$profiles = glob(__DIR__ . '/../content/*.php');
assertTrueValue(count($profiles) >= 2, 'the bundled content profiles are present');
foreach ($profiles as $profile) {
    $content = include $profile;
    assertTrueValue(is_array($content), basename($profile) . ' still returns its content');
}
$gameserversWorld = include __DIR__ . '/../content/gameservers-world.php';
$stacked = billing_content_stack(array(include __DIR__ . '/../content/default.php', $gameserversWorld, array(), array()));
assertTrueValue(is_array($stacked) && $stacked !== array(), 'a customized profile stacks on the default');

echo "WebsiteUpdateSafetyTest OK\n";

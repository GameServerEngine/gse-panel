<?php
// Website administration access (tests 61, 63, 64): only administrators manage the website, every form on the
// Website pages carries the CSRF token, and the preview and export routes check access before they show anything.
// Run with: timeout 120 php modules/billing/tests/WebsiteAccessTest.php
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/website_settings.php';
require_once __DIR__ . '/../includes/website_seo_admin.php';
require_once __DIR__ . '/../includes/website_publish_admin.php';
require_once __DIR__ . '/../includes/website_transfer_admin.php';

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

// Test 61: only a signed-in administrator manages the website.
assertTrueValue(billing_website_can_manage(array('user_id' => 3, 'users_role' => 'admin')), 'an administrator may manage the website');
assertTrueValue(!billing_website_can_manage(array('user_id' => 4, 'users_role' => 'customer')), 'a customer may not manage the website');
assertTrueValue(!billing_website_can_manage(array('users_role' => 'admin')), 'no signed-in user may not manage the website');
assertTrueValue(!billing_website_can_manage(array()), 'an empty session may not manage the website');

// Test 63: a form is accepted only with the session token, and the token is required.
assertTrueValue(billing_website_csrf_ok('token-value', 'token-value'), 'the matching token is accepted');
assertTrueValue(!billing_website_csrf_ok('token-value', 'other'), 'a wrong token is refused');
assertTrueValue(!billing_website_csrf_ok('', ''), 'an empty token is refused');

// Every form on the new pages carries the CSRF token: the count of forms equals the count of token fields.
$csrfPages = array(
    'SEO' => billing_seo_admin_page(billing_website_defaults(), 'tok'),
    'Preview and publish' => billing_publish_admin_page(billing_website_defaults(), true, array(array('revision_id' => 1, 'note' => 'n', 'created_at' => '2026-12-01', 'created_by' => 2)), 'tok'),
    'Import and export' => billing_transfer_admin_page(null, 'tok'),
);
foreach ($csrfPages as $name => $html) {
    $forms = substr_count($html, '<form');
    assertTrueValue($forms > 0, $name . ' has forms');
    assertSameValue($forms, substr_count($html, 'name="csrf" value="tok"'), $name . ': every form carries the CSRF token');
}

// Test 64: the preview and export routes check access before any output, and say noindex.
$preview = file_get_contents(__DIR__ . '/../website_preview.php');
assertTrueValue(strpos($preview, 'includes/login_required.php') !== false, 'the preview requires the login check');
assertTrueValue(strpos($preview, 'billing_website_can_manage') < strpos($preview, "include(__DIR__ . '/index.php')"), 'the preview checks the administrator before it renders the storefront');
assertTrueValue(strpos($preview, 'X-Robots-Tag: noindex') !== false, 'the preview sends noindex');
$export = file_get_contents(__DIR__ . '/../website_export.php');
assertTrueValue(strpos($export, 'billing_website_can_manage') < strpos($export, 'billing_transfer_export_json'), 'the export checks the administrator before it builds the file');
assertTrueValue(strpos($export, "\$_SERVER['REQUEST_METHOD'] !== 'POST'") !== false, 'the export needs a POST');
assertTrueValue(strpos($export, 'billing_website_csrf_ok') !== false, 'the export checks the CSRF token');

// The Website page checks the administrator (admin_auth) and the CSRF token before it saves anything.
$page = file_get_contents(__DIR__ . '/../admin_website.php');
assertTrueValue(strpos($page, 'includes/admin_auth.php') !== false, 'the Website page checks the administrator');
// The first save line inside the POST branch comes after the token check.
assertTrueValue(strpos($page, 'billing_website_csrf_ok($csrf') < strpos($page, '$userId = (int)$_SESSION'), 'the Website page checks the CSRF token before saving');

echo "WebsiteAccessTest OK\n";

<?php
// Website settings: precedence of the text layers, validation, theme colours, and who may manage the website.
// Run with: timeout 120 php modules/billing/tests/WebsiteSettingsTest.php
// No database is used; the draft and publish path needs a real database and is checked separately.
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/website_settings.php';

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

// Precedence: default < profile < site_config.local < published. Each later layer wins.
$default = array('home' => array('hero' => array('title' => 'Default title', 'sub' => 'Default sub')));
$profile = array('home' => array('hero' => array('title' => 'Profile title')));
$local = array('home' => array('hero' => array('title' => 'Local title')));
$published = array('home' => array('hero' => array('title' => 'Published title')));

$all = billing_content_stack(array($default, $profile, $local, $published));
assertSameValue('Published title', $all['home']['hero']['title'], 'published content wins over every other layer');
assertSameValue('Default sub', $all['home']['hero']['sub'], 'a key no layer changes keeps the default');
assertSameValue('Local title', billing_content_stack(array($default, $profile, $local, array()))['home']['hero']['title'], 'without published content the local override wins');
assertSameValue('Profile title', billing_content_stack(array($default, $profile, array(), array()))['home']['hero']['title'], 'the profile wins over the default');
assertSameValue('Default title', billing_content_stack(array($default))['home']['hero']['title'], 'the default alone is used when nothing else is set');

// A list in a higher layer replaces the list below it; it does not add to it.
$listed = billing_content_stack(array(array('items' => array('a', 'b')), array('items' => array('x'))));
assertSameValue(array('x'), $listed['items'], 'a higher list replaces the lower list');

// Empty or wrong layers are ignored.
assertSameValue($default, billing_content_stack(array($default, 'not an array', array())), 'non-array layers are ignored');

// Validation: good values pass, bad values give a message and are not treated as saved.
$good = billing_website_clean(array(
    'general' => array('site_name' => 'Acme', 'support_email' => 'help@acme.test', 'website_url' => 'https://order.example.com'),
    'theme' => array('preset' => 'modern_light', 'colors' => array('primary' => '#1F6FEB')),
));
assertSameValue(array(), $good['errors'], 'valid general fields and a valid colour give no errors');
assertSameValue('#1f6feb', $good['settings']['theme']['colors']['primary'], 'colours are stored in lower case');
assertSameValue('modern_light', $good['settings']['theme']['preset'], 'the chosen theme is kept');

$bad = billing_website_clean(array(
    'general' => array('support_email' => 'not-an-email', 'website_url' => 'javascript:alert(1)'),
    'theme' => array('preset' => 'neon', 'colors' => array('primary' => 'red')),
));
assertSameValue(4, count($bad['errors']), 'a bad email, a bad address, an unknown theme and a bad colour each give one message');
assertSameValue('cinematic_dark', $bad['settings']['theme']['preset'], 'an unknown theme falls back to the first theme');
assertSameValue('#ff8a00', $bad['settings']['theme']['colors']['primary'], 'a bad colour falls back to the theme colour');

// Text is cut to its length and loses control characters. Unknown keys are dropped.
$long = billing_website_clean(array('general' => array('tagline' => "Hi\x00 " . str_repeat('x', 300)), 'secret' => 'nope'));
assertSameValue(160, mb_strlen($long['settings']['general']['tagline']), 'the tagline is cut to 160 characters');
assertSameValue(false, strpos($long['settings']['general']['tagline'], "\x00") !== false, 'control characters are removed');
assertSameValue(false, isset($long['settings']['secret']), 'unknown keys are dropped');

// Content keeps text only. Numbers and objects are dropped. Script text stays as plain text (escaped on output).
$content = billing_website_clean(array('content' => array('home' => array('title' => '<script>x</script>', 'count' => 5))));
assertSameValue(array('home' => array('title' => '<script>x</script>')), $content['settings']['content'], 'content keeps text and drops other types');

// Stored JSON that is not valid gives the defaults; valid stored JSON is cleaned again.
assertSameValue(billing_website_defaults(), billing_website_read_body('not json'), 'invalid stored JSON gives the defaults');
assertSameValue(billing_website_defaults(), billing_website_read_body('{"schema":99}'), 'an unknown schema version gives the defaults');
assertSameValue('Acme', billing_website_read_body(json_encode(array('schema' => 1, 'general' => array('site_name' => 'Acme'))))['general']['site_name'], 'a stored document is read back');

// Theme colours become CSS variables. Only checked hex values are printed.
$style = billing_website_theme_style(billing_website_defaults());
assertSameValue(true, strpos($style, '<style>:root{--orange:#ff8a00;') === 0, 'the default theme sets the storefront variables');
$hostile = billing_website_defaults();
$hostile['theme']['colors']['primary'] = "#ff8a00;}</style><script>alert(1)</script>";
$hostileStyle = billing_website_theme_style($hostile);
assertSameValue(false, strpos($hostileStyle, '<script>') !== false, 'a colour that is not hex is never printed');
assertSameValue(false, strpos($hostileStyle, '--orange:') !== false, 'the bad colour is skipped, not partly printed');
assertSameValue(true, strpos(billing_website_theme_style($hostile), '--cyan:#6ddcff') !== false, 'the other colours still print');

// Presets are complete: each has all eight colours and every colour is valid hex.
foreach (billing_website_theme_presets() as $name => $preset) {
    assertSameValue(8, count($preset['colors']), $name . ' has eight colours');
    foreach ($preset['colors'] as $key => $value) {
        assertSameValue(1, preg_match('/^#[0-9a-f]{6}$/', $value), $name . ' ' . $key . ' is a hex colour');
    }
}

// Admin only: a panel administrator can manage the website. Customers, visitors and missing sessions cannot.
assertSameValue(true, billing_website_can_manage(array('user_id' => 5, 'users_role' => 'admin')), 'an administrator can manage the website');
assertSameValue(true, billing_website_can_manage(array('user_id' => 5, 'users_role' => 'Admin')), 'the role name is not case sensitive');
assertSameValue(false, billing_website_can_manage(array('user_id' => 6, 'users_role' => 'customer')), 'a customer cannot manage the website');
assertSameValue(false, billing_website_can_manage(array('users_role' => 'admin')), 'a session without a user cannot manage the website');
assertSameValue(false, billing_website_can_manage(array()), 'an empty session cannot manage the website');

// CSRF: the token must be present on both sides and match.
assertSameValue(true, billing_website_csrf_ok('abc123', 'abc123'), 'a matching token is accepted');
assertSameValue(false, billing_website_csrf_ok('abc123', ''), 'a missing form token is rejected');
assertSameValue(false, billing_website_csrf_ok('', ''), 'an empty session token is rejected');
assertSameValue(false, billing_website_csrf_ok('abc123', 'abc124'), 'a different token is rejected');

echo "WebsiteSettingsTest OK\n";

<?php
// Placeholders in storefront text: allowlist, fill, unknown-token warnings, and no re-expansion.
// Run with: timeout 120 php modules/billing/tests/WebsitePlaceholdersTest.php
// No database is used, so the count placeholders show 0 here.
require_once __DIR__ . '/../includes/brand.php';
require_once __DIR__ . '/../includes/content.php';

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

// Brand values come from the runtime site config when no panel settings exist.
$GLOBALS['billing_runtime_site_config'] = array(
    'brand' => array('company' => 'Acme Hosting', 'email' => 'help@acme.test', 'tagline' => 'Fast servers'),
);

assertSameValue('Acme Hosting', billing_placeholder_fill('{company}'), 'the existing {company} placeholder still resolves');
assertSameValue('help@acme.test', billing_placeholder_fill('{email}'), 'the existing {email} placeholder still resolves');
assertSameValue('Welcome to GameServer Engine.', billing_placeholder_fill('Welcome to {site_name}.'), 'site_name falls back to the brand name');
assertSameValue('Contact us at help@acme.test.', billing_placeholder_fill('Contact us at {support_email}.'), 'support_email falls back to the brand email');
assertSameValue('help@acme.test', billing_placeholder_fill('{sales_email}'), 'sales_email falls back to the support email');
assertSameValue(date('Y'), billing_placeholder_fill('{current_year}'), 'current_year is the current year');
assertSameValue('0', billing_placeholder_fill('{available_game_count}'), 'game count is 0 without a database');
assertSameValue('0', billing_placeholder_fill('{location_count}'), 'location count is 0 without a database');
assertSameValue('', billing_placeholder_fill('{website_url}'), 'an empty website address stays empty');
assertSameValue('', billing_placeholder_fill('{support_url}'), 'the support address is empty when there is no website address');

// Several placeholders in one text, and text without any placeholder.
assertSameValue('Acme Hosting at help@acme.test', billing_placeholder_fill('{company} at {email}'), 'two placeholders in one text');
assertSameValue('Plain text', billing_placeholder_fill('Plain text'), 'text without braces is unchanged');

// Unknown tokens are left as written, so the admin can see them.
assertSameValue('Hi {nope}', billing_placeholder_fill('Hi {nope}'), 'an unknown placeholder is not replaced');
assertSameValue(array('nope'), billing_placeholder_unknown('Hi {nope} and {company}'), 'the admin warning lists unknown tokens only');
assertSameValue(array(), billing_placeholder_unknown('Only {company}'), 'known tokens give no warning');
assertSameValue(array(), billing_placeholder_unknown('No braces here'), 'text without tokens gives no warning');

// A value is never scanned again: a brand value that looks like a token stays as written.
$GLOBALS['billing_runtime_site_config']['brand']['company'] = '{email}';
assertSameValue('{email}', billing_placeholder_fill('{company}'), 'a value that contains a token is not expanded again');
$GLOBALS['billing_runtime_site_config']['brand']['company'] = 'Acme Hosting';

// Code inside a placeholder is never run. The text is only searched and replaced.
assertSameValue('<?php echo 1; ?>Acme Hosting', billing_placeholder_fill('<?php echo 1; ?>{company}'), 'PHP in the text is not run');

// billing_content_fill goes through the same code.
assertSameValue('Mail help@acme.test', billing_content_fill('Mail {email}'), 'billing_content_fill uses the placeholders');

// The admin reference lists every allowed name, and each one resolves to something when filled.
foreach (array_keys(billing_placeholder_names()) as $name) {
    assertSameValue(true, billing_placeholder_fill('{' . $name . '}') !== '{' . $name . '}', 'allowlisted ' . $name . ' is resolved');
}

echo "WebsitePlaceholdersTest OK\n";

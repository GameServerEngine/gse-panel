<?php
// Website import and export, without a database: the export holds only presentation settings (no secrets, customers,
// orders or prices), the file is checked on read, and an import is reconciled to the destination's catalog.
// Run with: timeout 120 php modules/billing/tests/WebsiteTransferTest.php
require_once __DIR__ . '/../includes/content.php';
require_once __DIR__ . '/../includes/website_transfer.php';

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

// Recursively list every key name in a value. Used to prove that no secret-looking key is in the export.
function collectKeyNames($value, array &$names): void
{
    if (!is_array($value)) {
        return;
    }
    foreach ($value as $key => $item) {
        $names[] = (string)$key;
        collectKeyNames($item, $names);
    }
}

// The source installation: a settings document with the secret-looking keys a careless export might copy.
$source = billing_website_defaults();
$source['general']['site_name'] = 'Source Hosting';
$source['general']['support_email'] = 'help@shop.example.test';
$source['featured']['mode'] = 'manual';
$source['featured']['games'] = array(
    'alpha' => array('game_key' => 'alpha', 'enabled' => true, 'order' => 1, 'label' => 'Alpha', 'description' => ''),
    'beta' => array('game_key' => 'beta', 'enabled' => true, 'order' => 2, 'label' => 'Beta', 'description' => ''),
);
$source['locations'] = array('5' => 'Near the coast', '99' => 'Only on the source');
$source['pages']['legal_reviewed'] = true;
$source['publishing']['revisions_keep'] = 50;
$source['images'] = array('logo_main' => 'abc.png');
$source['db_pass'] = 'do-not-export';
$source['paypal_secret'] = 'do-not-export';
$source['agent_token'] = 'do-not-export';

$document = array(
    'format' => billing_transfer_format(),
    'version' => billing_transfer_version(),
    'exported_at' => '2026-12-01T00:00:00Z',
    'settings' => billing_transfer_presentation($source),
    'media' => array(),
);

// Export: presentation only. Secrets, the revision limit, image file names and the legal review flag are left out.
$names = array();
collectKeyNames($document, $names);
// "order" is a normal key for sort order in featured games, so only the names that never belong in an export are checked.
foreach (array('db_pass', 'paypal_secret', 'agent_token', 'publishing', 'password', 'api_key', 'customer', 'invoice') as $forbidden) {
    assertTrueValue(!in_array($forbidden, $names, true), 'the export does not contain the key ' . $forbidden);
}
assertTrueValue(!isset($document['settings']['images']), 'image file names are not exported (images travel as media)');
assertSameValue(false, $document['settings']['pages']['legal_reviewed'], 'an export clears the legal review flag');
assertSameValue('Source Hosting', $document['settings']['general']['site_name'], 'the presentation text is kept');

// Round trip: the JSON file is read back and planned on the destination.
$json = json_encode($document);
$read = billing_transfer_read($json);
assertSameValue('', $read['error'], 'a valid export is accepted');

// Destination catalog: only alpha is enabled here. Location 5 exists here, location 99 does not.
$catalog = array(array('game_key' => 'alpha', 'home_cfg_id' => 1), array('game_key' => 'gamma', 'home_cfg_id' => 2));
$plan = billing_transfer_plan($read['document'], $catalog, array(5, 7));
assertSameValue(array('alpha'), array_keys($plan['settings']['featured']['games']), 'a featured game that is not enabled here is removed');
assertSameValue(array(5 => 'Near the coast'), $plan['settings']['locations'], 'location text for a missing location is removed');
assertSameValue(false, $plan['settings']['pages']['legal_reviewed'], 'the imported legal text needs a new review');
$notesText = implode(' ', $plan['notes']);
assertTrueValue(strpos($notesText, '"beta"') !== false, 'the preview names the removed game');
assertTrueValue(strpos($notesText, 'Legal page text is imported unreviewed') !== false, 'the preview says the legal text needs review');

// Images: only slots that exist here are kept; an image for an unknown slot is skipped with a note.
$withMedia = $document;
$withMedia['media'] = array(
    array('slot' => 'logo_main', 'data' => base64_encode('x'), 'display_name' => 'Logo'),
    array('slot' => 'no_such_slot', 'data' => base64_encode('x'), 'display_name' => 'Bad'),
);
$planned = billing_transfer_plan($withMedia, $catalog, array(5));
assertSameValue(1, count($planned['media']), 'one image has a slot that exists here');
assertTrueValue(strpos(implode(' ', $planned['notes']), 'unknown slot') !== false, 'the unknown slot is reported');

// Bad files are refused before anything is read into the settings.
assertTrueValue(billing_transfer_read('not json')['error'] !== '', 'text that is not JSON is refused');
assertTrueValue(billing_transfer_read(json_encode(array('format' => 'something-else', 'version' => 1, 'settings' => array(), 'media' => array())))['error'] !== '', 'another format is refused');
assertTrueValue(billing_transfer_read(json_encode(array('format' => 'website-export', 'version' => 2, 'settings' => array(), 'media' => array())))['error'] !== '', 'a newer version is refused');
assertTrueValue(billing_transfer_read(json_encode(array('format' => 'website-export', 'version' => 1, 'settings' => 'x', 'media' => array())))['error'] !== '', 'settings that are not a list of values are refused');

// A bad colour in the file is corrected on import and the correction is listed in the preview.
$badColour = $document;
$badColour['settings']['theme']['colors']['primary'] = 'red';
$corrected = billing_transfer_plan($badColour, $catalog, array(5));
assertTrueValue(strpos(implode(' ', $corrected['notes']), 'Corrected on import') !== false, 'a bad colour is corrected and listed');
assertSameValue('#ff8a00', $corrected['settings']['theme']['colors']['primary'], 'a bad colour falls back to the theme colour');

// A hand-edited file that says the legal pages were reviewed must not skip the review here.
$edited = $document;
$edited['settings']['pages']['legal_reviewed'] = true;
$editedPlan = billing_transfer_plan($edited, $catalog, array(5));
assertSameValue(false, $editedPlan['settings']['pages']['legal_reviewed'], 'an edited file cannot switch the legal review flag on');

echo "WebsiteTransferTest OK\n";

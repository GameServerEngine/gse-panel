<?php
// Homepage layout: the compact storefront homepage, checking of what the form sends, and section actions.
// Run with: timeout 120 php modules/billing/tests/HomepageSettingsTest.php
// No database is used.
require_once __DIR__ . '/../includes/website_settings.php';
require_once __DIR__ . '/../includes/website_homepage_admin.php';

function assertSameValue($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message . ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true));
    }
}

function assertTrueValue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function sectionIds(array $sections): array
{
    $ids = array();
    foreach ($sections as $section) {
        $ids[] = $section['id'];
    }
    return $ids;
}

// The default homepage: hero plus the compact product flow (hero is not in the list).
$defaults = billing_homepage_defaults();
assertSameValue(
    array('games', 'benefits', 'management', 'ai_assist', 'community', 'locations', 'closing'),
    sectionIds($defaults['sections']),
    'the default homepage lists the sections in the handoff order'
);
assertSameValue(false, $defaults['hero']['secondary_show'], 'the demo button is hidden until a destination is set');
assertSameValue('', $defaults['hero']['headline'], 'the hero headline is empty so the content text is used');

// The management section is the user tools card row, with a link to the full features page.
// The two full-screen picture sections are listed but off by default.
foreach ($defaults['sections'] as $section) {
    if ($section['id'] === 'management') {
        $titles = billing_homepage_item_titles($section);
        assertTrueValue($section['type'] === 'cards', 'management is a card section');
        assertTrueValue(count($titles) >= 5, 'management has at least five tool cards');
        assertTrueValue(in_array('One-Click Mod Installs', $titles, true) && in_array('Steam Workshop', $titles, true), 'management names one-click mods and Steam Workshop');
        assertSameValue('features.php', $section['button_url'], 'management links to the features page');
    }
    if (in_array($section['id'], array('ai_assist', 'community'), true)) {
        assertSameValue(false, $section['enabled'], $section['id'] . ' is off by default');
    }
}

// A saved homepage that still has the cards shipped up to 2.43.0 gets the new cards and loses the picture sections.
$old = array('sections' => array(
    array('id' => 'benefits', 'type' => 'cards', 'items' => array(array('title' => 'A', 'text' => 'a'), array('title' => 'REAL HELP. SMARTER TOOLS.', 'text' => 'old'))),
    array('id' => 'management', 'type' => 'cards', 'title' => 'Kept?', 'items' => array(
        array('title' => 'Easy and Expert Controls'), array('title' => 'Mods and Custom Content'),
        array('title' => 'Files and FTP'), array('title' => 'Backups and Automation'))),
    array('id' => 'community', 'type' => 'story', 'title' => 'Better together.', 'enabled' => true),
    array('id' => 'closing', 'type' => 'cta', 'title' => 'My own closing', 'enabled' => true),
));
$upgraded = billing_homepage_upgrade_old_defaults($old);
assertTrueValue(in_array('Steam Workshop', billing_homepage_item_titles($upgraded['sections'][1]), true), 'old management cards are replaced');
assertSameValue(false, $upgraded['sections'][2]['enabled'], 'the old picture section is turned off');
assertSameValue('My own closing', $upgraded['sections'][3]['title'], 'other sections are left alone');
assertSameValue('A', $upgraded['sections'][0]['items'][0]['title'], 'other benefit lines are kept');
assertSameValue('REAL HELP. AI ASSISTANT.', $upgraded['sections'][0]['items'][1]['title'], 'the old help line now names the AI assistant');
$edited = $old;
$edited['sections'][1]['items'][0]['title'] = 'My controls';
assertSameValue($edited, billing_homepage_upgrade_old_defaults($edited), 'an edited management section is not touched');

assertSameValue('{refund_headline_caps}', $defaults['sections'][1]['items'][0]['title'], 'the refund benefit is written from the configured refund policy, not fixed text');
assertSameValue('{refund_claim}', $defaults['sections'][1]['items'][0]['text'], 'the refund benefit sentence comes from the configured refund policy');

// Button addresses: pages, anchors and https are allowed; script and other schemes are not.
assertTrueValue(billing_homepage_url_ok('serverlist.php'), 'a page in this folder is allowed');
assertTrueValue(billing_homepage_url_ok('https://example.com/plans'), 'an https address is allowed');
assertTrueValue(billing_homepage_url_ok('#management'), 'a section anchor is allowed');
assertTrueValue(billing_homepage_url_ok(''), 'an empty address means no button');
assertTrueValue(!billing_homepage_url_ok('javascript:alert(1)'), 'a javascript address is refused');
assertTrueValue(!billing_homepage_url_ok('data:text/html,x'), 'a data address is refused');
assertTrueValue(!billing_homepage_url_ok('https://example.com/"onmouseover=x'), 'quotes in an address are refused');

// Cleaning: unknown types, slots, alignments and animation presets fall back to safe values; bad ids are dropped.
$errors = array();
$dirty = billing_homepage_clean_section('x1', array(
    'type' => 'raw_html',
    'title' => '<script>alert(1)</script>Hello',
    'align' => 'middle',
    'background' => 'neon',
    'animation' => 'spin',
    'image' => 'no_such_slot',
    'button_url' => 'javascript:bad()',
), $errors);
assertSameValue('story', $dirty['type'], 'an unknown type becomes a story');
assertSameValue('left', $dirty['align'], 'an unknown alignment becomes left');
assertSameValue('dark', $dirty['background'], 'an unknown background becomes dark');
assertSameValue('none', $dirty['animation'], 'an unknown animation becomes none');
assertSameValue('', $dirty['image'], 'an unknown picture slot is dropped');
assertSameValue('', $dirty['button_url'], 'a script address is dropped');
assertTrueValue(strpos($dirty['title'], '<script>') === 0, 'the title is kept as text (it is escaped when shown)');
assertTrueValue(count($errors) === 1, 'a refused address gives one message');

$clean = billing_homepage_clean(array(
    'sections' => array(
        'Bad Id!' => array('type' => 'story'),
        'ok_one' => array('type' => 'cards', 'enabled' => '1', 'items' => array(
            array('title' => 'Card', 'text' => 'Words'),
            array('title' => '', 'text' => '', 'image' => ''),
        )),
    ),
));
assertSameValue(array('ok_one'), sectionIds($clean['homepage']['sections']), 'ids with capitals or symbols are dropped');
assertSameValue(1, count($clean['homepage']['sections'][0]['items']), 'empty items are dropped');
assertSameValue(array(), $clean['errors'], 'a valid list gives no messages');

// Hero: numbers are kept in range and an unknown choice falls back.
$heroErrors = array();
$hero = billing_homepage_clean_hero(array('overlay' => '999', 'intensity' => 'wild', 'secondary_show' => '1', 'secondary_url' => 'javascript:x'), $heroErrors);
assertSameValue(80, $hero['overlay'], 'the overlay is capped at 80 percent');
assertSameValue('normal', $hero['intensity'], 'an unknown intensity becomes normal');
assertTrueValue($hero['secondary_show'] === true, 'the secondary switch is kept as on');
assertSameValue('', $hero['secondary_url'], 'a bad secondary address is dropped, so the button stays hidden in the page');

// Animation switches: a site switch that is off turns the preset off everywhere.
$animation = billing_homepage_animation_defaults();
assertSameValue('zoom', billing_homepage_animation($animation, 'zoom'), 'zoom works when its switch is on');
$animation['zoom'] = false;
assertSameValue('none', billing_homepage_animation($animation, 'zoom'), 'zoom is off when its switch is off');
assertSameValue('layered', billing_homepage_animation($animation, 'layered'), 'layered has no site switch, so it is kept');
$animation = billing_homepage_animation_defaults();
$animation['enabled'] = false;
assertSameValue('none', billing_homepage_animation($animation, 'parallax'), 'nothing animates when animations are off');

// List actions: move, add, remove and restore.
$list = $defaults['sections'];
$movedDown = billing_homepage_move($list, 'benefits', 'down');
assertSameValue('management', sectionIds($movedDown)[1], 'move down swaps with the next section');
assertSameValue('benefits', sectionIds($movedDown)[2], 'move down puts the section after the next one');
assertSameValue($list, billing_homepage_move($list, 'games', 'up'), 'the first section cannot move up');

$added = billing_homepage_add($list, 'cards');
assertSameValue(8, count($added), 'add puts one section at the end');
$addedId = sectionIds($added)[7];
assertTrueValue(strpos($addedId, 'added_') === 0, 'an added section gets an added_ id');
assertSameValue('cards', $added[7]['type'], 'the Feature Cards template makes a cards section');
assertSameValue(3, count($added[7]['items']), 'the Feature Cards template starts with three cards');
assertSameValue($list, billing_homepage_add($list, 'not_a_template'), 'an unknown template adds nothing');

assertSameValue(7, count(billing_homepage_remove($added, $addedId)), 'an added section can be removed');
assertSameValue(8, count(billing_homepage_remove($added, 'management')), 'a shipped section cannot be removed (disable it instead)');

$edited = $list;
$edited[2]['title'] = 'Changed heading';
$restored = billing_homepage_restore_section($edited, 'management');
assertSameValue('Everything you need to run your community.', $restored[2]['title'], 'restore puts the default heading back');
assertSameValue(array_keys($list), array_keys($restored), 'restore keeps the section where it was');

// The Homepage form action router: a homepage action changes only the homepage part of the draft.
assertTrueValue(billing_homepage_admin_is_action('home_move'), 'home_move is a homepage action');
assertTrueValue(!billing_homepage_admin_is_action('save_general'), 'save_general is not a homepage action');

echo "HomepageSettingsTest: all checks passed\n";

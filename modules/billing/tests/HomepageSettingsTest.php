<?php
// Homepage layout: the default 14-part homepage, checking of what the form sends, and the section list actions.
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

// The default homepage: hero plus 13 sections, in the order of handoff section 34 (hero is not in the list).
$defaults = billing_homepage_defaults();
assertSameValue(
    array('games', 'benefits', 'build', 'customize', 'management', 'ai_assist', 'modes', 'files', 'backup', 'community', 'locations', 'ordering', 'closing'),
    sectionIds($defaults['sections']),
    'the default homepage lists the sections in the handoff order'
);
assertSameValue(false, $defaults['hero']['secondary_show'], 'the demo button is hidden until a destination is set');
assertSameValue('', $defaults['hero']['headline'], 'the hero headline is empty so the content text is used');

// Sections A to I are all present as default story sections (G and H share one section).
$storyIds = array('build', 'customize', 'management', 'ai_assist', 'modes', 'files', 'backup', 'community');
foreach ($defaults['sections'] as $section) {
    if (in_array($section['id'], $storyIds, true)) {
        assertTrueValue($section['type'] === 'story' || $section['type'] === 'showcase', $section['id'] . ' is an image section');
        // A story has one picture; the showcase has one picture per screenshot item.
        $picture = $section['type'] === 'story' ? $section['image'] : ($section['items'][0]['image'] ?? '');
        assertTrueValue($picture !== '', $section['id'] . ' has a picture slot');
    }
}

// Alternating layout: A left, B right, the next picture-and-text sections alternate.
$byId = array();
foreach ($defaults['sections'] as $section) {
    $byId[$section['id']] = $section;
}
assertSameValue('left', $byId['build']['align'], 'section A puts its picture on the left');
assertSameValue('right', $byId['customize']['align'], 'section B puts its picture on the right');
assertSameValue('left', $byId['ai_assist']['align'], 'section E puts its picture on the left');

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
assertSameValue('build', sectionIds($movedDown)[1], 'move down swaps with the next section');
assertSameValue('benefits', sectionIds($movedDown)[2], 'move down puts the section after the next one');
assertSameValue($list, billing_homepage_move($list, 'games', 'up'), 'the first section cannot move up');

$added = billing_homepage_add($list, 'cards');
assertSameValue(14, count($added), 'add puts one section at the end');
$addedId = sectionIds($added)[13];
assertTrueValue(strpos($addedId, 'added_') === 0, 'an added section gets an added_ id');
assertSameValue('cards', $added[13]['type'], 'the Feature Cards template makes a cards section');
assertSameValue(3, count($added[13]['items']), 'the Feature Cards template starts with three cards');
assertSameValue($list, billing_homepage_add($list, 'not_a_template'), 'an unknown template adds nothing');

assertSameValue(13, count(billing_homepage_remove($added, $addedId)), 'an added section can be removed');
assertSameValue(14, count(billing_homepage_remove($added, 'build')), 'a shipped section cannot be removed (disable it instead)');

$edited = $list;
$edited[2]['title'] = 'Changed heading';
$restored = billing_homepage_restore_section($edited, 'build');
assertSameValue('Build something extraordinary.', $restored[2]['title'], 'restore puts the default heading back');
assertSameValue(array_keys($list), array_keys($restored), 'restore keeps the section where it was');

// The Homepage form action router: a homepage action changes only the homepage part of the draft.
assertTrueValue(billing_homepage_admin_is_action('home_move'), 'home_move is a homepage action');
assertTrueValue(!billing_homepage_admin_is_action('save_general'), 'save_general is not a homepage action');

echo "HomepageSettingsTest: all checks passed\n";

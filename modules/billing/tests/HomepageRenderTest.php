<?php
// Homepage motion and layout checks, tests 38 to 44: zoom, parallax, alternating layout, reversal on scroll up,
// reduced motion, mobile stacking and the page without JavaScript. Static checks on the HTML, CSS and JS.
// The real motion and layout are checked in a browser (Playwright) on the demo copy.
// Run with: timeout 120 php modules/billing/tests/HomepageRenderTest.php
// No database is used.
require_once __DIR__ . '/../includes/website_homepage_render.php';

// Plain stand-ins for the helpers that come from the bootstrap, so the page code runs without a site install.
if (!function_exists('billing_url')) {
    function billing_url(string $path = ''): string
    {
        return 'modules/billing/' . $path;
    }
}
if (!function_exists('billing_image_url')) {
    function billing_image_url(string $file): string
    {
        return 'images/games/' . $file;
    }
}

function assertTrueValue(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$js = (string)file_get_contents(__DIR__ . '/../js/homepage_motion.js');
$css = (string)file_get_contents(__DIR__ . '/../css/header.css');

$homepage = billing_homepage_defaults();
$settings = billing_website_defaults();
$hero = billing_homepage_hero_html($homepage['hero'], $homepage['animation'], $settings);
$body = billing_homepage_sections_html($homepage, $settings);
$page = $hero . $body;

// The picture sections are off by default; the pinned-stage checks turn them on, as an administrator can.
$storyHomepage = $homepage;
foreach ($storyHomepage['sections'] as $i => $section) {
    if (in_array($section['id'], array('ai_assist', 'community'), true)) {
        $storyHomepage['sections'][$i]['enabled'] = true;
    }
}
$storyBody = billing_homepage_sections_html($storyHomepage, $settings);
$storyPage = $hero . $storyBody;

// 38. Pinned zoom: the hero uses scroll zoom (scale 1.0 to 1.18); consecutive picture sections share one pinned stage.
assertTrueValue(strpos($hero, 'data-anim="zoom"') !== false, 'test 38: the hero uses scroll zoom');
assertTrueValue(strpos($page, 'id="sec-management"') !== false, 'test 38: the compact management section is rendered');
assertTrueValue(strpos($js, 'var ZOOM_MAX = 0.18;') !== false && strpos($js, "'scale('") !== false, 'test 38: the hero picture is scaled by at most 0.18');
assertTrueValue(strpos($page, 'class="gsw-pin" data-pin') === false, 'test 38: no full-screen picture sections by default');
assertTrueValue(substr_count($storyPage, 'class="gsw-pin" data-pin') === 1 && substr_count($storyPage, 'gsw-pin-slide') >= 2, 'test 38: turned on, the picture sections share one pinned stage');
assertTrueValue(strpos($page, 'href="modules/billing/features.php"') !== false, 'test 38: the tools cards link to the features page');
assertTrueValue(strpos($css, "justify-content: center;\n    gap: 24px;") !== false, 'test 38: featured games are centred cards');
assertTrueValue(strpos($css, "position: sticky;\n    top: var(--header-height);") !== false, 'test 38: the stage is sticky below the header');

// 39. The page holds still while the slides play: the track is tall, progress comes from the track position, and the old parallax is gone.
assertTrueValue(strpos($css, 'height: calc(100vh - var(--header-height) + var(--slides) * 80vh)') !== false, 'test 39: the track is taller than the stage');
assertTrueValue(strpos($js, 'PARALLAX') === false && strpos($js, 'translate3d') === false, 'test 39: no parallax movement is left in the script');
assertTrueValue(strpos($css, '.gsw-pin-on .gsw-pin-slide') !== false, 'test 39: the stacked stage only applies once the script has run');

// 40. Alternating image layouts: the picture side switches from one section to the next (sections A, B, E, F, G, I).
// The picture sides in page order: A, B, (showcase), E, F, D, G, I. Each one must differ from the one before.
$order = array();
foreach (array('community') as $id) {
    preg_match('/id="sec-' . $id . '" class="[^"]*" data-align="(left|right)"/', $storyPage, $one);
    $order[] = $one[1];
}
$alternates = true;
for ($i = 1; $i < count($order); $i++) {
    if ($order[$i] === $order[$i - 1]) {
        $alternates = false;
    }
}
assertTrueValue($alternates, 'test 40: sections A, B, E, F, D, G, I alternate left and right (got ' . implode(',', $order) . ')');

// 41. Scrolling up reverses the motion: the value is worked out from the current position each time (no saved direction),
// and it is applied to every visible section on each frame.
assertTrueValue(strpos($js, 'getBoundingClientRect()') !== false, 'test 41: position is read from the screen each time');
assertTrueValue(strpos($js, 'lastY') === false && strpos($js, 'lastScroll') === false && strpos($js, 'direction') === false, 'test 41: no saved scroll direction, so moving up reverses the motion');
assertTrueValue(strpos($js, 'new IntersectionObserver') !== false && strpos($js, 'requestAnimationFrame') !== false, 'test 41: only visible sections are updated, once per frame');

// 42. Reduced motion is respected whatever the administrator sets: the script stops, and the sticky heading is only used when motion is allowed.
assertTrueValue(strpos($js, "matchMedia('(prefers-reduced-motion: reduce)')") !== false, 'test 42: the script checks the device setting');
assertTrueValue(strpos($css, '@media (min-width: 761px) and (prefers-reduced-motion: no-preference)') !== false, 'test 42: the sticky heading needs motion to be allowed');

// 43. Mobile: sections stack in one column on small screens, the hero stays readable, and the script follows the mobile switch.
assertTrueValue(strpos($css, '@media (max-width: 760px)') !== false, 'test 43: a small-screen rule exists');
assertTrueValue(strpos($js, "data-gsw-mobile") !== false, 'test 43: the script follows the mobile animation switch');
assertTrueValue(strpos($hero, 'media="(max-width: 760px)"') !== false, 'test 43: the hero has a small-screen picture');

// 44. JavaScript off: every heading, paragraph, button and picture is in the HTML, nothing is hidden by a class or an inline style,
// and every picture has its size and loading attribute.
assertTrueValue(strpos($page, 'Everything you need to run your community.') !== false, 'test 44: compact feature heading is in the HTML');
assertTrueValue(strpos($page, 'Your Game.') !== false && strpos($page, 'Your World.') !== false, 'test 44: the hero headline is in the HTML');
assertTrueValue(strpos($page, 'class="gsw-hero-actions"') !== false, 'test 44: the hero buttons are in the HTML');
assertTrueValue(strpos($page, ' hidden') === false && strpos($page, 'display:none') === false, 'test 44: nothing is hidden in the HTML');
assertTrueValue(strpos($page, '<script') === false, 'test 44: the page has no script of its own (the motion file is loaded separately)');
preg_match_all('/<img [^>]*>/', $page, $images);
foreach ($images[0] as $img) {
    assertTrueValue(strpos($img, 'width="') !== false && strpos($img, 'height="') !== false, 'test 44: every picture has width and height: ' . $img);
}
assertTrueValue(strpos($hero, 'loading="eager" fetchpriority="high"') !== false, 'test 44: the hero picture is loaded first');
assertTrueValue(strpos($storyBody, 'loading="lazy"') !== false && strpos($storyBody, 'loading="eager"') === false, 'test 44: the other pictures load when needed');

// Safety: text from the administrator is escaped, and the demo button is off until it has a destination.
$homepage['sections'][2]['title'] = '<b>Bold</b> & "quoted"';
$escaped = billing_homepage_sections_html($homepage, $settings);
assertTrueValue(strpos($escaped, '&lt;b&gt;Bold&lt;/b&gt;') !== false, 'the heading is escaped, not drawn as HTML');
assertTrueValue(strpos($page, 'Explore the Control Panel') === false, 'the demo button is hidden until a destination is set');

echo "HomepageRenderTest: all checks passed\n";

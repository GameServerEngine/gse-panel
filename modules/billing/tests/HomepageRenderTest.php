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

// 38. Images zoom while scrolling: the hero and section A use the zoom preset, and the script scales the picture 1.0 to 1.18.
assertTrueValue(strpos($hero, 'data-anim="zoom"') !== false, 'test 38: the hero uses scroll zoom');
assertTrueValue(strpos($page, 'id="sec-build" class="gsw-block gsw-story" data-align="left" data-bg="dark" data-anim="zoom"') !== false, 'test 38: section A uses scroll zoom');
assertTrueValue(strpos($js, 'var ZOOM_MAX = 0.18;') !== false && strpos($js, "'scale('") !== false, 'test 38: the script scales the picture by at most 0.18 (1.0 to 1.18)');

// 39. Images move at different speeds: parallax 40 to 140 px, and layered movement moves the text the other way.
assertTrueValue(strpos($js, 'var PARALLAX_MIN = 40;') !== false && strpos($js, 'var PARALLAX_MAX = 140;') !== false, 'test 39: parallax range is 40 to 140 px');
assertTrueValue(strpos($page, 'data-anim="parallax"') !== false && strpos($page, 'data-anim="layered"') !== false, 'test 39: parallax and layered sections are in the default page');
assertTrueValue(strpos($js, "'translate3d(0,'") !== false, 'test 39: movement is a transform (translate3d)');

// 40. Alternating image layouts: the picture side switches from one section to the next (sections A, B, E, F, G, I).
// The picture sides in page order: A, B, (showcase), E, F, D, G, I. Each one must differ from the one before.
$order = array();
foreach (array('build', 'customize', 'ai_assist', 'modes', 'files', 'backup', 'community') as $id) {
    preg_match('/id="sec-' . $id . '" class="[^"]*" data-align="(left|right)"/', $page, $one);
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
assertTrueValue(strpos($page, 'Build something extraordinary.') !== false, 'test 44: section A text is in the HTML');
assertTrueValue(strpos($page, 'Your Game.') !== false && strpos($page, 'Your World.') !== false, 'test 44: the hero headline is in the HTML');
assertTrueValue(strpos($page, 'class="gsw-hero-actions"') !== false, 'test 44: the hero buttons are in the HTML');
assertTrueValue(strpos($page, ' hidden') === false && strpos($page, 'display:none') === false, 'test 44: nothing is hidden in the HTML');
assertTrueValue(strpos($page, '<script') === false, 'test 44: the page has no script of its own (the motion file is loaded separately)');
preg_match_all('/<img [^>]*>/', $page, $images);
foreach ($images[0] as $img) {
    assertTrueValue(strpos($img, 'width="') !== false && strpos($img, 'height="') !== false, 'test 44: every picture has width and height: ' . $img);
}
assertTrueValue(strpos($hero, 'loading="eager" fetchpriority="high"') !== false, 'test 44: the hero picture is loaded first');
assertTrueValue(strpos($body, 'loading="lazy"') !== false && strpos($body, 'loading="eager"') === false, 'test 44: the other pictures load when needed');

// Safety: text from the administrator is escaped, and the demo button is off until it has a destination.
$homepage['sections'][2]['title'] = '<b>Bold</b> & "quoted"';
$escaped = billing_homepage_sections_html($homepage, $settings);
assertTrueValue(strpos($escaped, '&lt;b&gt;Bold&lt;/b&gt;') !== false, 'the heading is escaped, not drawn as HTML');
assertTrueValue(strpos($page, 'Explore the Control Panel') === false, 'the demo button is hidden until a destination is set');

echo "HomepageRenderTest: all checks passed\n";

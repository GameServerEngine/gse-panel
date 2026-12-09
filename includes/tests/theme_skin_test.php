<?php
// Run: php includes/tests/theme_skin_test.php  (from the panel root)
chdir(dirname(__DIR__, 2));
require_once 'includes/theme_skin.php';

$fail = 0;
function check($ok, $label) { global $fail; echo ($ok ? "ok   " : "FAIL ") . $label . "\n"; if (!$ok) $fail++; }

$s = theme_skin_sanitize(array(
	'colors' => array('primary' => '#ABCDEF', 'header_bg' => 'red;}</style><script>', 'accent' => '#12345'),
	'brand' => array('scale' => 9999, 'offset' => -5, 'show_name' => '1', 'wide' => '0'),
	'css' => "a{color:red}\n@import url(x);b{width:expression(alert(1))}<script>",
));
check($s['colors']['primary'] === '#abcdef', 'valid hex colour is kept, lower-cased');
check($s['colors']['header_bg'] === '' && $s['colors']['accent'] === '', 'invalid colours are dropped');
check($s['brand']['scale'] === 300 && $s['brand']['offset'] === 0, 'scale and offset are clamped');
check($s['brand']['show_name'] === 1 && $s['brand']['wide'] === 0, 'switches become 0 or 1');
check(strpos($s['css'], '@import') === false && stripos($s['css'], 'expression(') === false && strpos($s['css'], '<') === false, 'dangerous CSS is removed');
check(strpos($s['css'], 'a{color:red}') !== false, 'ordinary CSS survives');

$skin = theme_skin_sanitize(array('colors' => array('primary' => '#102030', 'header_bg' => '#000000', 'accent' => '#ff0000'), 'brand' => array('scale' => 50, 'offset' => 30), 'css' => '.x{y:z}'));
check(theme_skin_logo_height($skin) == 56.0, 'logo height is 112px times the scale');
$style = theme_skin_panel_style('SimpleBootstrap', $skin);
check(strpos($style, '--skin-primary:#102030') !== false && strpos($style, '--skin-primary-dark:') !== false, 'panel style has the primary colour and its dark shade');
check(strpos($style, '--skin-accent') === false, 'a colour the theme does not apply is left out of the panel');
check(strpos($style, '.logo{padding-left:30px}') !== false, 'logo offset is printed');
check(strrpos($style, '.x{y:z}') > strrpos($style, '.logo{padding-left'), 'custom CSS comes last');
$store = theme_skin_storefront_style($skin);
check(strpos($store, '--orange:#102030') !== false && strpos($store, '--orange-strong:#ff0000') !== false && strpos($store, '--midnight:#000000') !== false, 'storefront gets the palette');
check(strpos($store, '.x{y:z}') === false, 'storefront ignores custom CSS');

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);

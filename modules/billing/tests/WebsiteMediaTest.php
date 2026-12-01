<?php
// Website media library without a database: upload validation (tests 25-28), update and backup protection (30),
// unauthorized upload (62) and private paths (65). Test 29 (referenced images) needs MySQL: WebsiteMediaMysqlTest.php.
// Run with: timeout 120 php modules/billing/tests/WebsiteMediaTest.php

require_once __DIR__ . '/../includes/website_media.php';
require_once __DIR__ . '/../includes/website_settings.php';
require_once __DIR__ . '/../../update/update_safety.php';

function check($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function makeTempDir(): string
{
    $dir = sys_get_temp_dir() . '/media_test_' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    return $dir;
}

/** Write a small test image of the given format and return its path. */
function makeImage(string $dir, string $format, int $w = 400, int $h = 300): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 20, 120, 200));
    $path = $dir . '/source_' . bin2hex(random_bytes(3)) . '.' . $format;
    if ($format === 'png') {
        imagepng($im, $path);
    } elseif ($format === 'webp') {
        imagewebp($im, $path);
    } else {
        imagejpeg($im, $path);
    }
    return $path;
}

$work = makeTempDir();
$store = $work . '/uploads/website';

// Test 25: valid images upload successfully, in three sizes, with random names.
foreach (array('jpg', 'png', 'webp') as $format) {
    $result = billing_media_store(makeImage($work, $format, 3000, 2000), $store);
    check($result['error'] === '', "valid $format rejected: " . $result['error']);
    $name = $result['info']['stored_name'];
    check(billing_media_stored_name_ok($name), "stored name not in the expected form: $name");
    check($result['info']['width'] === 2400, 'a wide image is scaled down to 2400 pixels');
    check(is_file($store . '/' . billing_media_variant($name, 'm')) && is_file($store . '/' . billing_media_variant($name, 't')), 'medium and thumbnail made');
}
check(is_file($store . '/.htaccess'), 'the upload folder blocks direct requests');

// Test 26: invalid images are rejected.
$cases = array(
    'text renamed to png' => 'this is not an image',
    'svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
    'empty file' => '',
    'truncated png' => substr(file_get_contents(makeImage($work, 'png')), 0, 60),
);
foreach ($cases as $label => $content) {
    $path = $work . '/bad_' . md5($label) . '.png';
    file_put_contents($path, $content);
    check(billing_media_store($path, $store)['error'] !== '', "$label was accepted");
}
check(billing_media_store(makeImage($work, 'png', 8, 8), $store)['error'] !== '', 'a tiny image was accepted');
check(billing_media_store($work . '/missing.png', $store)['error'] !== '', 'a missing file was accepted');

// Test 27: executable uploads are rejected, and a polyglot loses its code when it is re-saved.
$phpPath = $work . '/shell.jpg';
file_put_contents($phpPath, '<?php system($_GET["c"]); ?>');
check(billing_media_store($phpPath, $store)['error'] !== '', 'a PHP file named .jpg was accepted');
$gifPath = $work . '/shell.gif';
file_put_contents($gifPath, "GIF89a<?php system('id'); ?>");
check(billing_media_store($gifPath, $store)['error'] !== '', 'a GIF with PHP was accepted');
$polyglot = makeImage($work, 'png');
file_put_contents($polyglot, "\n<?php system('id'); ?>", FILE_APPEND);
$result = billing_media_store($polyglot, $store);
check($result['error'] === '', 'the PNG part of a polyglot should still be usable');
foreach (glob($store . '/' . substr($result['info']['stored_name'], 0, 32) . '*') as $file) {
    check(strpos(file_get_contents($file), '<?php') === false, 'PHP code survived in ' . basename($file));
}
foreach (glob($store . '/*') as $file) {
    check(preg_match('/\.(php|phtml|svg|gif)$/', $file) !== 1, 'a dangerous extension was stored: ' . basename($file));
}

// Test 28: file names cannot cause path traversal. The original name is never used for storing.
foreach (array('../../etc/passwd', '../x.jpg', 'a/b.jpg', str_repeat('a', 32) . '.php', str_repeat('a', 32) . '.jpg/../x', '') as $bad) {
    check(!billing_media_stored_name_ok($bad), "name accepted: $bad");
}
$before = count(glob($store . '/*'));
$result = billing_media_store(makeImage($work, 'png'), $store);
check(count(glob($store . '/*')) === $before + 3, 'one upload adds exactly three files inside the media folder');
check(!file_exists($work . '/uploads/passwd'), 'nothing is written outside the media folder');
$route = $work . '/route.php';
file_put_contents($route, '<?php $_GET = array("f" => "../../../etc/passwd"); require ' . var_export(realpath(__DIR__ . '/../website_media.php'), true) . ';');
$out = shell_exec('php ' . escapeshellarg($route) . ' 2>&1');
check(trim((string)$out) === 'Not found', 'the route should refuse a traversal name, got: ' . $out);

// Test 30: media survives updates and is included in the update backup.
check(update_should_skip('uploads/website/' . $result['info']['stored_name']), 'the updater would replace uploaded media');
$panel = $work . '/panel';
mkdir($panel . '/uploads', 0700, true);
rename($store, $panel . '/uploads/website');
mkdir($panel . '/modules');
$backup = update_backup_copy($panel, $work . '/backup', array($work . '/backup'));
check($backup['success'], 'the backup failed: ' . $backup['error']);
check(is_file($work . '/backup/uploads/website/' . $result['info']['stored_name']), 'the backup does not contain the media folder');

// Test 62: only administrators with a valid CSRF token can upload.
check(!billing_website_can_manage(array()), 'a visitor can manage the website');
check(!billing_website_can_manage(array('user_id' => 5, 'users_role' => 'user')), 'a customer can manage the website');
check(billing_website_can_manage(array('user_id' => 1, 'users_role' => 'admin')), 'an administrator cannot manage the website');
check(!billing_website_csrf_ok('abc', ''), 'an empty CSRF token was accepted');
$source = file_get_contents(__DIR__ . '/../admin_website.php');
check(strpos($source, 'includes/admin_auth.php') !== false, 'the page must require the admin check');
check(strpos($source, 'billing_website_csrf_ok') < strpos($source, 'billing_media_admin_post('), 'the CSRF check must come before the media action');

// Test 65: public output does not show physical paths.
$urls = array(billing_media_url($result['info']['stored_name'], 't'), billing_media_default_url('hero_background'),
    billing_media_slot_url(array('images' => array('favicon' => $result['info']['stored_name'])), 'favicon'));
foreach ($urls as $url) {
    check(strpos($url, '/uploads/') === false && strpos($url, '/home/') === false && strpos($url, $work) === false, "a path leaks in $url");
}
check(strpos(billing_media_slot_url(array(), 'logo_main'), 'website_media.php?d=logo_main') !== false, 'an empty slot uses the default');
foreach (array_keys(billing_media_slots()) as $slot) {
    check(is_file(billing_media_defaults_dir() . '/placeholder-' . $slot . '.webp'), "missing default for $slot");
}
$clean = billing_website_clean_images(array('favicon' => '../../x.php', 'logo_main' => $result['info']['stored_name'], 'bogus' => $result['info']['stored_name']));
check($clean === array('logo_main' => $result['info']['stored_name']), 'only known slots with valid names are kept');

echo "WebsiteMediaTest OK\n";

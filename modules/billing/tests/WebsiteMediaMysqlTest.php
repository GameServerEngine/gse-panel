<?php
// Test 29: an image used by the draft, the published website or a saved revision cannot be deleted.
// Also covers adding a row, search and filter. Needs a MySQL test database (same variables as WebsiteStorageMysqlTest.php);
// without one the test is skipped. The database name must start with placement_test or gse_resource_validation.
// Run with: timeout 120 php modules/billing/tests/WebsiteMediaMysqlTest.php

$host = getenv('GSE_PLACEMENT_TEST_HOST') ?: '';
$socket = getenv('GSE_PLACEMENT_TEST_SOCKET') ?: '';
if ($host === '' && $socket === '') {
    echo "WebsiteMediaMysqlTest SKIPPED (no test database configured)\n";
    exit(0);
}
$dbName = getenv('GSE_PLACEMENT_TEST_DB') ?: 'placement_test';
if (!preg_match('/^(placement_test|gse_resource_validation|gse_storefront_test)[A-Za-z0-9_]*$/', $dbName)) {
    fwrite(STDERR, "Refusing database '$dbName': the name must start with placement_test, gse_resource_validation or gse_storefront_test\n");
    exit(1);
}

function check($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

define('DB_PREFIX', 'wmt_');
require_once __DIR__ . '/../module.php';
require_once __DIR__ . '/../includes/website_settings.php';
require_once __DIR__ . '/../includes/website_media.php';

$db = new mysqli($socket !== '' ? 'localhost' : $host, getenv('GSE_PLACEMENT_TEST_USER') ?: 'root',
    getenv('GSE_PLACEMENT_TEST_PASSWORD') ?: '', $dbName, (int)(getenv('GSE_PLACEMENT_TEST_PORT') ?: 3306), $socket !== '' ? $socket : null);
$db->set_charset('utf8mb4');
$prefix = 'wmt_';
foreach (array('billing_website_media', 'billing_website_revisions', 'billing_website_documents') as $table) {
    $db->query("DROP TABLE IF EXISTS `{$prefix}{$table}`");
}
foreach (array(20, 21) as $step) {
    foreach ($install_queries[$step] as $sql) {
        $db->query($sql);
    }
}

// Publishing checks that a chosen image is on disk in the real media folder (uploads/website, ignored by git),
// so the test uploads there too. The test removes every file it adds, and the folder if it made it.
$dir = billing_media_dir();
$madeDir = !is_dir($dir);
$im = imagecreatetruecolor(300, 200);
$source = sys_get_temp_dir() . '/media_mysql_' . bin2hex(random_bytes(4)) . '_source.png';
imagepng($im, $source);

$upload = function (string $name) use ($db, $prefix, $dir, $source): array {
    return billing_media_upload($db, $prefix, $dir, array('error' => UPLOAD_ERR_OK, 'tmp_name' => $source, 'name' => $name),
        array('category' => 'hero', 'alt_text' => 'Alt for ' . $name), 3);
};

$first = $upload('first.png');
check($first['error'] === '' && $first['media_id'] > 0, 'upload failed: ' . $first['error']);
$second = $upload('second.png');
$row = billing_media_find($db, $prefix, $first['media_id']);
check($row['alt_text'] === 'Alt for first.png' && $row['category'] === 'hero', 'the typed details are stored');
check(count(billing_media_list($db, $prefix)) === 2, 'the gallery lists both images');
check(count(billing_media_list($db, $prefix, 'second')) === 1, 'search finds one image');
check(count(billing_media_list($db, $prefix, '', 'branding')) === 0, 'the category filter works');

// Unreferenced: delete works and removes the files.
$rowSecond = billing_media_find($db, $prefix, $second['media_id']);
check(billing_media_delete($db, $prefix, $dir, $second['media_id']) === '', 'an unused image can be deleted');
check(!is_file($dir . '/' . $rowSecond['stored_name']), 'the file is removed with the row');

// Used by the draft: delete is refused.
$stored = $row['stored_name'];
$draft = billing_website_load($db, $prefix, 'draft');
$draft['images']['hero_background'] = $stored;
check(billing_website_save_draft($db, $prefix, billing_website_clean($draft)['settings'], 1), 'draft saved');
check(billing_media_delete($db, $prefix, $dir, $first['media_id']) !== '', 'an image in the draft was deleted');
check(is_file($dir . '/' . $stored), 'the file stays while the draft uses it');

// Published, then removed from the draft: the published site and the revision still use it.
check(billing_website_publish($db, $prefix, 1) === '', 'publish');
$draft['images']['hero_background'] = '';
check(billing_website_save_draft($db, $prefix, billing_website_clean($draft)['settings'], 1), 'draft saved without the image');
check(billing_media_delete($db, $prefix, $dir, $first['media_id']) !== '', 'a published image was deleted');

// Replace the published site and drop all revisions: now nothing uses it.
check(billing_website_publish($db, $prefix, 1) === '', 'publish without the image');
$db->query("DELETE FROM `{$prefix}billing_website_revisions`");
check(billing_media_delete($db, $prefix, $dir, $first['media_id']) === '', 'an image that nothing uses can be deleted');

foreach (array('billing_website_media', 'billing_website_revisions', 'billing_website_documents') as $table) {
    $db->query("DROP TABLE IF EXISTS `{$prefix}{$table}`");
}
unlink($source);
if ($madeDir && count(scandir($dir)) === 2) {
    rmdir($dir);
    @rmdir(dirname($dir));
}
echo "WebsiteMediaMysqlTest OK\n";

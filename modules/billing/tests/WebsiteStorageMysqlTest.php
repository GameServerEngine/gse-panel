<?php
// Website storage on a real MySQL server: the migration (module.php step 20), saving a draft, publishing,
// a failed publish that keeps the old website, and the revision limit.
//
// Connection uses the same environment variables as placement_mysql.inc (the password is never printed):
//   GSE_PLACEMENT_TEST_HOST or GSE_PLACEMENT_TEST_SOCKET   without either, the test is skipped
//   GSE_PLACEMENT_TEST_PORT, GSE_PLACEMENT_TEST_USER, GSE_PLACEMENT_TEST_PASSWORD
//   GSE_PLACEMENT_TEST_DB  must start with placement_test or gse_resource_validation
// Run with: timeout 120 php modules/billing/tests/WebsiteStorageMysqlTest.php

$host = getenv('GSE_PLACEMENT_TEST_HOST') ?: '';
$socket = getenv('GSE_PLACEMENT_TEST_SOCKET') ?: '';
if ($host === '' && $socket === '') {
    echo "WebsiteStorageMysqlTest SKIPPED (no test database configured)\n";
    exit(0);
}
$dbName = getenv('GSE_PLACEMENT_TEST_DB') ?: 'placement_test';
if (!preg_match('/^(placement_test|gse_resource_validation|gse_storefront_test)[A-Za-z0-9_]*$/', $dbName)) {
    fwrite(STDERR, "Refusing database '$dbName': the name must start with placement_test, gse_resource_validation or gse_storefront_test\n");
    exit(1);
}

function assertTrueValue($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// The migration SQL is the one module.php runs. The prefix is a test prefix so no real table is touched.
define('DB_PREFIX', 'wst_');
require_once __DIR__ . '/../module.php';
require_once __DIR__ . '/../includes/website_settings.php';

$db = new mysqli($socket !== '' ? 'localhost' : $host, getenv('GSE_PLACEMENT_TEST_USER') ?: 'root',
    getenv('GSE_PLACEMENT_TEST_PASSWORD') ?: '', $dbName, (int)(getenv('GSE_PLACEMENT_TEST_PORT') ?: 3306), $socket !== '' ? $socket : null);
$db->set_charset('utf8mb4');
$prefix = 'wst_';
$userId = 7;

function dropWebsiteTables(mysqli $db, string $prefix): void
{
    $db->query("DROP TABLE IF EXISTS `{$prefix}billing_website_revisions`");
    $db->query("DROP TABLE IF EXISTS `{$prefix}billing_website_documents`");
}

function countRevisions(mysqli $db, string $prefix): int
{
    $row = $db->query("SELECT COUNT(*) AS n FROM `{$prefix}billing_website_revisions`")->fetch_assoc();
    return (int)$row['n'];
}

try {
    dropWebsiteTables($db, $prefix);
    foreach ($install_queries[20] as $sql) {
        assertTrueValue($db->query($sql) === true, 'migration step 20 runs: ' . $db->error);
    }
    // Running the step again must be safe (idempotent), as on an upgrade.
    foreach ($install_queries[20] as $sql) {
        assertTrueValue($db->query($sql) === true, 'migration step 20 can run twice: ' . $db->error);
    }

    // Nothing saved yet: the public site and the draft both show the defaults.
    assertTrueValue(billing_website_load($db, $prefix, 'published') === billing_website_defaults(), 'no published website gives the defaults');

    // A draft is saved, but the public site does not see it.
    $draft = billing_website_defaults();
    $draft['general']['site_name'] = 'Acme Hosting';
    assertTrueValue(billing_website_save_draft($db, $prefix, $draft, $userId), 'the draft is saved');
    assertTrueValue(billing_website_load($db, $prefix, 'draft')['general']['site_name'] === 'Acme Hosting', 'the draft is read back');
    assertTrueValue(billing_website_load($db, $prefix, 'published')['general']['site_name'] === '', 'a draft does not change the published website');

    // Publish copies the draft and keeps a revision.
    assertTrueValue(billing_website_publish($db, $prefix, $userId) === '', 'publish succeeds');
    assertTrueValue(billing_website_load($db, $prefix, 'published')['general']['site_name'] === 'Acme Hosting', 'published shows the draft');
    assertTrueValue(countRevisions($db, $prefix) === 1, 'one revision after one publish');

    // A failed publish (revision table missing) rolls back: the previous published website stays.
    $draft['general']['site_name'] = 'Second';
    billing_website_save_draft($db, $prefix, $draft, $userId);
    $db->query("DROP TABLE `{$prefix}billing_website_revisions`");
    $error = billing_website_publish($db, $prefix, $userId);
    assertTrueValue($error !== '', 'a failed publish reports an error');
    assertTrueValue(billing_website_load($db, $prefix, 'published')['general']['site_name'] === 'Acme Hosting', 'a failed publish keeps the old website');
    $db->query($install_queries[20][1]);

    // The revision list keeps only the newest 20.
    for ($i = 0; $i < 22; $i++) {
        assertTrueValue(billing_website_publish($db, $prefix, $userId) === '', 'publish ' . $i . ' succeeds');
    }
    assertTrueValue(countRevisions($db, $prefix) === 20, 'only the newest 20 revisions are kept');

    // The revision limit set in the draft is used at the next publish (5 here).
    $draft = billing_website_load($db, $prefix, 'draft');
    $draft['publishing']['revisions_keep'] = 5;
    billing_website_save_draft($db, $prefix, $draft, $userId);
    for ($i = 0; $i < 7; $i++) {
        assertTrueValue(billing_website_publish($db, $prefix, $userId) === '', 'publish with limit 5 succeeds');
    }
    assertTrueValue(countRevisions($db, $prefix) === 5, 'the revision limit of 5 is applied');

    // A publish refused by a check (an unknown placeholder) keeps the live website and adds no revision.
    $before = countRevisions($db, $prefix);
    $draft = billing_website_load($db, $prefix, 'draft');
    $draft['general']['tagline'] = 'Hello {no_such_token}';
    billing_website_save_draft($db, $prefix, $draft, $userId);
    $live = billing_website_load($db, $prefix, 'published')['general']['site_name'];
    $error = billing_website_publish($db, $prefix, $userId);
    assertTrueValue(strpos($error, 'no_such_token') !== false, 'a refused publish names the unknown placeholder');
    assertTrueValue(billing_website_load($db, $prefix, 'published')['general']['site_name'] === $live, 'a refused publish keeps the live website');
    assertTrueValue(countRevisions($db, $prefix) === $before, 'a refused publish adds no revision');

    // Discard: the draft goes back to the live website.
    $draft = billing_website_load($db, $prefix, 'draft');
    $draft['general']['site_name'] = 'Discard me';
    billing_website_save_draft($db, $prefix, $draft, $userId);
    assertTrueValue(billing_website_discard_draft($db, $prefix, $userId), 'the draft can be discarded');
    assertTrueValue(billing_website_load($db, $prefix, 'draft')['general']['site_name'] === $live, 'discarding copies the live website to the draft');

    // Restore a revision: publish a new name, then restore the oldest revision and check its name is live again.
    $draft = billing_website_load($db, $prefix, 'draft');
    $draft['general']['site_name'] = 'Newest name';
    billing_website_save_draft($db, $prefix, $draft, $userId);
    assertTrueValue(billing_website_publish($db, $prefix, $userId) === '', 'publish before the restore succeeds');
    $oldest = (int)$db->query("SELECT MIN(revision_id) AS id FROM `{$prefix}billing_website_revisions`")->fetch_assoc()['id'];
    assertTrueValue(billing_website_restore_revision($db, $prefix, $oldest, $userId) === '', 'an old revision can be restored');
    assertTrueValue(billing_website_load($db, $prefix, 'published')['general']['site_name'] === $live, 'the restored revision is live');
    assertTrueValue(billing_website_load($db, $prefix, 'draft')['general']['site_name'] === $live, 'the restored revision is the draft too');
    assertTrueValue(billing_website_restore_revision($db, $prefix, 999999, $userId) !== '', 'a revision that does not exist is refused');
    echo "WebsiteStorageMysqlTest OK\n";
} finally {
    dropWebsiteTables($db, $prefix);
}

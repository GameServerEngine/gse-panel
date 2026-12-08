<?php
// Admin only: download the website (published or draft) as an export file (see includes/website_transfer.php).
// It is a POST with the admin CSRF token, so a link on another site cannot start a download.
require_once(__DIR__ . '/includes/login_required.php');
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/website_transfer.php');

if (!billing_website_can_manage($_SESSION ?? array())) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Only panel administrators can export the website.';
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !billing_website_csrf_ok((string)($_SESSION['admin_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'The request could not be checked. Open Billing > Website and try again.';
    exit;
}
$db = billing_website_connection();
if (!$db) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'The database connection failed.';
    exit;
}
$prefix = (string)($GLOBALS['table_prefix'] ?? '');
// "published" is what visitors see now (the default); "draft" is the unpublished working copy.
$state = (($_POST['state'] ?? 'published') === 'draft') ? 'draft' : 'published';
$json = billing_transfer_export_json($db, $prefix, billing_website_load($db, $prefix, $state));
header('Content-Type: application/json; charset=UTF-8');
header('Content-Disposition: attachment; filename="website-export-' . gmdate('Ymd-His') . '.json"');
header('X-Content-Type-Options: nosniff');
echo $json;

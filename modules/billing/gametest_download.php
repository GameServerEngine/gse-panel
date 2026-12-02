<?php
// Admin only: download a game test's report (Billing > Hardware > Game tests).
// A POST with the admin CSRF token, so a link on another site cannot start a download.
require_once(__DIR__ . '/includes/login_required.php');
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/game_tests.php');

function gt_download_refuse(int $code, string $text): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $text;
    exit;
}

if (empty($_SESSION['user_id']) || strtolower((string)($_SESSION['users_role'] ?? '')) !== 'admin') {
    gt_download_refuse(403, 'Only panel administrators can download game test reports.');
}
$token = (string)($_SESSION['admin_csrf'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $token === '' || !hash_equals($token, (string)($_POST['csrf'] ?? ''))) {
    gt_download_refuse(403, 'The request could not be checked. Open Billing > Hardware > Game tests and try again.');
}
$db = function_exists('billing_get_db') ? billing_get_db() : null;
if (!($db instanceof mysqli)) {
    gt_download_refuse(500, 'The database connection failed.');
}
$prefix = (string)($GLOBALS['table_prefix'] ?? '');
$test = gt_get($db, $prefix, (int)($_POST['test_id'] ?? 0), true);
if ($test === null) {
    gt_download_refuse(404, 'No such test.');
}
$name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $test['game_file'] . '-' . $test['agent_name'] . '-test' . $test['test_id']);
$what = (string)($_POST['what'] ?? 'archive');
header('X-Content-Type-Options: nosniff');
if ($what === 'file') {
    $dir = gt_store_ensure($test);
    $real = $dir !== '' ? gt_store_resolve($dir, (string)($_POST['file'] ?? '')) : null;
    if ($real === null) {
        gt_download_refuse(404, 'No such file in this test.');
    }
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name . '-' . basename($real)) . '"');
    header('Content-Length: ' . filesize($real));
    readfile($real);
    exit;
}
if ($what === 'json') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $name . '.json"');
    echo (string)$test['report_json'];
} elseif ($what === 'md') {
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $name . '.md"');
    echo (string)$test['report_md'];
} else {
    if ($test['artifact_tgz'] === null || $test['artifact_tgz'] === '') {
        gt_download_refuse(404, 'This test has no archive.');
    }
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $name . '.tar.gz"');
    echo $test['artifact_tgz'];
}

<?php
/**
 * Login gate for storefront pages that need a signed-in customer or admin.
 *
 * Include this file at the top of a page. A visitor with no login is sent to login.php and
 * returns to the same page afterwards; a POST or AJAX call gets a 401 instead of a redirect.
 */
require_once(__DIR__ . '/session_bridge.php');

if (!function_exists('billing_session_is_logged_in')) {
    /** True when the session holds a panel or storefront user id. */
    function billing_session_is_logged_in(array $session): bool
    {
        return (int)($session['website_user_id'] ?? 0) > 0 || (int)($session['user_id'] ?? 0) > 0;
    }
}

if (!function_exists('billing_login_return_path')) {
    /** Path of the current page for login.php's return_to (letters, digits and . _ / ? & = % : - only). */
    function billing_login_return_path(string $scriptName, string $queryString): string
    {
        $path = '/' . basename($scriptName);
        $query = preg_replace('/[^A-Za-z0-9_.\/?&=%:\-]/', '', $queryString);
        return $path . ($query !== '' ? '?' . $query : '');
    }
}

if (!billing_session_is_logged_in($_SESSION ?? array()) && PHP_SAPI !== 'cli') {
    $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || $isAjax) {
        http_response_code(401);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(array('error' => 'login_required'));
        exit;
    }
    $return = billing_login_return_path((string)($_SERVER['SCRIPT_NAME'] ?? ''), (string)($_SERVER['QUERY_STRING'] ?? ''));
    header('Location: login.php?return_to=' . rawurlencode($return));
    exit;
}

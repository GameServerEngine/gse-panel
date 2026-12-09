<?php
/*
 * Runs before every panel and storefront page (Apache auto_prepend_file from the generated site config, and also
 * from includes/functions.php and the storefront bootstrap for sites whose config predates it). Two jobs:
 *
 * 1. Session cookies are HttpOnly and SameSite=Lax (and Secure over HTTPS), so browsers do not send a signed-in
 *    session with a form posted from another website.
 * 2. A form post (POST, PUT, PATCH, DELETE) whose browser-supplied Origin, or Referer when there is no Origin, is a
 *    different site is refused with 403. Requests without either header (payment webhooks, agents, the API, curl)
 *    are not browser form posts from another site and pass. Subdomains of the same domain count as the same site
 *    (panel.example.com and order.example.com post to each other).
 */

if (defined('GSE_REQUEST_GUARD')) {
    return;
}
define('GSE_REQUEST_GUARD', 1);

if (!function_exists('gse_request_site')) {
    /** "example.com" for "panel.example.com:443"; IP addresses and single labels stay as they are. */
    function gse_request_site(string $host): string
    {
        $host = strtolower(preg_replace('/:\d+$/', '', trim($host)));
        if ($host === '' || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return $host;
        }
        $labels = explode('.', $host);
        return count($labels) <= 2 ? $host : implode('.', array_slice($labels, -2));
    }
}

if (!function_exists('gse_request_is_cross_site')) {
    /** True when the request is a state-changing browser request coming from another site. */
    function gse_request_is_cross_site(array $server): bool
    {
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
        if (!in_array($method, array('POST', 'PUT', 'PATCH', 'DELETE'), true)) {
            return false;
        }
        $own = gse_request_site((string)($server['HTTP_HOST'] ?? ''));
        $origin = trim((string)($server['HTTP_ORIGIN'] ?? ''));
        $source = '';
        if ($origin !== '' && strtolower($origin) !== 'null') {
            $source = (string)parse_url($origin, PHP_URL_HOST);
        } elseif (($server['HTTP_REFERER'] ?? '') !== '') {
            $source = (string)parse_url((string)$server['HTTP_REFERER'], PHP_URL_HOST);
        } else {
            return false;
        }
        return $own === '' || $source === '' || gse_request_site($source) !== $own;
    }
}

if (PHP_SAPI !== 'cli') {
    $gseHttps = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.use_strict_mode', '1');
        if ($gseHttps) {
            ini_set('session.cookie_secure', '1');
        }
    } elseif (session_status() === PHP_SESSION_ACTIVE && !headers_sent()
        && strcasecmp((string)(session_get_cookie_params()['samesite'] ?? ''), 'Lax') !== 0) {
        // The page started its session before this file ran: send the same cookie again with the safe flags.
        $p = session_get_cookie_params();
        setcookie(session_name(), session_id(), array('expires' => $p['lifetime'] ? time() + $p['lifetime'] : 0,
            'path' => $p['path'] ?: '/', 'domain' => $p['domain'], 'secure' => $gseHttps || $p['secure'],
            'httponly' => true, 'samesite' => 'Lax'));
    }
    if (gse_request_is_cross_site($_SERVER)) {
        error_log('request_guard: refused cross-site ' . ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['REQUEST_URI'] ?? '')
            . ' from ' . ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '') . ' ip ' . ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!headers_sent()) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo "This form was sent from another website, so it was refused. Open the page on this site and try again.\n";
        exit;
    }
}

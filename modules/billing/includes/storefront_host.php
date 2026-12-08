<?php
/**
 * Public storefront pages answer only on the storefront host.
 *
 * The storefront host is 'storefront_host' in site_config.php (or site_config.local.php).
 * A public page that is opened on any other host (for example the panel host at
 * /panel/modules/billing/index.php) gets a 404. With no storefront host set, the
 * public pages are blocked everywhere.
 *
 * Put these two lines at the top of a public page:
 *   require_once __DIR__ . '/includes/storefront_host.php';
 *   billing_require_storefront_host();
 *
 * Do not use it on admin pages, payment return pages, webhooks or api calls.
 */
require_once __DIR__ . '/../billing_bootstrap.php';

if (!function_exists('billing_host_name')) {
    /** A Host header as a plain lower-case name: no port, no spaces. */
    function billing_host_name(string $host): string
    {
        $host = strtolower(trim($host));
        return preg_replace('/:\d+$/', '', $host);
    }
}

if (!function_exists('billing_is_storefront_host')) {
    /** True when the request host is the configured storefront host. An empty setting never matches. */
    function billing_is_storefront_host(string $requestHost, string $configuredHost): bool
    {
        $configured = billing_host_name($configuredHost);
        return $configured !== '' && billing_host_name($requestHost) === $configured;
    }
}

if (!function_exists('billing_require_storefront_host')) {
    /** Ends the request with a 404 unless this is the storefront host. Command-line runs pass. */
    function billing_require_storefront_host(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $config = $GLOBALS['billing_runtime_site_config'] ?? array();
        $configured = (string)($config['storefront_host'] ?? '');
        if (billing_is_storefront_host((string)($_SERVER['HTTP_HOST'] ?? ''), $configured)) {
            return;
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Not found';
        exit;
    }
}

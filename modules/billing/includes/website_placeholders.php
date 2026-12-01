<?php
/*
 * Placeholders for storefront text, such as "Contact us at {support_email}."
 *
 * Only the names in billing_placeholder_names() are filled. Each value comes from trusted settings or
 * from the live catalog and location lists. Replacement is one pass with a callback, so a value is never
 * scanned again, and nothing inside braces is ever run as code. Escaping stays with the caller.
 */

require_once __DIR__ . '/website_settings.php';
require_once __DIR__ . '/policy_store.php';

if (!function_exists('billing_placeholder_brand')) {
    /** A brand value (name, company, email, tagline) from brand.php, or '' when brand.php is not loaded. */
    function billing_placeholder_brand(string $key): string
    {
        return function_exists('billing_brand') ? billing_brand($key) : '';
    }
}

if (!function_exists('billing_placeholder_names')) {
    /** The allowlist: name => short description shown next to the text fields in the admin. */
    function billing_placeholder_names(): array
    {
        return array(
            'name' => 'Site name (the panel name, as before)',
            'company' => 'Company name (as before)',
            'email' => 'Contact email (as before)',
            'site_name' => 'Website display name',
            'company_name' => 'Company legal name',
            'tagline' => 'Tagline',
            'support_email' => 'Support email',
            'sales_email' => 'Sales email (falls back to support email)',
            'website_url' => 'Website address',
            'support_url' => 'Support page address',
            'storefront_url' => 'Order page address (same as website address)',
            'current_year' => 'The current year',
            'available_game_count' => 'Number of games customers can order',
            'location_count' => 'Number of locations customers can order in',
            'refund_headline' => 'Short title of the refund policy chosen in Billing > Settings',
            'refund_headline_caps' => 'The same title in capital letters',
            'refund_claim' => 'One sentence about the refund policy chosen in Billing > Settings',
            'performance_claim' => 'One sentence about the performance policy chosen in Billing > Settings (empty when there is no guarantee)',
        );
    }
}

if (!function_exists('billing_placeholder_published')) {
    /** A General value from the published website, or $fallback when the administrator has not set it. */
    function billing_placeholder_published(string $field, string $fallback): string
    {
        $general = billing_website_published()['general'] ?? array();
        $value = (string)($general[$field] ?? '');
        return $value !== '' ? $value : $fallback;
    }
}

if (!function_exists('billing_placeholder_db_count')) {
    /**
     * How many games or locations customers can order, from the same enabled-list queries the order pages use.
     * Returns 0 when there is no database (a storefront page still renders).
     */
    function billing_placeholder_db_count(string $kind): int
    {
        $db = billing_website_connection();
        if (!($db instanceof mysqli)) {
            return 0;
        }
        $prefix = (string)($GLOBALS['table_prefix'] ?? '');
        if ($kind === 'games' && function_exists('catalog_load_enabled_games')) {
            return count(catalog_load_enabled_games($db, $prefix));
        }
        if ($kind === 'locations' && function_exists('storefront_load_enabled_cities')) {
            return count(storefront_load_enabled_cities($db, $prefix));
        }
        return 0;
    }
}

if (!function_exists('billing_placeholder_value')) {
    /** The value for one allowlisted name. Returns '' for a name that is not on the list. */
    function billing_placeholder_value(string $name): string
    {
        if (!array_key_exists($name, billing_placeholder_names())) {
            return '';
        }
        $websiteUrl = billing_placeholder_published('website_url', '');
        switch ($name) {
            case 'name':
            case 'company':
            case 'email':
                return billing_placeholder_brand($name);
            case 'site_name':
                return billing_placeholder_published('site_name', billing_placeholder_brand('name'));
            case 'company_name':
                return billing_placeholder_published('company_name', billing_placeholder_brand('company'));
            case 'tagline':
                return billing_placeholder_published('tagline', billing_placeholder_brand('tagline'));
            case 'support_email':
                return billing_placeholder_published('support_email', billing_placeholder_brand('email'));
            case 'sales_email':
                return billing_placeholder_published('sales_email', billing_placeholder_value('support_email'));
            case 'website_url':
            case 'storefront_url':
                return $websiteUrl;
            case 'support_url':
                return $websiteUrl === '' ? '' : rtrim($websiteUrl, '/') . '/support.php';
            case 'current_year':
                return date('Y');
            case 'available_game_count':
                return (string)billing_placeholder_db_count('games');
            case 'location_count':
                return (string)billing_placeholder_db_count('locations');
            case 'refund_headline':
                return policy_refund_headline(policy_store_current()['refund']);
            case 'refund_headline_caps':
                return strtoupper(policy_refund_headline(policy_store_current()['refund']));
            case 'refund_claim':
                return policy_refund_claim(policy_store_current()['refund']);
            case 'performance_claim':
                return policy_performance_claim(policy_store_current()['performance']);
        }
        return '';
    }
}

if (!function_exists('billing_placeholder_fill')) {
    /**
     * Replace each allowlisted {name} in $text with its value. Unknown {tokens} are left exactly as written,
     * so the admin warning can show them.
     */
    function billing_placeholder_fill(string $text): string
    {
        if (strpos($text, '{') === false) {
            return $text;
        }
        return preg_replace_callback('/\{([A-Za-z0-9_]+)\}/', function (array $match): string {
            $name = $match[1];
            return array_key_exists($name, billing_placeholder_names())
                ? billing_placeholder_value($name)
                : $match[0];
        }, $text);
    }
}

if (!function_exists('billing_placeholder_unknown')) {
    /** The {tokens} in $text that are not on the allowlist, without the braces. Used for the admin warning. */
    function billing_placeholder_unknown(string $text): array
    {
        if (!preg_match_all('/\{([A-Za-z0-9_]+)\}/', $text, $matches)) {
            return array();
        }
        $known = billing_placeholder_names();
        $unknown = array();
        foreach (array_unique($matches[1]) as $name) {
            if (!array_key_exists($name, $known)) {
                $unknown[] = $name;
            }
        }
        return $unknown;
    }
}

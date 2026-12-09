<?php
/*
 * Storefront abuse protection helpers: settings, a fixed-window rate limiter and Cloudflare Turnstile.
 * Limits and keys are panel settings (table `settings`), editable on the billing admin config page:
 *   billing_limit_servers_new          servers an account may own until it has owned a server for the hours below (5)
 *   billing_limit_servers_established  servers an account may own after that (10)
 *   billing_limit_established_hours    hours since its first paid server that make an account established (24)
 *   billing_vip_days                   days since its first paid server that make an account a VIP, no limit (30)
 *   billing_limit_unpaid               new servers that may sit unpaid in the cart at once (2)
 *   billing_email_verification         1: new accounts confirm their email before ordering (0; needs working SMTP)
 *   billing_turnstile_site_key / billing_turnstile_secret_key   Turnstile is off while either is empty
 * See docs/features/storefront-abuse-protection.md.
 */

if (!function_exists('billing_abuse_defaults')) {
    function billing_abuse_defaults(): array
    {
        return array(
            'billing_limit_servers_new' => '5',
            'billing_limit_servers_established' => '10',
            'billing_limit_established_hours' => '24',
            'billing_vip_days' => '30',
            'billing_limit_unpaid' => '2',
            'billing_email_verification' => '0',
            'billing_turnstile_site_key' => '',
            'billing_turnstile_secret_key' => '',
        );
    }
}

if (!function_exists('billing_abuse_setting')) {
    /** One of the settings above, from the panel settings table, or its default. Cached per request. */
    function billing_abuse_setting(mysqli $db, string $prefix, string $key): string
    {
        $cache =& $GLOBALS['billing_abuse_setting_cache'];
        if (!is_array($cache)) {
            $cache = array();
        }
        $defaults = billing_abuse_defaults();
        if (!array_key_exists($key, $defaults)) {
            return '';
        }
        if (!array_key_exists($prefix, $cache)) {
            $cache[$prefix] = array();
            $names = array_keys($defaults);
            $marks = implode(',', array_fill(0, count($names), '?'));
            $stmt = $db->prepare("SELECT `setting`, `value` FROM `{$prefix}settings` WHERE `setting` IN ($marks)");
            if ($stmt) {
                $stmt->bind_param(str_repeat('s', count($names)), ...$names);
                if ($stmt->execute()) {
                    $res = $stmt->get_result();
                    while ($row = $res->fetch_assoc()) {
                        $cache[$prefix][(string)$row['setting']] = (string)$row['value'];
                    }
                }
                $stmt->close();
            }
        }
        $value = isset($cache[$prefix][$key]) ? trim($cache[$prefix][$key]) : '';
        return $value !== '' ? $value : $defaults[$key];
    }
}

if (!function_exists('billing_abuse_save')) {
    /**
     * Saves the order-protection settings from the admin form. Numbers are clamped to sane ranges; the Turnstile
     * secret is kept when its field is left empty. Returns array(ok, message).
     */
    function billing_abuse_save(mysqli $db, string $prefix, array $in): array
    {
        $clamp = function ($v, int $min, int $max): string { return (string)min($max, max($min, (int)$v)); };
        $values = array(
            'billing_limit_servers_new' => $clamp($in['billing_limit_servers_new'] ?? 5, 1, 100),
            'billing_limit_servers_established' => $clamp($in['billing_limit_servers_established'] ?? 10, 1, 500),
            'billing_limit_established_hours' => $clamp($in['billing_limit_established_hours'] ?? 24, 0, 8760),
            'billing_vip_days' => $clamp($in['billing_vip_days'] ?? 30, 1, 3650),
            'billing_limit_unpaid' => $clamp($in['billing_limit_unpaid'] ?? 2, 1, 50),
            'billing_email_verification' => !empty($in['billing_email_verification']) ? '1' : '0',
            'billing_turnstile_site_key' => trim((string)($in['billing_turnstile_site_key'] ?? '')),
        );
        $secret = trim((string)($in['billing_turnstile_secret_key'] ?? ''));
        if ($secret !== '' || !empty($in['billing_turnstile_clear'])) {
            $values['billing_turnstile_secret_key'] = $secret;
        }
        if (!empty($in['billing_turnstile_clear'])) {
            $values['billing_turnstile_site_key'] = '';
        }
        $stmt = $db->prepare("INSERT INTO `{$prefix}settings` (`setting`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        if (!$stmt) {
            return array(false, 'Could not save: the settings table is not available.');
        }
        foreach ($values as $k => $v) {
            $stmt->bind_param('ss', $k, $v);
            $stmt->execute();
        }
        $stmt->close();
        $GLOBALS['billing_abuse_setting_cache'] = array();
        return array(true, 'Order protection saved.');
    }
}

if (!function_exists('billing_abuse_set_user_limit')) {
    /** Per-account server limit. 0 or empty removes the override. Returns array(ok, message). */
    function billing_abuse_set_user_limit(mysqli $db, string $prefix, string $login, int $limit): array
    {
        $limit = max(0, min(1000, $limit));
        $value = $limit > 0 ? $limit : null;
        $stmt = $db->prepare("UPDATE `{$prefix}users` SET billing_server_limit = ? WHERE users_login = ?");
        if (!$stmt) {
            return array(false, 'The per-account limit column is missing. Run the billing module update (database version 32).');
        }
        $stmt->bind_param('is', $value, $login);
        $stmt->execute();
        $stmt->close();
        $found = billing_abuse_user_exists($db, $prefix, $login);
        if (!$found) {
            return array(false, 'No account is named ' . $login . '.');
        }
        return array(true, $limit > 0 ? "{$login} may now run up to {$limit} servers." : "{$login} uses the normal limits again.");
    }
}

if (!function_exists('billing_abuse_user_exists')) {
    function billing_abuse_user_exists(mysqli $db, string $prefix, string $login): bool
    {
        $stmt = $db->prepare("SELECT 1 FROM `{$prefix}users` WHERE users_login = ? LIMIT 1");
        $stmt->bind_param('s', $login);
        $stmt->execute();
        $found = (bool)$stmt->get_result()->fetch_row();
        $stmt->close();
        return $found;
    }
}

if (!function_exists('billing_abuse_user_limits')) {
    /** Accounts with their own server limit, for the admin page. */
    function billing_abuse_user_limits(mysqli $db, string $prefix): array
    {
        $res = @$db->query("SELECT users_login, billing_server_limit FROM `{$prefix}users` WHERE billing_server_limit > 0 ORDER BY users_login");
        $rows = array();
        while ($res && ($row = $res->fetch_assoc())) {
            $rows[] = $row;
        }
        return $rows;
    }
}

if (!function_exists('billing_abuse_int')) {
    function billing_abuse_int(mysqli $db, string $prefix, string $key): int
    {
        return max(0, (int)billing_abuse_setting($db, $prefix, $key));
    }
}

if (!function_exists('billing_client_ip')) {
    /** The caller's address. REMOTE_ADDR only: no proxy sits in front of the panel. */
    function billing_client_ip(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '');
    }
}

if (!function_exists('billing_rate_window')) {
    function billing_rate_window(int $windowSeconds, ?int $now = null): string
    {
        $now = $now ?? time();
        return gmdate('Y-m-d H:i:s', intdiv($now, max(1, $windowSeconds)) * max(1, $windowSeconds));
    }
}

if (!function_exists('billing_rate_count')) {
    /** How many times $key was counted in $bucket in the current window. 0 when the table is missing. */
    function billing_rate_count(mysqli $db, string $prefix, string $bucket, string $key, int $windowSeconds): int
    {
        $hash = hash('sha256', $key);
        $window = billing_rate_window($windowSeconds);
        $stmt = $db->prepare("SELECT `count` FROM `{$prefix}billing_rate_limit` WHERE bucket = ? AND key_hash = ? AND window_start = ?");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('sss', $bucket, $hash, $window);
        $count = 0;
        if ($stmt->execute()) {
            $row = $stmt->get_result()->fetch_assoc();
            $count = $row ? (int)$row['count'] : 0;
        }
        $stmt->close();
        return $count;
    }
}

if (!function_exists('billing_rate_hit')) {
    /** Counts one event for $key in $bucket and returns the count in the current window. */
    function billing_rate_hit(mysqli $db, string $prefix, string $bucket, string $key, int $windowSeconds): int
    {
        $hash = hash('sha256', $key);
        $window = billing_rate_window($windowSeconds);
        $stmt = $db->prepare("INSERT INTO `{$prefix}billing_rate_limit` (bucket, key_hash, window_start, `count`) VALUES (?, ?, ?, 1) ON DUPLICATE KEY UPDATE `count` = `count` + 1");
        if (!$stmt) {
            return 0;
        }
        $stmt->bind_param('sss', $bucket, $hash, $window);
        $stmt->execute();
        $stmt->close();
        if (mt_rand(1, 100) === 1) { // now and then, drop windows older than two days
            $db->query("DELETE FROM `{$prefix}billing_rate_limit` WHERE window_start < UTC_TIMESTAMP() - INTERVAL 2 DAY");
        }
        return billing_rate_count($db, $prefix, $bucket, $key, $windowSeconds);
    }
}

if (!function_exists('billing_rate_allowed')) {
    /** Counts one event and says whether it is still within $max for the window. */
    function billing_rate_allowed(mysqli $db, string $prefix, string $bucket, string $key, int $max, int $windowSeconds): bool
    {
        return billing_rate_hit($db, $prefix, $bucket, $key, $windowSeconds) <= $max;
    }
}

if (!function_exists('billing_turnstile_site_key')) {
    /** The Turnstile site key, or '' when Turnstile is off (either key missing). */
    function billing_turnstile_site_key(mysqli $db, string $prefix): string
    {
        $site = billing_abuse_setting($db, $prefix, 'billing_turnstile_site_key');
        $secret = billing_abuse_setting($db, $prefix, 'billing_turnstile_secret_key');
        return ($site !== '' && $secret !== '') ? $site : '';
    }
}

if (!function_exists('billing_turnstile_widget')) {
    /** The widget for a form, or '' when Turnstile is off. */
    function billing_turnstile_widget(mysqli $db, string $prefix): string
    {
        $site = billing_turnstile_site_key($db, $prefix);
        if ($site === '') {
            return '';
        }
        return '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'
            . '<div class="cf-turnstile" data-sitekey="' . htmlspecialchars($site, ENT_QUOTES, 'UTF-8') . '"></div>';
    }
}

if (!function_exists('billing_turnstile_passes')) {
    /**
     * Whether the posted Turnstile answer is valid. True when Turnstile is off. $http, for tests, takes
     * (url, fields) and returns the response body.
     */
    function billing_turnstile_passes(mysqli $db, string $prefix, ?callable $http = null): bool
    {
        if (billing_turnstile_site_key($db, $prefix) === '') {
            return true;
        }
        $token = (string)($_POST['cf-turnstile-response'] ?? '');
        if ($token === '' || strlen($token) > 2048) {
            return false;
        }
        $fields = array(
            'secret' => billing_abuse_setting($db, $prefix, 'billing_turnstile_secret_key'),
            'response' => $token,
            'remoteip' => billing_client_ip(),
        );
        $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
        if ($http !== null) {
            $body = (string)$http($url, $fields);
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($fields),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
            ));
            $body = (string)curl_exec($ch);
            curl_close($ch);
        }
        $json = json_decode($body, true);
        return is_array($json) && !empty($json['success']);
    }
}

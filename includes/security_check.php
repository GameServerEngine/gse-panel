<?php
/*
 * Security check for an installed panel: what is protected and what still needs doing, with a fix for each item.
 * Every install gets the same list (Administration > Settings > Security check). Checks only read; nothing here
 * changes the server. Each check returns array('status' => ok|warn|fail|unknown, 'title', 'detail', 'fix').
 *
 * $env (for tests) can replace: 'http' => fn(url): int status code, 'root' => panel directory,
 * 'https' => bool, 'display_errors' => string.
 */

if (!function_exists('panel_security_checks')) {
    function panel_security_checks($db, array $env = array()): array
    {
        $s = (array)$db->getSettings();
        $root = $env['root'] ?? dirname(__DIR__);
        $checks = array();
        $add = function (string $key, string $status, string $title, string $detail, string $fix = '') use (&$checks) {
            $checks[$key] = array('status' => $status, 'title' => $title, 'detail' => $detail, 'fix' => $fix);
        };

        // Outgoing mail: needed for password resets and account confirmation.
        $mailOk = (int)($s['mail_test_ok_at'] ?? 0);
        if (trim((string)($s['smtp_server'] ?? '')) === '') {
            $add('mail', 'fail', 'Outgoing email', 'No SMTP server is set, so password resets and confirmation emails cannot be sent.',
                'Settings: fill in the SMTP server, port, login and password, save, then press Send test email.');
        } elseif ($mailOk > 0) {
            $add('mail', 'ok', 'Outgoing email', 'Last successful test ' . date('Y-m-d H:i', $mailOk) . '.');
        } else {
            $err = trim((string)($s['mail_test_error'] ?? ''));
            $add('mail', 'fail', 'Outgoing email', $err !== '' ? 'The last test failed: ' . $err : 'Mail has not been tested yet.',
                'Settings: press Send test email. Port 465 uses SSL, 587 uses TLS; the server name must be your mail host, not this server.');
        }

        // Storefront protections (billing module).
        if (array_key_exists('billing_email_verification', $s) && $s['billing_email_verification'] === '1') {
            $add('verify', 'ok', 'New accounts confirm their email', 'New store accounts must open the link in their email before ordering.');
        } else {
            $add('verify', 'warn', 'New accounts confirm their email', 'Off: anyone can order with a made-up email address.',
                $mailOk > 0 ? 'Billing > Order protection: tick "New accounts must confirm their email".'
                            : 'Turns on by itself after the first successful test email.');
        }
        $tsOn = trim((string)($s['billing_turnstile_site_key'] ?? '')) !== '' && trim((string)($s['billing_turnstile_secret_key'] ?? '')) !== '';
        $add('turnstile', $tsOn ? 'ok' : 'warn', 'Bot check on sign-up, sign-in and password reset',
            $tsOn ? 'Cloudflare Turnstile is on.' : 'Off. Rate limits still apply, but bots can still try sign-ups and sign-ins at those limited rates.',
            $tsOn ? '' : 'Free: dash.cloudflare.com > Turnstile > add a widget for your store domain, then paste both keys in Billing > Order protection.');
        $limNew = (int)($s['billing_limit_servers_new'] ?? 3) ?: 3;
        $limUnpaid = (int)($s['billing_limit_unpaid'] ?? 2) ?: 2;
        $add('limits', 'ok', 'Order limits', "On: new accounts run up to {$limNew} servers, at most {$limUnpaid} unpaid in the cart; sign-up, sign-in and reset are rate limited.");

        // Panel sign-in lockout.
        $attempts = (int)($s['login_attempts_before_banned'] ?? 0);
        $add('lockout', $attempts > 0 ? 'ok' : 'fail', 'Panel sign-in lockout',
            $attempts > 0 ? "An address is banned after {$attempts} wrong passwords." : 'Off: unlimited password guesses on the panel sign-in.',
            $attempts > 0 ? '' : 'Settings: set "Login attempts before banned" (5 is a good value).');

        // HTTPS.
        $https = $env['https'] ?? (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
        $add('https', $https ? 'ok' : 'fail', 'HTTPS', $https ? 'This page was loaded over HTTPS.' : 'This page was loaded without HTTPS: passwords travel in plain text.',
            $https ? '' : 'Get a free certificate: sudo certbot --apache -d your.panel.domain');

        // PHP errors shown to visitors.
        $de = strtolower((string)($env['display_errors'] ?? ini_get('display_errors')));
        $shown = in_array($de, array('1', 'on', 'stdout', 'true'), true);
        $add('errors', $shown ? 'warn' : 'ok', 'PHP errors hidden from visitors', $shown ? 'display_errors is on: error messages can show file paths and queries.' : 'display_errors is off.',
            $shown ? 'In php.ini for Apache set display_errors = Off and reload Apache.' : '');

        // Leftover files that should not be on a live server.
        $bad = array();
        foreach (array('phpinfo.php', 'info.php', 'test.php', 'index.orig.php', 'biedi.php', 'tz.php', 'adminer.php') as $f) {
            if (is_file($root . '/' . $f)) {
                $bad[] = $f;
            }
        }
        foreach ((array)glob($root . '/*.php') as $file) {
            $name = basename($file);
            if (!in_array($name, $bad, true) && @filesize($file) < 200000 && preg_match('/\bphpinfo\s*\(/', (string)@file_get_contents($file))) {
                $bad[] = $name;
            }
        }
        $add('files', $bad ? 'fail' : 'ok', 'No test or info pages', $bad ? 'Found: ' . implode(', ', $bad) . '. They show server details to anyone.' : 'None found in the panel folder.',
            $bad ? 'Delete them from the panel folder.' : '');

        // Database admin pages open to the internet.
        $http = $env['http'] ?? 'panel_security_http_status';
        $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '') {
            $open = array();
            foreach (array('/phpmyadmin/', '/phpMyAdmin/', '/adminer.php') as $path) {
                if ((int)$http('https://' . $host . $path) === 200) {
                    $open[] = $path;
                }
            }
            $add('dbadmin', $open ? 'fail' : 'ok', 'Database admin pages not public',
                $open ? 'Open to everyone: ' . implode(', ', $open) . '. Attackers try these constantly.' : 'phpMyAdmin and Adminer are not reachable from this address.',
                $open ? 'Limit them to your own network, e.g. in /etc/apache2/conf-available/phpmyadmin.conf add "Require ip 127.0.0.1 YOUR.VPN.RANGE" inside <Directory /usr/share/phpmyadmin>, then reload Apache.' : '');
        } else {
            $add('dbadmin', 'unknown', 'Database admin pages not public', 'Could not tell (no host name for this request).');
        }

        // Passwords: no plain MD5 left (old ones are wrapped and upgrade at the next sign-in).
        $pw = @$db->resultQuery("SELECT SUM(users_passwd REGEXP '^[0-9a-f]{32}$') AS md5, SUM(users_passwd LIKE 'md5wrap:%') AS wrapped, COUNT(*) AS total FROM `DB_PREFIXusers`");
        if (is_array($pw) && isset($pw[0]) && array_key_exists('md5', $pw[0])) {
            $raw = (int)$pw[0]['md5'];
            $wrapped = (int)$pw[0]['wrapped'];
            $add('passwords', $raw > 0 ? 'fail' : 'ok', 'Passwords stored safely',
                $raw > 0 ? "{$raw} account(s) still have a plain MD5 password." : 'Modern hashing' . ($wrapped > 0 ? "; {$wrapped} older account(s) switch to the newest form at their next sign-in." : '.'),
                $raw > 0 ? 'Run the panel update (Administration > Update) so the user admin module protects them.' : '');
        }

        // Cross-site form protection and web server hardening.
        $guard = defined('GSE_REQUEST_GUARD');
        $early = strpos((string)($env['auto_prepend_file'] ?? ini_get('auto_prepend_file')), 'request_guard.php') !== false;
        $add('forms', $guard ? ($early ? 'ok' : 'warn') : 'fail', 'Forms refused when sent from other websites',
            $guard ? ($early ? 'On for every page, before the page runs.' : 'On, but some store pages start their session before it runs.') : 'Off.',
            $guard && !$early ? 'Add to the panel and store site configs: php_value auto_prepend_file /path/to/panel/includes/request_guard.php (new installs have it).' : '');
        $mods = $env['apache_modules'] ?? (function_exists('apache_get_modules') ? apache_get_modules() : null);
        if (is_array($mods)) {
            $missing = array();
            foreach (array('mod_reqtimeout' => 'slow-client timeouts', 'mod_evasive20' => 'flood protection', 'mod_headers' => 'safety headers') as $m => $what) {
                if (!in_array($m, $mods, true)) {
                    $missing[] = $what;
                }
            }
            $add('webserver', $missing ? 'warn' : 'ok', 'Web server protections', $missing ? 'Missing: ' . implode(', ', $missing) . '.' : 'Slow-client timeouts, flood protection and safety headers are on.',
                $missing ? 'Run: sudo bash ' . $root . '/scripts/install-panel.sh --prereqs-only --path ' . $root . ' (installs and switches them on).' : '');
        } else {
            $add('webserver', 'unknown', 'Web server protections', 'PHP does not run inside Apache here, so the modules cannot be listed.', 'Check that mod_reqtimeout and mod_evasive (or your web server\'s equivalents) are on.');
        }

        // MySQL accounts that accept connections from any address.
        $rows = @$db->resultQuery("SELECT CONCAT(user, '@', host) AS who FROM mysql.user WHERE host = '%' AND user <> ''");
        if ($rows === false || $rows === null) {
            $add('dbusers', 'unknown', 'Database accounts limited to known hosts', 'The panel database user may not read the account list.',
                "As MySQL root: SELECT user, host FROM mysql.user WHERE host = '%'; then limit those accounts to localhost or your network.");
        } else {
            $who = array_map(function ($r) { return (string)$r['who']; }, (array)$rows);
            $add('dbusers', $who ? 'warn' : 'ok', 'Database accounts limited to known hosts',
                $who ? count($who) . ' account(s) accept connections from any address: ' . implode(', ', array_slice($who, 0, 10)) . '.' : 'No account accepts connections from any address.',
                $who ? 'Make sure a firewall blocks port 3306 from the internet, and limit these accounts to the hosts that need them.' : '');
        }
        return $checks;
    }
}

if (!function_exists('panel_security_http_status')) {
    /** HTTP status of a GET, 0 when it cannot connect. Short timeout; the certificate is not checked (own host). */
    function panel_security_http_status(string $url): int
    {
        if (!function_exists('curl_init')) {
            return 0;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, array(CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_FOLLOWLOCATION => false));
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code;
    }
}

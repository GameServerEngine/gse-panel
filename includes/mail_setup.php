<?php
/*
 * Panel mail setup: picks the right encryption for the SMTP port, sends a test email, and remembers the result.
 * The first successful test also turns on email verification for new storefront accounts (unless an admin has
 * already chosen), so a fresh install becomes safe as soon as its mail works. Used by Settings and Security check.
 */

if (!function_exists('panel_smtp_secure_for_port')) {
    /** 465 always needs SSL from the start, 587 always STARTTLS ("tls"); other ports keep the admin's choice. */
    function panel_smtp_secure_for_port($port, string $chosen): string
    {
        $port = (int)$port;
        if ($port === 465) {
            return 'ssl';
        }
        if ($port === 587) {
            return 'tls';
        }
        return in_array($chosen, array('ssl', 'tls'), true) ? $chosen : '';
    }
}

if (!function_exists('panel_mail_send_test')) {
    /**
     * Sends a test email to $to with the saved SMTP settings. Returns array(ok, message). Records
     * mail_test_ok_at (unix time) or mail_test_error in the settings.
     * $send, for tests, replaces mymail(): ($to, $subject, $html, $settings) => true or an error text.
     */
    function panel_mail_send_test($db, string $to, ?callable $send = null): array
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return array(false, 'Enter a valid email address to send the test to.');
        }
        $settings = (array)$db->getSettings();
        if (trim((string)($settings['smtp_server'] ?? '')) === '') {
            return array(false, 'Set the SMTP server first.');
        }
        $subject = 'Test email from ' . (($settings['panel_name'] ?? '') !== '' ? $settings['panel_name'] : 'your game panel');
        $html = 'This test email was sent at ' . date('r') . '. Password resets and account emails will work.';
        $error = '';
        try {
            if ($send !== null) {
                $result = $send($to, $subject, $html, $settings);
            } else {
                ob_start();
                $result = mymail($to, $subject, $html, $settings, false, get_mail_sender($settings, true), 15);
                $noise = trim(strip_tags((string)ob_get_clean()));
                if ($result !== true) {
                    $result = $noise !== '' ? $noise : 'The mail server did not accept the message.';
                }
            }
        } catch (Throwable $e) {
            $result = $e->getMessage();
        }
        if ($result === true) {
            $save = array('mail_test_ok_at' => (string)time(), 'mail_test_error' => '');
            // The first successful test ever turns verification on (an admin can turn it off again afterwards).
            if ((int)($settings['mail_test_ok_at'] ?? 0) === 0 && ($settings['billing_email_verification'] ?? '') !== '1') {
                $save['billing_email_verification'] = '1';
            }
            $db->setSettings($save);
            $msg = "Test email sent to {$to}.";
            if (isset($save['billing_email_verification'])) {
                $msg .= ' New store accounts now confirm their email before ordering.';
            }
            return array(true, $msg);
        }
        $error = substr((string)$result, 0, 300);
        $db->setSettings(array('mail_test_error' => $error));
        return array(false, 'The test email failed: ' . $error . panel_mail_hint($settings));
    }
}

if (!function_exists('panel_mail_hint')) {
    /** A short hint for the most common SMTP mistakes. */
    function panel_mail_hint(array $s): string
    {
        $hints = array();
        $port = (int)($s['smtp_port'] ?? 0);
        $host = trim((string)($s['smtp_server'] ?? ''));
        if ($host !== '' && function_exists('gethostbyname')) {
            $ip = gethostbyname($host);
            $own = isset($_SERVER['SERVER_ADDR']) ? (string)$_SERVER['SERVER_ADDR'] : '';
            if ($ip === $host) {
                $hints[] = "{$host} does not resolve.";
            } elseif ($own !== '' && $ip === $own) {
                $hints[] = "{$host} points at this server, which has no mail server. Use your mail host's name.";
            }
        }
        if ($port === 465 && empty($s['smtp_ssl'])) {
            $hints[] = 'Port 465 needs SSL.';
        } elseif ($port === 587 && empty($s['smtp_tls'])) {
            $hints[] = 'Port 587 needs TLS.';
        }
        return $hints ? ' (' . implode(' ', $hints) . ')' : '';
    }
}

if (!function_exists('panel_csrf_token')) {
    /** One token per admin session for panel forms that change settings. */
    function panel_csrf_token(): string
    {
        if (empty($_SESSION['panel_csrf'])) {
            $_SESSION['panel_csrf'] = bin2hex(random_bytes(16));
        }
        return $_SESSION['panel_csrf'];
    }
}

if (!function_exists('panel_csrf_ok')) {
    function panel_csrf_ok(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['panel_csrf']) && is_string($_POST['panel_csrf'])
            && hash_equals(panel_csrf_token(), $_POST['panel_csrf']);
    }
}

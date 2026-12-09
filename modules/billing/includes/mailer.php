<?php
/*
 * Storefront mail: sends through the panel's own SMTP settings (smtp_* in the panel settings) with
 * mymail(), the same path provisioning mails use. PHP's mail() is not used: hosts often have no
 * sendmail (core has none), and it silently fails there.
 */

require_once __DIR__ . '/panel_bridge.php';

if (!function_exists('billing_send_mail')) {
    /** Sends a plain-text message. Returns true only when the SMTP server accepted it. */
    function billing_send_mail(string $to, string $subject, string $text): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $ctx = billing_panel_bootstrap();
        if (!$ctx || empty($ctx['db']) || !function_exists('mymail')) {
            error_log('billing_send_mail: panel mail is not available');
            return false;
        }
        try {
            $settings = $ctx['db']->getSettings();
            $html = nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
            // mymail() prints its SMTP errors; keep them out of the page (they are logged by PHPMailer).
            ob_start();
            $sent = mymail($to, $subject, $html, $settings, false, get_mail_sender($settings, true), 15) === true;
            $noise = trim(strip_tags((string)ob_get_clean()));
            if (!$sent && $noise !== '') {
                error_log('billing_send_mail: ' . $noise);
            }
            return $sent;
        } catch (Throwable $e) {
            error_log('billing_send_mail: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('billing_public_url')) {
    /**
     * Absolute link for an email. Uses $SITE_BASE_URL when it is set; otherwise the request host,
     * reduced to host-name characters so a forged Host header cannot inject anything else.
     */
    function billing_public_url(string $path): string
    {
        $base = rtrim((string)($GLOBALS['SITE_BASE_URL'] ?? ''), '/');
        if ($base === '') {
            $host = preg_replace('/[^A-Za-z0-9.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
            $base = 'https://' . $host;
        }
        return $base . billing_url($path);
    }
}

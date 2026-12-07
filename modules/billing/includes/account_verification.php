<?php
/*
 * Email confirmation for new storefront accounts. Off until the panel setting billing_email_verification is
 * 1 (it needs working outgoing mail). While it is off, new accounts are created confirmed, exactly as before.
 * The link carries a random token; only its SHA-256 is stored, and it expires after 48 hours.
 */

require_once __DIR__ . '/abuse_protection.php';
require_once __DIR__ . '/mailer.php';

if (!function_exists('billing_email_verification_on')) {
    function billing_email_verification_on(mysqli $db, string $prefix): bool
    {
        if (billing_abuse_setting($db, $prefix, 'billing_email_verification') !== '1') {
            return false;
        }
        $res = $db->query("SHOW COLUMNS FROM `{$prefix}users` LIKE 'users_email_verify_token'");
        return $res && $res->num_rows > 0;
    }
}

if (!function_exists('billing_verification_send')) {
    /** Makes a new token for the account and emails the link. Returns 'sent' or 'mail_failed'. */
    function billing_verification_send(mysqli $db, string $prefix, int $userId, string $email, string $username): string
    {
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $stmt = $db->prepare("UPDATE `{$prefix}users` SET users_email_verified = 0, users_email_verify_token = ?, users_email_verify_expires = NOW() + INTERVAL 48 HOUR WHERE user_id = ?");
        $stmt->bind_param('si', $hash, $userId);
        $stmt->execute();
        $stmt->close();
        $link = billing_public_url('verify_email.php') . '?token=' . $token;
        $body = "Hello {$username},\n\nPlease confirm your email address to finish setting up your account:\n\n{$link}\n\n"
              . "The link expires in 48 hours. If you did not create this account, ignore this email.";
        return billing_send_mail($email, 'Confirm your email address', $body) ? 'sent' : 'mail_failed';
    }
}

if (!function_exists('billing_verification_start')) {
    /** Called right after an account is created. Returns 'off' (nothing to do), 'sent' or 'mail_failed'. */
    function billing_verification_start(mysqli $db, string $prefix, int $userId, string $email, string $username): string
    {
        if ($userId <= 0 || !billing_email_verification_on($db, $prefix)) {
            return 'off';
        }
        return billing_verification_send($db, $prefix, $userId, $email, $username);
    }
}

if (!function_exists('billing_verification_confirm')) {
    /** Confirms the account that owns a valid, unexpired token. Returns the user id, or 0. */
    function billing_verification_confirm(mysqli $db, string $prefix, string $token): int
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return 0;
        }
        $hash = hash('sha256', $token);
        $stmt = $db->prepare("SELECT user_id FROM `{$prefix}users` WHERE users_email_verify_token = ? AND users_email_verify_expires >= NOW() LIMIT 1");
        $stmt->bind_param('s', $hash);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return 0;
        }
        $userId = (int)$row['user_id'];
        $stmt = $db->prepare("UPDATE `{$prefix}users` SET users_email_verified = 1, users_email_verify_token = NULL, users_email_verify_expires = NULL WHERE user_id = ?");
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->close();
        return $userId;
    }
}

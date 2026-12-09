<?php
/*
 * Panel and storefront passwords. users_passwd holds one of:
 *   - a modern hash from password_hash() (bcrypt "$2y$..." or argon "$argon2..."): every new password;
 *   - "md5wrap:" + password_hash(md5(password)): an old MD5 password protected in place by the user_admin
 *     module update (db_version 8), so no plain MD5 is left in the database;
 *   - a plain 32-character MD5: only before that update has run.
 * A successful sign-in with either old form rewrites the value as a modern hash (panel_password_upgrade).
 * Because the stored value changes, sessions that compare it ($_SESSION['users_passwd']) must be refreshed by the
 * sign-in that upgraded it, which the sign-in pages do.
 */

if (!function_exists('panel_password_hash')) {
    function panel_password_hash(string $plain): string
    {
        return password_hash($plain, PASSWORD_DEFAULT);
    }
}

if (!function_exists('panel_password_is_legacy_md5')) {
    function panel_password_is_legacy_md5(string $stored): bool
    {
        return (bool)preg_match('/^[0-9a-f]{32}$/i', $stored);
    }
}

if (!function_exists('panel_password_wrap_md5')) {
    /** Protects an old MD5 value without knowing the password. */
    function panel_password_wrap_md5(string $md5): string
    {
        return 'md5wrap:' . password_hash(strtolower($md5), PASSWORD_DEFAULT);
    }
}

if (!function_exists('panel_password_verify')) {
    function panel_password_verify(string $plain, string $stored): bool
    {
        if ($stored === '' || $plain === '') {
            return false;
        }
        if (strncmp($stored, 'md5wrap:', 8) === 0) {
            return password_verify(md5($plain), substr($stored, 8));
        }
        if (panel_password_is_legacy_md5($stored)) {
            return hash_equals(strtolower($stored), md5($plain));
        }
        return password_verify($plain, $stored);
    }
}

if (!function_exists('panel_password_needs_upgrade')) {
    function panel_password_needs_upgrade(string $stored): bool
    {
        return strncmp($stored, 'md5wrap:', 8) === 0 || panel_password_is_legacy_md5($stored)
            || password_needs_rehash($stored, PASSWORD_DEFAULT);
    }
}

if (!function_exists('panel_password_upgrade')) {
    /**
     * After a successful sign-in: stores a modern hash when the stored value is an old form. $db is the panel
     * database object or a mysqli link. Returns the value now stored (use it to refresh $_SESSION['users_passwd']).
     */
    function panel_password_upgrade($db, string $prefix, int $userId, string $plain, string $stored): string
    {
        if ($userId <= 0 || !panel_password_needs_upgrade($stored)) {
            return $stored;
        }
        $new = panel_password_hash($plain);
        if ($db instanceof mysqli) {
            $stmt = $db->prepare("UPDATE `{$prefix}users` SET users_passwd = ? WHERE user_id = ? AND users_passwd = ?");
            if (!$stmt) {
                return $stored;
            }
            $stmt->bind_param('sis', $new, $userId, $stored);
            $stmt->execute();
            $ok = $stmt->affected_rows === 1;
            $stmt->close();
            return $ok ? $new : $stored;
        }
        return $db->updateUsersPassword($userId, $new) ? $new : $stored;
    }
}

if (!function_exists('panel_password_reset_token')) {
    /**
     * Token for a "lost password" link: tied to the account and its current stored password, so it stops working
     * as soon as the password changes, and it reveals nothing about the stored value.
     */
    function panel_password_reset_token($db, int $userId, string $stored): string
    {
        $settings = (array)$db->getSettings();
        $secret = (string)($settings['panel_secret'] ?? '');
        if (strlen($secret) < 32) {
            $secret = bin2hex(random_bytes(32));
            $db->setSettings(array('panel_secret' => $secret));
        }
        return hash_hmac('sha256', $userId . '|' . $stored, $secret);
    }
}

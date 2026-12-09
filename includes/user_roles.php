<?php
/*
 * User roles. users.users_role holds one of: admin, user, subuser, banned, vip.
 * VIP is a normal user with no server limit in the storefront (modules/billing/includes/vip.php).
 * Everywhere else the panel treats VIP exactly like 'user', so every place that puts a role into the
 * session calls panel_session_role() first. Code that reads the role from the database and compares it
 * to 'user' must also accept 'vip' (see panel_role_is_user()).
 */

if (!function_exists('panel_session_role')) {
    /** The role the rest of the panel sees: 'vip' becomes 'user', everything else is unchanged. */
    function panel_session_role($role): string
    {
        $role = (string)$role;
        return $role === 'vip' ? 'user' : $role;
    }
}

if (!function_exists('panel_role_is_user')) {
    /** True for a normal user, including a VIP. */
    function panel_role_is_user($role): bool
    {
        return panel_session_role($role) === 'user';
    }
}

if (!function_exists('panel_assignable_roles')) {
    /** The roles an admin can give a user from the Users list or Edit Profile. 'subuser' is set when a subuser is created, not here. */
    function panel_assignable_roles(): array
    {
        return array('admin', 'user', 'vip', 'banned');
    }
}

if (!function_exists('panel_role_change_error')) {
    /**
     * Why an admin may not give $target_id the role $new_role, or '' when the change is allowed.
     * $admin_count is how many users are admin right now. Pure function: the caller reads the data.
     */
    function panel_role_change_error(bool $actor_is_admin, $actor_id, $target_id, string $current_role, string $new_role, int $admin_count): string
    {
        if (!$actor_is_admin) {
            return 'Only an admin can change a role.';
        }
        if (!in_array($new_role, panel_assignable_roles(), true)) {
            return 'That role is not allowed.';
        }
        if ($new_role === $current_role) {
            return '';
        }
        if ($current_role === 'subuser') {
            return 'A subuser keeps its role.';
        }
        if ($current_role === 'admin' && (string)$actor_id === (string)$target_id) {
            return 'You cannot remove your own admin role.';
        }
        if ($current_role === 'admin' && $admin_count <= 1) {
            return 'The last admin cannot be changed.';
        }
        return '';
    }
}

if (!function_exists('panel_save_user_role')) {
    /** Checks the change with panel_role_change_error() and saves it. Returns '' on success or the reason it was refused. */
    function panel_save_user_role($db, $actor_id, $target_id, string $new_role): string
    {
        $target = $db->getUserById($target_id);
        if (!is_array($target)) {
            return 'User not found.';
        }
        $admin_count = 0;
        foreach ((array)$db->getUserList() as $user) {
            if ($user['users_role'] === 'admin') {
                $admin_count++;
            }
        }
        $error = panel_role_change_error($db->isAdmin($actor_id), $actor_id, $target_id, (string)$target['users_role'], $new_role, $admin_count);
        if ($error !== '') {
            return $error;
        }
        if ($new_role !== $target['users_role']) {
            if (!$db->editUser(array('users_role' => $new_role), $target_id)) {
                return 'The role could not be saved.';
            }
            panel_announce_role_change($target['users_login'], $target['users_role'], $new_role);
        }
        return '';
    }
}

if (!function_exists('panel_announce_role_change')) {
    /** Tells the admin Discord channel that a role changed. */
    function panel_announce_role_change($login, $old_role, $new_role): void
    {
        global $settings;
        $msg = "User Role Changed :warning: \nIP: " . getClientIPAddress() . " \nUser: " . $login . " \nUser Role: " . $old_role . " \nNew Role: " . $new_role;
        discordmsg(array('content' => $msg), $settings['discord_webhook_admin'] ?? '');
    }
}

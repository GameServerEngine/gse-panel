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

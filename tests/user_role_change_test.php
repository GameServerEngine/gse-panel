<?php
// Role change rules (Users list dropdown and Edit Profile) and the Administration menu order.
// Run: php tests/user_role_change_test.php
require_once dirname(__DIR__) . '/includes/user_roles.php';
require_once dirname(__DIR__) . '/includes/module_menus.php';

$fail = 0; $n = 0;
function t($ok, $name) { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }

// Stubs for what the panel provides.
function getClientIPAddress() { return '127.0.0.1'; }
function discordmsg($a, $b) {}
function get_lang($key) { $l = array('settings' => 'Settings', 'dashboard' => 'dashboard'); return isset($l[$key]) ? $l[$key] : 'LANG_' . $key; }

class FakeDb
{
    public $users = array();
    public function getUserById($id) { return isset($this->users[$id]) ? $this->users[$id] : null; }
    public function getUserList() { return array_values($this->users); }
    public function isAdmin($id) { return isset($this->users[$id]) && $this->users[$id]['users_role'] === 'admin'; }
    public function editUser($fields, $id) { $this->users[$id]['users_role'] = $fields['users_role']; return true; }
}
function user($id, $role) { return array('user_id' => $id, 'users_login' => "u$id", 'users_role' => $role); }

$db = new FakeDb();
$db->users = array(1 => user(1, 'admin'), 2 => user(2, 'admin'), 3 => user(3, 'user'), 4 => user(4, 'subuser'));

t(panel_save_user_role($db, 1, 3, 'vip') === '' && $db->users[3]['users_role'] === 'vip', 'admin can make a user VIP');
t(panel_save_user_role($db, 1, 3, 'admin') === '' && $db->users[3]['users_role'] === 'admin', 'admin can make a user admin');
t(panel_save_user_role($db, 1, 3, 'user') === '' && $db->users[3]['users_role'] === 'user', 'admin can make an admin a user');
t(panel_save_user_role($db, 3, 3, 'admin') !== '' && $db->users[3]['users_role'] === 'user', 'a non-admin cannot change roles');
t(panel_save_user_role($db, 1, 3, 'root') !== '' && $db->users[3]['users_role'] === 'user', 'an unknown role is refused');
t(panel_save_user_role($db, 1, 3, 'subuser') !== '', 'subuser is not assignable');
t(panel_save_user_role($db, 1, 4, 'user') !== '' && $db->users[4]['users_role'] === 'subuser', 'a subuser row keeps its role');
t(panel_save_user_role($db, 1, 1, 'user') !== '' && $db->users[1]['users_role'] === 'admin', 'an admin cannot demote themself');
t(panel_save_user_role($db, 1, 2, 'user') === '' && $db->users[2]['users_role'] === 'user', 'one admin can demote another while two exist');
t(panel_save_user_role($db, 2, 1, 'user') !== '', 'the demoted user is no longer admin and cannot act');
t(panel_role_change_error(true, 9, 1, 'admin', 'user', 1) !== '', 'the last remaining admin cannot lose admin');
t(panel_role_change_error(true, 1, 1, 'admin', 'admin', 1) === '', 'saving the same role is fine');
t(panel_save_user_role($db, 1, 99, 'user') !== '', 'a missing user is refused');

$menus = array(
    array('module' => 'user_admin', 'subpage' => '', 'menu_name' => 'User Admin'),
    array('module' => 'billing', 'subpage' => '', 'menu_name' => 'billing'),
    array('module' => 'settings', 'subpage' => '', 'menu_name' => 'Settings'),
    array('module' => 'ai_assist', 'subpage' => '', 'menu_name' => 'AI Assist'),
);
$names = array_map('admin_menu_label', admin_menus_sorted($menus));
t($names === array('AI Assist', 'billing', 'Settings', 'User Admin'), 'admin menu is one A-Z list ignoring case: ' . implode(',', $names));

echo "user_role_change_test: $n checks, $fail failures\n";
exit($fail ? 1 : 0);

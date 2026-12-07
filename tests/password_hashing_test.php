<?php
// Panel password hashing: verify old MD5, wrapped MD5 and modern hashes; upgrade on sign-in; user_admin step 8.
// Run: php tests/password_hashing_test.php
require __DIR__ . '/../includes/password.php';
$fail = 0; $n = 0;
function t($ok, $name) { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }

$pw = 'Corr3ct horse!';
$md5 = md5($pw);
$modern = panel_password_hash($pw);
$wrapped = panel_password_wrap_md5($md5);
t(strpos($modern, '$2y$') === 0 || strpos($modern, '$argon') === 0, 'new passwords use a modern hash');
t(!panel_password_is_legacy_md5($modern) && panel_password_is_legacy_md5($md5), 'MD5 is recognised');
t(strpos($wrapped, 'md5wrap:$') === 0 && strpos($wrapped, $md5) === false, 'the wrapped form does not contain the MD5');
foreach (array('md5' => $md5, 'wrapped' => $wrapped, 'modern' => $modern) as $k => $stored) {
    t(panel_password_verify($pw, $stored), "$k: right password accepted");
    t(!panel_password_verify('wrong', $stored), "$k: wrong password refused");
    t(!panel_password_verify('', $stored), "$k: empty password refused");
}
t(!panel_password_verify($pw, ''), 'empty stored value refused');
t(!panel_password_verify($md5, $wrapped), 'knowing the MD5 is not enough for a wrapped hash');
t(panel_password_needs_upgrade($md5) && panel_password_needs_upgrade($wrapped) && !panel_password_needs_upgrade($modern), 'old forms need upgrading');

// Upgrade through a fake panel db object.
class FakePanelDb {
    public $rows = array(); public $settings = array();
    public function updateUsersPassword($id, $v) { $this->rows[$id] = $v; return true; }
    public function getSettings() { return $this->settings; }
    public function setSettings($a) { $this->settings = $a + $this->settings; return true; }
    public function resultQuery($q) { $o = array(); foreach ($this->rows as $id => $p) { $o[] = array('user_id' => $id, 'users_passwd' => $p); } return $o; }
    public function realEscapeSingle($s) { return addslashes($s); }
    public function query($q) {
        if (preg_match("/SET users_passwd = '(.*)' WHERE user_id = (\\d+) AND users_passwd = '(.*)'/", $q, $m) && $this->rows[(int)$m[2]] === stripslashes($m[3])) {
            $this->rows[(int)$m[2]] = stripslashes($m[1]);
        }
        return true;
    }
}
$db = new FakePanelDb();
$db->rows[5] = $md5;
$new = panel_password_upgrade($db, '', 5, $pw, $md5);
t($new === $db->rows[5] && !panel_password_needs_upgrade($new) && panel_password_verify($pw, $new), 'sign-in upgrades MD5 to a modern hash');
t(panel_password_upgrade($db, '', 5, $pw, $new) === $new, 'a modern hash is left alone');

// user_admin db_version 8 wraps every MD5 and leaves modern hashes alone.
define('DB_PREFIX', 'gse_');
$install_queries = array();
include __DIR__ . '/../modules/user_admin/module.php';
$db = new FakePanelDb();
$db->rows = array(1 => md5('a'), 2 => $modern, 3 => md5('b'));
t($install_queries[8][0]($db) === true, 'step 8 runs');
t(strpos($db->rows[1], 'md5wrap:') === 0 && strpos($db->rows[3], 'md5wrap:') === 0 && $db->rows[2] === $modern, 'step 8 wraps MD5 only');
t(panel_password_verify('a', $db->rows[1]) && panel_password_verify('b', $db->rows[3]), 'wrapped accounts still sign in');
$before = $db->rows; $install_queries[8][0]($db);
t($db->rows === $before, 'step 8 is safe to run again');

// Lost-password token: tied to the stored value, reveals nothing.
$db = new FakePanelDb();
$tok = panel_password_reset_token($db, 7, $wrapped);
t(strlen($db->settings['panel_secret']) >= 32 && strlen($tok) === 64 && strpos($tok, $wrapped) === false, 'reset token made with a panel secret');
t(panel_password_reset_token($db, 7, $wrapped) === $tok && panel_password_reset_token($db, 7, $modern) !== $tok, 'token stops working once the password changes');

echo "password_hashing_test: $n checks, $fail failures\n";
exit($fail ? 1 : 0);

<?php
// Panel mail setup and security check, with a fake settings store. Run: php tests/panel_security_test.php
require __DIR__ . '/../includes/mail_setup.php';
require __DIR__ . '/../includes/security_check.php';

class FakeSettingsDb
{
    public $s = array();
    public $users = array();
    public function getSettings() { return $this->s; }
    public function setSettings($a) { foreach ($a as $k => $v) { $this->s[$k] = (string)$v; } return true; }
    public function resultQuery($q) { return $this->users; }
}
$fail = 0; $n = 0;
function check($ok, $name) { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }

check(panel_smtp_secure_for_port(465, 'tls') === 'ssl', '465 is always SSL');
check(panel_smtp_secure_for_port('587', '') === 'tls', '587 is always TLS');
check(panel_smtp_secure_for_port(2525, 'tls') === 'tls', 'other ports keep the choice');
check(panel_smtp_secure_for_port(25, 'bogus') === '', 'unknown choice means none');

$db = new FakeSettingsDb();
check(!panel_mail_send_test($db, 'a@example.test', function () { return true; })[0], 'no SMTP server: refused');
$db->s = array('smtp_server' => 'mail.example.test', 'smtp_port' => '465', 'smtp_ssl' => '0');
check(!panel_mail_send_test($db, 'not-an-email', function () { return true; })[0], 'bad address refused');
list($ok, $msg) = panel_mail_send_test($db, 'a@example.test', function () { return 'SMTP connect() failed.'; });
check(!$ok && strpos($msg, 'SMTP connect() failed.') !== false && strpos($msg, 'Port 465 needs SSL') !== false, 'failure explains itself');
check($db->s['mail_test_error'] === 'SMTP connect() failed.' && empty($db->s['mail_test_ok_at']), 'failure is recorded');
check(!isset($db->s['billing_email_verification']), 'a failed test does not turn verification on');
$db->s['billing_email_verification'] = '0'; // saved off by the order protection page before mail worked
list($ok, $msg) = panel_mail_send_test($db, 'a@example.test', function () { return true; });
check($ok && (int)$db->s['mail_test_ok_at'] > 0 && $db->s['mail_test_error'] === '', 'success is recorded');
check($db->s['billing_email_verification'] === '1' && strpos($msg, 'confirm their email') !== false, 'the first success turns verification on');
$db->s['billing_email_verification'] = '0'; // admin turns it off afterwards
panel_mail_send_test($db, 'a@example.test', function () { return true; });
check($db->s['billing_email_verification'] === '0', 'later tests respect the admin turning it off');

// Security check
$root = sys_get_temp_dir() . '/gse_sec_' . getmypid();
@mkdir($root);
file_put_contents("$root/index.php", '<?php echo 1;');
$env = array('root' => $root, 'https' => true, 'display_errors' => 'Off', 'http' => function ($u) { return 404; },
    'auto_prepend_file' => '/srv/panel/includes/request_guard.php', 'apache_modules' => array('mod_reqtimeout', 'mod_evasive20', 'mod_headers'));
$_SERVER['HTTP_HOST'] = 'panel.example.test';
$db = new FakeSettingsDb();
$c = panel_security_checks($db, $env);
check($c['mail']['status'] === 'fail' && $c['verify']['status'] === 'warn' && $c['turnstile']['status'] === 'warn', 'fresh install: mail fails, verification and bot check need work');
check($c['lockout']['status'] === 'fail', 'no panel lockout is a failure');
check($c['files']['status'] === 'ok' && $c['dbadmin']['status'] === 'ok' && $c['https']['status'] === 'ok' && $c['errors']['status'] === 'ok', 'clean server passes');
check($c['dbusers']['status'] === 'ok', 'no wildcard database accounts');
check($c['webserver']['status'] === 'ok', 'web server protections found');
check(panel_security_checks($db, array('apache_modules' => array('mod_headers')) + $env)['webserver']['status'] === 'warn', 'missing flood protection is reported');
$db->s = array('smtp_server' => 'm', 'mail_test_ok_at' => (string)time(), 'billing_email_verification' => '1',
    'billing_turnstile_site_key' => 'a', 'billing_turnstile_secret_key' => 'b', 'login_attempts_before_banned' => '5');
$db->users = array(array('who' => 'app@%'));
file_put_contents("$root/x.php", '<?php phpinfo();');
file_put_contents("$root/tz.php", '<?php echo time();');
$c = panel_security_checks($db, array('http' => function ($u) { return strpos($u, '/phpmyadmin/') ? 200 : 404; }, 'https' => false, 'display_errors' => '1') + $env);
check($c['mail']['status'] === 'ok' && $c['verify']['status'] === 'ok' && $c['turnstile']['status'] === 'ok' && $c['lockout']['status'] === 'ok', 'configured protections pass');
check($c['files']['status'] === 'fail' && strpos($c['files']['detail'], 'x.php') !== false && strpos($c['files']['detail'], 'tz.php') !== false, 'phpinfo and leftover files are found');
check($c['dbadmin']['status'] === 'fail' && strpos($c['dbadmin']['detail'], '/phpmyadmin/') !== false, 'public phpMyAdmin is found');
check($c['https']['status'] === 'fail' && $c['errors']['status'] === 'warn', 'no HTTPS and shown errors are reported');
check($c['dbusers']['status'] === 'warn' && strpos($c['dbusers']['detail'], 'app@%') !== false, 'wildcard database accounts are listed');
$db->users = false;
check(panel_security_checks($db, $env)['dbusers']['status'] === 'unknown', 'no permission to read accounts is reported as unknown');
array_map('unlink', glob("$root/*")); rmdir($root);

echo "panel_security_test: $n checks, $fail failures\n";
exit($fail ? 1 : 0);

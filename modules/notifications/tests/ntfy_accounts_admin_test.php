<?php
// Tests for ntfy_accounts.php and ntfy_admin.php: read tokens, rotation, removal, the publish-address
// warning, the connection check and the admin settings form. No network, no shell, no real database.
//   php modules/notifications/tests/ntfy_accounts_admin_test.php

require_once(dirname(__DIR__) . '/ntfy_admin.php');

function acct_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
	echo "PASS: {$message}\n";
}

/* A database that remembers settings and the ntfy_user_tokens table. */
class AcctFakeDb
{
	public $settings = array('ntfy_enabled' => '1', 'ntfy_base_url' => 'http://127.0.0.1:2586', 'ntfy_public_url' => 'https://ntfy.test', 'ntfy_publish_token' => 'tk_publish1234', 'ntfy_topic_secret' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
	public $tokens = array();
	function getSettings() { return $this->settings; }
	function real_escape_string($v) { return addslashes((string)$v); }
	function resultQuery($sql)
	{
		if (preg_match('/ntfy_user_tokens` WHERE user_id = (\d+)/', $sql, $m)) {
			return isset($this->tokens[(int)$m[1]]) ? array($this->tokens[(int)$m[1]]) : array();
		}
		if (preg_match("/setting = '([^']+)'/", $sql, $m)) {
			return isset($this->settings[$m[1]]) ? array(array('value' => $this->settings[$m[1]])) : array();
		}
		return array();
	}
	function query($sql)
	{
		if (preg_match("/REPLACE INTO `DB_PREFIXntfy_user_tokens` .* VALUES \((\d+), '([^']*)', '([^']*)'\)/", $sql, $m)) {
			$this->tokens[(int)$m[1]] = array('token' => $m[2], 'password' => $m[3]);
		} elseif (preg_match('/DELETE FROM `DB_PREFIXntfy_user_tokens` WHERE user_id = (\d+)/', $sql, $m)) {
			unset($this->tokens[(int)$m[1]]);
		} elseif (preg_match("/INSERT INTO `DB_PREFIXsettings` \(setting, value\) VALUES \('([^']+)', '([^']*)'\)/", $sql, $m)) {
			$this->settings[$m[1]] = $m[2];
		}
		return true;
	}
}

/* A fake helper: remembers every call and hands out a new token each time, like the real one. */
$helper_calls = array();
$helper_count = 0;
$fake_helper = function (array $args) use (&$helper_calls, &$helper_count) {
	$helper_calls[] = $args;
	if ($args[0] === 'make-reader') {
		$helper_count++;
		return array(true, "token=tk_reader{$helper_count}\npassword=pass{$helper_count}\n");
	}
	return array(true, '');
};

/* ---------- a user's read-only account ---------- */
$db = new AcctFakeDb();
list($ok) = ntfy_user_make_token($db, 5, $fake_helper);
$topic = ntfy_topic_name(5, $db->settings['ntfy_topic_secret']);
acct_assert($ok && $helper_calls[0] === array('make-reader', 'gse-u5', $topic), 'making a user token asks the helper for a reader of that user\'s own topic only');
acct_assert(ntfy_user_credentials($db, 5) === array('tk_reader1', 'pass1'), 'the user token and password are saved in the panel database');

list($ok) = ntfy_user_make_token($db, 5, $fake_helper);
acct_assert($ok && ntfy_user_credentials($db, 5) === array('tk_reader2', 'pass2') && count($db->tokens) === 1, 'rotating makes a new token that replaces the old one (the helper re-creates the account, so the old token stops working)');

$db->settings['ntfy_enabled'] = '0';
$calls_before = count($helper_calls);
list($ok) = ntfy_user_make_token($db, 6, $fake_helper);
acct_assert(!$ok && count($helper_calls) === $calls_before, 'with ntfy off no account is made and the helper is not run');
$db->settings['ntfy_enabled'] = '1';

$bad = function (array $args) { return array(true, 'something odd'); };
list($ok) = ntfy_user_make_token($db, 7, $bad);
acct_assert(!$ok && ntfy_user_credentials($db, 7) === null, 'a helper answer without a token saves nothing');

/* ---------- deleting a user removes the ntfy account ---------- */
$helper_calls = array();
ntfy_forget_user($db, 5, $fake_helper);
acct_assert($helper_calls === array(array('remove', 'gse-u5')) && ntfy_user_credentials($db, 5) === null, 'deleting a panel user removes their ntfy account and their saved token');
$helper_calls = array();
ntfy_forget_user($db, 99, $fake_helper);
acct_assert($helper_calls === array(), 'a user who never had an ntfy account causes no helper call');

/* ---------- admin level tokens ---------- */
$helper_calls = array();
list($ok) = ntfy_admin_make_token($db, 'red', 'ntfy_admin_save_setting', $fake_helper);
acct_assert($ok && $helper_calls[0] === array('make-reader', 'gse-admin-red', 'gse-admin-red') && $db->settings['ntfy_admin_token_red'] === 'tk_reader3', 'the red level gets its own read-only account and token');
list($ok) = ntfy_admin_make_token($db, 'purple', 'ntfy_admin_save_setting', $fake_helper);
acct_assert(!$ok, 'only blue, yellow and red exist');
ntfy_admin_make_token($db, 'blue', 'ntfy_admin_save_setting', $fake_helper);
acct_assert($db->settings['ntfy_admin_token_blue'] !== $db->settings['ntfy_admin_token_red'], 'each level has its own token');

/* ---------- subscribe links ---------- */
$info = ntfy_subscribe_info('https://ntfy.test/', 'gse-u5-abc', 'gse-u5', 'tk_abc', 'pw');
$auth = rtrim(strtr(base64_encode('Bearer tk_abc'), '+/', '-_'), '=');
acct_assert($info['stream_url'] === 'https://ntfy.test/gse-u5-abc/sse?auth=' . $auth && $info['server'] === 'https://ntfy.test', 'the stream link is the public address plus ?auth= with the Bearer token');
acct_assert(strpos($auth, '=') === false && strpos($auth, '+') === false && strpos($auth, '/') === false, 'the auth value is URL safe');

$html = '';
$_SESSION = array();
ob_start();
ntfy_admin_render($db);
$html = ob_get_clean();
acct_assert(strpos($html, 'https://ntfy.test/gse-admin-red/sse?auth=') !== false && strpos($html, 'Rotate token') !== false, 'the admin page shows the subscribe link of a level that has a token, with a Rotate button');
acct_assert(strpos($html, 'tk_publish1234') === false && strpos($html, '<code>...1234</code>') !== false, 'the publish token is shown only as its last 4 characters');

/* ---------- warning for a publish address outside localhost and the VPN ---------- */
foreach (array('http://127.0.0.1:2586', 'http://localhost:2586', 'http://10.255.0.1:2586', 'http://10.255.0.254:2586') as $url) {
	acct_assert(ntfy_admin_address_warning($url) === '', "$url is fine for publishing");
}
foreach (array('http://203.0.113.5:2586', 'https://ntfy.gameserverengine.com', 'http://10.255.1.1:2586', 'http://192.168.1.5:2586') as $url) {
	acct_assert(ntfy_admin_address_warning($url) !== '', "$url gets a warning");
}

/* ---------- Check connection ---------- */
$seen = array();
$ok_post = function ($request) use (&$seen) { $seen[] = $request; return 200; };
list($ok, $text) = ntfy_admin_check_connection($db, $ok_post);
acct_assert($ok && $seen[0]['url'] === 'http://127.0.0.1:2586/gse-admin-blue' && in_array('Authorization: Bearer tk_publish1234', $seen[0]['headers'], true), 'the check publishes to the admin Blue topic with the publish token');
list($ok, $text) = ntfy_admin_check_connection($db, function ($r) { return 403; });
acct_assert(!$ok && strpos($text, 'token') !== false, 'a refused token is reported as a token problem');
list($ok, $text) = ntfy_admin_check_connection($db, function ($r) { return 0; });
acct_assert(!$ok && strpos($text, 'Nothing answered') !== false, 'no answer is reported');
$db->settings['ntfy_enabled'] = '0';
$seen = array();
list($ok) = ntfy_admin_check_connection($db, $ok_post);
acct_assert(!$ok && $seen === array(), 'with ntfy off the check sends nothing');
$db->settings['ntfy_enabled'] = '1';

/* ---------- saving the settings ---------- */
$m = ntfy_admin_save_settings($db, array('ntfy_enabled' => '1', 'ntfy_publish_url' => 'http://203.0.113.5:2586/', 'ntfy_public_url' => 'https://ntfy.test/', 'ntfy_publish_token' => ''));
acct_assert($db->settings['ntfy_base_url'] === 'http://203.0.113.5:2586' && $db->settings['ntfy_publish_token'] === 'tk_publish1234', 'saving cleans the addresses and an empty token field keeps the saved token');
acct_assert(count($m) === 2 && $m[1][0] === false, 'saving a non-VPN publish address shows the warning');
$m = ntfy_admin_save_settings($db, array('ntfy_publish_url' => 'http://127.0.0.1:2586', 'ntfy_public_url' => 'https://ntfy.test', 'ntfy_publish_token' => 'tk_newone5678'));
acct_assert($db->settings['ntfy_publish_token'] === 'tk_newone5678' && $db->settings['ntfy_enabled'] === '0', 'a new token replaces the old one, and an unticked box switches ntfy off');
$m = ntfy_admin_save_settings($db, array('ntfy_publish_url' => 'not an address'));
acct_assert($m[0][0] === false && $db->settings['ntfy_base_url'] === 'http://127.0.0.1:2586', 'a bad address is refused and nothing changes');

echo "All ntfy accounts and admin tests passed.\n";

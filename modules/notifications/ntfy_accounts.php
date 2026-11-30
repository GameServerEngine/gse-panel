<?php
/*
 * ntfy accounts and read tokens.
 *
 * Every panel user gets one ntfy account that can only READ their own topic. Each admin level
 * (blue, yellow, red) gets one read-only account for its admin topic.
 *
 * How the accounts are made: ntfy has no HTTP call that creates users (the open-source server only has
 * the "ntfy user", "ntfy access" and "ntfy token" commands), so the panel runs one small helper on the
 * ntfy host: /usr/local/sbin/gse-ntfy-admin, installed by scripts/install-ntfy.sh, started with sudo.
 * The helper has two jobs: "make-reader USER TOPIC" (create or re-create a read-only account and print
 * its token and password) and "remove USER". Making a reader again is how a token is rotated: the old
 * account, and so the old token, stops working. See docs/NTFY.md.
 *
 * Why the password too: the ntfy phone app signs in with a user name and password, not a token. The
 * token is for browser links and scripts. Both belong to the same read-only account.
 */
require_once __DIR__ . '/ntfy_helpers.php';

if (!defined('NTFY_ACCOUNTS_LOADED')) {
	define('NTFY_ACCOUNTS_LOADED', true);
	define('NTFY_ADMIN_HELPER', '/usr/local/sbin/gse-ntfy-admin');

	/** Runs the helper on this machine. Returns array(ok, output text). The runner is a parameter so tests need no shell. */
	function ntfy_run_helper(array $args, $runner = null)
	{
		if ($runner !== null) {
			return call_user_func($runner, $args);
		}
		if (!is_file(NTFY_ADMIN_HELPER)) {
			return array(false, 'The ntfy helper is not installed (' . NTFY_ADMIN_HELPER . '). Run scripts/install-ntfy.sh first.');
		}
		$command = 'sudo -n ' . escapeshellarg(NTFY_ADMIN_HELPER);
		foreach ($args as $arg) {
			$command .= ' ' . escapeshellarg($arg);
		}
		exec($command . ' 2>&1', $output, $code);
		return array($code === 0, implode("\n", $output));
	}

	/** Reads "token=..." and "password=..." out of the helper's output. Returns array(token, password) or null. */
	function ntfy_parse_helper_output($text)
	{
		if (preg_match('/^token=(tk_[A-Za-z0-9]+)$/m', $text, $t) && preg_match('/^password=(\S+)$/m', $text, $p)) {
			return array($t[1], $p[1]);
		}
		return null;
	}

	/** Makes (or re-makes) a read-only account for one topic. Returns array(ok, token, password, message). */
	function ntfy_make_reader($ntfy_user, $topic, $runner = null)
	{
		list($ok, $text) = ntfy_run_helper(array('make-reader', $ntfy_user, $topic), $runner);
		$parsed = $ok ? ntfy_parse_helper_output($text) : null;
		if ($parsed === null) {
			return array(false, '', '', $ok ? 'The helper gave no token.' : $text);
		}
		return array(true, $parsed[0], $parsed[1], '');
	}

	/** The ntfy account name of a panel user. */
	function ntfy_user_account_name($user_id)
	{
		return 'gse-u' . (int)$user_id;
	}

	/** The saved account of a user: array(token, password) or null. */
	function ntfy_user_credentials($db, $user_id)
	{
		$rows = $db->resultQuery("SELECT token, password FROM `DB_PREFIXntfy_user_tokens` WHERE user_id = " . (int)$user_id . " LIMIT 1");
		if (!is_array($rows) || empty($rows[0]['token'])) {
			return null;
		}
		return array($rows[0]['token'], (string)$rows[0]['password']);
	}

	/** Creates the user's read-only account, or rotates it if there is one. Returns array(ok, message). */
	function ntfy_user_make_token($db, $user_id, $runner = null)
	{
		$config = ntfy_settings($db);
		if (!$config['enabled']) {
			return array(false, 'ntfy is switched off.');
		}
		$topic = ntfy_topic_name($user_id, $config['secret']);
		list($ok, $token, $password, $message) = ntfy_make_reader(ntfy_user_account_name($user_id), $topic, $runner);
		if (!$ok) {
			return array(false, $message);
		}
		$db->query("REPLACE INTO `DB_PREFIXntfy_user_tokens` (user_id, token, password) VALUES (" . (int)$user_id . ", '" . $db->real_escape_string($token) . "', '" . $db->real_escape_string($password) . "')");
		return array(true, 'Done.');
	}

	/** Called when a panel user is deleted: removes their ntfy account and the saved token. Never throws. */
	function ntfy_forget_user($db, $user_id, $runner = null)
	{
		try {
			if (ntfy_user_credentials($db, $user_id) === null) {
				return;
			}
			ntfy_run_helper(array('remove', ntfy_user_account_name($user_id)), $runner);
			$db->query("DELETE FROM `DB_PREFIXntfy_user_tokens` WHERE user_id = " . (int)$user_id);
		} catch (Throwable $e) {
			error_log('ntfy_forget_user: ' . $e->getMessage());
		}
	}

	/** Makes (or rotates) the read-only account for one admin level and saves it in the settings. Returns array(ok, message). */
	function ntfy_admin_make_token($db, $level, $save_setting, $runner = null)
	{
		if (!in_array($level, ntfy_admin_levels(), true)) {
			return array(false, 'Unknown level.');
		}
		list($ok, $token, $password, $message) = ntfy_make_reader('gse-admin-' . $level, ntfy_admin_topic($level), $runner);
		if (!$ok) {
			return array(false, $message);
		}
		call_user_func($save_setting, $db, 'ntfy_admin_token_' . $level, $token);
		call_user_func($save_setting, $db, 'ntfy_admin_pass_' . $level, $password);
		return array(true, 'The ' . $level . ' token was made. The old one no longer works.');
	}

	/**
	 * What a reader needs to subscribe: the topic address, the stream link with the token in it, and the
	 * account name and password for the phone app.
	 * The link uses ?auth=, which ntfy accepts on subscribe URLs: it is the Authorization header value
	 * ("Bearer <token>") written in base64 without padding and with URL-safe characters.
	 */
	function ntfy_subscribe_info($public_url, $topic, $account, $token, $password)
	{
		$public_url = rtrim($public_url, '/');
		$auth = rtrim(strtr(base64_encode('Bearer ' . $token), '+/', '-_'), '=');
		return array(
			'topic_url' => $public_url . '/' . rawurlencode($topic),
			'stream_url' => $public_url . '/' . rawurlencode($topic) . '/sse?auth=' . $auth,
			'server' => $public_url,
			'account' => $account,
			'password' => $password,
			'token' => $token,
		);
	}
}

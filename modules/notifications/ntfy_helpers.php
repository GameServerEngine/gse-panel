<?php
/*
 * ntfy notification helpers.
 *
 * One ntfy topic per USER (the server owner), with a secret part so nobody can guess another user's
 * topic. A server's events go to the users assigned to that server (directly or through a group);
 * announcements go to the users they were sent to. There is no admin-wide topic and no shared topic.
 * Every push is also kept as an in-panel notification (the notification and notification_recipients
 * tables), so the Notifications page can list what is current (not read yet) and, behind a link, what
 * has expired (already read).
 *
 * This file knows how to publish. It does not decide when to notify; callers (the assistant, the
 * announcement form, later the scheduler and agent events) pick the event type and priority. The HTTP
 * transport is a parameter so it can be unit tested with a fake.
 */

if (!defined('NTFY_HELPERS_LOADED')) {
	define('NTFY_HELPERS_LOADED', true);

	/** The topic name for one user: stable for that user, impossible to guess without the panel's secret. */
	function ntfy_topic_name($user_id, $secret)
	{
		$user_id = (int)$user_id;
		return 'gse-u' . $user_id . '-' . substr(hash_hmac('sha256', 'ntfy-user-' . $user_id, (string)$secret), 0, 20);
	}

	/** The notification table stores Latin-1: characters it cannot keep become '?' instead of making the insert fail. */
	function ntfy_latin1_safe($text)
	{
		$text = (string)$text;
		$clean = @preg_replace('/[^\x{0000}-\x{00FF}]/u', '?', $text);
		return $clean === null ? preg_replace('/[^\x20-\x7E\r\n\t]/', '?', $text) : $clean;
	}

	/** The panel's topic secret: made once and kept in the settings table. */
	function ntfy_topic_secret($db)
	{
		static $secret = null;
		if ($secret !== null) {
			return $secret;
		}
		$settings = $db->getSettings();
		$secret = isset($settings['ntfy_topic_secret']) ? (string)$settings['ntfy_topic_secret'] : '';
		if (strlen($secret) < 32) {
			$secret = bin2hex(random_bytes(16));
			$e = $db->real_escape_string($secret);
			$db->query("INSERT INTO `DB_PREFIXsettings` (setting, value) VALUES ('ntfy_topic_secret', '" . $e . "') ON DUPLICATE KEY UPDATE value = '" . $e . "'");
		}
		return $secret;
	}

	function ntfy_topic_for_user($db, $user_id)
	{
		return ntfy_topic_name($user_id, ntfy_topic_secret($db));
	}

	/**
	 * Priority: expected events are low priority; crashes, give-ups and failed tasks are high priority.
	 * Unknown event types default to low so an unrecognized event never pages someone by mistake.
	 */
	function ntfy_priority_for_event($event_type)
	{
		$high = array('crash', 'give_up', 'task_failed', 'agent_unreachable');
		return in_array($event_type, $high, true) ? 'high' : 'low';
	}

	/**
	 * Builds the ntfy publish request (method, url, headers, body) without sending it, so the HTTP
	 * transport can be swapped/mocked in tests. $baseUrl is the self-hosted ntfy server's base URL.
	 */
	function ntfy_build_request($baseUrl, $topic, $title, $message, $priority = 'low', $tags = array())
	{
		return array(
			'method' => 'POST',
			'url' => rtrim($baseUrl, '/') . '/' . rawurlencode($topic),
			'headers' => array(
				'Title: ' . $title,
				'Priority: ' . $priority,
				'Tags: ' . implode(',', $tags),
			),
			'body' => $message,
		);
	}

	/**
	 * Sends a request built by ntfy_build_request() using curl. Returns true on HTTP 2xx, false otherwise
	 * (including when curl is unavailable). Never throws: a notification failure must not break the
	 * caller's own flow.
	 */
	function ntfy_send_request($request)
	{
		if (!function_exists('curl_init')) {
			error_log('ntfy_send_request: curl extension not available');
			return false;
		}
		$ch = curl_init($request['url']);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $request['body']);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $request['headers']);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_TIMEOUT, 5);
		curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$errored = curl_errno($ch) !== 0;
		curl_close($ch);
		if ($errored) {
			return false;
		}
		return $status >= 200 && $status < 300;
	}

	/** The users a server's notifications go to: everyone assigned to it, directly or through a group. */
	function ntfy_home_owner_ids($db, $home_id)
	{
		$ids = array();
		foreach (array($db->getUsersByHomeId($home_id), $db->getGroupUsersByHomeId($home_id)) as $rows) {
			if (!is_array($rows)) {
				continue;
			}
			foreach ($rows as $row) {
				if (isset($row['user_id'])) {
					$ids[(int)$row['user_id']] = (int)$row['user_id'];
				}
			}
		}
		return array_values($ids);
	}

	/**
	 * Keeps one unread in-panel notification for each user, so the Notifications page shows it until it is
	 * read. The message is escaped: it is shown as HTML. Returns the notification id, or 0.
	 */
	function ntfy_record_notification($db, array $user_ids, $subject, $message)
	{
		if (empty($user_ids)) {
			return 0;
		}
		$html = ntfy_latin1_safe(nl2br(htmlspecialchars((string)$message, ENT_QUOTES, 'UTF-8')));
		$id = (int)$db->resultInsertId('notification', array('subject' => ntfy_latin1_safe((string)$subject), 'message' => $html));
		if ($id < 1) {
			return 0;
		}
		foreach ($user_ids as $user_id) {
			$db->query(sprintf("INSERT IGNORE INTO `DB_PREFIXnotification_recipients` VALUES('%d','%d','0')", (int)$user_id, $id));
		}
		return $id;
	}

	/**
	 * Pushes one message to each user's own topic. Returns array(user_id => bool). The title goes into an
	 * HTTP header, so it is reduced to one plain line.
	 */
	function ntfy_push_to_users($db, $baseUrl, array $user_ids, $title, $message, $priority = 'low', $tags = array(), $send = 'ntfy_send_request')
	{
		$results = array();
		if (empty($baseUrl)) {
			return $results;
		}
		$title = trim(preg_replace('/[^\x20-\x7E]/', ' ', (string)$title));
		foreach (array_values(array_unique(array_map('intval', $user_ids))) as $user_id) {
			$request = ntfy_build_request($baseUrl, ntfy_topic_for_user($db, $user_id), $title, (string)$message, $priority, $tags);
			$results[$user_id] = (bool)call_user_func($send, $request);
		}
		return $results;
	}

	/**
	 * Tells users something: keeps it as an in-panel notification and pushes it to their own topics.
	 * Returns array('users' => how many, 'pushed' => how many pushes ntfy accepted).
	 */
	function ntfy_notify_users($db, $baseUrl, array $user_ids, $title, $message, $priority = 'low', $tags = array(), $send = 'ntfy_send_request')
	{
		$user_ids = array_values(array_unique(array_map('intval', $user_ids)));
		ntfy_record_notification($db, $user_ids, $title, $message);
		$results = ntfy_push_to_users($db, $baseUrl, $user_ids, $title, $message, $priority, $tags, $send);
		return array('users' => count($user_ids), 'pushed' => count(array_filter($results)));
	}

	/**
	 * An event on a server goes to the users assigned to that server, nobody else. $baseUrl comes from
	 * $settings['ntfy_base_url'] (set by an admin; see scripts/install-ntfy.sh).
	 */
	function ntfy_publish_event($db, $baseUrl, $home_id, $event_type, $title, $message, $tags = array(), $send = 'ntfy_send_request')
	{
		$owners = ntfy_home_owner_ids($db, $home_id);
		if (empty($owners)) {
			return array('users' => 0, 'pushed' => 0);
		}
		return ntfy_notify_users($db, $baseUrl, $owners, $title, $message, ntfy_priority_for_event($event_type), $tags, $send);
	}

	/**
	 * Scheduler v2 run-event hook point. NOT WIRED to any execution path yet (scheduler v2 phase P1 has none;
	 * see docs/plans/scheduler-v2/PLAN.md). $status is one of success|failed|skipped.
	 */
	function ntfy_notify_scheduled_task_run($db, $baseUrl, $home_id, $action_key, $status)
	{
		$eventType = $status === 'failed' ? 'task_failed' : 'task_' . $status;
		return ntfy_publish_event($db, $baseUrl, $home_id, $eventType, "Scheduled task: {$action_key}", "Server {$home_id}: {$action_key} {$status}.", array('scheduler'));
	}
}

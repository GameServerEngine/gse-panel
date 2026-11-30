<?php
/*
 * ntfy notification helpers.
 *
 * One ntfy topic per USER (the server owner), with a secret part so nobody can guess another user's
 * topic. A server's events go to the users assigned to that server (directly or through a group);
 * announcements go to the users they were sent to. Issues (yellow and red events) are also sent to an
 * admin topic for their level (gse-admin-blue, gse-admin-yellow, gse-admin-red).
 * Every push is also kept as an in-panel notification (the notification and notification_recipients
 * tables), so the Notifications page can list what is current (not read yet) and, behind a link, what
 * has expired (already read).
 *
 * ntfy is optional: when it is off, or fails, the in-panel notification is still made and nothing waits.
 * Only the panel publishes (with one publish-only token); agents never talk to ntfy. See docs/NTFY.md.
 * This file knows how to publish. It does not decide when to notify; callers pick the event type or level.
 * The HTTP transport is a parameter so it can be unit tested with a fake.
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

	/*
	 * Which severity each event has. blue = information, yellow = warning, red = problem.
	 * This is the ONE table: change a row here to change where an event goes.
	 * A yellow or red event is an issue, so it also goes to the admin topic of that colour,
	 * in addition to the owner's own topic. An event that is not in this table is not announced
	 * by agent_event_notify_owners(), and counts as blue everywhere else.
	 */
	function ntfy_event_levels()
	{
		return array(
			// blue: normal things happening
			'start' => 'blue',
			'stop' => 'blue',
			'server_start_confirmed' => 'blue',
			'server_stop_confirmed' => 'blue',
			'server_force_stop_confirmed' => 'blue',
			'scheduled_restart' => 'blue',
			'scheduled_restart_started' => 'blue',
			'scheduled_restart_succeeded' => 'blue',
			'automatic_restart_succeeded' => 'blue',
			'task_ok' => 'blue',
			'task_success' => 'blue',
			'task_skipped' => 'blue',
			// yellow: something to look at
			'server_unresponsive' => 'yellow',
			'automatic_restart_started' => 'yellow',
			'restart_attempted' => 'yellow',
			'resource_overuse' => 'yellow',
			'task_failed' => 'yellow',
			// red: a real problem
			'crash' => 'red',
			'server_crash_detected' => 'red',
			'automatic_restart_failed' => 'red',
			'restart_attempt_limit_reached' => 'red',
			'give_up' => 'red',
			'agent_unreachable' => 'red',
			'agent_offline' => 'red',
			'backup_failed' => 'red',
			'payment_failed' => 'red',
			'billing_failed' => 'red',
			'server_start_failed' => 'red',
			'server_stop_failed' => 'red',
			'server_force_stop_failed' => 'red',
			'scheduled_restart_failed' => 'red',
		);
	}

	/** The level of an event: blue, yellow or red. Unknown events are blue, so a typo never alarms an admin. */
	function ntfy_level_for_event($event_type)
	{
		$levels = ntfy_event_levels();
		return isset($levels[$event_type]) ? $levels[$event_type] : 'blue';
	}

	/** The ntfy priority word each level is pushed with. */
	function ntfy_priority_for_level($level)
	{
		$priorities = array('blue' => 'low', 'yellow' => 'default', 'red' => 'high');
		return isset($priorities[$level]) ? $priorities[$level] : 'low';
	}

	function ntfy_priority_for_event($event_type)
	{
		return ntfy_priority_for_level(ntfy_level_for_event($event_type));
	}

	/** Yellow and red are issues: they are also sent to the admin topic of that level. */
	function ntfy_level_is_issue($level)
	{
		return $level === 'yellow' || $level === 'red';
	}

	/** The admin topic for a level. ntfy's access rules protect it, so it needs no secret part. */
	function ntfy_admin_topic($level)
	{
		return 'gse-admin-' . $level;
	}

	/** The three admin levels, in the order they are shown. */
	function ntfy_admin_levels()
	{
		return array('blue', 'yellow', 'red');
	}

	/**
	 * The ntfy settings in one place. 'enabled' is only true when ntfy is switched on AND an internal
	 * publish address is set. ntfy is optional: when this says false nobody talks to ntfy at all.
	 */
	function ntfy_settings($db)
	{
		$all = $db->getSettings();
		$publish_url = isset($all['ntfy_base_url']) ? rtrim(trim((string)$all['ntfy_base_url']), '/') : '';
		$public_url = isset($all['ntfy_public_url']) ? rtrim(trim((string)$all['ntfy_public_url']), '/') : '';
		return array(
			'enabled' => (isset($all['ntfy_enabled']) && $all['ntfy_enabled'] === '1' && $publish_url !== ''),
			'publish_url' => $publish_url,
			'public_url' => $public_url,
			'publish_token' => isset($all['ntfy_publish_token']) ? trim((string)$all['ntfy_publish_token']) : '',
			'secret' => ntfy_topic_secret($db),
		);
	}

	/**
	 * Builds the ntfy publish request (method, url, headers, body) without sending it, so the HTTP
	 * transport can be swapped/mocked in tests. $token is the panel's publish-only token.
	 */
	function ntfy_build_request($baseUrl, $topic, $title, $message, $priority = 'low', $tags = array(), $token = '')
	{
		$headers = array(
			'Title: ' . $title,
			'Priority: ' . $priority,
			'Tags: ' . implode(',', $tags),
		);
		if ($token !== '') {
			$headers[] = 'Authorization: Bearer ' . $token;
		}
		return array(
			'method' => 'POST',
			'url' => rtrim($baseUrl, '/') . '/' . rawurlencode($topic),
			'headers' => $headers,
			'body' => $message,
		);
	}

	/** Sends a request built by ntfy_build_request(). Returns the HTTP status, or 0 when nothing answered. Never throws. */
	function ntfy_http_post($request)
	{
		if (!function_exists('curl_init')) {
			error_log('ntfy_http_post: curl extension not available');
			return 0;
		}
		$ch = curl_init($request['url']);
		curl_setopt($ch, CURLOPT_POST, true);
		curl_setopt($ch, CURLOPT_POSTFIELDS, $request['body']);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $request['headers']);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
		curl_setopt($ch, CURLOPT_TIMEOUT, 3);
		curl_exec($ch);
		$status = curl_errno($ch) !== 0 ? 0 : (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
		curl_close($ch);
		return $status;
	}

	/** True when ntfy accepted the request (HTTP 2xx). */
	function ntfy_send_request($request)
	{
		$status = ntfy_http_post($request);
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
	 * Works out every ntfy request one notice needs, without sending anything: one for each user's own topic,
	 * and (for a yellow or red level) one for the admin topic of that level. $config comes from ntfy_settings()
	 * (it is an array so the billing code, which has no panel database object, can build one too).
	 * Returns a list of array('user_id' => id, 'request' => ...); the admin copy has user_id 0.
	 * Returns an empty list when ntfy is off: ntfy is optional and nothing is sent then.
	 */
	function ntfy_notice_requests(array $config, array $user_ids, $title, $message, $level = 'blue', $tags = array(), $priority = '')
	{
		if (empty($config['enabled'])) {
			return array();
		}
		if ($priority === '') {
			$priority = ntfy_priority_for_level($level);
		}
		$title = trim(preg_replace('/[^\x20-\x7E]/', ' ', (string)$title));
		$requests = array();
		foreach (array_values(array_unique(array_map('intval', $user_ids))) as $user_id) {
			$topic = ntfy_topic_name($user_id, $config['secret']);
			$requests[] = array('user_id' => $user_id, 'request' => ntfy_build_request($config['publish_url'], $topic, $title, (string)$message, $priority, $tags, $config['publish_token']));
		}
		if (ntfy_level_is_issue($level)) {
			$requests[] = array('user_id' => 0, 'request' => ntfy_build_request($config['publish_url'], ntfy_admin_topic($level), $title, (string)$message, $priority, $tags, $config['publish_token']));
		}
		return $requests;
	}

	/**
	 * Sends the requests of one notice. A failure (ntfy down, refused, an exception) only makes that
	 * request false: it never reaches the caller. Returns array('users' => array(user_id => bool), 'admin' => bool or null).
	 */
	function ntfy_push_to_users($db, array $user_ids, $title, $message, $level = 'blue', $tags = array(), $send = 'ntfy_send_request', $priority = '')
	{
		$results = array('users' => array(), 'admin' => null);
		foreach (ntfy_notice_requests(ntfy_settings($db), $user_ids, $title, $message, $level, $tags, $priority) as $item) {
			try {
				$ok = (bool)call_user_func($send, $item['request']);
			} catch (Throwable $e) {
				error_log('ntfy push failed: ' . $e->getMessage());
				$ok = false;
			}
			if ($item['user_id'] === 0) {
				$results['admin'] = $ok;
			} else {
				$results['users'][$item['user_id']] = $ok;
			}
		}
		return $results;
	}

	/**
	 * Tells users something. The in-panel notification is always kept first; the ntfy push comes after and
	 * can fail without changing anything. Returns array('users' => how many, 'pushed' => how many user
	 * pushes ntfy accepted, 'admin' => whether the admin copy was accepted, or null if there was none).
	 */
	function ntfy_notify_users($db, array $user_ids, $title, $message, $level = 'blue', $tags = array(), $send = 'ntfy_send_request', $priority = '')
	{
		$user_ids = array_values(array_unique(array_map('intval', $user_ids)));
		ntfy_record_notification($db, $user_ids, $title, $message);
		$results = ntfy_push_to_users($db, $user_ids, $title, $message, $level, $tags, $send, $priority);
		return array('users' => count($user_ids), 'pushed' => count(array_filter($results['users'])), 'admin' => $results['admin']);
	}

	/** An event on a server goes to the users assigned to that server (and, for an issue, to the admin level topic). */
	function ntfy_publish_event($db, $home_id, $event_type, $title, $message, $tags = array(), $send = 'ntfy_send_request')
	{
		$owners = ntfy_home_owner_ids($db, $home_id);
		$level = ntfy_level_for_event($event_type);
		if (empty($owners) && !ntfy_level_is_issue($level)) {
			return array('users' => 0, 'pushed' => 0, 'admin' => null);
		}
		return ntfy_notify_users($db, $owners, $title, $message, $level, $tags, $send);
	}

	/**
	 * Scheduler v2 run-event hook point. NOT WIRED to any execution path yet (scheduler v2 phase P1 has none;
	 * see docs/plans/scheduler-v2/PLAN.md). $status is one of success|failed|skipped.
	 */
	function ntfy_notify_scheduled_task_run($db, $home_id, $action_key, $status)
	{
		$eventType = $status === 'failed' ? 'task_failed' : 'task_' . $status;
		return ntfy_publish_event($db, $home_id, $eventType, "Scheduled task: {$action_key}", "Server {$home_id}: {$action_key} {$status}.", array('scheduler'));
	}
}

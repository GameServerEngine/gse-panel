<?php
/*
 * Tell one user something from code outside the notifications module (tickets, billing): the message is kept in
 * the panel as an unread notification and pushed to the user's own ntfy topic when push is on (and, for a
 * yellow or red level, also to the admin topic of that level). Two entry points,
 * one for each kind of database handle:
 *   gse_notify_user($db, ...)                       the panel's database object (tickets)
 *   gse_notify_user_mysqli($mysqli, $prefix, ...)   a plain mysqli connection (the billing module)
 * Neither throws and neither changes what its caller does or returns: a notification is never worth breaking a
 * payment or a ticket.
 */
require_once __DIR__ . '/ntfy_helpers.php';

function gse_notify_user($db, $user_id, $subject, $message, $level = 'blue')
{
	try {
		return ntfy_notify_users($db, array((int)$user_id), $subject, $message, $level);
	} catch (Throwable $e) {
		error_log('gse_notify_user: ' . $e->getMessage());
		return array('users' => 0, 'pushed' => 0, 'admin' => null);
	}
}

/** Returns the notification id, or 0 when nothing was kept. */
function gse_notify_user_mysqli($db, $prefix, $user_id, $subject, $message, $level = 'blue')
{
	try {
		$user_id = (int)$user_id;
		if ($user_id < 1) {
			return 0;
		}
		$prefix = (string)$prefix;
		$subject = ntfy_latin1_safe(trim((string)$subject));
		if ($subject === '') {
			$subject = 'Notice';
		}
		$html = ntfy_latin1_safe(nl2br(htmlspecialchars((string)$message, ENT_QUOTES, 'UTF-8')));
		$stmt = $db->prepare("INSERT INTO `{$prefix}notification` (subject, message) VALUES (?, ?)");
		if (!$stmt) {
			return 0;
		}
		$stmt->bind_param('ss', $subject, $html);
		$id = $stmt->execute() ? (int)$db->insert_id : 0;
		$stmt->close();
		if ($id < 1) {
			return 0;
		}
		$stmt = $db->prepare("INSERT IGNORE INTO `{$prefix}notification_recipients` (user_id, notification_id, status) VALUES (?, ?, 0)");
		if (!$stmt) {
			return $id;
		}
		$stmt->bind_param('ii', $user_id, $id);
		$stmt->execute();
		$stmt->close();
		gse_push_user_mysqli($db, $prefix, $user_id, $subject, (string)$message, $level);
		return $id;
	} catch (Throwable $e) {
		error_log('gse_notify_user_mysqli: ' . $e->getMessage());
		return 0;
	}
}

/** The push half for a mysqli connection: the same requests as the panel path, sent only when ntfy is on. */
function gse_push_user_mysqli($db, $prefix, $user_id, $title, $message, $level, $send = 'ntfy_send_request')
{
	$settings = array();
	$res = $db->query("SELECT setting, value FROM `{$prefix}settings` WHERE setting IN ('ntfy_enabled','ntfy_base_url','ntfy_publish_token','ntfy_topic_secret')");
	while ($res && ($row = $res->fetch_assoc())) {
		$settings[$row['setting']] = (string)$row['value'];
	}
	$base = rtrim(trim($settings['ntfy_base_url'] ?? ''), '/');
	if (($settings['ntfy_enabled'] ?? '') !== '1' || $base === '') {
		return false;
	}
	$secret = $settings['ntfy_topic_secret'] ?? '';
	if (strlen($secret) < 32) {
		$secret = bin2hex(random_bytes(16));
		$stmt = $db->prepare("INSERT INTO `{$prefix}settings` (setting, value) VALUES ('ntfy_topic_secret', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)");
		if ($stmt) {
			$stmt->bind_param('s', $secret);
			$stmt->execute();
			$stmt->close();
		}
	}
	$config = array('enabled' => true, 'publish_url' => $base, 'publish_token' => trim($settings['ntfy_publish_token'] ?? ''), 'secret' => $secret);
	$all_sent = true;
	foreach (ntfy_notice_requests($config, array($user_id), $title, $message, $level) as $item) {
		$all_sent = (bool)call_user_func($send, $item['request']) && $all_sent;
	}
	return $all_sent;
}

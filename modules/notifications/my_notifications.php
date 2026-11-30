<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2018 The GSP Development Team
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or any later version.
 *
 */

// The owner's page: the notifications that are current (not read yet) at the top, a link to the
// expired ones (already read), and the ntfy subscribe links (with the user's own read-only token). The same page
// for every user, admins included: there is no admin-wide notification.

require_once('modules/notifications/ntfy_helpers.php');
require_once('modules/notifications/ntfy_accounts.php');
require_once('modules/notifications/functions.php');

function notifications_newest_first($a, $b)
{
	$by_time = strcmp((string)$b['timestamp'], (string)$a['timestamp']);
	return $by_time !== 0 ? $by_time : ((int)$b['notification_id'] - (int)$a['notification_id']);
}

function notifications_page_url($extra = '')
{
	return '?m=notifications&amp;p=my_notifications' . $extra;
}

// The subject as shown: without the old "Yellow:" style level word at the start.
function notifications_clean_subject($subject)
{
	return preg_replace('/^(Blue|Yellow|Red|Green):\s*/i', '', (string)$subject);
}

// Reads the checked rows (or the one row whose button was pressed) from the POST and does the action.
// Only ids that belong to this user are used. Works the same with ntfy off.
function notifications_handle_list_post($user_id)
{
	if (!isset($_POST['list_action'])) {
		return;
	}
	if (!isset($_SESSION['ntfy_user_csrf']) || !hash_equals((string)$_SESSION['ntfy_user_csrf'], (string)($_POST['list_csrf'] ?? ''))) {
		return;
	}
	$own_ids = array();
	foreach (get_notifications() as $row) {
		$own_ids[] = (int)$row['notification_id'];
	}
	$action = (string)$_POST['list_action'];
	$wanted = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : array();
	if (strpos($action, ':') !== false) {
		list($action, $one_id) = explode(':', $action, 2);
		$wanted = array($one_id);
	}
	foreach ($wanted as $id) {
		if (!ctype_digit((string)$id) || !in_array((int)$id, $own_ids, true)) {
			continue;
		}
		if ($action === 'read') {
			set_notification_readed((int)$id);
		} elseif ($action === 'delete') {
			remove_notification((int)$id);
		}
	}
}

function notifications_print_rows(array $rows, $with_actions)
{
	$buttons = ($with_actions ? '<button type="submit" name="list_action" value="read">' . get_lang('notifications_mark_marked') . '</button> ' : '')
		. '<button type="submit" name="list_action" value="delete" onclick="return confirm(\'' . get_lang('notifications_delete_confirm') . '\');">' . get_lang('notifications_delete_marked') . '</button>';
	echo '<form method="post" action="' . notifications_page_url() . '">'
		. '<input type="hidden" name="list_csrf" value="' . htmlspecialchars($_SESSION['ntfy_user_csrf']) . '">'
		. '<p>' . $buttons . '</p>';
	echo '<table class="center"><thead><tr><th><input type="checkbox" title="' . get_lang('notifications_check_all') . '" onclick="for (var b = this.form.querySelectorAll(\'input[name=&quot;ids[]&quot;]\'), i = 0; i < b.length; i++) { b[i].checked = this.checked; }"></th>'
		. '<th>' . get_lang('date') . '</th><th>' . get_lang('notifications_level') . '</th><th>' . get_lang('subject') . '</th><th></th></tr></thead><tbody>';
	foreach ($rows as $row) {
		$id = (int)$row['notification_id'];
		$preview = trim(html_entity_decode(strip_tags((string)$row['message']), ENT_QUOTES, 'UTF-8'));
		$preview = function_exists('mb_substr') ? mb_substr($preview, 0, 140) : substr($preview, 0, 140);
		$level = (string)($row['level'] ?? 'blue');
		$colors = array('blue' => '#2980b9', 'yellow' => '#d4a017', 'red' => '#c0392b');
		$badge = '<span style="color:' . ($colors[$level] ?? $colors['blue']) . '"><small>' . htmlspecialchars(ucfirst($level)) . '</small></span>';
		$subject = htmlspecialchars(notifications_clean_subject($row['subject']));
		if ($with_actions) {
			$subject = '<b>' . $subject . '</b>';
		}
		echo '<tr><td><input type="checkbox" name="ids[]" value="' . $id . '"></td>'
			. '<td>' . htmlspecialchars((string)$row['timestamp']) . '</td><td>' . $badge . '</td>'
			. '<td><a href="?m=notifications&amp;p=inbox&amp;read_notification=' . $id . '">' . $subject . '</a>'
			. ($preview !== '' ? '<br><small>' . htmlspecialchars($preview) . '</small>' : '') . '</td>'
			. '<td>' . ($with_actions ? '<button type="submit" name="list_action" value="read:' . $id . '">' . get_lang('mark_as_read') . '</button> ' : '')
			. '<button type="submit" name="list_action" value="delete:' . $id . '">' . get_lang('delete') . '</button></td></tr>';
	}
	echo '</tbody></table></form>';
}

// Makes or rotates the signed-in user's read-only ntfy account when they press the button. Returns a message or ''.
function notifications_handle_token_post($db, $user_id)
{
	if (($_POST['ntfy_user_action'] ?? '') !== 'make_token') {
		return '';
	}
	if (!isset($_SESSION['ntfy_user_csrf']) || !hash_equals((string)$_SESSION['ntfy_user_csrf'], (string)($_POST['ntfy_user_csrf'] ?? ''))) {
		return get_lang('notifications_page_expired');
	}
	list($ok, $message) = ntfy_user_make_token($db, $user_id);
	return $ok ? get_lang('notifications_token_made') : $message;
}

// The phone and browser part of the page: the subscribe links with this user's own read token.
function notifications_print_subscribe($db, $user_id, $message)
{
	$config = ntfy_settings($db);
	echo '<h3>' . get_lang('notifications_phone') . '</h3>';
	if (!$config['enabled'] || $config['public_url'] === '') {
		echo '<p>' . get_lang('notifications_not_configured') . '</p>';
		return;
	}
	echo '<p>' . get_lang('notifications_intro') . '</p>';
	if ($message !== '') {
		echo '<p><b>' . htmlspecialchars($message) . '</b></p>';
	}
	$credentials = ntfy_user_credentials($db, $user_id);
	if ($credentials !== null) {
		$info = ntfy_subscribe_info($config['public_url'], ntfy_topic_name($user_id, $config['secret']), ntfy_user_account_name($user_id), $credentials[0], $credentials[1]);
		echo '<table class="center">';
		echo '<tr><th>' . get_lang('notifications_web_link') . '</th><td><a href="' . htmlspecialchars($info['stream_url']) . '" target="_blank" rel="noopener">' . htmlspecialchars($info['stream_url']) . '</a></td></tr>';
		echo '<tr><th>' . get_lang('notifications_app_server') . '</th><td>' . htmlspecialchars($info['server']) . '</td></tr>';
		echo '<tr><th>' . get_lang('notifications_app_topic') . '</th><td>' . htmlspecialchars(ntfy_topic_name($user_id, $config['secret'])) . '</td></tr>';
		echo '<tr><th>' . get_lang('notifications_app_user') . '</th><td>' . htmlspecialchars($info['account']) . '</td></tr>';
		echo '<tr><th>' . get_lang('notifications_app_password') . '</th><td>' . htmlspecialchars($info['password']) . '</td></tr>';
		echo '</table>';
		echo '<p><small>' . get_lang('notifications_link_private') . '</small></p>';
		echo '<p><small>' . get_lang('notifications_how_it_works') . '</small></p>';
	}
	$label = $credentials === null ? get_lang('notifications_make_token') : get_lang('notifications_new_token');
	$confirm = $credentials === null ? '' : ' onclick="return confirm(\'' . get_lang('notifications_new_token_confirm') . '\');"';
	echo '<form method="post" action="' . notifications_page_url() . '">'
		. '<input type="hidden" name="ntfy_user_csrf" value="' . htmlspecialchars($_SESSION['ntfy_user_csrf']) . '">'
		. '<input type="hidden" name="ntfy_user_action" value="make_token">'
		. '<button type="submit"' . $confirm . '>' . $label . '</button></form>';

	echo '<h3>' . get_lang('notifications_get_the_app') . '</h3>';
	echo '<ul>';
	echo '<li><a href="https://play.google.com/store/apps/details?id=io.heckel.ntfy" target="_blank" rel="noopener">Android (Google Play)</a></li>';
	echo '<li><a href="https://f-droid.org/packages/io.heckel.ntfy/" target="_blank" rel="noopener">Android (F-Droid)</a></li>';
	echo '<li><a href="https://apps.apple.com/us/app/ntfy/id1625396347" target="_blank" rel="noopener">iOS (App Store)</a></li>';
	echo '<li><a href="https://docs.ntfy.sh/subscribe/web/" target="_blank" rel="noopener">Browser / web push</a></li>';
	echo '</ul>';
}

function exec_module()
{
	global $db;
	$user_id = (int)$_SESSION['user_id'];
	$token_message = notifications_handle_token_post($db, $user_id);

	if (empty($_SESSION['ntfy_user_csrf'])) {
		$_SESSION['ntfy_user_csrf'] = bin2hex(random_bytes(16));
	}
	notifications_handle_list_post($user_id);
	if (isset($_GET['mark_all_read'])) {
		$db->query("UPDATE `DB_PREFIXnotification_recipients` SET `status` = '1' WHERE `user_id` = '" . $user_id . "' AND `status` = '0'");
	}
	$show_expired = isset($_GET['show']) && $_GET['show'] === 'expired';

	$current = array();
	$expired = array();
	foreach (get_notifications() as $row) {
		if (($row['issue_key'] ?? '') === 'game_configurations' ? (int)($row['resolved_at'] ?? 0) === 0 : (string)$row['status'] === '0') {
			$current[] = $row;
		} else {
			$expired[] = $row;
		}
	}
	usort($current, 'notifications_newest_first');
	usort($expired, 'notifications_newest_first');

	echo '<h2>' . get_lang('notifications_title') . '</h2>';

	echo '<h3>' . get_lang('notifications_current') . '</h3>';
	if (empty($current)) {
		echo '<p>' . get_lang('notifications_none') . '</p>';
	} else {
		notifications_print_rows($current, true);
		echo '<p><a href="' . notifications_page_url('&amp;mark_all_read=1') . '">' . get_lang('notifications_mark_all_read') . '</a></p>';
	}

	if ($show_expired) {
		echo '<h3>' . get_lang('notifications_expired') . '</h3>';
		if (empty($expired)) {
			echo '<p>' . get_lang('notifications_none_expired') . '</p>';
		} else {
			notifications_print_rows(array_slice($expired, 0, 100), false);
		}
		echo '<p><a href="' . notifications_page_url() . '">' . get_lang('notifications_hide_expired') . '</a></p>';
	} else {
		echo '<p><a href="' . notifications_page_url('&amp;show=expired') . '">' . get_lang('notifications_show_expired') . ' (' . count($expired) . ')</a></p>';
	}

	notifications_print_subscribe($db, $user_id, $token_message);

	return 1;
}
?>

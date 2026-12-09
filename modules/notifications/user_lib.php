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

function notifications_page_url($extra = '', $page = 'my_notifications')
{
	return '?m=notifications&amp;p=' . $page . $extra;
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
		return 0;
	}
	if (!isset($_SESSION['ntfy_user_csrf']) || !hash_equals((string)$_SESSION['ntfy_user_csrf'], (string)($_POST['list_csrf'] ?? ''))) {
		return 0;
	}
	$kept = 0; // open warnings that could not be deleted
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
			if (remove_notification((int)$id) === false) {
				$kept++;
			}
		}
	}
	return $kept;
}

// What the bell at the top of every page shows: the unread count and the newest notifications.
function notifications_bell_data(array $all)
{
	usort($all, 'notifications_newest_first');
	$unread = 0;
	$items = array();
	foreach ($all as $row) {
		$is_unread = (string)$row['status'] === '0';
		if ($is_unread) {
			$unread++;
		}
		if (count($items) < 8) {
			$items[] = array('id' => (int)$row['notification_id'], 'subject' => notifications_clean_subject($row['subject']),
				'time' => (string)$row['timestamp'], 'level' => (string)($row['level'] ?? 'blue'), 'unread' => $is_unread);
		}
	}
	return array('unread' => $unread, 'total' => count($all), 'items' => $items);
}

// One notification, opened from the list, the bell or the dashboard. Opening it marks it read.
function notifications_print_one(array $all, $id)
{
	$found = null;
	foreach ($all as $row) {
		if ((int)$row['notification_id'] === (int)$id) {
			$found = $row;
			break;
		}
	}
	$back = '<p><a href="' . notifications_page_url() . '">&laquo; ' . get_lang('notifications_all') . '</a></p>';
	if ($found === null) {
		echo '<h2>Notifications</h2><p>' . get_lang('notifications_not_found') . '</p>' . $back;
		return;
	}
	if ((string)$found['status'] === '0') {
		set_notification_readed((int)$found['notification_id']);
	}
	echo $back;
	echo '<h2>' . htmlspecialchars(notifications_clean_subject($found['subject'])) . '</h2>';
	echo '<p>' . notifications_level_badge((string)($found['level'] ?? 'blue')) . ' &middot; <small>' . htmlspecialchars((string)$found['timestamp']) . '</small></p>';
	echo '<div id="notification_message">' . $found['message'] . '</div>';
	echo '<form method="post" action="' . notifications_page_url() . '">'
		. '<input type="hidden" name="list_csrf" value="' . htmlspecialchars($_SESSION['ntfy_user_csrf']) . '">'
		. '<button type="submit" name="list_action" value="delete:' . (int)$found['notification_id'] . '" onclick="return confirm(\'' . get_lang('notifications_delete_one_confirm') . '\');">' . get_lang('delete') . '</button></form>';
	echo $back;
}

function notifications_level_badge($level)
{
	$colors = array('blue' => '#2980b9', 'yellow' => '#d4a017', 'red' => '#c0392b');
	return '<span style="color:' . ($colors[$level] ?? $colors['blue']) . '"><small>' . htmlspecialchars(ucfirst($level)) . '</small></span>';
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
		$badge = notifications_level_badge((string)($row['level'] ?? 'blue'));
		$subject = htmlspecialchars(notifications_clean_subject($row['subject']));
		if ($with_actions) {
			$subject = '<b>' . $subject . '</b>';
		}
		echo '<tr><td><input type="checkbox" name="ids[]" value="' . $id . '"></td>'
			. '<td>' . htmlspecialchars((string)$row['timestamp']) . '</td><td>' . $badge . '</td>'
			. '<td><a href="' . notifications_page_url('&amp;read=' . $id) . '">' . $subject . '</a>'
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
	echo '<form method="post" action="' . notifications_page_url('', 'notification_settings') . '">'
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


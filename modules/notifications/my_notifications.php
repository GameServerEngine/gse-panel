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

require_once('modules/notifications/user_lib.php');

function exec_module()
{
	global $db;
	$user_id = (int)$_SESSION['user_id'];
	if (empty($_SESSION['ntfy_user_csrf'])) {
		$_SESSION['ntfy_user_csrf'] = bin2hex(random_bytes(16));
	}
	if (isset($_GET['bell'])) {
		// The bell at the top of every page (js/modules/notifications_bell.js), asked with type=cleared&data_type=json.
		echo json_encode(notifications_bell_data(get_notifications()));
		return;
	}
	$kept = notifications_handle_list_post($user_id);
	if (isset($_GET['mark_all_read'])) {
		$db->query("UPDATE `DB_PREFIXnotification_recipients` SET `status` = '1' WHERE `user_id` = '" . $user_id . "' AND `status` = '0'");
	}
	$all = get_notifications();
	if (isset($_GET['read']) && ctype_digit((string)$_GET['read'])) {
		notifications_print_one($all, (int)$_GET['read']);
		return 1;
	}
	usort($all, 'notifications_newest_first');
	$unread = array();
	foreach ($all as $row) {
		if ((string)$row['status'] === '0') {
			$unread[] = $row;
		}
	}
	$only_unread = isset($_GET['show']) && $_GET['show'] === 'unread';
	$per = 50;
	$list = $only_unread ? $unread : $all;
	$pages = max(1, (int)ceil(count($list) / $per));
	$pg = isset($_GET['pg']) ? max(1, min($pages, (int)$_GET['pg'])) : 1;
	$rows = array_slice($list, ($pg - 1) * $per, $per);

	echo '<h2>Notifications</h2>';
	if ($kept > 0) {
		echo '<p><b>' . get_lang('notifications_open_warning_kept') . '</b></p>';
	}
	echo '<p>' . count($unread) . ' unread, ' . count($all) . ' total. '
		. ($only_unread ? '<a href="' . notifications_page_url() . '">Show all</a>' : '<a href="' . notifications_page_url('&amp;show=unread') . '">Show unread only</a>')
		. ' | <a href="' . notifications_page_url('&amp;mark_all_read=1') . '">Mark all as read</a>'
		. ' | <a href="' . notifications_page_url('', 'notification_settings') . '">Notification settings (phone / browser alerts)</a></p>';
	if (empty($rows)) {
		echo '<p>' . ($only_unread ? 'Nothing unread.' : 'You have no notifications.') . '</p>';
	} else {
		notifications_print_rows($rows, true);
		if ($pages > 1) {
			echo '<p>Page ' . $pg . ' of ' . $pages . ': ';
			for ($i = 1; $i <= $pages; $i++) {
				$extra = '&amp;pg=' . $i . ($only_unread ? '&amp;show=unread' : '');
				echo $i === $pg ? '<b>' . $i . '</b> ' : '<a href="' . notifications_page_url($extra) . '">' . $i . '</a> ';
			}
			echo '</p>';
		}
	}
	return 1;
}
?>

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
// expired ones (already read), and one personal ntfy subscribe link for the phone. The same page
// for every user, admins included: there is no admin-wide notification.

require_once('modules/notifications/ntfy_helpers.php');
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

function notifications_print_rows(array $rows, $with_actions)
{
	echo '<table class="center"><thead><tr><th>' . get_lang('date') . '</th><th>' . get_lang('subject') . '</th><th></th></tr></thead><tbody>';
	foreach ($rows as $row) {
		$id = (int)$row['notification_id'];
		$preview = trim(html_entity_decode(strip_tags((string)$row['message']), ENT_QUOTES, 'UTF-8'));
		$preview = function_exists('mb_substr') ? mb_substr($preview, 0, 140) : substr($preview, 0, 140);
		echo '<tr><td>' . htmlspecialchars((string)$row['timestamp']) . '</td>'
			. '<td><a href="?m=notifications&amp;p=inbox&amp;read_notification=' . $id . '">' . htmlspecialchars((string)$row['subject']) . '</a>'
			. ($preview !== '' ? '<br><small>' . htmlspecialchars($preview) . '</small>' : '') . '</td>'
			. '<td>' . ($with_actions ? '<a href="' . notifications_page_url('&amp;mark_read=' . $id) . '">' . get_lang('mark_as_read') . '</a>' : '') . '</td></tr>';
	}
	echo '</tbody></table>';
}

function exec_module()
{
	global $db, $settings;
	$user_id = (int)$_SESSION['user_id'];

	if (isset($_GET['mark_read']) && ctype_digit((string)$_GET['mark_read'])) {
		set_notification_readed($_GET['mark_read']);
	}
	if (isset($_GET['mark_all_read'])) {
		$db->query("UPDATE `DB_PREFIXnotification_recipients` SET `status` = '1' WHERE `user_id` = '" . $user_id . "' AND `status` = '0'");
	}
	$show_expired = isset($_GET['show']) && $_GET['show'] === 'expired';

	$current = array();
	$expired = array();
	foreach (get_notifications() as $row) {
		if ((string)$row['status'] === '0') {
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

	$baseUrl = isset($settings['ntfy_base_url']) ? rtrim((string)$settings['ntfy_base_url'], '/') : '';
	echo '<h3>' . get_lang('notifications_phone') . '</h3>';
	if ($baseUrl === '') {
		echo '<p>' . get_lang('notifications_not_configured') . '</p>';
		return 1;
	}
	echo '<p>' . get_lang('notifications_intro') . '</p>';
	$subscribeUrl = $baseUrl . '/' . rawurlencode(ntfy_topic_for_user($db, $user_id));
	echo '<table class="center"><tr><th>' . get_lang('notifications_your_link') . '</th><td><a href="' . htmlspecialchars($subscribeUrl)
		. '" target="_blank" rel="noopener">' . htmlspecialchars($subscribeUrl) . '</a></td></tr></table>';
	echo '<p><small>' . get_lang('notifications_link_private') . '</small></p>';

	echo '<h3>' . get_lang('notifications_get_the_app') . '</h3>';
	echo '<ul>';
	echo '<li><a href="https://play.google.com/store/apps/details?id=io.heckel.ntfy" target="_blank" rel="noopener">Android (Google Play)</a></li>';
	echo '<li><a href="https://f-droid.org/packages/io.heckel.ntfy/" target="_blank" rel="noopener">Android (F-Droid)</a></li>';
	echo '<li><a href="https://apps.apple.com/us/app/ntfy/id1625396347" target="_blank" rel="noopener">iOS (App Store)</a></li>';
	echo '<li><a href="https://docs.ntfy.sh/subscribe/web/" target="_blank" rel="noopener">Browser / web push</a></li>';
	echo '</ul>';

	return 1;
}
?>

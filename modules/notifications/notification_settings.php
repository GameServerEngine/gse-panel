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
	$token_message = notifications_handle_token_post($db, $user_id);
	echo '<h2>Notification settings</h2>';
	echo '<p><a href="' . notifications_page_url() . '">&lt;&lt; Back to my notifications</a></p>';
	notifications_print_subscribe($db, $user_id, $token_message);
	return 1;
}
?>

<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2018 The GSP Development Team
 *
 *
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.
 *
 */
include 'modules/notifications/functions.php';
function exec_module()
{
	if(isset($_GET['mark_read']) and is_numeric($_GET['mark_read']))
		set_notification_readed($_GET['mark_read']);
	if(isset($_GET['delete_notification']) and is_numeric($_GET['delete_notification']))
		remove_notification($_GET['delete_notification']);

	$notifications = get_notifications();
	if(isset($_GET['type']) && $_GET['type'] === 'bell')
	{
		usort($notifications, function($a, $b){ $t = strcmp((string)$b['timestamp'], (string)$a['timestamp']); return $t !== 0 ? $t : ((int)$b['notification_id'] - (int)$a['notification_id']); });
		$unread = 0; $items = array();
		foreach ($notifications as $n)
		{
			if ((string)$n['status'] === '0') $unread++;
			if (count($items) < 8)
				$items[] = array('id' => (int)$n['notification_id'], 'subject' => preg_replace('/^(Blue|Yellow|Red|Green):\\s*/i', '', (string)$n['subject']), 'time' => (string)$n['timestamp'], 'unread' => (string)$n['status'] === '0');
		}
		header('Content-Type: application/json');
		echo json_encode(array('unread' => $unread, 'total' => count($notifications), 'items' => $items));
		return;
	}
	if(isset($_GET['list']))
	{
		echo '<h2>'.get_lang('your_notifications').'</h2>';
		rsort($notifications);
		echo "<table id='notification_list'>\n".
			 "<thead><tr><th>".get_lang('status')."</th><th>".get_lang('subject')."</th><th>".get_lang('date')."</th><th></th></tr></thead><tbody>\n";
		foreach ((array)$notifications as $notification)
		{
			$id = (int)$notification['notification_id'];
			$actions = '';
			if($notification['status'] == '0')
				$actions .= "<a href='?m=notifications&p=inbox&list=true&mark_read=$id'>".get_lang('mark_as_read')."</a> ";
			$actions .= "<a href='?m=notifications&p=inbox&list=true&delete_notification=$id'>".get_lang('delete')."</a>";
			echo '<tr><td><i class="status_'.$notification['status'].'"></i></td>'.
				 '<td><a href="?m=notifications&p=inbox&read_notification='.$id.'">'.htmlspecialchars($notification['subject']).'</a></td>'.
				 '<td>'.$notification['timestamp'].'</td><td>'.$actions.'</td></tr>'."\n";
		}
		echo "</tbody></table>\n";
	}
	elseif(isset($_GET['read_notification']) and is_numeric($_GET['read_notification']))
	{
		$found = null;
		foreach ((array)$notifications as $n)
			if($n['notification_id'] == $_GET['read_notification']) { $found = $n; break; }
		if($found === null) { echo '<p>Notification not found.</p><p><a href="?m=notifications&p=my_notifications">&lt;&lt; All notifications</a></p>'; return; }
		$subject = preg_replace('/^(Blue|Yellow|Red|Green):\\s*/i', '', (string)$found['subject']);
		echo '<h2>'.htmlspecialchars($subject).'</h2><p><small>'.htmlspecialchars((string)$found['timestamp']).'</small></p>'.
			 '<div id="notification_message">'.$found['message']."</div>\n".
			 '<p><a href="?m=notifications&p=my_notifications">&lt;&lt; All notifications</a></p>'."\n";
		if($found['status'] == "0")
			set_notification_readed($found['notification_id']);
	}
	else
	{
		foreach ((array)$notifications as $key => $notification)
			if($notification['status'] == "1")
				unset($notifications[$key]);
		sort($notifications);
		header('Content-Type: application/json');
		echo json_encode($notifications);
	}
}
?>

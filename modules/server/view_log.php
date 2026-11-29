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

require_once('includes/lib_remote.php');
require_once(__DIR__ . '/agent_helpers.php');
function exec_module() {

    global $view;
    global $db;
	echo "<h2>". get_lang("view_log") ."</h2>";
	$rhost_id = (int)@$_REQUEST['rhost_id'];
	$which = (isset($_GET['which']) && $_GET['which'] === 'update') ? 'update' : 'agent';
    $remote_server = $db->getRemoteServer($rhost_id);
	if (!$remote_server)
	{
		print_failure( get_lang("not_found") );
		return;
	}
	$remote = new RemoteLibrary($remote_server['agent_ip'], $remote_server['agent_port'], $remote_server['encryption_key'], $remote_server['timeout'] );
	$base = "?m=server&amp;p=log&amp;rhost_id=" . $rhost_id;
	echo "<p><a href='$base'>Agent log</a> | <a href='$base&amp;which=update'>Update log</a> | <a href='$base&amp;which=$which'>Refresh</a></p>";

	// The log is shown read-only: it used to be an editable box, and saving a shortened view would have cut the log down.
	$found = '';
	$data = '';
	foreach (agent_log_files($which) as $path)
	{
		$text = '';
		$rc = $remote->remote_readfile($path, $text);
		if ($rc === -1)
		{
			print_failure( get_lang("agent_offline") );
			return;
		}
		if ($rc === 0 || $rc === -2)
			continue;
		if (trim((string)$text) !== '')
		{
			$found = $path;
			$data = $text;
			break;
		}
	}
	if ($found === '')
	{
		echo "<p>This agent has not written a log file the panel can read (looked for " . htmlspecialchars(implode(', ', agent_log_files($which))) . "). The Windows agent does not keep one.</p>";
	}
	else
	{
		$tail = agent_log_tail($data, 300);
		echo "<p>" . htmlspecialchars(ltrim($found, './')) . ": the last " . (int)$tail['shown'] . " of " . (int)$tail['total'] . " lines.</p>";
		echo "<pre class='log' style='white-space:pre-wrap;overflow-x:auto;'>" . htmlspecialchars($tail['text']) . "</pre>";
	}
	echo create_back_button($_GET['m']);
}
?>

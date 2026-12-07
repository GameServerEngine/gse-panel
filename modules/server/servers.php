<script type="text/javascript" src="js/modules/server.js"></script>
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

require_once('modules/server/agent_helpers.php');
function exec_module() {

	global $view;
	global $db;
	if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
	if (empty($_SESSION['server_stats_csrf'])) $_SESSION['server_stats_csrf'] = bin2hex(random_bytes(16));
	$statsToken = (string)$_SESSION['server_stats_csrf'];
	if (isset($_POST['stats_action'])) {
		$given = isset($_POST['server_stats_csrf']) ? (string)$_POST['server_stats_csrf'] : '';
		if (!hash_equals($statsToken, $given)) {
			print_failure('Invalid security token. Reload the page and try again.');
		} else {
			$value = $_POST['stats_action'] === 'all_on' ? 1 : ($_POST['stats_action'] === 'all_off' ? 0 : null);
			if ($value === null && isset($_POST['remote_server_id'])) $value = isset($_POST['stats_enabled']) ? 1 : 0;
			if ($value !== null) {
				if (isset($_POST['remote_server_id'])) {
					$db->query('UPDATE DB_PREFIXremote_servers SET stats_enabled = ' . (int)$value . ' WHERE remote_server_id = ' . (int)$_POST['remote_server_id']);
				} else {
					$db->query('UPDATE DB_PREFIXremote_servers SET stats_enabled = ' . (int)$value);
				}
			}
		}
	}

	echo "<h2>". get_lang("add_new_remote_host") ."</h2>";
	echo "<p>". get_lang("note_remote_host") ."</p>";
	echo "<p><a href='?m=server&amp;p=deploy'>[Add a Linux server automatically over SSH]</a> (or fill in the manual form below)</p>";
	echo "<p><a href='?m=server&amp;p=port_blocks'>[". get_lang("port_blocks") ."]</a></p>";

	require_once("includes/form_table_class.php");

	$ft = new FormTable();
	$ft->start_form("?m=server&amp;p=add");
	$ft->start_table();
	$ft->add_field('string','remote_host',"");
	$ft->add_field('string','remote_host_port',"12679");
	$ft->add_field('string','remote_host_name',"");
	$ft->add_field('string','remote_host_ftp_ip',"");
	$ft->add_field('string','remote_host_ftp_port',"21");
	$ft->add_field('string','remote_encryption_key',"");
	$ft->add_field('string','remote_host_user_name',"gameserver");
	$ft->add_field('string','timeout',"5");
	$ft->add_field('on_off','use_nat',"0");
	$ft->add_field('string','display_public_ip',"");
	$ft->end_table();
	require_once(dirname(__DIR__) . '/billing/includes/hardware_class.php');
	echo '<p>Hardware class: <select name="hardware_class">' . hardware_class_options(null) . '</select> A high end, B mid range, C low-end VPS, D bottom line. You decide; it controls which games are offered here.</p>';
	$ft->add_button('submit','add_remote_host', get_lang("add_remote_host") );
	$ft->end_form();

	$servers = $db->getRemoteServers();

	if ( $servers === FALSE )
		return;

	$tr = 0;

	agent_ensure_snapshot_table($db);
	agent_refresh_one_stale_snapshot($db, $servers, 300);

	?>
	<p><form method='post' style='display:inline'><input type='hidden' name='server_stats_csrf' value='<?php echo htmlspecialchars($statsToken); ?>'><button name='stats_action' value='all_on'>Stats: all on</button></form> <form method='post' style='display:inline'><input type='hidden' name='server_stats_csrf' value='<?php echo htmlspecialchars($statsToken); ?>'><button name='stats_action' value='all_off'>Stats: all off</button></form> <a href='?m=status_history&amp;p=game'>Game resource stats</a></p>
	<table id="servermonitor" class="tablesorter remote">
		<thead>
		<tr>
			<th colspan="8" class="header sorter-false"><?php print_lang('configured_remote_hosts'); ?></th>
		</tr>
		<tr>
			<th>ID</th>
			<th>Agent</th>
			<th>Address</th>
			<th>Status</th>
			<th>OS / Version</th>
			<th>Game Servers</th>
			<th>Stats</th>
			<th>Resources</th>
			<th>Actions</th>
		</tr>
		</thead>
		<tbody> <?php
	foreach ((array)$servers as $server_row)
	{
		$remote = agent_build_remote($server_row);
		$host_stat = $remote->status_chk();
		$snapshot = agent_get_snapshot($db, $server_row['remote_server_id']);
		$home_count = agent_count_homes($db, $server_row['remote_server_id']);
		$os = agent_snapshot_field($snapshot, 'os', '');
		if ($os === '' || strtolower((string)$os) === 'unknown') {
			$os = (string)($server_row['server_os'] ?? '');
		}
		$version = agent_snapshot_field($snapshot, 'agent_version', '');
		$cpu_percent = agent_snapshot_field($snapshot, 'cpu_percent', '');
		$ram_percent = agent_snapshot_field($snapshot, 'ram_percent', '');
		$disk_percent = agent_snapshot_field($snapshot, 'disk_percent', '');
		$load_average = agent_snapshot_field($snapshot, 'load_average', '');
		$buttons = "<div class='agent-actions'>\n<button type='button' onclick=\"location.href='?m=server&amp;p=agent_interface&amp;rhost_id=".$server_row['remote_server_id']."'\">Manage Agent</button>\n".
					"<a href='?m=server&amp;p=edit&amp;rhost_id=".$server_row['remote_server_id']."&amp;edit'>". get_lang("edit") ."</a>\n".
					"<a href='?m=server&amp;p=edit&amp;rhost_id=".$server_row['remote_server_id']."&amp;delete'>". get_lang("delete") ."</a>\n".
					"<a href='?m=status_history&amp;p=chart&amp;rhost_id=".(int)$server_row['remote_server_id']."&amp;range=24h'>Charts</a>\n".
					"<a href='?m=server&amp;p=log&amp;rhost_id=".$server_row['remote_server_id']."'>". get_lang("view_log") ."</a>\n".
					"<a href='?m=server&amp;p=restart&amp;rhost_id=".$server_row['remote_server_id']."'>". get_lang("restart") ."</a>\n".
					"<a href='?m=server&amp;p=reboot&amp;rhost_id=".$server_row['remote_server_id']."'>". get_lang("reboot") ."</a>\n</div>";

		// Each figure opens its chart (the history of that resource, with the placement limit drawn on it).
		$chart_url = "?m=status_history&amp;p=chart&amp;rhost_id=" . (int)$server_row['remote_server_id'] . "&amp;range=24h";
		$resource_text = "<a href='$chart_url#cpu'>CPU: " . (is_numeric($cpu_percent) ? round($cpu_percent, 1) . '%' : 'n/a') . "</a><br />" .
			"<a href='$chart_url#ram'>RAM: " . (is_numeric($ram_percent) ? round($ram_percent, 1) . '%' : 'n/a') . "</a><br />" .
			"<a href='$chart_url#disk'>Disk: " . (is_numeric($disk_percent) ? round($disk_percent, 1) . '%' : 'n/a') . "</a><br />" .
			"<a href='$chart_url#load'>Load: " . ($load_average !== '' ? agent_html($load_average) : 'n/a') . "</a><br />" .
			"Snapshot: " . agent_format_age($snapshot) . "<br />" .
			agent_resource_badges($snapshot);

		echo "<tr class='maintr'>";
		echo "<td>".(int)$server_row['remote_server_id']."</td>";
		echo "<td>".agent_html($server_row['remote_server_name'])."</td>";
		echo "<td>".agent_html($server_row['agent_ip']).":".(int)$server_row['agent_port']."</td>";
		echo "<td>".agent_status_label($host_stat)."</td>";
		echo "<td>".agent_html($os ?: 'unknown')."<br />".agent_html($version ?: 'version unknown')."</td>";
		echo "<td>".(int)$home_count."</td>";
		$statsOn = (int)($server_row['stats_enabled'] ?? 1) === 1;
		echo "<td><form method='post'><input type='hidden' name='server_stats_csrf' value='" . htmlspecialchars($statsToken) . "'><input type='hidden' name='remote_server_id' value='" . (int)$server_row['remote_server_id'] . "'><button name='stats_action' value='toggle'>" . ($statsOn ? 'On' : 'Off') . "</button><input type='hidden' name='stats_enabled' value='" . ($statsOn ? '0' : '1') . "'></form></td>";
		echo "<td>".$resource_text."</td>";
		echo "<td>".$buttons."</td>";
		echo "</tr>";

		$ftp_ip = empty( $server_row['ftp_ip'] ) ? $server_row['agent_ip'] : $server_row['ftp_ip'];
		$agent_user = isset($server_row['user']) && $server_row['user'] !== '' ? $server_row['user'] : (isset($server_row['user']) ? $server_row['user'] : '');
				$remote_user = $agent_user !== '' ? agent_html($agent_user) : 'n/a';
		$ip_list = $db->getRemoteServerIPs($server_row['remote_server_id']);
		if (empty($ip_list)) {
			$ip_text = "<span class='failure'>". get_lang("no_ip_for_remote_host") ."</span>";
		} else {
			$ip_items = array();
			foreach ((array)$ip_list as $ip_row) {
				$ip_items[] = agent_html($ip_row['ip']);
			}
			$ip_text = implode(', ', $ip_items);
		}
		$detail_parts = array(
			"<span><b>". get_lang("agent_ip_port") .":</b> ".agent_html($server_row['agent_ip']).":".(int)$server_row['agent_port']."</span>",
			"<span><b>". get_lang("remote_host_ftp_ip") .":</b> ".agent_html($ftp_ip).":".(int)$server_row['ftp_port']."</span>",
			"<span><b>". get_lang("timeout") .":</b> ".(int)$server_row['timeout']." ". get_lang("seconds") ."</span>",
			"<span><b>". get_lang("encryption_key") .":</b> ".agent_mask_secret($server_row['encryption_key'])."</span>",
			"<span><b>". get_lang("display_public_ip") .":</b> ".checkDisplayPublicIP($server_row['display_public_ip'], $server_row['agent_ip'])."</span>",
			"<span><b>". get_lang("ips") .":</b> ".$ip_text."</span>",
		);
		if ($remote_user !== 'n/a') {
			array_unshift($detail_parts, "<span><b>". get_lang("user") .":</b> ".$remote_user."</span>");
		}
		$data = "<tr class='expand-child'><td></td><td colspan='8'><div class='agent-details'>"
			. implode('', $detail_parts)
			. "<a href='?m=server&amp;p=firewall&amp;rhost_id=".(int)$server_row['remote_server_id']."'>[". get_lang("firewall_settings") ."]</a>"
			. "</div></td></tr>";
		echo $data;
	}
	echo "</tbody>";
	echo "</table>\n";
}

<?php
/*
 *
 * GSP - Game Server Panel (a heavily customized fork of GSP maintained by WDS)
 *
 * User page: Server Content (module: addonsmanager, page: user_addons)
 * ─────────────────────────────────────────────────────────────────────────────
 * Shows the available Server Content categories for a specific game server
 * home.  Each category that has at least one content item configured for the
 * server's game type is displayed as a clickable link that takes the user to
 * the installer (addons_installer.php).
 *
 * Group filtering: non-admin users only see content items assigned to one of
 * their groups, or to the "All groups" (group_id=0 / NULL) bucket.
 *
 */

// Central category map — load so we can iterate all types dynamically.
require_once(dirname(__FILE__) . '/server_content_categories.php');
require_once(dirname(__FILE__) . '/server_content_helpers.php');
require_once("includes/lib_remote.php");
require_once("modules/config_games/server_config_parser.php");

function exec_module() {
	global $db;
	$home_id = $_GET['home_id'];
	$mod_id  = $_GET['mod_id'];
	$ip      = $_GET['ip'];
	$port    = $_GET['port'];
	$user_id = $_SESSION['user_id'];
	// Check if user has some games.
	$isAdmin = $db->isAdmin( $user_id );
	$query_groups = "";
	if($isAdmin)
		$home_info = $db->getGameHome($home_id);
	else
	{
		$home_info = $db->getUserGameHome($user_id,$home_id);
		$groups = $db->getUsersGroups($_SESSION['user_id']);
		if (!is_array($groups)) {
			$groups = [];
		}
		$query_groups .= " AND (";
		foreach ((array)$groups as $group)
			$query_groups .= "group_id=".$group['group_id']." OR ";
		$query_groups .= "group_id=0 OR group_id IS NULL)";
	}
	if ($home_info)
	{
		require_once(dirname(__FILE__) . '/server_content_rsync.php');
		$home_cfg_id = scm_content_cfg_id($db, (int)$home_info['home_cfg_id']);
		scm_ensure_phase2_schema($db);
		$server_bot_os_filter = scm_server_bot_os_filter_sql($home_info);
		if (isset($_POST['scm_manifest_action']) && isset($_POST['manifest_id'])) {
			$server_xml = read_server_config(SERVER_CONFIG_LOCATION . "/" . $home_info['home_cfg_file'], os_for_install_row($home_info));
			$remote = new RemoteLibrary($home_info['agent_ip'], $home_info['agent_port'], $home_info['encryption_key'], $home_info['timeout']);
			$action_message = '';
			if ($server_xml === false) {
				print_failure('Unable to load server XML configuration.');
			}
			elseif (scm_conversion_is_manifest_row($db, (int)$_POST['manifest_id'], (int)$home_id)) {
				if ($_POST['scm_manifest_action'] !== 'uninstall') {
					print_failure('A Total Conversion can only be uninstalled.');
				}
				elseif (scm_conversion_manifest_uninstall($db, $remote, $home_info, (int)$_POST['manifest_id'], $user_id, $action_message)) {
					print_success($action_message);
					$home_info = $db->getUserGameHome($user_id, $home_id);
					$home_cfg_id = scm_content_cfg_id($db, (int)$home_info['home_cfg_id']);
				}
				else {
					print_failure($action_message);
				}
			}
			elseif (scm_server_bot_manifest_action($db, $remote, $home_info, $server_xml, (int)$_POST['manifest_id'], $_POST['scm_manifest_action'], $user_id, $action_message)) {
				print_success($action_message);
			}
			else {
				print_failure($action_message);
			}
		}
		// Content the customer ticked when ordering this server and has not installed yet.
		$ordered_pending = array();
		$ordered_helper = dirname(__DIR__) . '/billing/includes/order_content.php';
		if (is_file($ordered_helper)) {
			require_once($ordered_helper);
			$ordered_pending = order_content_pending_for_home($db, DB_PREFIX, (int)$home_id);
		}
		echo "<h2>Server Content: ".htmlentities($home_info['home_name'])."</h2>\n".
			 "<table class='center' >\n".
			 "<tr>\n";

		// Iterate all registered content types.  Each type that has at least
		// one item for this game generates a link to the installer page.
		// New types added to server_content_categories.php automatically
		// appear here without any further code changes.
		$categories       = get_server_content_categories();   // key => label
		$printed_any_cell = false;

		foreach ((array)$categories as $type_key => $type_label)
		{
			$items = $db->resultQuery(
				"SELECT DISTINCT addon_id, name, game_name " .
				"FROM DB_PREFIXaddons " .
				"NATURAL JOIN DB_PREFIXconfig_homes " .
				"WHERE addon_type='" . $db->realEscapeSingle($type_key) . "' " .
				"AND home_cfg_id=" . (int)$home_cfg_id . $query_groups . $server_bot_os_filter
				);
				$items_qty = is_array($items) ? count((array)$items) : 0;
				if ($items && $items_qty >= 1)
				{
					if ($printed_any_cell)
					echo "</td><td>\n";
					else
						echo "<td>\n";
					$printed_any_cell = true;
					echo "<a href='?m=addonsmanager&amp;p=addons" .
						 "&amp;home_id=" . (int)$home_id .
						 "&amp;mod_id=" . (int)$mod_id .
						 "&amp;addon_type=" . urlencode($type_key) .
						 "&amp;ip=" . htmlspecialchars($ip) .
						 "&amp;port=" . htmlspecialchars($port) . "'>" .
						 htmlspecialchars($type_label) . " (" . $items_qty . ")" .
						 "</a>\n";
				}
			}

		if ($printed_any_cell)
			echo "</td>\n";

		echo "</tr>\n".
			 "</table>\n";
		if ($ordered_pending) {
			$names = array();
			foreach ($ordered_pending as $o) { $names[] = htmlspecialchars($o['name']); }
			echo "<p><b>Ordered with this server, not installed yet:</b> " . implode(', ', $names)
				. ". Open the content type above to install them.</p>\n";
		}
		echo scm_render_installed_content_table($db, $home_info, $home_id, $mod_id, $ip, $port) .
			 "<form action='?m=gamemanager&amp;p=game_monitor&amp;home_id-mod_id-ip-port=$home_id-$mod_id-$ip-$port' method='POST'>\n".
			 "<input type='submit' value='".get_lang('back')."' />\n".
			 "</form>\n".
			 "<br>\n";
	}
	else
		print_failure(get_lang('no_games_servers_available'));
}
?>

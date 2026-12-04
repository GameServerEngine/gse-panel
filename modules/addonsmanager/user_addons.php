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
		echo "<h2>Server Content: ".htmlentities($home_info['home_name'])."</h2>\n";

		// One list of everything available for this game, the same content the order page offers.
		// Each item installs with one button; Server Bot items keep their arguments page.
		$categories = get_server_content_categories();   // key => label
		$avail = $db->resultQuery(
			"SELECT addon_id, name, addon_type, description, install_method FROM DB_PREFIXaddons " .
			"WHERE home_cfg_id=" . (int)$home_cfg_id . " AND addon_type <> 'workshop_item'" .
			$query_groups . $server_bot_os_filter . " ORDER BY addon_type, name"
		);
		$avail = is_array($avail) ? $avail : array();
		$have = array();
		$mrows = $db->resultQuery("SELECT addon_id FROM DB_PREFIXserver_content_manifest WHERE home_id=" . (int)$home_id);
		foreach ((array)$mrows as $mr) { $have[(int)$mr['addon_id']] = true; }
		$base_q = "m=addonsmanager&amp;home_id=" . (int)$home_id . "&amp;mod_id=" . (int)$mod_id .
			"&amp;ip=" . urlencode($ip) . "&amp;port=" . urlencode($port);
		echo "<style>
.scm-list{max-width:900px;margin:0 auto 14px;border:1px solid rgba(255,255,255,.18);border-radius:4px;background:rgba(0,0,0,.18)}
.scm-list-head{display:flex;gap:10px;align-items:center;padding:8px 12px;border-bottom:1px solid rgba(255,255,255,.12)}
.scm-list-head b{text-transform:uppercase;font-size:.8rem;letter-spacing:.04em}
.scm-list-head input{margin-left:auto;padding:3px 8px;min-width:180px}
.scm-scroll{max-height:340px;overflow:auto}
.scm-type{padding:6px 12px;font-size:.75rem;text-transform:uppercase;letter-spacing:.05em;opacity:.7;background:rgba(255,255,255,.05)}
.scm-row{display:flex;gap:12px;align-items:center;padding:8px 12px;border-top:1px solid rgba(255,255,255,.08)}
.scm-row .scm-name{flex:1;min-width:0;font-size:16px}
.scm-row .scm-name small{display:block;font-size:14px;line-height:1.4;opacity:.85;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
.scm-row .scm-state{font-size:.9rem;opacity:.85;white-space:nowrap}
.scm-row a.scm-btn{flex:0 0 104px;box-sizing:border-box;display:block;width:104px;height:36px;line-height:34px;padding:0;text-align:center;border-radius:3px;background:#1e5f99!important;background-image:none!important;border:1px solid #6fb3e8;color:#fff!important;text-decoration:none;font-size:15px;font-weight:600;letter-spacing:.02em;text-shadow:none;box-shadow:none;white-space:nowrap;overflow:hidden}
.scm-row a.scm-btn::before,.scm-row a.scm-btn::after{content:none!important;display:none!important}
.scm-row a.scm-btn:hover{background:#2878bd!important}
</style>";
		if (!$avail) {
			echo "<p class='info'>No server content is offered for this game yet.</p>\n";
		}
		else {
			echo "<div class='scm-list'><div class='scm-list-head'><b>Mods &amp; extras</b><span>" . count($avail) . " available</span>";
			if (count($avail) > 8) {
				echo "<input type='text' id='scmFilter' placeholder='Filter...' oninput=\"var q=this.value.toLowerCase();document.querySelectorAll('.scm-row').forEach(function(r){r.style.display=r.getAttribute('data-n').indexOf(q)<0?'none':'';});\" />";
			}
			echo "</div><div class='scm-scroll'>";
			$last_type = null;
			foreach ($avail as $it) {
				if ($it['addon_type'] !== $last_type) {
					$last_type = $it['addon_type'];
					$lbl = isset($categories[$last_type]) ? $categories[$last_type] : ucfirst(str_replace('_', ' ', $last_type));
					echo "<div class='scm-type'>" . htmlspecialchars($lbl) . "</div>";
				}
				$aid = (int)$it['addon_id'];
				$is_bot = ($it['addon_type'] === 'server_bot' || $it['install_method'] === 'server_bot');
				$link = $is_bot
					? "?{$base_q}&amp;p=addons&amp;addon_type=" . urlencode($it['addon_type'])
					: "?{$base_q}&amp;p=addons&amp;state=start&amp;addon_id={$aid}&amp;update=Install";
				$desc = trim((string)($it['description'] ?? ''));
				echo "<div class='scm-row' data-n='" . htmlspecialchars(strtolower($it['name']), ENT_QUOTES) . "'><div class='scm-name'>" . htmlspecialchars($it['name']) .
					($desc !== '' ? "<small>" . htmlspecialchars($desc) . "</small>" : "") . "</div>";
				if (isset($have[$aid])) {
					echo "<span class='scm-state'>Installed</span>";
				}
				echo "<a class='scm-btn' href='{$link}'>" . ($is_bot ? "Set up" : (isset($have[$aid]) ? "Reinstall" : "Install")) . "</a></div>";
			}
			echo "</div></div>\n";
		}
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

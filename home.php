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

require_once("includes/functions.php");
require_once("includes/helpers.php");
require_once("includes/html_functions.php");
startSession();

// Error reporting level is managed centrally by includes/debug.php,
// which is loaded via includes/config.inc.php. DEBUG_MODE=true enables E_ALL
// with a visual panel; DEBUG_MODE=false suppresses all output (production).

// Path definitions
define("IMAGES", "images/");
define("INCLUDES", "includes/");
define("MODULES", "modules/");

define("CONFIG_FILE","includes/config.inc.php");

require_once CONFIG_FILE;
// Connect to the database server and select database.
$db = createDatabaseConnection($db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix, isset($db_port) ? $db_port : NULL);

// Load languages.
include_once("includes/lang.php");

if (!$db instanceof Database) {
	lang();
	die(get_lang('no_db_connection'));
}

// Logged in user settings - access this global variable where needed
if(hasValue($_SESSION['user_id'])){
	$loggedInUserInfo = $db->getUserById($_SESSION['user_id']);
}

$settings = $db->getSettings();
@$GLOBALS['panel_language'] = $settings['panel_language'];
lang();

// Apply debug level from panel settings (overrides the DEBUG_LEVEL constant)
if (defined('DEBUG_MODE') && DEBUG_MODE && function_exists('apply_debug_level')) {
    apply_debug_level((int)($settings['debug_level'] ?? DEBUG_LEVEL));
}

require_once("includes/view.php");
$view = new View();
$view->setCharset(get_lang('lang_charset'));
$view->setTimeZone($settings['time_zone']);
if(isset($_GET['type']) && $_GET['type'] == 'cleared')
{
	if(isset($_GET['data_type'])){
		heading(true);
		$view->printView(true, $_GET['data_type']);
	}else{
	   heading(true);
	   $view->printView(true);
	}
}
else
{
	home();
	$view->printView();
}

function heading()
{
	global $db,$view,$settings;

	if ( !file_exists(CONFIG_FILE) )
    {
        print_failure(get_lang('failed_to_read_config'));
        $view->refresh("index.php");
        return;
    }
    // Start Output Buffering
    if (!isset($_SESSION['users_login']))
    {
        print_failure(get_lang('invalid_login_information'));
		echo "<p class='note' style='color:red;'>".get_lang('invalid_redirect')."...</p>";
		$view->refresh("index.php", 2);
        return;
    }
    else
    {
        $info = $db->getUserById($_SESSION['user_id']);

        // Use parent expiration date for subusers
		if(!is_null($info['users_parent']) && is_numeric($info['users_parent'])){
			$parentInfo = $db->getUserById($info['users_parent']);
			if(is_array($parentInfo) && array_key_exists("user_expires", (array)$parentInfo) && $parentInfo['user_expires'] != "X"){
				$info['user_expires'] = $parentInfo['user_expires'];
			}
		}

		if($info['user_expires'] != "X")
		{
			list($days,$strd,$hours,$strh,$minutes,$strm) = explode(" ", read_expire($info['user_expires']));

			$minutes2expire = $minutes + intval( $hours * 60 ) + intval( $days * 24 * 60 );

 			if($minutes2expire <= 0)
			{
				echo "<h1>".get_lang('account_expired')."</h1>";
				echo "<p class='note'>".get_lang('contact_admin_to_enable_account')."</p>";
				session_destroy();
				return;
			}
		}

		if( isset($settings['maintenance_mode']) && $settings['maintenance_mode'] == "1" )
		{
			if ($_SESSION['users_role'] == "user")
			{
				echo "<h2>".$settings['maintenance_title']."</h2>";
				echo "<p>".$settings['maintenance_message']."</p>";
				$view->setTitle("GSP: Maintenance.");
				echo "<p class='failure'>".get_lang('logging_out_10')."...</p>";
				$view->refresh("index.php", 10);
				session_destroy();
				return;
			}
		}
		if ( isset($_REQUEST['logout']) )
		{
			session_destroy();
			print_success(get_lang('logout_message'));
			$view->refresh("index.php");
			return;
		}
		include "includes/navig.php";
	}
	if(isset($maintenance))echo $maintenance;
}

function home()
{
    global $db,$view,$settings;
	?>
	%top%
	<?php
	if(isset($_SESSION['user_id']))
	{
		$isAdmin = $db->isAdmin($_SESSION['user_id']);

		if ( $isAdmin )
			$server_homes = $db->getHomesFor('admin', $_SESSION['user_id']);
		else
			$server_homes = $db->getHomesFor('user_and_group', $_SESSION['user_id']);

		if(!empty($server_homes))
		{
			// Game Monitor menu: every game server directly, with its game's icon, sorted by game and name.
			$menu_homes = array();
			foreach ((array)$server_homes as $server_home)
			{
				if(isset($settings['check_expiry_by']) and $settings['check_expiry_by'] == "once_logged_in")
				{
					if($db->check_expire_date($_SESSION['user_id'], $server_home['home_id']))
						continue;
				}
				$menu_homes[] = $server_home;
			}
			usort($menu_homes, function ($x, $y) {
				$c = strcasecmp((string)$x['game_name'], (string)$y['game_name']);
				return $c !== 0 ? $c : strcasecmp((string)$x['home_name'], (string)$y['home_name']);
			});
			$game_homes_list = "<ul id='submenu_0' class='game_homes'>\n";
			$game_homes_list .= "<li><a class='user_menu_link' href='?m=gamemanager&p=game_monitor'>".get_lang('game_monitor_all')."</a></li>\n";
			require_once("modules/config_games/server_config_parser.php");
			$icon_by_cfg = array();
			foreach ($menu_homes as $server_home)
			{
				$cfg_key = $server_home['home_cfg_file'] . '|' . $server_home['mod_key'];
				if (!array_key_exists($cfg_key, $icon_by_cfg))
				{
					$server_xml = read_server_config(SERVER_CONFIG_LOCATION."/".$server_home['home_cfg_file'], os_for_install_row($server_home));
					if ($server_xml === FALSE)
					{
						// Bad XML: leave the server out of the menu; the error is shown to admins below.
						$icon_by_cfg[$cfg_key] = FALSE;
					}
					else
					{
						$mod = $server_home['mod_key'];
						// If query name does not exist use mod key instead.
						if ($server_xml->protocol == "gameq")
							$query_name = $server_xml->gameq_query_name;
						elseif ($server_xml->protocol == "lgsl")
							$query_name = $server_xml->lgsl_query_name;
						elseif ($server_xml->protocol == "teamspeak3")
							$query_name = 'ts3';
						else
							$query_name = $mod;
						$icon_by_cfg[$cfg_key] = get_first_existing_file(array("images/icons/$mod.png",
							"images/icons/$query_name.png",
							"protocol/lgsl/other/icon_unknown.gif"));
					}
				}
				if ($icon_by_cfg[$cfg_key] === FALSE)
					continue;
				$button_name = htmlentities($server_home['home_name'] ?? '', ENT_QUOTES, 'UTF-8');
				if( ! preg_match("/none/i", (string)$server_home['mod_name']) )
					$button_name .= " - ".htmlentities((string)$server_home['mod_name'], ENT_QUOTES, 'UTF-8');
				$game_homes_list .= "<li><a title='".htmlentities($server_home['game_name'].' - '.$server_home['ip'].':'.$server_home['port'], ENT_QUOTES, 'UTF-8').
									"' class='user_menu_link' href='?m=gamemanager&p=game_monitor&home_id-mod_id-ip-port=".
									$server_home['home_id'].'-'.$server_home['mod_id'].'-'.$server_home['ip'].'-'.
									$server_home['port']."'><span data-icon_path='".$icon_by_cfg[$cfg_key]."' data-home_id='".(int)$server_home['home_id']."'>".$button_name."</span></a></li>\n";
			}
			$game_homes_list .= "</ul>\n";
		}
		else
			$game_homes_list = "";

		// Show admin-only warning for any game config XMLs that failed to parse.
		if ($isAdmin) {
			$xml_errors = function_exists('get_xml_errors') ? get_xml_errors() : array();
			if (!empty($xml_errors)) {
				echo "<div class='gsp-xml-error-banner' style='background:#fff3cd;border:1px solid #ffc107;border-radius:4px;padding:10px 14px;margin:10px 0;color:#856404;font-size:0.9em;'>";
				echo "<strong>⚠ One or more game config XML files failed to load and have been skipped:</strong><ul style='margin:6px 0 0 16px;'>";
				foreach ($xml_errors as $xe) {
					echo "<li><code>" . htmlspecialchars(basename($xe['file']), ENT_QUOTES, 'UTF-8') . "</code>: "
						. htmlspecialchars($xe['title'], ENT_QUOTES, 'UTF-8');
					if (!empty($xe['details'])) {
						echo " — <em>" . nl2br(htmlspecialchars($xe['details'], ENT_QUOTES, 'UTF-8')) . "</em>";
					}
					echo "</li>";
				}
				echo "</ul>";
				echo "<p style='margin:6px 0 0;'>Use <a href='?m=config_games'>Game/Mod Config</a> to edit and fix the broken file(s).</p>";
				echo "</div>";
			}
		}
		?>
		<div class="menu-bg">
			<div class="menu">
			<ul>
			<?php
			$menus = $db->getMenusForGroup('user');
			foreach ((array)$menus as $menu)
			{
				$module = $menu['module'];
				// Some pages are opened from links (the dashboard's Open links) and are not listed in the menu: setting hidden_menu_items.
				require_once('includes/menu_hidden.php');
				if ( menu_item_hidden($module, isset($menu['subpage']) ? $menu['subpage'] : '', $settings) )
					continue;
				if ( !empty( $menu['subpage'] ) )
				{
					$subpage = "&amp;p=".$menu['subpage'];
					$button = $menu['subpage'];
					if (isset($_GET['p']) AND $_GET['p'] == $menu['subpage'] ) $menu_link_class = 'user_menu_link_selected'; else $menu_link_class = 'user_menu_link';
				}
				else
				{
					$subpage = "";
					$button = $menu['module'];
					if (isset($_GET['m']) AND $_GET['m'] == $menu['module'] ) $menu_link_class = 'user_menu_link_selected'; else $menu_link_class = 'user_menu_link';
				}
				$button_url = "?m=".$module.$subpage;

				if ( preg_match( '/\\_?\\_/', get_lang("$button") ) )
				{
					$button_name = $menu['menu_name'];
				}
				else
				{
					$button_name = get_lang("$button");
				}

				echo "<li><a class='".$menu_link_class."' href='".$button_url."'><span class='$button'>".$button_name."</span></a>";
				if( $menu['subpage'] == "game_monitor" )
						echo $game_homes_list;
				echo "</li>\n";
			}

			if($isAdmin)
			{
				$data = "";
				$TotalSelected = false;
				$menus = $db->getMenusForGroup('admin');

				foreach ((array)$menus as $key => $row) {
					if ( !empty( $row['subpage'] ) )
						$name[$key]  = $row['subpage'];
					else
						$name[$key]  = $row['module'];

					$translation[$key] = get_lang($name[$key]);
				}
				array_multisort($translation, $name, SORT_DESC, $menus);

				foreach ((array)$menus as $menu)
				{
					$module = $menu['module'];
					if ( !empty( $menu['subpage'] ) )
					{
						$subpage = "&amp;p=".$menu['subpage'];
						$button = $menu['subpage'];
						if (isset($_GET['p']) AND $_GET['p'] == $menu['subpage'] ) $menu_link_class = 'admin_menu_link_selected'; else $menu_link_class = 'admin_menu_link';
					}
					else
					{
						$subpage = "";
						$button = $menu['module'];
						if (isset($_GET['m']) AND $_GET['m'] == $menu['module'] ) $menu_link_class = 'admin_menu_link_selected'; else $menu_link_class = 'admin_menu_link';
					}
					if($menu_link_class == 'admin_menu_link_selected' && isset($_GET['m']) && $_GET['m'] != 'user_admin')
						$TotalSelected = true;
					else if (isset($_GET['m']) && $_GET['m'] == 'user_admin')
						if(!isset($_GET['p']))
							$TotalSelected = true;
						else if($_GET['p'] != 'edit_user')
							$TotalSelected = true;
					$button_url = "?m=".$module.$subpage;

					if ( preg_match( '/\\_?\\_/', get_lang("$button") ) )
					{
						$button_name = $menu['menu_name'];
					}
					else
					{
						$button_name = get_lang("$button");
					}

					$data .= "<li><a class='".$menu_link_class."' href='".$button_url."'><span class='$button'>".$button_name."</span></a></li>\n";
				}
				?>
				<li><a href="?m=administration&amp;p=main"
				<?php
				if ((isset($_GET['m']) AND $_GET['m'] == "administration") || $TotalSelected )
					echo 'class="admin_menu_link_selected"'; else echo 'class="admin_menu_link"';
				?> target="_self" ><span class="administration" ><?php echo get_lang('administration'); ?></span></a>
				<?php
					// Only show the dropdown when the Panel Setting asks for it.
					if (($settings['administration_menu'] ?? 'page') == 'dropdown')
					{
						echo '<ul id="administration" >'.$data.'</ul>';
					}
					?>
			</li>
			<?php
			}
			else
				$isSubUser = $db->isSubUser($_SESSION['user_id']);
				?>
				<?php // The account menu (profile, API, groups, sub-users) is hidden unless the setting show_account_menu is 1; Logout always stays. ?>
				<?php if ( isset($settings['show_account_menu']) && $settings['show_account_menu'] == '1' ) { ?>
				<li>
					<a href="?m=user_admin&amp;p=edit_user&amp;user_id=<?php echo $_SESSION['user_id'] ?>"
					<?php if (isset($_GET['p']) AND $_GET['p'] == "edit_user" ) echo 'class="user_menu_link_selected"'; else echo 'class="user_menu_link"';
					?> target="_self" ><span class="username" ><?php echo $_SESSION['users_login']; ?></span></a>
					<ul>
						<li class="user_dropdown_item"><a href="?m=user_admin&p=edit_user&user_id=<?php echo $_SESSION['user_id'] ?>"><span class="username"><?php print_lang('profile_settings'); ?></span></a></li>
						<li class="user_dropdown_item"><a href="?m=user_admin&p=api_page"><span class="api"><?php print_lang('api_menu'); ?></span></a></li>
					<?php
					// Normal users only!
					if(!$isAdmin && !$isSubUser)
					{
						if($db->isModuleInstalled("subusers")){
					?>
						<li><a href="?m=subusers&p=submanage"><span class="subusers"><?php print_lang('sub_users'); ?></span></a></li>
					<?php
						}
					?>
						<li><a href="?m=user_admin&p=show_groups"><span class="groups"><?php print_lang('show_groups'); ?></span></a></li>
					<?php
					}
					?>
						<li><a href="?logout"><span class="logout">[<?php print_lang('logout'); ?>]</span></a></li>
					</ul>
				</li>
				<?php } else { ?>
				<li><a href="?logout"><span class="logout">[<?php print_lang('logout'); ?>]</span></a></li>
				<?php } ?>
			<?php
			// Custom Tabs
			if( isset($settings['custom_tab']) && $settings['custom_tab'] == "1" && isset($settings['custom_tab_name']) && $settings['custom_tab_name'] != "" )
			{
				echo "<li><a href='$settings[custom_tab_link]' target='$settings[custom_tab_target_blank]'><span class='customtab'>$settings[custom_tab_name]</span></a>";

				if( isset($settings['custom_tab_sub']) && $settings['custom_tab_sub'] == "1" )
				{
					echo '<ul>';
					for($i = 1; $i <= 4; $i++)
					{
						$num = $i == 1 ? "" : $i;
						if( isset($settings["custom_tab_sub_name$num"]) && $settings["custom_tab_sub_name$num"] != "" )
						{
							echo '<li><a href="'.$settings["custom_tab_sub_link$num"].'" target="'.
								 $settings["custom_tab_target_blank"].'" ><span class="customtab">'.$settings["custom_tab_sub_name$num"].'</span></a></li>';
						}
					}
					echo '</ul>';
				}
				echo '</li>';
			}
			?>
			</ul>
			</div>
		</div>
	<?php
	}
	?>
	%topbody%
	<?php
	heading();
	?>
	<div class="clear"></div>
	%botbody%
	%bottom%
<?php
}
?>

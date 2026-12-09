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

/*
 * Settings > Themes: one page for how the panel and the storefront look.
 *  - General: the default theme, the themes users may choose from, the welcome title and the custom menu tab.
 *  - Customize: for one theme at a time, its colours, the logo block (logo file, size, distance from the left edge,
 *    site name) and custom CSS. Each theme keeps its own settings, so switching themes loads what was set for it.
 * The storefront (modules/billing) takes the colours and logo block of the default theme.
 */

function themes_h($value)
{
	return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function exec_module()
{
	require_once('modules/settings/functions.php');
	require_once('includes/form_table_class.php');
	require_once('includes/mail_setup.php');
	require_once('includes/theme_skin.php');
	global $db,$view,$settings;

	$row = (array)$db->getSettings();
	$supported = theme_skin_supported_themes();
	$edit = isset($_REQUEST['edit_theme']) && in_array($_REQUEST['edit_theme'], $supported, true)
		? $_REQUEST['edit_theme'] : theme_skin_default_theme($row);

	if ( isset($_POST['update_settings']) || isset($_POST['save_skin']) || isset($_POST['reset_skin']) )
	{
		if ( !panel_csrf_ok() )
		{
			print_failure('The form expired. Reload the page and try again.');
			return;
		}
		if ( isset($_POST['update_settings']) )
		{
			$default = isset($_POST['theme']) && in_array($_POST['theme'], $supported, true) ? $_POST['theme'] : theme_skin_default_theme($row);
			$available = array_values(array_intersect($supported, (array)($_POST['theme_available'] ?? array())));
			if ( $default !== '' && !in_array($default, $available, true) )
				$available[] = $default;
			$save = array("theme" => $default,
				"theme_available" => implode(',', $available),
				"theme_user_choice" => !empty($_POST['theme_user_choice']) ? '1' : '0',
				"welcome_title" => $_REQUEST['welcome_title'],
				"welcome_title_message" => $_REQUEST['welcome_title_message'],
				"logo_link" => $_REQUEST['logo_link'],
				"custom_tab" => $_REQUEST['custom_tab'],
				"custom_tab_name" => @$_REQUEST['custom_tab_name'],
				"custom_tab_link" => @$_REQUEST['custom_tab_link'],
				"custom_tab_sub" => @$_REQUEST['custom_tab_sub'],
				"custom_tab_sub_name" => @$_REQUEST['custom_tab_sub_name'],
				"custom_tab_sub_link" => @$_REQUEST['custom_tab_sub_link'],
				"custom_tab_sub_name2" => @$_REQUEST['custom_tab_sub_name2'],
				"custom_tab_sub_link2" => @$_REQUEST['custom_tab_sub_link2'],
				"custom_tab_sub_name3" => @$_REQUEST['custom_tab_sub_name3'],
				"custom_tab_sub_link3" => @$_REQUEST['custom_tab_sub_link3'],
				"custom_tab_sub_name4" => @$_REQUEST['custom_tab_sub_name4'],
				"custom_tab_sub_link4" => @$_REQUEST['custom_tab_sub_link4'],
				"custom_tab_target_blank" => @$_REQUEST['custom_tab_target_blank']);
			$db->setSettings($save);
			print_success(get_lang('settings_updated'));
			$view->refresh("?m=settings&p=themes&edit_theme=" . urlencode($edit));
			return;
		}

		$target = isset($_POST['edit_theme']) && in_array($_POST['edit_theme'], $supported, true) ? $_POST['edit_theme'] : '';
		if ( $target === '' )
		{
			print_failure('That theme has no skin settings.');
			return;
		}
		if ( isset($_POST['reset_skin']) )
		{
			theme_skin_reset($target);
			print_success($target . ' is back to its own look.');
		}
		else
		{
			settings_save_panel_logo();
			$colors = array();
			foreach ( array_keys(theme_skin_color_keys()) as $key )
				$colors[$key] = !empty($_POST['skin_default'][$key]) ? '' : (string)($_POST['skin']['colors'][$key] ?? '');
			$brand = (array)($_POST['skin']['brand'] ?? array());
			$brand['show_name'] = !empty($brand['show_name']) ? 1 : 0;
			$brand['wide'] = !empty($brand['wide']) ? 1 : 0;
			if ( theme_skin_save($target, array('colors' => $colors, 'brand' => $brand, 'css' => (string)($_POST['skin']['css'] ?? ''))) === null )
			{
				print_failure('The settings could not be saved.');
				return;
			}
			print_success($target . ' settings saved.');
		}
		$view->refresh("?m=settings&p=themes&edit_theme=" . urlencode($target));
		return;
	}

	echo "<h2>".get_lang('theme_settings')."</h2>";

	$tab_targets = array("_self" => "Self Page",
						 "_blank" => "New Page");

	// --- General -----------------------------------------------------------------------------------------------------
	$available = theme_skin_available_themes($row);
	$default = theme_skin_default_theme($row);
	$default_select = "<select id='theme' name='theme'>";
	$available_boxes = '';
	foreach ( $supported as $name )
	{
		$default_select .= "<option value='" . themes_h($name) . "'" . ($name === $default ? " selected='selected'" : '') . ">" . themes_h($name) . "</option>";
		$available_boxes .= "<label style='display:block;'><input type='checkbox' name='theme_available[]' value='" . themes_h($name) . "'"
			. (in_array($name, $available, true) ? " checked='checked'" : '') . "> " . themes_h($name) . "</label>";
	}
	$default_select .= "</select> <small>The storefront takes its colours and logo block from the default theme.</small>";

	$ft = new FormTable();
	$ft->start_form("?m=settings&p=themes&edit_theme=" . urlencode($edit));
	$ft->add_field_hidden('panel_csrf', panel_csrf_token());
	$ft->start_table();
	$ft->add_custom_field('theme', $default_select);
	$ft->add_custom_field('theme_available', $available_boxes);
	$ft->add_field('on_off','theme_user_choice', theme_skin_user_may_choose($row) ? 1 : 0);
	$ft->add_field('on_off','welcome_title',@$row['welcome_title']);
	$ft->add_field('text','welcome_title_message',@$row['welcome_title_message'], 38);
	$ft->add_field('string','logo_link',@$row['logo_link']);
	$ft->add_field('on_off','custom_tab',@$row['custom_tab']);

	if( isset($row['custom_tab']) && $row['custom_tab'] == "1" )
	{
		$ft->add_field('string','custom_tab_name',@$row['custom_tab_name']);
		$ft->add_field('string','custom_tab_link',@$row['custom_tab_link']);
		$ft->add_field('on_off','custom_tab_sub',@$row['custom_tab_sub']);

		if( isset($row['custom_tab_sub']) && $row['custom_tab_sub'] == "1" )
		{
			$ft->add_field('string','custom_tab_sub_name',@$row['custom_tab_sub_name']);
			$ft->add_field('string','custom_tab_sub_link',@$row['custom_tab_sub_link']);
			$ft->add_field('string','custom_tab_sub_name2',@$row['custom_tab_sub_name2']);
			$ft->add_field('string','custom_tab_sub_link2',@$row['custom_tab_sub_link2']);
			$ft->add_field('string','custom_tab_sub_name3',@$row['custom_tab_sub_name3']);
			$ft->add_field('string','custom_tab_sub_link3',@$row['custom_tab_sub_link3']);
			$ft->add_field('string','custom_tab_sub_name4',@$row['custom_tab_sub_name4']);
			$ft->add_field('string','custom_tab_sub_link4',@$row['custom_tab_sub_link4']);
		}
		$ft->add_custom_field('custom_tab_target_blank',
		 create_drop_box_from_array($tab_targets,"custom_tab_target_blank",@$row['custom_tab_target_blank'],false));
	}

	$ft->end_table();
	$ft->add_button("submit","update_settings",get_lang('update_settings'));
	$ft->end_form();

	// --- Customize one theme -----------------------------------------------------------------------------------------
	if ( $edit === '' )
	{
		echo "<p>No installed theme supports customizing yet.</p>";
		return;
	}
	$manifest = theme_skin_manifest($edit);
	$skin = theme_skin_get($edit, $row);
	$applies = (array)($manifest['applies'] ?? array());
	$samples = (array)($manifest['samples'] ?? array());

	echo "<h2>Customize: " . themes_h($edit) . "</h2>";
	if ( count($supported) > 1 )
	{
		echo "<p>";
		foreach ( $supported as $name )
			echo ($name === $edit ? "<strong>" . themes_h($name) . "</strong>" : "<a href='?m=settings&amp;p=themes&amp;edit_theme=" . urlencode($name) . "'>" . themes_h($name) . "</a>") . " &nbsp; ";
		echo "</p>";
	}
	echo "<p>These settings belong to this theme only. Switching the default theme loads the settings saved for that theme."
		. " Colours marked <em>storefront only</em> are used by the order site, not by this theme's panel pages.</p>";

	echo "<form method='post' enctype='multipart/form-data' action='?m=settings&amp;p=themes&amp;edit_theme=" . urlencode($edit) . "'>";
	echo "<input type='hidden' name='panel_csrf' value='" . themes_h(panel_csrf_token()) . "'>";
	echo "<input type='hidden' name='edit_theme' value='" . themes_h($edit) . "'>";

	echo "<h4>Colours</h4><table class='themes-skin-table'>";
	foreach ( theme_skin_color_keys() as $key => $label )
	{
		$value = $skin['colors'][$key];
		$shown = $value !== '' ? $value : (string)($samples[$key] ?? '#000000');
		$note = in_array($key, $applies, true) ? '' : " <small><em>storefront only</em></small>";
		echo "<tr><td>" . themes_h($label) . $note . "</td><td>"
			. "<input type='color' name='skin[colors][" . $key . "]' value='" . themes_h($shown) . "'"
			. " onchange=\"document.getElementById('skin_default_" . $key . "').checked=false\"> "
			. "<label><input type='checkbox' id='skin_default_" . $key . "' name='skin_default[" . $key . "]' value='1'" . ($value === '' ? " checked='checked'" : '')
			. "> use the theme's own colour</label></td></tr>";
	}
	echo "</table>";

	echo "<h4>Logo block</h4><table class='themes-skin-table'>";
	$logo_preview = is_file('images/logo.png') ? "<img src='images/logo.png?v=" . filemtime('images/logo.png') . "' style='max-height:64px;background:#222;padding:4px;'>" : '';
	echo "<tr><td>Logo (PNG, up to 2 MB)</td><td><input type='file' name='panel_logo' accept='image/png'> " . $logo_preview
		. " <small>One logo for the panel and the storefront.</small></td></tr>";
	echo "<tr><td>Show the site name beside the logo</td><td><input type='checkbox' name='skin[brand][show_name]' value='1'" . ($skin['brand']['show_name'] ? " checked='checked'" : '') . "> "
		. "<small>Turn off when the logo already contains the name. The name is the Panel name from Settings.</small></td></tr>";
	echo "<tr><td>Logo size (%)</td><td><input type='number' name='skin[brand][scale]' min='10' max='300' value='" . (int)$skin['brand']['scale'] . "' style='width:80px;'> "
		. "<small>100 is the normal size (112 px high).</small></td></tr>";
	echo "<tr><td>Distance from the left edge (px)</td><td><input type='number' name='skin[brand][offset]' min='0' max='400' value='" . (int)$skin['brand']['offset'] . "' style='width:80px;'></td></tr>";
	echo "<tr><td>Logo at the page edge</td><td><input type='checkbox' name='skin[brand][wide]' value='1'" . ($skin['brand']['wide'] ? " checked='checked'" : '') . "> "
		. "<small>On: the storefront header runs edge to edge, logo left, menu right. Off: the header stays in its centered column.</small></td></tr>";
	echo "</table>";

	echo "<h4>Custom CSS</h4>";
	echo "<p><small>Added after this theme's own stylesheet on every panel page, so it wins. It is stored with the theme's settings, not in the theme's files, so updates never overwrite it. The storefront does not use it.</small></p>";
	echo "<textarea name='skin[css]' rows='14' style='width:100%;font-family:monospace;' spellcheck='false'>" . themes_h($skin['css']) . "</textarea>";

	echo "<p><button type='submit' name='save_skin' value='1'>Save " . themes_h($edit) . " settings</button> "
		. "<button type='submit' name='reset_skin' value='1' onclick=\"return confirm('Remove every saved setting of this theme and use its own look?');\">Reset this theme</button></p>";
	echo "</form>";
}
?>

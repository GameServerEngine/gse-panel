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
 * Saves an uploaded logo to images/logo.png (the one logo the panel and the storefront show). PNG only, 2 MB max.
 * Leaves the current logo alone when no file was chosen.
 */
function settings_save_panel_logo()
{
	if (!isset($_FILES['panel_logo']) || $_FILES['panel_logo']['error'] === UPLOAD_ERR_NO_FILE) {
		return;
	}
	$file = $_FILES['panel_logo'];
	if ($file['error'] !== UPLOAD_ERR_OK) {
		echo "<div class='error'>Logo not saved: the upload failed.</div>";
		return;
	}
	if ($file['size'] > 2 * 1024 * 1024) {
		echo "<div class='error'>Logo not saved: the file is larger than 2 MB.</div>";
		return;
	}
	$info = @getimagesize($file['tmp_name']);
	if ($info === false || $info[2] !== IMAGETYPE_PNG) {
		echo "<div class='error'>Logo not saved: the file must be a PNG.</div>";
		return;
	}
	if (!move_uploaded_file($file['tmp_name'], 'images/logo.png')) {
		echo "<div class='error'>Logo not saved: images/logo.png could not be written.</div>";
		return;
	}
	echo "<div class='success'>Logo saved.</div>";
}

/// @param $selected What value should be selected.
function get_theme_html_str( $selected, $add_empty = FALSE )
{
    require_once('includes/theme_skin.php');
    $themes = makefilelist("themes/", ".|..|.svn", true, "folders");
    // Only the themes an administrator made available (and have a skin) are offered; the saved choice stays listed.
    $supported = theme_skin_supported_themes();
    if ($supported) {
        global $settings;
        $themes = array_values(array_unique(array_merge(theme_skin_available_themes((array)$settings), $selected !== '' && $selected !== null ? array($selected) : array())));
    }

    $retval = "<select id='theme' name='theme'>";
    if ( empty($selected) )
    {
        $retval .= "<option value='' selected=selected >-</option>";
    }
    foreach ((array)$themes as $theme)
    {
        $retval .= "<option value='$theme'";
        if ( $theme === $selected )
            $retval .= ' selected=selected ';
        $retval .= ">$theme</option>";
    }
    if ( $add_empty )
    {
        $retval .= "<option value='' >-</option>";
    }

    $retval .= "</select>";
    return $retval;
}
?>

<?php
/*
 * Total Conversion game configs.
 *
 * A Total Conversion is a game XML that is a copy of a base game with the changes a mod needs (launch
 * folder, config paths, replace texts).  It is not sold and not offered when adding a server: installing the
 * matching Server Content item moves a server onto it, and uninstalling moves the server back.
 *
 * The XML game_key must be unique, so the link to the base game is the key itself:
 *     <base game key>_mod_<mod folder name on the files server>      e.g.  hldm_mod_actionhalflife
 * Nothing else is needed to recognise one, so no database change is involved.
 */

if (!defined('GSE_CONVERSION_MARKER')) {
	define('GSE_CONVERSION_MARKER', '_mod_');
}

/** True when the game key names a Total Conversion config. */
function gse_is_conversion_game_key($game_key)
{
	$game_key = (string)$game_key;
	$pos = strpos($game_key, GSE_CONVERSION_MARKER);
	return $pos !== false && $pos > 0 && strlen($game_key) > $pos + strlen(GSE_CONVERSION_MARKER);
}

/** The base game key of a Total Conversion key, or '' when the key is an ordinary game. */
function gse_conversion_base_key($game_key)
{
	if (!gse_is_conversion_game_key($game_key)) {
		return '';
	}
	return substr((string)$game_key, 0, strpos((string)$game_key, GSE_CONVERSION_MARKER));
}

/** The Total Conversion key for a base game and a files-server mod folder. */
function gse_conversion_game_key($base_key, $mod_folder)
{
	return (string)$base_key . GSE_CONVERSION_MARKER . (string)$mod_folder;
}

/** SQL condition that leaves Total Conversion configs out.  $column is the game_key column, e.g. "ch.game_key". */
function gse_conversion_sql_exclude($column = 'game_key')
{
	return $column . " NOT LIKE '%\\_mod\\_%'";
}

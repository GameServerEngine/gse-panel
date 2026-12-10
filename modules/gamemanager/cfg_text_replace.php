<?php
require_once(__DIR__ . '/../../includes/game_query_port.php');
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

if (empty($server_home["ip"]))
	$server_home["ip"] = $ip;
if (empty($server_home["port"]))
	$server_home["port"] = $port;

$server_home['ip_port'] = $server_home['ip'] . ':' . $server_home['port'];

$server_home["true"] = "";
$last_param = json_decode($db->getLastParam($server_home["home_id"]), True);
$server_home["max_players"] = isset($cli_param_data['PLAYERS']) ? $cli_param_data['PLAYERS'] : $last_param['players'];
$server_home["webhost_ip"] = $_SERVER['SERVER_ADDR'];
$server_home["incremental"] = $db->incrementalNumByHomeId( $server_home["home_id"], $server_home["mod_cfg_id"], $server_home["remote_server_id"] );
$server_home["map"] = isset($cli_param_data['MAP']) ? $cli_param_data['MAP'] : $last_param['map'];

$path_error = '';
$server_home = with_game_root($server_home, $server_xml, $path_error);
if ($server_home === false) {
	print_failure('Invalid game directory for this server: ' . htmlentities($path_error));
	return;
}

$isWin = preg_match('/CYGWIN/', $remote->what_os());

if(	isset($server_xml->gameq_query_name) )
{
	$server_home["query_port"] = get_query_port($server_xml, $server_home['port']);
}
elseif(	isset($server_xml->lgsl_query_name) )
{
	$get_q_and_s = lgsl_port_conversion((string)$server_xml->lgsl_query_name, $server_home['port'], "", "");
	// The query port the game XML sets (the one on the start command) wins over the LGSL default.
	$server_home["query_port"] = xml_query_port_offset($server_xml) !== null ? get_query_port($server_xml, $server_home['port']) : $get_q_and_s['1'];
}

// Every <reserve_ports> id is also a replace key (<text key="TELNETPORT">), so a config file gets the same
// port the start line gets for %TELNETPORT%. The keys above (port, query_port, ...) are never replaced.
foreach (reserved_port_values($server_xml, $server_home['port']) as $reserved_id => $reserved_port) {
	if (!isset($server_home[$reserved_id])) {
		$server_home[$reserved_id] = $reserved_port;
	}
}

// <text key="db_host|db_port|db_name|db_user|db_pass"> take the server's own linked MySQL database.
$wants_database = false;
foreach ($server_xml->replace_texts->text as $database_text) {
	if (strpos((string)$database_text['key'], 'db_') === 0) {
		$wants_database = true;
	}
}
if ($wants_database) {
	require_once(__DIR__ . '/../../includes/home_database.php');
	foreach (gse_home_database_values($server_home['home_id']) as $database_key => $database_value) {
		// The value goes into a preg_replace replacement text: keep backslashes and dollar signs literal.
		$server_home[$database_key] = str_replace(array('\\', '$'), array('\\\\', '\\$'), $database_value);
	}
}

$replace_texts = $server_xml->replace_texts->text;
$replace_id = 0;
if($replace_texts)
{
	foreach ($replace_texts as $array )
	{
		$param = (string)$array['key'];

		if ($param == 'home_path') {
			$info_param = $server_home['game_root'];
			if ($isWin) {
				$info_param = trim($remote->exec('cygpath -w ' . $server_home['game_root']));
			}
		} else {
			$info_param = $server_home[$param];
		}

		$replacements[$replace_id]['info_param'] = $info_param;

		foreach ((array)$array as $key => $value )
		{
			if ($key == "default")
				$replacements[$replace_id]['default'] = (string)$value;
			if ($key == "var")
				$replacements[$replace_id]['var'] = (string)$value;
			if ($key == "filepath")
				$replacements[$replace_id]['filepath'] = (string)$value;
			if ($key == "options")
				$replacements[$replace_id]['options'] = (string)$value;
			if ($key == "occurrence")
				$replacements[$replace_id]['occurrence'] = (string)$value;
		}
		$replace_id++;
	}
}

$custom_fields = (array)json_decode($db->getCustomFields($server_home["home_id"]), True);
$fields = $server_xml->custom_fields->field;
if($fields && !empty($custom_fields))
{
	foreach ($fields as $array )
	{
		foreach ((array)$array as $key => $value )
		{
			if ($key == "default_value")
			{
				if (array_key_exists((string)$array['key'], $custom_fields))
					$replacements[$replace_id]['info_param'] = strip_real_escape_string((string)$custom_fields[(string)$array['key']]);
				else
					$replacements[$replace_id]['info_param'] = (string)$value;
			}
			if ($key == "default")
				$replacements[$replace_id]['default'] = (string)$value;
			if ($key == "var")
				$replacements[$replace_id]['var'] = (string)$value;
			if ($key == "filepath")
				$replacements[$replace_id]['filepath'] = (string)$value;
			if ($key == "options")
				$replacements[$replace_id]['options'] = (string)$value;
			if ($key == "occurrence")
				$replacements[$replace_id]['occurrence'] = (string)$value;
		}
		$replace_id++;
	}
}

foreach ((array)$replacements as $key => $replacement)
{
	$filepath = $replacement['filepath'];
	$file_replacements[$filepath][$key] = $replacement;
}

/* echo "<xmp>";
print_r($file_replacements);
echo "</xmp>"; */

require_once('includes/lib_remote.php');
$remote = new RemoteLibrary($server_home['agent_ip'], $server_home['agent_port'], $server_home['encryption_key'], $server_home['timeout']);

foreach ((array)$file_replacements as $filepath => $replacements)
{
	$file_path = clean_path($server_home['game_root'] . "/" . $filepath);
	$file_info =  $remote->remote_readfile($file_path,$file_content);

	if ( $file_info === 0 )
	{
		$remote->exec( "touch ".escapeshellarg($file_path) );
		$file_info = "";
	}

	foreach ((array)$replacements as $replacement)
	{
		$info_param = $replacement['info_param'];
		$default = $replacement['default'];
		$var = $replacement['var'];
		$options = $replacement['options'];
		$occurrence = !isset($replacement['occurrence']) || empty($replacement['occurrence']) || !is_numeric($replacement['occurrence']) || $replacement['occurrence'] < 1 ? false : $replacement['occurrence'];

		if( !in_array( $options, array("tags","tagValueByName","sc","sqc") ) )
		{
			$match_found = preg_match("/$default/m", $file_content);
			if($var == "")
			{
				$preg_info_param = preg_quote($info_param, "/");
				if ($options == "s")//separated
					$match_info_param = preg_match("/^\s$preg_info_param/m", $file_content);
				elseif ($options == "q")//quoted
					$match_info_param = preg_match("/^\"$preg_info_param\"/m", $file_content);
				elseif ($options == "sq")//separated & quoted
					$match_info_param = preg_match("/^\s\"$preg_info_param\"/m", $file_content);
				elseif ($options == "")
					$match_info_param = preg_match("/^$preg_info_param/m", $file_content);

				if($match_info_param == 1)
					continue;
			}
		}
		else
			$match_found = 1;

		if(!$match_found or $match_found === 0)
		{
			if ($options == "s")//separated
				$file_content .= "\n$var $info_param";
			elseif ($options == "q")//quoted
				$file_content .= "\n$var\"" . str_replace('"', '\"', $info_param) . "\"";
			elseif ($options == "sq")//separated & quoted
				$file_content .= "\n$var \"" . str_replace('"', '\"', $info_param) . "\"";
			elseif ($options == "key-regex")
			{
				// The var is built from the regex capture groups (${1}, $2...). With no match there is
				// nothing to fill them from, so appending it would write the raw ${n} text into the file.
				if (!preg_match('/\$\{?\d/', $var))
				{
					$var = str_replace("%key%", $info_param, $var);
					$file_content .= "\n$var";
				}
			}
			elseif ($options == "")
				$file_content .= "\n$var$info_param";
		}
		else
		{
			if ($options == "tags"){
				if($occurrence !== false){
					$file_content = preg_replace_nth("/(<$default$var>)(.*)(<\/$default>)/m", '${1}'.$info_param.'${3}', $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/(<$default$var>)(.*)(<\/$default>)/m", '${1}'.$info_param.'${3}', $file_content, 1);
				}
			}
			elseif ($options == "tagValueByName"){
				if($occurrence !== false){
					$file_content = preg_replace_nth('/('.$default.'.*name="'.$var.'".*value=)("[^"]*")/m', '${1}"' . str_replace('"', '\"', $info_param) . '"', $file_content, $occurrence);
				}else{
					$file_content = preg_replace('/('.$default.'.*name="'.$var.'".*value=)("[^"]*")/m', '${1}"' . str_replace('"', '\"', $info_param) . '"', $file_content, 1);
				}
			}
			elseif($options == "s"){//separated
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var $info_param", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var $info_param", $file_content, 1);
				}
			}
			elseif ($options == "q"){//quoted
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var\"" . str_replace('"', '\"', $info_param) . "\"", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var\"" . str_replace('"', '\"', $info_param) . "\"", $file_content, 1);
				}
			}
			elseif ($options == "sq"){//separated & quoted
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var \"" . str_replace('"','\"',$info_param) . "\"", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var \"" . str_replace('"','\"',$info_param) . "\"", $file_content, 1);
				}
			}
			elseif ($options == "sc"){//separated & ending with a comma (used in JC2MP Example)
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var $info_param,", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var $info_param,", $file_content, 1);
				}
			}
			elseif ($options == "sqc"){//separated & quoted & ending with a comma
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var \"" . str_replace('"', '\"', $info_param) . "\",", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var \"" . str_replace('"', '\"', $info_param) . "\",", $file_content, 1);
				}
			}
			elseif ($options == "key-regex")//replace %key% in <var> and use a regular expression
			{
				$var = str_replace("%key%", $info_param, $var);
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var", $file_content, 1);
				}
			}
			else{
				if($occurrence !== false){
					$file_content = preg_replace_nth("/$default/m", "$var$info_param", $file_content, $occurrence);
				}else{
					$file_content = preg_replace("/$default/m", "$var$info_param", $file_content, 1);
				}
			}
		}

	}
	//echo "<xmp>".$file_content."</xmp>";
	$write_result = $remote->remote_writefile($file_path, $file_content);
	if (isset($GLOBALS['replace_text_results']) && is_array($GLOBALS['replace_text_results'])) {
		$GLOBALS['replace_text_results'][] = array(
			'file' => $file_path,
			'replacements' => count((array)$replacements),
			'write_result' => $write_result,
		);
	}
}
?>

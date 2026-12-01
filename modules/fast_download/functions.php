<?php
function createIndexString( $title, $charset )
{
	return "<html>\n".
		   " <head>\n".
		   "  <title>$title</title>\n".
		   "  <meta http-equiv='Content-Type' content='text/html; charset=$charset' />\n".
		   " </head>\n".
		   " <body>\n".
		   "  <h2>$title</h2>\n".
		   " </body>\n".
		   "</html>";
}

function in_array_match($needle, $haystack) {
	if (!is_array($haystack))
		trigger_error('Argument 2 must be array');
	$needle = "#".preg_quote($needle)."#";
	foreach ((array)$haystack as $value) {
		$match = preg_match($needle, $value);
		if ($match === 1) {
			return true;
		}
	}
	return false;
}

function get_alias_by_home_path($home_path, $aliases) {
	if (!is_array($aliases))
		trigger_error('Argument 2 must be array');
	$home_path = "#".preg_quote($home_path)."#";
	$alias_info = false;
	foreach ((array)$aliases as $alias => $info) {
		if( preg_match($home_path, $info['home']) )
		{
			$alias_info = $aliases[$alias];
			$alias_info['alias'] = $alias;
			break;
		}
	}
	return $alias_info;
}

function clean_string($string)
{
	$string = preg_replace("/[^0-9a-zA-Z_ ]/m", "", $string);
	return str_replace(" ", "_", $string);
}

function get_access_rules($home_cfg_id = "")
{
	global $db;
	if($home_cfg_id == "")
	{
		return $db->resultQuery("SELECT * FROM `".DB_PREFIX."fastdl_access_rules`;");
	}
	else
	{
		$result = $db->resultQuery("SELECT * FROM `".DB_PREFIX."fastdl_access_rules`
									WHERE `home_cfg_id`='".$db->realEscapeSingle($home_cfg_id)."'");
		if($result === FALSE)
		{
			$result = $db->resultQuery("SELECT * FROM `".DB_PREFIX."fastdl_access_rules`
										WHERE `home_cfg_id`='0'");
			if($result === FALSE)
				return array('match_file_extension' => NULL,'match_client_ip', NULL);
		}
		return $result[0];
	}
}

function set_access_rule($home_cfg_id, $match_file_extension, $match_client_ip)
{
	global $db;
	if (!$db->resultQuery("SELECT * FROM `".DB_PREFIX."fastdl_access_rules`
								WHERE `home_cfg_id`='".$db->realEscapeSingle($home_cfg_id)."'"))
	{
		if($match_file_extension == "" and  $match_client_ip == "")
			return TRUE;
		return $db->query("INSERT INTO `".DB_PREFIX."fastdl_access_rules`
						  (`home_cfg_id`,`match_file_extension`,`match_client_ip`)
						  VALUES('" . $db->realEscapeSingle($home_cfg_id) . "','" . $db->realEscapeSingle($match_file_extension) . "','" . $db->realEscapeSingle($match_client_ip) . "');");
	}
	else
	{
		if($match_file_extension == "" and  $match_client_ip == "")
		{
			return $db->query("DELETE FROM `".DB_PREFIX."fastdl_access_rules` WHERE `home_cfg_id`='" . $db->realEscapeSingle($home_cfg_id) . "';");
		}
		else
		{
			return $db->query("UPDATE `".DB_PREFIX."fastdl_access_rules`
							  SET `match_file_extension`='" . $db->realEscapeSingle($match_file_extension) . "',
								  `match_client_ip`='" . $db->realEscapeSingle($match_client_ip) . "'
							  WHERE `home_cfg_id`='" . $db->realEscapeSingle($home_cfg_id) . "';");
		}
	}
}

function del_access_rule($home_cfg_id)
{
	global $db;
	return $db->query("DELETE FROM `".DB_PREFIX."fastdl_access_rules` WHERE `home_cfg_id`='" . $db->realEscapeSingle($home_cfg_id) . "';");
}

function check_access_rules_entries()
{
	$match_file_extension = "";
	$match_client_ip = "";
	$ip_entry_fail = FALSE;
	$extension_entry_fail = FALSE;
	$failures = get_lang("invalid_entries_found").":<br>";
	if($_POST['match_file_extension'] != "")
	{
		$entries = explode(",",$_POST['match_file_extension']);
		$entries = array_unique(array_filter($entries));
		foreach ((array)$entries as $key => $entry)
		{
			$entry = trim($entry);
			if(!preg_match("/^[a-z0-9]+$/i",$entry))
			{
				$failures .= "$entry<br>";
				unset($entries[$key]);
				$extension_entry_fail = TRUE;
			}
			else
			{
				$entries[$key] = $entry;
			}
		}
		$match_file_extension = implode(",",$entries);
	}
	if($_POST['match_client_ip'] != "")
	{
		$entries = explode(",",$_POST['match_client_ip']);
		$entries = array_unique(array_filter($entries));
		foreach ((array)$entries as $key => $entry)
		{
			$entry = trim($entry);
			if( !preg_match('#(^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})/(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})$|'.
							'(^\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})/(\d{1,2})$|'.
							'(^\d{1,3}\.\d{1,3}\.\d{1,3}\.)(\d{1,3})-(\d{1,3})$|'.
							'^[\d\*]{1,3}\.[\d\*]{1,3}\.[\d\*]{1,3}\.[\d\*]{1,3}$#',$entry) )
			{
				$failures .= "$entry<br>";
				unset($entries[$key]);
				$ip_entry_fail = TRUE;
			}
			else
			{
				$entries[$key] = $entry;
			}
		}
		$match_client_ip = implode(",",$entries);
	}
	if($ip_entry_fail or $extension_entry_fail)
		print_failure($failures);
	return array('match_client_ip' => $match_client_ip,
				 'match_file_extension' => $match_file_extension,
				 'ip_entry_fail' => $ip_entry_fail,
				 'extension_entry_fail' => $extension_entry_fail);
}

function get_fastdl_settings($remote_server_id)
{
	global $db;
	if( !is_numeric($remote_server_id) ) return FALSE;
	$result = $db->resultQuery("SELECT `setting`,`value` FROM `".DB_PREFIX."fastdl_settings`
								WHERE `remote_server_id`='".$db->realEscapeSingle($remote_server_id)."'");
	if(!$result) return FALSE;
	$results = array();
	foreach ((array)$result as $row)
	{
		$results[$row['setting']] = $row['value'];
	}
	return $results;

}

function set_fastdl_settings($remote_server_id, $settings)
{
	global $db;
	if( !is_numeric($remote_server_id) ) return FALSE;
	if( !is_array($settings) ) return FALSE;
	foreach ((array)$settings as $s_key => $s_value )
	{
		$query = 'INSERT INTO `'.DB_PREFIX.'fastdl_settings` (`remote_server_id`,`setting`,`value`)
			VALUES(\''.$db->realEscapeSingle($remote_server_id).'\', \''.$db->realEscapeSingle($s_key).'\', \''.$db->realEscapeSingle($s_value).'\') ON DUPLICATE KEY
			UPDATE value=\''.$db->realEscapeSingle($s_value).'\'';
		$db->query($query);
	}
	return TRUE;
}

// Delivery choice for one remote server: "daemon" (default) or "fileserver".
function fastdl_uses_fileserver($settings)
{
	return is_array($settings) and isset($settings['delivery']) and $settings['delivery'] == 'fileserver';
}

// "https://fastdl.example.com/" -> "https://fastdl.example.com/<home_id>/"
function fastdl_download_url($settings, $home_id)
{
	$base = isset($settings['public_base_url']) ? trim($settings['public_base_url']) : '';
	if ($base == '' or !is_numeric($home_id)) return '';
	return rtrim($base, '/') . '/' . intval($home_id) . '/';
}

// "user@host:/var/www/fastdl/" -> "user@host:/var/www/fastdl/<home_id>/"
function fastdl_rsync_target($settings, $home_id)
{
	$base = isset($settings['rsync_base']) ? trim($settings['rsync_base']) : '';
	if ($base == '' or !is_numeric($home_id)) return '';
	return rtrim($base, '/') . '/' . intval($home_id) . '/';
}

// The agent knows three kinds of game: source, gmod, goldsrc. Others return ''.
function fastdl_game_type($game_key, $exe_name)
{
	if (strpos($game_key, 'garrysmod') === 0) return 'gmod';
	if ($exe_name == 'srcds_run' or $exe_name == 'srcds.exe') return 'source';
	if ($exe_name == 'hlds_run' or $exe_name == 'hlds.exe') return 'goldsrc';
	return '';
}

// The two server.cfg lines that tell players where to download from.
function fastdl_cfg_lines($url)
{
	return array('sv_downloadurl "' . $url . '"', 'sv_allowdownload 1');
}

// Returns the config text with any missing fastdl line added at the end.
function fastdl_add_cfg_lines($cfg_text, $url)
{
	$existing = array_map('trim', preg_split('/\r\n|\n/', $cfg_text));
	foreach (fastdl_cfg_lines($url) as $wanted)
	{
		if (in_array($wanted, $existing)) continue;
		if ($cfg_text != '' and substr($cfg_text, -1) != "\n") $cfg_text .= "\n";
		$cfg_text .= $wanted . "\n";
	}
	return $cfg_text;
}
?>

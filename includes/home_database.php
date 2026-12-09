<?php
/**
 * The MySQL database linked to a game server (every game server gets its own), as plain values for
 * replace texts (<text key="db_host">) and for content install scripts (%db_host%).
 * All values are empty when the server has no database.
 */
function gse_home_database_keys()
{
	return array('db_host', 'db_port', 'db_name', 'db_user', 'db_pass');
}

/** Turns a mysql_databases row joined with its mysql_servers row into the values above. */
function gse_home_database_values_from_row($row)
{
	$values = array_fill_keys(gse_home_database_keys(), '');
	if (!is_array($row)) {
		return $values;
	}
	$values['db_host'] = isset($row['mysql_ip']) ? (string)$row['mysql_ip'] : '';
	$values['db_port'] = isset($row['mysql_port']) ? (string)$row['mysql_port'] : '';
	$values['db_name'] = isset($row['db_name']) ? (string)$row['db_name'] : '';
	$values['db_user'] = isset($row['db_user']) ? (string)$row['db_user'] : '';
	$values['db_pass'] = isset($row['db_passwd']) ? (string)$row['db_passwd'] : '';
	return $values;
}

/** The first enabled database of the server. */
function gse_home_database_values($home_id)
{
	global $db_host, $db_user, $db_pass, $db_name, $table_prefix, $db_port;
	require_once('modules/mysql/mysqli_database.php');
	$mod_db = new MySQLModuleDatabase();
	require_once('includes/config.inc.php');
	$mod_db->connect($db_host, $db_user, $db_pass, $db_name, $table_prefix, isset($db_port) ? $db_port : NULL);
	$dbs = $mod_db->getMysqlDBsbyHomeId((int)$home_id);
	if (!is_array($dbs) || empty($dbs)) {
		return gse_home_database_values_from_row(null);
	}
	return gse_home_database_values_from_row($mod_db->getMysqlHomeDBbyId((int)$home_id, $dbs[0]['db_id']));
}

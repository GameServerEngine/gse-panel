<?php
/**
 * Database tables that come with Server Content.
 *
 * When the content's files-server folder has a sql/ folder with an install.list (file names, one per line, in the
 * order to run them), the panel logs in to the MySQL server of the game server's own linked database and runs them,
 * but only while that database is still empty, so a reinstall never touches existing data. Nothing runs on the agent.
 */
require_once __DIR__ . '/../../includes/home_database.php';

/** The sql/ folder next to the content's files, or '' when the url is not a files-server mods/tools folder. */
function scm_database_sql_source($url)
{
	if (!preg_match('#^(rsync://[A-Za-z0-9.-]+/repository/(?:mods|tools)/[A-Za-z0-9][A-Za-z0-9._-]{0,63})/?$#', trim((string)$url), $m)) {
		return '';
	}
	return $m[1] . '/sql/';
}

/** File names from install.list: one per line, no folders going up, blank lines and # comments skipped. */
function scm_database_parse_list($text)
{
	$files = array();
	foreach (preg_split('/\R/', (string)$text) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#' || strpos($line, '..') !== false || $line[0] === '/') {
			continue;
		}
		$files[] = $line;
	}
	return $files;
}

/** Runs a command with the database password in its environment (never on the command line). */
function scm_database_exec(array $command, array $values, $stdin_file, &$output)
{
	$env = array('MYSQL_PWD' => $values['db_pass'], 'PATH' => getenv('PATH') ?: '/usr/bin:/bin');
	$spec = array(0 => $stdin_file === null ? array('pipe', 'r') : array('file', $stdin_file, 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$proc = proc_open($command, $spec, $pipes, null, $env);
	if (!is_resource($proc)) {
		$output = 'The command could not be started.';
		return false;
	}
	if ($stdin_file === null) {
		fclose($pipes[0]);
	}
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$output = trim($out . ' ' . $err);
	return proc_close($proc) === 0;
}

function scm_database_mysql_command(array $values)
{
	return array('mysql', '-h', $values['db_host'], '-P', $values['db_port'], '-u', $values['db_user'], $values['db_name']);
}

/** Returns true when there is nothing to do or the tables were installed (or already there); false with $message otherwise. */
function scm_database_install($home_id, array $addon_info, &$message = '')
{
	$message = '';
	$source = scm_database_sql_source(isset($addon_info['url']) ? $addon_info['url'] : '');
	if ($source === '') {
		return true;
	}
	$list_out = '';
	$tmp = sys_get_temp_dir() . '/gse-sql-' . bin2hex(random_bytes(6));
	if (!@mkdir($tmp, 0700)) {
		$message = 'A temporary folder for the database files could not be created.';
		return false;
	}
	$done = function ($ok) use ($tmp) {
		foreach ((array)glob($tmp . '/*') as $f) { @unlink($f); }
		@rmdir($tmp);
		return $ok;
	};
	// A content folder without sql/ simply has no database part.
	if (!scm_database_exec(array('rsync', '-a', '--include=*.sql', '--include=install.list', '--exclude=*', $source, $tmp . '/'), array('db_pass' => ''), null, $list_out)
		|| !is_file($tmp . '/install.list')) {
		return $done(true);
	}
	$files = scm_database_parse_list(file_get_contents($tmp . '/install.list'));
	$values = gse_home_database_values($home_id);
	if ($values['db_name'] === '' || $values['db_host'] === '') {
		$message = 'This server has no database linked to it, so the content tables could not be installed. Add a database for the server first.';
		return $done(false);
	}
	foreach ($files as $file) {
		if (!is_file($tmp . '/' . $file)) {
			$message = 'The content database file ' . $file . ' is missing on the files server.';
			return $done(false);
		}
	}
	$out = '';
	if (!scm_database_exec(array_merge(scm_database_mysql_command($values), array('-N', '-e', 'SHOW TABLES')), $values, null, $out)) {
		$message = 'The server database could not be reached: ' . $out;
		return $done(false);
	}
	if (trim($out) !== '') {
		return $done(true); // already has tables: leave the data alone
	}
	foreach ($files as $file) {
		if (!scm_database_exec(scm_database_mysql_command($values), $values, $tmp . '/' . $file, $out)) {
			$message = 'Importing ' . $file . ' into the server database failed: ' . $out;
			return $done(false);
		}
	}
	return $done(true);
}

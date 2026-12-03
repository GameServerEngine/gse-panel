<?php
/**
 * Read-only audit of the install and post-install scripts saved in the panel database.
 *
 * Why: the controller runs a saved script before the XML one, so an old saved script that
 * downloads the whole game would run next to the new native installer. This tool only REPORTS.
 * It never writes to the database or to any file, and never changes a script.
 *
 * Sources of scripts:
 *   config_mods.def_precmd, def_postcmd  default for a game mod
 *   game_mods.precmd, postcmd            saved for one home
 *
 * Usage:
 *   php tools/audit_install_hooks.php                       read the live database (read-only transaction)
 *   php tools/audit_install_hooks.php --dump backup.sql     read a SQL dump (INSERT statements)
 *   php tools/audit_install_hooks.php --dump hooks.json     read a JSON dump {"config_mods":[...],"game_mods":[...]}
 *   add --json for machine output, --fail-on-findings to exit 3 when something is found
 * Exit codes: 0 done, 2 the source could not be read, 3 findings with --fail-on-findings.
 *
 * The report names the row and the kinds of finding with the line numbers. It never prints the
 * script text, because scripts can hold passwords.
 */

/** The patterns, each a finding name => regular expression applied per line. */
function hook_audit_patterns()
{
	return array(
		'runs_steamcmd' => '/steamcmd|\+app_update|\bapp_update\b/i',
		'runs_rsync' => '/\brsync\b/i',
		'downloads_files' => '/\b(wget|curl|aria2c)\b|git\s+clone/i',
		'extracts_archive' => '/\b(unzip|unrar|7za?\s+x|gunzip|bunzip2|xz\s+-d)\b|\btar\s+(-\w*\s+)*-?\w*x/i',
		'removes_files' => '/\brm\s+(-\w+\s+)*-\w*[rf]|\bfind\b.*-delete|\brmdir\b/i',
		'overwrites_config' => '/\bcp\s+(?!.*(-\w*n\b|--no-clobber))[^\n]*\.(cfg|ini|conf|json|xml|ya?ml|properties|txt)\b|\b(echo|cat|printf)\b[^\n>]*[^>]>\s*\S+\.(cfg|ini|conf|json|xml|ya?ml|properties|txt)\b/i',
	);
}

/**
 * Findings for one script: array of finding name => list of line numbers. Empty when clean.
 * A "set only if missing" guard on the same line (test -e, [ ! -f, --no-clobber) clears the
 * overwrite finding for that line.
 */
function hook_audit_script($script)
{
	$findings = array();
	foreach (preg_split('/\r\n|\r|\n/', (string)$script) as $index => $line) {
		if (trim($line) === '' || ltrim($line)[0] === '#') {
			continue;
		}
		foreach (hook_audit_patterns() as $name => $pattern) {
			$guarded = $name === 'overwrites_config' && preg_match('/\[\s*!?\s*-[efd]\b|\btest\s+!?\s*-[efd]\b/', $line);
			if (!$guarded && preg_match($pattern, $line)) {
				$findings[$name][] = $index + 1;
			}
		}
	}
	return $findings;
}

/** The script columns of each table. */
function hook_audit_tables()
{
	return array(
		'config_mods' => array('id' => 'mod_cfg_id', 'columns' => array('def_precmd', 'def_postcmd')),
		'game_mods' => array('id' => 'mod_id', 'columns' => array('precmd', 'postcmd')),
	);
}

/**
 * Audits rows (table => list of row arrays). Returns a list of
 * array(table, id, home_id, column, findings).
 */
function hook_audit_rows(array $rows_by_table)
{
	$report = array();
	foreach (hook_audit_tables() as $table => $spec) {
		foreach ((array)($rows_by_table[$table] ?? array()) as $row) {
			foreach ($spec['columns'] as $column) {
				$findings = hook_audit_script(isset($row[$column]) ? $row[$column] : '');
				if ($findings) {
					$report[] = array('table' => $table, 'id' => (string)($row[$spec['id']] ?? ''), 'home_id' => (string)($row['home_id'] ?? ''),
						'column' => $column, 'findings' => $findings);
				}
			}
		}
	}
	return $report;
}

/** Splits the text of one VALUES list "(..),(..)" into rows of PHP values. */
function hook_audit_sql_tuples($text)
{
	$rows = array();
	$row = null;
	$value = '';
	$quoted = false;
	$was_string = false;
	$length = strlen($text);
	for ($i = 0; $i < $length; $i++) {
		$char = $text[$i];
		if ($quoted) {
			if ($char === '\\' && $i + 1 < $length) {
				$map = array('n' => "\n", 'r' => "\r", 't' => "\t", '0' => "\0");
				$next = $text[++$i];
				$value .= $map[$next] ?? $next;
			} elseif ($char === "'" && ($text[$i + 1] ?? '') === "'") {
				$value .= "'";
				$i++;
			} elseif ($char === "'") {
				$quoted = false;
			} else {
				$value .= $char;
			}
		} elseif ($char === "'") {
			$quoted = true;
			$was_string = true;
		} elseif ($row !== null && ($char === ',' || $char === ')')) {
			$row[] = $was_string ? $value : (strtoupper(trim($value)) === 'NULL' ? null : trim($value));
			$value = '';
			$was_string = false;
			if ($char === ')') {
				$rows[] = $row;
				$row = null;
			}
		} elseif ($char === '(' && $row === null) {
			$row = array();
		} elseif ($row !== null) {
			$value .= $char;
		}
	}
	return $rows;
}

/** Reads the INSERT statements of the audited tables from SQL dump text. */
function hook_audit_read_sql($sql)
{
	$tables = array();
	$pattern = '/INSERT\s+(?:IGNORE\s+)?INTO\s+`?(?:\w+?)?(config_mods|game_mods)`?\s*\(([^)]*)\)\s*VALUES\s*(.*?);\s*(?:\r?\n|$)/is';
	preg_match_all($pattern, $sql, $inserts, PREG_SET_ORDER);
	foreach ($inserts as $insert) {
		$columns = array_map(function ($name) { return trim($name, " `"); }, explode(',', $insert[2]));
		foreach (hook_audit_sql_tuples($insert[3]) as $values) {
			if (count($values) === count($columns)) {
				$tables[$insert[1]][] = array_combine($columns, $values);
			}
		}
	}
	return $tables;
}

/** Loads a dump file (.json or SQL). Returns table => rows, or throws RuntimeException. */
function hook_audit_read_dump($path)
{
	$content = is_readable($path) ? file_get_contents($path) : false;
	if ($content === false) {
		throw new RuntimeException('The dump file could not be read.');
	}
	if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'json') {
		$data = json_decode($content, true);
		if (!is_array($data)) {
			throw new RuntimeException('The JSON dump is not valid.');
		}
		return $data;
	}
	return hook_audit_read_sql($content);
}

/** Reads the two tables from the live database inside a read-only transaction. */
function hook_audit_read_database()
{
	$config = dirname(__DIR__) . '/includes/config.inc.php';
	if (!is_file($config)) {
		throw new RuntimeException('No panel configuration here. Use --dump <file>.');
	}
	require $config;
	mysqli_report(MYSQLI_REPORT_OFF);
	$db = new mysqli($db_host, $db_user, $db_pass, $db_name, (int)($db_port ?? 3306));
	if ($db->connect_errno) {
		throw new RuntimeException('The panel database connection failed.');
	}
	$db->query('SET TRANSACTION READ ONLY');
	$db->begin_transaction();
	$prefix = preg_replace('/[^A-Za-z0-9_]/', '', (string)($table_prefix ?? ''));
	$tables = array();
	foreach (array('config_mods' => 'mod_cfg_id, def_precmd, def_postcmd', 'game_mods' => 'mod_id, home_id, precmd, postcmd') as $table => $columns) {
		$result = $db->query("SELECT {$columns} FROM `{$prefix}{$table}`");
		$tables[$table] = $result ? $result->fetch_all(MYSQLI_ASSOC) : array();
	}
	$db->rollback();
	return $tables;
}

/** Plain text report. */
function hook_audit_format(array $report)
{
	if (!$report) {
		return "No saved install script has a finding.\n";
	}
	$lines = array();
	foreach ($report as $item) {
		$parts = array();
		foreach ($item['findings'] as $name => $numbers) {
			$parts[] = $name . ' (line ' . implode(', ', $numbers) . ')';
		}
		$where = $item['table'] . ' ' . $item['id'] . ($item['home_id'] !== '' ? ' home ' . $item['home_id'] : '') . ' ' . $item['column'];
		$lines[] = $where . ': ' . implode('; ', $parts);
	}
	return implode("\n", $lines) . "\n" . count($report) . " saved script(s) need review. Nothing was changed.\n";
}

function hook_audit_main(array $argv)
{
	$dump = '';
	$json = in_array('--json', $argv, true);
	$index = array_search('--dump', $argv, true);
	if ($index !== false) {
		$dump = (string)($argv[$index + 1] ?? '');
	}
	try {
		$rows = $dump !== '' ? hook_audit_read_dump($dump) : hook_audit_read_database();
	} catch (RuntimeException $e) {
		fwrite(STDERR, $e->getMessage() . "\n");
		return 2;
	}
	$report = hook_audit_rows($rows);
	echo $json ? json_encode($report, JSON_PRETTY_PRINT) . "\n" : hook_audit_format($report);
	return ($report && in_array('--fail-on-findings', $argv, true)) ? 3 : 0;
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
	exit(hook_audit_main($argv));
}

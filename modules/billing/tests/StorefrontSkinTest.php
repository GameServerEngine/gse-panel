<?php
// Run: php modules/billing/tests/StorefrontSkinTest.php
// The storefront header must read the saved skin (show_name off) on every page, whether the page loads
// bootstrap.php (DB settings are globals) or only billing_bootstrap.php (they are not).
chdir(dirname(__DIR__, 3));
require_once 'includes/theme_skin.php';

$fail = 0;
function sk_check($ok, $label) { global $fail; echo ($ok ? "ok   " : "FAIL ") . $label . "\n"; if (!$ok) $fail++; }

// 1. Config resolution from the file alone (billing_bootstrap.php style: no globals).
$tmp = tempnam(sys_get_temp_dir(), 'cfg');
file_put_contents($tmp, "<?php\n\$db_host=\"127.0.0.1\";\n\$db_user = 'u\\'x';\n\$db_pass=\"p\\\"w\";\n\$db_name=\"gse\";\n\$table_prefix=\"ogp_\";\n");
foreach (array('db_host', 'db_user', 'db_pass', 'db_name', 'db_port', 'table_prefix') as $v) { unset($GLOBALS[$v]); }
$cfg = theme_skin_db_config($tmp);
sk_check($cfg['db_host'] === '127.0.0.1' && $cfg['db_name'] === 'gse' && $cfg['table_prefix'] === 'ogp_', 'file only: host, name and prefix are read');
sk_check($cfg['db_user'] === "u'x" && $cfg['db_pass'] === 'p"w', 'file only: escaped quotes are read');
// 2. Page globals (bootstrap.php style) win over the file.
$GLOBALS['table_prefix'] = 'zz_';
sk_check(theme_skin_db_config($tmp)['table_prefix'] === 'zz_', 'page globals take priority over the file');
unset($GLOBALS['table_prefix']);
sk_check(theme_skin_table() === 'theme_skins' || strpos(theme_skin_table(), 'theme_skins') !== false, 'table name keeps theme_skins suffix');
unlink($tmp);

// 3. A failed lookup is not cached: with no DB the row is null, then a DB that appears is used.
sk_check(theme_skin_row('SimpleBootstrap') === null, 'no database: no saved row');
$GLOBALS['billing_db'] = new class extends mysqli { public function __construct() {} };
sk_check(theme_skin_connection() instanceof mysqli, 'a page connection is reused');
unset($GLOBALS['billing_db']);

// 4. Header name hidden when show_name is off (real database when one can be started).
$mysqld = trim((string)shell_exec('command -v mariadbd || command -v mysqld'));
if ($mysqld === '') {
	echo "skip database part (no mariadbd)\n";
} else {
	$dir = sys_get_temp_dir() . '/gse-skin-' . getmypid();
	$sock = $dir . '/s.sock';
	mkdir($dir);
	shell_exec('mariadb-install-db --no-defaults --datadir=' . escapeshellarg($dir . '/d') . ' --auth-root-authentication-method=normal >/dev/null 2>&1 || mysql_install_db --no-defaults --datadir=' . escapeshellarg($dir . '/d') . ' >/dev/null 2>&1');
	$proc = proc_open(array($mysqld, '--no-defaults', '--datadir=' . $dir . '/d', '--socket=' . $sock, '--port=33991', '--bind-address=127.0.0.1', '--skip-grant-tables=0'), array(array('file', '/dev/null', 'r'), array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')), $pipes);
	$db = null;
	for ($i = 0; $i < 40 && !$db; $i++) { usleep(500000); $db = @mysqli_connect('127.0.0.1', 'root', '', '', 33991); }
	if (!$db) {
		echo "skip database part (server did not start)\n";
	} else {
		mysqli_query($db, 'CREATE DATABASE gse');
		mysqli_select_db($db, 'gse');
		file_put_contents($dir . '/config.inc.php', "<?php\n\$db_host=\"127.0.0.1\";\n\$db_user=\"root\";\n\$db_pass=\"\";\n\$db_name=\"gse\";\n\$db_port=\"33991\";\n\$table_prefix=\"ogp_\";\n");
		mysqli_query($db, "CREATE TABLE ogp_theme_skins (theme varchar(63) NOT NULL, skin mediumtext NOT NULL, updated int NOT NULL DEFAULT 0, PRIMARY KEY (theme))");
		mysqli_query($db, "INSERT INTO ogp_theme_skins VALUES ('SimpleBootstrap', '" . json_encode(array('brand' => array('show_name' => 0))) . "', 1)");
		// Resolve through the file only (no globals), as billing_bootstrap.php pages do.
		$cfgFile = $dir . '/config.inc.php';
		$cfg = theme_skin_db_config($cfgFile);
		sk_check($cfg['db_port'] === '33991' && $cfg['table_prefix'] === 'ogp_', 'scratch config is read');
		$GLOBALS['db_host'] = $cfg['db_host']; $GLOBALS['db_user'] = $cfg['db_user']; $GLOBALS['db_pass'] = $cfg['db_pass'];
		$GLOBALS['db_name'] = $cfg['db_name']; $GLOBALS['db_port'] = $cfg['db_port'];
		// bootstrap.php style: prefix global set; billing_bootstrap.php style would read it from includes/config.inc.php.
		$GLOBALS['table_prefix'] = 'ogp_';
		$skin = theme_skin_row('SimpleBootstrap');
		sk_check($skin !== null && $skin['brand']['show_name'] === 0, 'saved show_name = 0 is read');
		require_once 'modules/billing/includes/brand.php';
		$GLOBALS['billing_website_preview_settings'] = billing_website_defaults();
		$GLOBALS['billing_website_preview_settings']['general']['site_name'] = 'My Site';
		sk_check(billing_header_site_name() === '' , 'header site name is empty while show_name is off');
		theme_skin_save('SimpleBootstrap', array('brand' => array('show_name' => 1)));
		sk_check(billing_header_site_name() === 'My Site', 'header site name returns once show_name is on');
	}
	if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
	shell_exec('rm -rf ' . escapeshellarg($dir));
}

echo $fail ? "\n$fail failed\n" : "\nall passed\n";
exit($fail ? 1 : 0);

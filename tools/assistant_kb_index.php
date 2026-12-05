#!/usr/bin/env php
<?php
/*
 * Builds or refreshes the AI Assist knowledge index (embeddings of game facts, product facts, docs/kb pages)
 * with the local Ollama. Only changed chunks are embedded; --force embeds all of them again.
 *
 * Usage: php tools/assistant_kb_index.php [--force] [--base /path/to/panel]
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this from the command line.\n");
    exit(1);
}

$force = in_array('--force', $argv, true);
$base_dir = dirname(__DIR__);
$base_index = array_search('--base', $argv, true);
if ($base_index !== false && isset($argv[$base_index + 1])) {
    $base_dir = realpath($argv[$base_index + 1]) ?: $argv[$base_index + 1];
}
if (!is_file($base_dir . '/includes/config.inc.php')) {
    fwrite(STDERR, "No includes/config.inc.php in {$base_dir}: the panel is not installed here.\n");
    exit(1);
}

chdir($base_dir);
$_GET = $_POST = $_REQUEST = array();
$_SERVER['PHP_SELF'] = 'tools/assistant_kb_index.php';
$_SESSION = array('user_id' => 0, 'users_lang' => 'English', 'users_role' => 'admin');

defined('CONFIG_FILE') || define('CONFIG_FILE', 'includes/config.inc.php');
defined('MODULES') || define('MODULES', 'modules/');
defined('INCLUDES') || define('INCLUDES', 'includes/');
defined('IMAGES') || define('IMAGES', 'images/');

require_once('includes/functions.php');
require_once('includes/helpers.php');
require_once('includes/html_functions.php');
require_once('includes/lang.php');
require_once(CONFIG_FILE);

$db = createDatabaseConnection($db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix, isset($db_port) ? $db_port : null);
$error_text = '';
if (function_exists('get_db_error_text') && get_db_error_text($db, $error_text)) {
    fwrite(STDERR, "Database connection failed: {$error_text}\n");
    exit(1);
}
$GLOBALS['db'] = $db;

require_once('modules/assistant/assistant_settings.php');
require_once('modules/assistant/assistant_retrieval.php');
assistant_kb_db($db);
$cfg = assistant_config($db->getSettings());

$result = assistant_kb_index($cfg, null, $force);
if (!$result['ok']) {
    fwrite(STDERR, 'Knowledge index failed: ' . $result['error'] . "\n");
    exit(1);
}
echo "Knowledge index: {$result['added']} embedded, {$result['kept']} unchanged, {$result['removed']} removed.\n";
exit(0);

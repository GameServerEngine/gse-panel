<?php
/**
 * Moves the game test queue on one step: polls running tests, collects finished ones, starts the next queued test on
 * every agent that is free. The Game tests page does the same on every page view; run this from cron (every minute)
 * to let queued tests continue when nobody has the page open:
 *
 *   * * * * * php /var/www/html/GSE/Panel/modules/billing/scripts/gametest_advance.php
 *
 * It reads the database settings from the panel's includes/config.inc.php.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$panelRoot = dirname(__DIR__, 3);
chdir($panelRoot);
require $panelRoot . '/includes/config.inc.php';
require_once __DIR__ . '/../includes/game_tests.php';

mysqli_report(MYSQLI_REPORT_OFF);
$db = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : 3306);
if (!$db) {
    fwrite(STDERR, "database connection failed\n");
    exit(1);
}
$db->set_charset('utf8mb4');
$prefix = (string)$table_prefix;
if (gt_ensure_table($db, $prefix) !== '') {
    fwrite(STDERR, "game tests table missing\n");
    exit(1);
}
$touched = gt_advance($db, $prefix, 50);
echo gmdate('c') . " touched $touched\n";

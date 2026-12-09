<?php
/*
 * CRON: cron-content.php  (Server Content ordered with a game)
 *
 * What it does, each run: for every game server that has Server Content ordered with it (billing_invoice_content)
 * and not installed yet, and whose game install has finished, takes one step. It records a finished content
 * install in the content manifest, or starts the next item whose requirements are installed. Results go to
 * the panel log and to this script's output. See modules/billing/includes/order_content_install.php.
 *
 * Run by hand (CLI only; a browser request gets a 404):
 *   php /var/www/html/GSE/Panel/cron/cron-content.php
 *
 * Suggested schedule: every minute, with flock so runs never overlap.
 *   * * * * * flock -n /tmp/gse-cron-content.lock php /var/www/html/GSE/Panel/cron/cron-content.php >> /var/log/gse-content.log 2>&1
 *
 * Add it with: crontab -e   (as the web server user)
 * Safe to re-run: yes. A server with nothing waiting costs one query; a failed item is tried 3 times, then given up.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

chdir(realpath(dirname(__FILE__)));
chdir('..'); // panel base path
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED);
$_SESSION = array('user_id' => 0, 'users_lang' => 'English', 'users_role' => 'admin', 'users_login' => 'content worker');
defined('CONFIG_FILE') || define('CONFIG_FILE', 'includes/config.inc.php');
require_once 'includes/functions.php';
require_once 'includes/helpers.php';
require_once 'includes/lang.php';
require_once CONFIG_FILE;
$db = createDatabaseConnection($db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix);
$panel_settings = $db->getSettings();
if (!empty($panel_settings['time_zone']))
    date_default_timezone_set($panel_settings['time_zone']);

require_once 'modules/billing/create_servers.php';
require_once 'modules/billing/includes/order_content_install.php';

order_content_install_pending($db);

<?php
/** Read-only CLI snapshot for development/production comparisons. Never imports or enables offers.
 * Run on each panel host: timeout 120 php tools/audit_game_catalog.php > /private/path/catalog.json
 * Output contains game/offer IDs and availability reasons, never credentials, customer rows or agent keys.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require_once 'modules/config_games/configuration_sync.php';
require_once 'tools/audit_game_images.php';
require_once 'modules/billing/includes/catalog_admin.php';
require_once 'modules/billing/includes/catalog_storefront.php';
require_once 'modules/billing/includes/placement_store.php';

$report = array('captured_at' => gmdate('c'), 'xml' => array_values(configuration_scan(__DIR__ . '/../modules/config_games/server_configs')),
    'artwork' => audit_game_images(dirname(__DIR__)), 'database_verified' => false);
try {
    if (!is_file('includes/config.inc.php')) throw new RuntimeException('Panel configuration not available on this checkout');
    require 'includes/config.inc.php';
    $prefix = configuration_prefix((string)($table_prefix ?? ''));
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli($db_host, $db_user, $db_pass, $db_name, (int)($db_port ?? 3306));
    if ($db->connect_errno) throw new RuntimeException('Panel database connection failed');
    $db->set_charset('utf8mb4');
    // Database-enforced read-only snapshot, even if an included helper is changed in the future.
    $db->query('SET TRANSACTION READ ONLY');
    $db->begin_transaction();
    $report['database'] = configuration_database_states($db, $prefix);
    $report['admin_catalog'] = catalog_admin_game_list($db, $prefix, '', '');
    $report['offers'] = configuration_query($db, "SELECT offer_id, home_cfg_id, remote_server_id, enabled, slot_min_qty, slot_max_qty FROM `{$prefix}catalog_offer` ORDER BY offer_id");
    $report['storefront'] = catalog_load_enabled_games($db, $prefix);
    $report['availability'] = array();
    foreach ($report['offers'] as $offer) {
        $decision = placement_decision($db, $prefix, (int)$offer['offer_id'], max(1, (int)$offer['slot_min_qty']));
        $report['availability'][] = array('offer_id' => (int)$offer['offer_id'], 'home_cfg_id' => (int)$offer['home_cfg_id'],
            'remote_server_id' => (int)$offer['remote_server_id'], 'orderable' => (bool)$decision['allowed'],
            'reason_codes' => $decision['reason_codes'], 'reasons' => $decision['reasons']);
    }
    $report['image_assignments'] = configuration_query($db, "SELECT home_cfg_id, img_url FROM `{$prefix}catalog_game` WHERE img_url <> ''");
    foreach ($report['image_assignments'] as &$assignment) {
        $assignment['valid_local_image'] = game_image_filename($assignment['img_url']) && game_image_valid(game_image_directory() . '/' . $assignment['img_url'], true);
        if (!game_image_filename($assignment['img_url'])) $assignment['img_url'] = '[non-local or invalid artwork reference]';
    }
    unset($assignment);
    $report['database_verified'] = true;
    $db->rollback();
} catch (Throwable $e) {
    // Do not print driver errors, credentials or host details.
    $report['database_error'] = 'Database snapshot unavailable; no database-stage conclusions can be made.';
}
$purchasable = array();
$resourceRestricted = array();
$telemetryRestricted = array();
if ($report['database_verified']) {
    $filesById = array();
    foreach ($report['database'] as $file => $rows) {
        foreach ($rows as $row) $filesById[(int)$row['home_cfg_id']] = $file;
    }
    foreach ($report['availability'] as $decision) {
        $file = $filesById[$decision['home_cfg_id']] ?? '';
        if ($decision['orderable']) $purchasable[$file] = true;
        if (array_intersect($decision['reason_codes'], array('ram_limit', 'cpu_limit', 'disk_limit', 'disk_physical'))) $resourceRestricted[$file] = true;
        if (array_intersect($decision['reason_codes'], array('host_no_data', 'host_stale_data', 'host_not_answering', 'ram_unknown', 'cpu_unknown', 'disk_unknown'))) $telemetryRestricted[$file] = true;
    }
    $resourceRestricted = array_diff_key($resourceRestricted, $purchasable);
    $telemetryRestricted = array_diff_key($telemetryRestricted, $purchasable);
}
$report['summary'] = array('xml_configurations' => count($report['xml']),
    'xml_linux_variants' => count(array_filter($report['xml'], function ($r) { return in_array('linux', $r['variants'], true); })),
    'xml_windows_variants' => count(array_filter($report['xml'], function ($r) { return in_array('windows', $r['variants'], true); })),
    'distinct_xml_game_names' => count(array_unique(array_column($report['xml'], 'game_name'))),
    'imported_database_configurations' => $report['database_verified'] ? array_sum(array_map('count', $report['database'])) : null,
    'administrative_catalog_games' => $report['database_verified'] ? count($report['admin_catalog']) : null,
    'commercial_offers' => $report['database_verified'] ? count($report['offers']) : null,
    'games_with_offers' => $report['database_verified'] ? count(array_unique(array_column($report['offers'], 'home_cfg_id'))) : null,
    'enabled_offers' => $report['database_verified'] ? count(array_filter($report['offers'], function ($r) { return (int)$r['enabled'] === 1; })) : null,
    'enabled_storefront_products' => $report['database_verified'] ? count($report['storefront']) : null,
    'purchasable_configuration_ids' => $report['database_verified'] ? count(array_unique(array_column(array_filter($report['availability'], function ($r) { return $r['orderable']; }), 'home_cfg_id'))) : null,
    'games_available_for_purchase' => $report['database_verified'] ? count($purchasable) : null,
    'games_unavailable_resource_restrictions' => $report['database_verified'] ? count($resourceRestricted) : null,
    'games_unavailable_telemetry_restrictions' => $report['database_verified'] ? count($telemetryRestricted) : null,
    'missing_artwork' => $report['artwork']['summary']['missing_images']);
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($report['database_verified'] ? 0 : 2);

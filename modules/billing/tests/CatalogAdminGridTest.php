<?php
require_once __DIR__ . '/../includes/catalog_games.php';
require_once __DIR__ . '/../includes/catalog_admin.php';

function gridExpect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('Expected: ' . $message);
    }
}

$agents = array(
    array('remote_server_id' => 7, 'remote_server_name' => 'Game3', 'location_id' => 6, 'city_name' => 'Kansas City', 'region_name' => 'Central USA'),
    array('remote_server_id' => 8, 'remote_server_name' => 'game5', 'location_id' => 6, 'city_name' => 'Kansas City', 'region_name' => 'Central USA'),
    array('remote_server_id' => 9, 'remote_server_name' => 'game6', 'location_id' => 4, 'city_name' => 'NYC', 'region_name' => 'East USA'),
    array('remote_server_id' => 10, 'remote_server_name' => 'demo', 'location_id' => null, 'city_name' => null),
    array('remote_server_id' => 11, 'remote_server_name' => 'area-only', 'location_id' => 2, 'city_name' => null),
);
$columns = catalog_admin_grid_columns($agents);
$byKey = array();
foreach ($columns as $col) {
    $byKey[$col['key']] = $col;
}

gridExpect(count($columns) === 5, 'every server gets its own column');
gridExpect($byKey['a7']['agent_ids'] === array(7) && $byKey['a8']['agent_ids'] === array(8), 'two servers in one city stay separate');
gridExpect($byKey['a7']['label'] === 'Game3' && $byKey['a7']['city_id'] === 6, 'an agent column keeps its city for gating');
gridExpect($byKey['a10']['label'] === 'demo' && $byKey['a10']['city_id'] === 0, 'a server with no city is named after the server');
gridExpect(isset($byKey['a11']), 'a server in a location that is not a city is treated as having no city');
gridExpect(array_column($columns, 'label') === array('Game3', 'game5', 'game6', 'area-only', 'demo'), 'columns are grouped by region, servers without a city last, each group by name');
gridExpect($byKey['a7']['region'] === 'Central USA' && $byKey['a9']['region'] === 'East USA' && $byKey['a10']['region'] === '', 'a column knows its region');
gridExpect(catalog_admin_grid_columns(array()) === array(), 'no servers, no columns');
gridExpect(catalog_admin_offer_is_os_mismatch(array('enabled' => 1), array('linux'), 'windows'), 'an enabled wrong-OS offer is a mismatch');
gridExpect(!catalog_admin_offer_is_os_mismatch(array('enabled' => 0), array('linux'), 'windows'), 'a disabled wrong-OS offer is harmless');
$adminSource = file_get_contents(__DIR__ . '/../includes/catalog_admin.php');
gridExpect(strpos($adminSource, 'WHERE co.enabled = 1') !== false && strpos($adminSource, 'SET enabled = 0') !== false, 'disable-all mismatch action only scans enabled offers and disables rows');

echo 'CatalogAdminGridTest passed' . PHP_EOL;

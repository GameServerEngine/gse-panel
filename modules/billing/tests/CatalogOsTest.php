<?php
// The OS rule: a game's XML <os> decides which agents may carry its offers.
require_once __DIR__ . '/../includes/catalog_admin.php';

function osExpect($condition, $message)
{
    if (!$condition) {
        throw new RuntimeException('Expected: ' . $message);
    }
}

// arma2oa.xml lists only <windows>, aoc.xml only <linux>, garrysmod.xml lists both.
osExpect(catalog_game_os_list('arma2oa.xml') === array('windows'), 'arma2oa.xml is Windows only');
osExpect(catalog_game_os_list('aoc.xml') === array('linux'), 'aoc.xml is Linux only');
osExpect(count(catalog_game_os_list('garrysmod.xml')) === 2, 'garrysmod.xml supports both');
osExpect(catalog_game_os_list('missing.xml') === array(), 'an unknown file is not restricted');

osExpect(catalog_os_matches(array('windows'), 'windows'), 'Windows game on a Windows agent');
osExpect(!catalog_os_matches(array('windows'), 'linux'), 'Windows game on a Linux agent is refused');
osExpect(!catalog_os_matches(array('windows'), 'any'), 'an agent whose OS is not known (any or empty) takes nothing');
osExpect(catalog_os_matches(array('windows', 'linux'), 'Linux'), 'a game with both OS runs on Linux');
osExpect(catalog_os_matches(array(), 'linux'), 'a game with no OS listed is not restricted');
osExpect(catalog_os_missing_reason(array('windows')) === 'No Windows server at this location', 'reason text');

osExpect(catalog_offer_os_reason(array('home_cfg_file' => 'arma2oa.xml', 'server_os' => 'linux')) === 'No Windows server at this location', 'offer on the wrong OS has a reason');
osExpect(catalog_offer_os_reason(array('home_cfg_file' => 'arma2oa.xml', 'server_os' => 'windows')) === '', 'offer on the right OS has none');

// A grid column with a Linux and a Windows agent: a Windows game may only use the Windows one.
$column = array('agent_ids' => array(1, 2), 'agent_os' => array(1 => 'linux', 2 => 'windows'));
osExpect(catalog_admin_column_agents($column, array('windows')) === array(2), 'only the Windows agent is used');
osExpect(catalog_admin_column_agents(array('agent_ids' => array(1), 'agent_os' => array(1 => 'linux')), array('windows')) === array(), 'a Linux-only location has no usable agent');

osExpect(catalog_offer_os_reason(array('home_cfg_file' => 'missing.xml', 'server_os' => 'linux')) !== '', 'removed XML cannot be sold even though OS lookup returns unknown');
osExpect(catalog_offer_os_reason(array('home_cfg_file' => '', 'server_os' => 'linux')) !== '', 'offer without a configuration filename cannot be sold');

echo 'CatalogOsTest passed' . PHP_EOL;

<?php
// Provisioning's profile choice, without a database, agent, logs, payment or network request.
function billing_provision_trace($message, array $context = array()): void {}
require_once dirname(__DIR__) . '/create_servers.php';

class ModOsTestDatabase
{
    function getCfgMods($id) { return array(
        array('mod_cfg_id' => 10, 'mod_key' => 'default', 'mod_name' => 'None'),
        array('mod_cfg_id' => 11, 'mod_key' => 'UTGame.UTDeathmatch', 'mod_name' => 'DeathMatch'),
        array('mod_cfg_id' => 12, 'mod_key' => 'UTGameContent.UTCTFGame_Content', 'mod_name' => 'Capture the Flag'));
    }
    function getRemoteServer($id) { return array('server_os' => array(1 => 'Windows', 2 => 'linux', 3 => 'unknown')[$id]); }
    function getGameCfg($id) { return array('home_cfg_file' => 'ut3.xml.inactive'); }
}

$db = new ModOsTestDatabase();
$cwd = getcwd();
chdir(sys_get_temp_dir()); // Billing callbacks must not depend on the panel working directory.
try {
    $windows = billing_resolve_mod_cfg_id($db, 1, 10, 1);
    if (!$windows['ok'] || $windows['mod_cfg_id'] !== 11) throw new RuntimeException('Linux-only preferred profile selected on Windows');
    $linux = billing_resolve_mod_cfg_id($db, 1, 11, 2);
    if (!$linux['ok'] || $linux['mod_cfg_id'] !== 10) throw new RuntimeException('Windows-only preferred profile selected on Linux');
    $preferred = billing_resolve_mod_cfg_id($db, 1, 12, 1);
    if (!$preferred['ok'] || $preferred['mod_cfg_id'] !== 12) throw new RuntimeException('Valid preferred Windows mode was not preserved');
    $unknown = billing_resolve_mod_cfg_id($db, 1, 10, 3);
    if ($unknown['ok']) throw new RuntimeException('Unknown OS received a profile');
    echo "4 provisioning mod/OS checks passed.\n";
} finally {
    chdir($cwd);
}

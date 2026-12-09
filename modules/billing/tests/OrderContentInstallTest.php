<?php
// Install order of the Server Content ordered with a game (order_content_plan), and the pending list.
define('DB_PREFIX', 'p_');
require_once __DIR__ . '/../includes/order_content_install.php';

$fails = 0;
function oci_assert($ok, $msg)
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$ok) { $fails++; }
}
function oci_item($id, $name, $requires = array(), $gaveUp = false, $na = false)
{
    return array('addon_id' => $id, 'name' => $name, 'requires' => $requires, 'gave_up' => $gaveUp, 'not_applicable' => $na);
}

$bec = oci_item(1, 'BEC - BattlEye Extended Controls');
$mission = oci_item(2, 'A3Wasteland - Altis (mission)', array('BEC - BattlEye Extended Controls'));

// The mission is listed after BEC here, but also when listed first: what it needs goes first.
$plan = order_content_plan(array($mission, $bec));
oci_assert($plan['start']['addon_id'] === 1, 'a requirement is started before the content that needs it');
$plan = order_content_plan(array($mission));
oci_assert($plan['start']['addon_id'] === 2, 'a requirement that is already installed (not in the list) does not hold anything back');
$plan = order_content_plan(array($bec, $mission));
oci_assert($plan['start']['addon_id'] === 1 && $plan['blocked'] === array(), 'nothing is blocked while the requirement may still install');

$becFailed = oci_item(1, 'BEC - BattlEye Extended Controls', array(), true);
$plan = order_content_plan(array($becFailed, $mission));
oci_assert($plan['start'] === null && isset($plan['blocked'][2]), 'content whose requirement failed is blocked, not started');

$deep = oci_item(3, 'Deep', array('A3Wasteland - Altis (mission)'));
$plan = order_content_plan(array($becFailed, $mission, $deep));
oci_assert(isset($plan['blocked'][2], $plan['blocked'][3]), 'a block spreads to what needs the blocked content');

$becNa = oci_item(1, 'BEC - BattlEye Extended Controls', array(), false, true);
$plan = order_content_plan(array($becNa, $mission));
oci_assert($plan['start']['addon_id'] === 2, 'content that does not apply to this server does not hold back what lists it');

$plan = order_content_plan(array(oci_item(5, 'Loop A', array('Loop B')), oci_item(6, 'Loop B', array('Loop A'))));
oci_assert($plan['start'] === null, 'requirements that need each other never start (and do not loop)');
oci_assert(order_content_plan(array())['start'] === null, 'nothing to install: nothing to start');

$src = file_get_contents(__DIR__ . '/../includes/order_content_install.php');
oci_assert(strpos($src, 'scm_rsync_content_begin') !== false && strpos($src, 'scm_server_bot_install') !== false, 'the install reuses the Server Content install code');
oci_assert(strpos(file_get_contents(__DIR__ . '/../../addonsmanager/server_content_rsync.php'), 'function scm_rsync_content_begin') !== false, 'the Install page and the cron share scm_rsync_content_begin');

exit($fails ? 1 : 0);

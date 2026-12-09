<?php
// Server content ticked on the order page: what is stored, what is added because it is required.
require_once __DIR__ . '/../includes/order_content.php';

$fails = 0;
function oc_assert($ok, $msg)
{
    global $fails;
    echo ($ok ? 'PASS ' : 'FAIL ') . $msg . "\n";
    if (!$ok) { $fails++; }
}

$offered = array(
    array('addon_id' => 10, 'name' => 'Arma 2 Combined Operations (content)', 'requires' => array()),
    array('addon_id' => 11, 'name' => 'DayZ Mod', 'requires' => array('Arma 2 Combined Operations (content)')),
    array('addon_id' => 12, 'name' => 'DayZ Epoch', 'requires' => array('DayZ Mod')),
    array('addon_id' => 13, 'name' => 'Some Tool', 'requires' => array()),
);
$names = function ($rows) { return array_column($rows, 'name'); };

oc_assert(order_content_resolve($offered, array()) === array(), 'nothing ticked stores nothing');
oc_assert(order_content_resolve($offered, null) === array(), 'no content field stores nothing');
oc_assert(array_column(order_content_resolve($offered, array('13')), 'addon_id') === array(13), 'a plain item is stored on its own');
oc_assert(array_column(order_content_resolve($offered, array('11')), 'addon_id') === array(10, 11), 'DayZ Mod brings Arma 2 content');
oc_assert(array_column(order_content_resolve($offered, array('12')), 'addon_id') === array(10, 11, 12), 'a requirement of a requirement is followed');
oc_assert(array_column(order_content_resolve($offered, array('12', '11', '10', '12')), 'addon_id') === array(10, 11, 12), 'duplicates are stored once, in offered order');
oc_assert(order_content_resolve($offered, array('999', '-1', 'abc', '0')) === array(), 'ids not offered for this game are ignored');
oc_assert(array_column(order_content_resolve($offered, '13'), 'addon_id') === array(13), 'a single value instead of a list still works');
$loop = array(
    array('addon_id' => 1, 'name' => 'A', 'requires' => array('B')),
    array('addon_id' => 2, 'name' => 'B', 'requires' => array('A')),
);
oc_assert(array_column(order_content_resolve($loop, array(1)), 'addon_id') === array(1, 2), 'requirements that need each other do not loop');

$mixed = array(
    array('addon_id' => 20, 'name' => 'BEC', 'requires' => array(), 'os_support' => 'windows'),
    array('addon_id' => 21, 'name' => 'BEC Config', 'requires' => array('BEC'), 'os_support' => 'any'),
    array('addon_id' => 22, 'name' => 'Mission', 'requires' => array(), 'os_support' => 'any'),
    array('addon_id' => 23, 'name' => 'Linux Tool', 'requires' => array(), 'os_support' => 'linux'),
);
$all = array('20', '21', '22', '23');
oc_assert(array_column(order_content_resolve($mixed, $all, 'linux'), 'addon_id') === array(22, 23), 'Linux drops Windows-only content and what needs it');
oc_assert(array_column(order_content_resolve($mixed, $all, 'windows'), 'addon_id') === array(20, 21, 22), 'Windows drops Linux-only content');
oc_assert(array_column(order_content_resolve($mixed, $all, ''), 'addon_id') === array(20, 21, 22, 23), 'an unknown OS filters nothing');
oc_assert(array_column(order_content_resolve($offered, array('11')), 'addon_id') === array(10, 11), 'content without an OS flag works everywhere');
oc_assert(order_content_os('Windows') === 'windows' && order_content_os('linux') === 'linux' && order_content_os('') === '', 'agent OS names map to windows, linux or unknown');
oc_assert(order_content_supports_os('win', 'windows') && !order_content_supports_os('windows', 'linux') && order_content_supports_os('', 'linux'), 'support values match the installer rule');

$ordered = array(array('addon_id' => 10, 'name' => 'X'), array('addon_id' => 11, 'name' => 'Y'));
oc_assert(count(order_content_pending($ordered, array())) === 2, 'nothing installed: all pending');
oc_assert(array_column(order_content_pending($ordered, array('10')), 'addon_id') === array(11), 'installed content is no longer pending');
oc_assert(order_content_pending($ordered, array(10, 11)) === array(), 'all installed: none pending');

$sql = implode(' ', order_content_install_sql('p_'));
oc_assert(strpos($sql, '`p_billing_invoice_content`') !== false && strpos($sql, 'PRIMARY KEY (`invoice_id`, `addon_id`)') !== false, 'table is created with the prefix and one row per invoice and content');

exit($fails ? 1 : 0);

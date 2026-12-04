<?php
// Convert to paid rejects bad input before it touches anything, and an admin order is recognised.
require_once __DIR__ . '/../server_order_sync.php';

class FakeOrderDb {
    public $queries = array();
    public function resultQuery($sql) { return array(array('home_id' => 7, 'home_cfg_file' => 'urban_terror_4.xml')); }
    public function getUserById($id) { return $id > 0 ? array('user_id' => $id) : false; }
    public function query($sql) { $this->queries[] = $sql; return true; }
}
$fails = 0;
function sos_check($ok, $label) { global $fails; echo ($ok ? "ok   " : "FAIL ") . $label . "\n"; if (!$ok) { $fails++; } }

$db = new FakeOrderDb();
$future = time() + 86400 * 30;
list($ok, $msg) = gse_convert_home_to_paid($db, 7, 2, 33, 5.0, 'month', $future);
sos_check(!$ok && strpos($msg, '32') !== false, 'slots above the XML cap (32) are refused');
list($ok, $msg) = gse_convert_home_to_paid($db, 7, 2, 16, 0.0, 'month', $future);
sos_check(!$ok, 'a price of 0 is refused');
list($ok, $msg) = gse_convert_home_to_paid($db, 7, 2, 16, 5.0, 'week', $future);
sos_check(!$ok, 'a period other than month or year is refused');
list($ok, $msg) = gse_convert_home_to_paid($db, 7, 2, 16, 5.0, 'month', time() - 10);
sos_check(!$ok, 'an expiration in the past is refused');
list($ok, $msg) = gse_convert_home_to_paid($db, 7, 0, 16, 5.0, 'month', $future);
sos_check(!$ok, 'a missing owner is refused');
sos_check(count($db->queries) === 0, 'nothing was written for refused input');
sos_check(gse_order_is_admin_open(array('payment_txid' => 'admin-created')) && !gse_order_is_admin_open(array('payment_txid' => 'admin-converted')) && !gse_order_is_admin_open(null), 'only unconverted admin orders show the convert form');
exit($fails ? 1 : 0);

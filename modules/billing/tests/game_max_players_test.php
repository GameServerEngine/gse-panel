<?php
// Player caps come from each game's XML <max_user_amount>; billing clamps offers to it.
require_once __DIR__ . '/../includes/catalog_os.php';
$fail = 0;
function chk($ok, $m) { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $m . "\n"; if (!$ok) $fail++; }
$dir = dirname(__DIR__, 2) . '/config_games/server_configs/';
$expected = array('palworld.xml'=>32,'satisfactory.xml'=>4,'rs_dragonwilds.xml'=>6,'dayz.xml'=>60,'craftopia.xml'=>8,'stickybots.xml'=>8,'valheim.xml.inactive'=>10);
foreach ($expected as $f => $n) chk(catalog_game_max_players($f) === $n, "$f cap = $n");
$o = catalog_offer_apply_game_cap(array('home_cfg_file'=>'satisfactory.xml','slot_min_qty'=>1,'slot_max_qty'=>100));
chk($o['slot_max_qty'] === 4, 'offer 1-100 clamps to 4');
$o = catalog_offer_apply_game_cap(array('home_cfg_file'=>'tf2.xml','slot_min_qty'=>1,'slot_max_qty'=>16));
chk($o['slot_max_qty'] === 16, 'lower offer limit is kept');
$o = catalog_offer_apply_game_cap(array('home_cfg_file'=>'nonexistent.xml','slot_min_qty'=>1,'slot_max_qty'=>100));
chk($o['slot_max_qty'] === 100, 'unknown XML leaves offer alone');
foreach (glob($dir . '*.xml*') as $f) {
    $x = @simplexml_load_file($f);
    if ($x === false) { chk(false, basename($f) . ' parses'); continue; }
}
chk(true, 'all game XMLs parse');
exit($fail ? 1 : 0);

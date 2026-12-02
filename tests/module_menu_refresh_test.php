<?php
require_once __DIR__ . '/../includes/module_menus.php';
$fail = 0;
function check($ok, $what) { global $fail; echo ($ok ? 'ok' : 'FAIL') . " - $what\n"; if (!$ok) $fail++; }
$declared = array(array('subpage' => 'assistant_admin', 'name' => 'AI Assist', 'group' => 'admin'));
$same = array(array('subpage' => 'assistant_admin', 'group' => 'admin', 'menu_name' => 'AI Assist', 'pos' => 3));
$old = array(array('subpage' => 'admin', 'group' => 'admin', 'menu_name' => 'AI Assist', 'pos' => 0));
check(!module_menus_differ($same, $declared), 'same menu is left alone (position does not matter)');
check(module_menus_differ($old, $declared), 'renamed page is refreshed');
check(module_menus_differ($same, array(array('subpage' => 'assistant_admin', 'name' => 'Other', 'group' => 'admin'))), 'changed label is refreshed');
check(module_menus_differ(array(), $declared), 'missing menu is added');
check(module_menus_differ($same, array()), 'removed menu is deleted');
check(!module_menus_differ(array(), array()), 'module without menus stays without');
check(module_menus_differ($same, array_merge($declared, array(array('subpage' => 'x', 'name' => 'X', 'group' => 'admin')))), 'extra menu is added');
$tickets = array(array('name' => 'Support Tickets', 'group' => 'user'));
$tickets_stored = array(array('subpage' => '', 'group' => 'user', 'menu_name' => 'Support Tickets', 'pos' => 0));
check(!module_menus_differ($tickets_stored, $tickets), 'entry without subpage matches the stored empty subpage');
echo $fail ? "\n$fail failed\n" : "\nall module menu refresh tests passed\n";
exit($fail ? 1 : 0);

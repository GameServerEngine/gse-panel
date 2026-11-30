<?php
// Hidden menu entries. Run from anywhere:  php tests/menu_hidden_test.php
require_once dirname(__DIR__) . '/includes/menu_hidden.php';
function mh_assert($ok, $m) { if (!$ok) { fwrite(STDERR, "FAIL: $m\n"); exit(1); } echo "PASS: $m\n"; }

mh_assert(menu_item_hidden('notifications', 'my_notifications', array()) && menu_item_hidden('status_history', 'detail', array()) && menu_item_hidden('news', 'news', array()), 'by default Notifications, Server status and News are not listed');
mh_assert(!menu_item_hidden('notifications', 'inbox', array()), 'only the listed page of a module is hidden, not every page of it');
mh_assert(!menu_item_hidden('dashboard', '', array()) && !menu_item_hidden('tickets', 'supportTickets', array()) && !menu_item_hidden('gamemanager', 'game_monitor', array()), 'other entries stay');
mh_assert(menu_item_hidden('news', '', array()) && menu_item_hidden('NEWS', 'anything', array()), 'a module name hides every entry of the module, whatever the case');
mh_assert(!menu_item_hidden('news', 'news', array('hidden_menu_items' => '-')), 'a single dash hides nothing');
mh_assert(menu_item_hidden('tickets', 'supportTickets', array('hidden_menu_items' => ' tickets:supporttickets , utilities ')) && menu_item_hidden('utilities', '', array('hidden_menu_items' => 'tickets:supporttickets,utilities')), 'the setting is a trimmed, case-insensitive comma list');
mh_assert(!menu_item_hidden('news', 'news', array('hidden_menu_items' => 'utilities')), 'a custom list replaces the default');
mh_assert(menu_item_hidden('news', 'news', array('hidden_menu_items' => '  ')), 'an empty setting means the default');
echo "All hidden menu tests passed.\n";

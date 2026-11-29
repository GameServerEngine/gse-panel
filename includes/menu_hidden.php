<?php
/*
 * Menu entries that exist, whose pages work and are opened by links, but that are not listed in the menu.
 * The pages stay registered in their module (module_menus); only the listing in the signed-in user's menu is skipped.
 *
 * The setting hidden_menu_items is a comma list. An item is a module folder ("news": every entry of that module) or
 * "module:page" (one entry). Not set or empty: the default below. A single "-": hide nothing.
 */
function menu_hidden_default()
{
	// News, Notifications and Server status are reached from the dashboard (its Open links).
	return 'news,notifications:my_notifications,status_history:detail';
}

function menu_hidden_list($settings)
{
	$raw = (is_array($settings) && isset($settings['hidden_menu_items'])) ? trim((string)$settings['hidden_menu_items']) : '';
	if ($raw === '') {
		$raw = menu_hidden_default();
	}
	if ($raw === '-') {
		return array();
	}
	$out = array();
	foreach (explode(',', $raw) as $item) {
		$item = strtolower(trim($item));
		if ($item !== '') {
			$out[] = $item;
		}
	}
	return $out;
}

function menu_item_hidden($module, $subpage, $settings)
{
	$module = strtolower(trim((string)$module));
	$subpage = strtolower(trim((string)$subpage));
	foreach (menu_hidden_list($settings) as $item) {
		if ($item === $module || ($subpage !== '' && $item === $module . ':' . $subpage)) {
			return true;
		}
	}
	return false;
}

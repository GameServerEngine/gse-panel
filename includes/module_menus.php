<?php
/*
 * GSE - GameServer Engine
 *
 * Does the menu stored in the database still match the menu a module declares in module.php?
 * update_module() rebuilds the stored menu when this says no, so renaming a page or changing a menu
 * label reaches existing installs without a module_version bump (a stale page name gave
 * "Invalid subpage given." on the Admin menu entry).
 */
if (!function_exists('module_menus_differ')) {
    // $stored: rows of module_menus (subpage, group, menu_name). $declared: $module_menus from module.php.
    function module_menus_differ($stored, $declared)
    {
        // A menu entry may leave out 'subpage' (it opens the module's default page); the database stores '' then.
        $key = function ($subpage, $group, $name) {
            return (string)$subpage . "\n" . $group . "\n" . $name;
        };
        $have = array();
        foreach ((array)$stored as $row) {
            $have[$key(isset($row['subpage']) ? $row['subpage'] : '', $row['group'], $row['menu_name'])] = true;
        }
        $want = array();
        foreach ((array)$declared as $menu) {
            $want[$key(isset($menu['subpage']) ? $menu['subpage'] : '', $menu['group'], $menu['name'])] = true;
        }
        return count($have) != count($want) || count(array_diff_key($have, $want)) > 0 || count(array_diff_key($want, $have)) > 0;
    }
}

if (!function_exists('admin_menu_label')) {
    /** The name shown for an Administration menu entry: its translation, or the module's own menu_name when there is none. */
    function admin_menu_label($menu)
    {
        $key = !empty($menu['subpage']) ? $menu['subpage'] : $menu['module'];
        $text = get_lang($key);
        // An untranslated key comes back with an underscore in it; use the name the module declared.
        return strpos($text, '_') !== false ? $menu['menu_name'] : $text;
    }
}

if (!function_exists('admin_menus_sorted')) {
    /** All Administration entries (core and module-added) as one list, A to Z by shown name, ignoring case. */
    function admin_menus_sorted($menus)
    {
        $menus = array_values((array)$menus);
        usort($menus, function ($a, $b) {
            return strcasecmp(admin_menu_label($a), admin_menu_label($b));
        });
        return $menus;
    }
}

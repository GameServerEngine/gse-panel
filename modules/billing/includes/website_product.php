<?php
/*
 * Storefront product settings: Featured Games, Customer Features, navigation and footer links, and the
 * Company / Legal page text. They are stored in the website settings document (the keys 'featured',
 * 'features', 'navigation', 'pages' and 'locations'), and checked here before they are saved.
 *
 * Prices, slots, offers, discounts and locations are never stored here. They come from the game catalog
 * and Billing Locations when the page is shown, so the catalog stays the only source of truth.
 */

require_once __DIR__ . '/website_settings.php';
require_once __DIR__ . '/featured_recency.php';

if (!function_exists('billing_product_section_keys')) {
    /** The settings keys that this file owns. A form that saves one of them keeps the others as they are. */
    function billing_product_section_keys(): array
    {
        return array('featured', 'features', 'navigation', 'pages', 'locations');
    }
}

if (!function_exists('billing_product_clean_key')) {
    /** A short identifier: letters, digits and underscores only. Used for game keys and card ids. */
    function billing_product_clean_key(string $value): string
    {
        return substr((string)preg_replace('/[^a-z0-9_]/', '', strtolower($value)), 0, 64);
    }
}

if (!function_exists('billing_product_safe_url')) {
    /**
     * A link that the storefront may show. Allowed: a path on this site (such as "order.php" or "/docs"),
     * http or https, and mailto. Anything else (javascript:, data:, "//host" or spaces) returns ''.
     */
    function billing_product_safe_url(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 300 || preg_match('/[\x00-\x20<>"\'`\\\\]/', $url)) {
            return '';
        }
        if (preg_match('#^https?://#i', $url)) {
            return filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : '';
        }
        if (preg_match('/^mailto:[^@\s]+@[^@\s]+$/i', $url)) {
            return $url;
        }
        // A relative path only. The lookahead stops "//host" (a link to another site).
        return preg_match('#^(?!//)/?[a-z0-9_./\-]+$#i', $url) ? $url : '';
    }
}

if (!function_exists('billing_product_sort_by_order')) {
    /** Sort a list of rows (arrays with an 'order' key) by that key, smallest first. */
    function billing_product_sort_by_order(array $rows): array
    {
        usort($rows, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });
        return $rows;
    }
}

/* ---------- Featured games ---------- */

if (!function_exists('billing_featured_defaults')) {
    /** Automatic mode is the default, so a new install features real catalog games without any setup. */
    function billing_featured_defaults(): array
    {
        return array('mode' => 'auto', 'when_unavailable' => 'hide', 'limit' => 3, 'games' => array());
    }
}

if (!function_exists('billing_product_clean_featured')) {
    /** Check the Featured Games settings. Prices are not kept here; only the choice, order and wording. */
    function billing_product_clean_featured($input): array
    {
        $input = is_array($input) ? $input : array();
        $featured = billing_featured_defaults();
        $featured['mode'] = in_array($input['mode'] ?? '', array('manual', 'auto'), true) ? $input['mode'] : 'auto';
        $featured['when_unavailable'] = ($input['when_unavailable'] ?? '') === 'show' ? 'show' : 'hide';
        $featured['limit'] = max(1, min(3, (int)($input['limit'] ?? 3)));
        $games = array();
        foreach (is_array($input['games'] ?? null) ? $input['games'] : array() as $key => $row) {
            $gameKey = billing_product_clean_key((string)$key);
            if ($gameKey === '' || !is_array($row) || count($games) >= 20) {
                continue;
            }
            // Keyed by game key, so a saved document is read back the same way it was written.
            $games[$gameKey] = array(
                'game_key' => $gameKey,
                'enabled' => !empty($row['enabled']),
                'order' => (int)($row['order'] ?? 0),
                'label' => billing_website_clean_text((string)($row['label'] ?? ''), 40),
                'description' => billing_website_clean_text((string)($row['description'] ?? ''), 240),
            );
        }
        $featured['games'] = $games;
        return $featured;
    }
}

if (!function_exists('billing_product_game_identity')) {
    /** The name a featured entry uses for a catalog row. The game key is kept when exports move between installs. */
    function billing_product_game_identity(array $row): string
    {
        $key = billing_product_clean_key((string)($row['game_key'] ?? ''));
        return $key !== '' ? $key : 'cfg_' . (int)($row['home_cfg_id'] ?? 0);
    }
}

if (!function_exists('billing_product_price_label')) {
    /** "From $x monthly" for a catalog starting price. Shows the free option when the price is zero. */
    function billing_product_price_label($value): string
    {
        if ($value === null) {
            return 'See pricing options';
        }
        if ((int)round(((float)$value) * 100) === 0) {
            return 'Free setup option';
        }
        return 'From $' . number_format((float)$value, 2) . ' monthly';
    }
}

if (!function_exists('billing_featured_pick_rows')) {
    /**
     * Choose which catalog rows to feature. Returns a list of items: array('row' => catalog row or null,
     * 'label', 'description', 'key'). A row of null means the game is set to feature but is not in the
     * enabled catalog. Those are shown as unavailable, or dropped, depending on the setting.
     */
    function billing_featured_pick_rows(array $catalogRows, array $featured): array
    {
        $limit = (int)$featured['limit'];
        $picked = array();
        if ($featured['mode'] === 'auto') {
            $eligible = array_values($catalogRows);
            usort($eligible, function ($a, $b) { return strcasecmp((string)($a['display_name'] ?? ''), (string)($b['display_name'] ?? '')); });
            $last = '';
            $recencyDb = function_exists('billing_website_connection') ? billing_website_connection() : null;
            if ($recencyDb instanceof mysqli) {
                $last = billing_featured_recent_game_key($recencyDb, (string)($GLOBALS['table_prefix'] ?? ''));
            }
            $lastRow = null;
            foreach ($eligible as $index => $row) {
                if ($last !== '' && billing_product_game_identity($row) === $last) { $lastRow = $row; unset($eligible[$index]); break; }
            }
            shuffle($eligible);
            if ($lastRow !== null) array_unshift($eligible, $lastRow);
            $selected = array_slice($eligible, 0, $limit);
            if ($lastRow !== null && count($selected) > 1) {
                $recentIndex = null;
                foreach ($selected as $index => $row) {
                    if (billing_product_game_identity($row) === $last) { $recentIndex = $index; break; }
                }
                if ($recentIndex !== null) {
                    $recent = $selected[$recentIndex];
                    unset($selected[$recentIndex]);
                    $selected = array_values($selected);
                    array_splice($selected, 1, 0, array($recent));
                }
            }
            foreach ($selected as $row) {
                $picked[] = array('row' => $row, 'label' => '', 'description' => '', 'key' => billing_product_game_identity($row));
            }
            return $picked;
        }
        $byKey = array();
        foreach ($catalogRows as $row) {
            $byKey[billing_product_game_identity($row)] = $row;
        }
        foreach (billing_product_sort_by_order(array_values($featured['games'])) as $game) {
            if (!$game['enabled'] || count($picked) >= $limit) {
                continue;
            }
            $inCatalog = isset($byKey[$game['game_key']]);
            if (!$inCatalog && $featured['when_unavailable'] !== 'show') {
                continue;
            }
            $picked[] = array(
                'row' => $inCatalog ? $byKey[$game['game_key']] : null,
                'label' => $game['label'],
                'description' => $game['description'],
                'key' => $game['game_key'],
            );
        }
        $last = '';
        $recencyDb = function_exists('billing_website_connection') ? billing_website_connection() : null;
        if ($recencyDb instanceof mysqli) {
            $last = billing_featured_recent_game_key($recencyDb, (string)($GLOBALS['table_prefix'] ?? ''));
        }
        if ($last !== '' && count($picked) > 1) {
            foreach ($picked as $index => $item) {
                if ($item['key'] === $last) {
                    $recent = $picked[$index];
                    unset($picked[$index]);
                    $picked = array_values($picked);
                    array_splice($picked, 1, 0, array($recent));
                    break;
                }
            }
        }
        return $picked;
    }
}

if (!function_exists('billing_featured_cards')) {
    /**
     * The cards for the homepage. $variantFor(row) returns the home_cfg_id to order, or null when no variant
     * is orderable. A card without an orderable variant is marked unavailable and gets no order link.
     * Prices and slots are read from the catalog row, never from the featured settings.
     */
    function billing_featured_cards(array $catalogRows, array $featured, callable $variantFor): array
    {
        $cards = array();
        foreach (billing_featured_pick_rows($catalogRows, $featured) as $item) {
            $row = $item['row'];
            $orderId = $row === null ? null : $variantFor($row);
            $cards[] = array(
                'name' => $row === null ? $item['key'] : (string)($row['display_name'] ?? $row['game_name'] ?? ''),
                'label' => $item['label'],
                'description' => $item['description'],
                'image' => $row === null ? '' : (string)($row['img_url'] ?? ''),
                'price' => $row === null ? '' : billing_product_price_label($row['starting_price_monthly'] ?? null),
                'slots' => $row === null ? '' : billing_product_slots_label($row),
                'available' => $orderId !== null,
                'order_id' => $orderId,
            );
        }
        return $cards;
    }
}

if (!function_exists('billing_product_slots_label')) {
    /** "2-16 slots" from the catalog row's slot range, or '' when the catalog has no range. */
    function billing_product_slots_label(array $row): string
    {
        if (empty($row['slot_min_qty']) && empty($row['slot_max_qty'])) {
            return '';
        }
        return (int)($row['slot_min_qty'] ?? 0) . '-' . (int)($row['slot_max_qty'] ?? 0) . ' slots';
    }
}

/* ---------- Customer features ---------- */

if (!function_exists('billing_features_icons')) {
    /** The approved icon names. The storefront draws a neutral marker from the name; no uploaded icons. */
    function billing_features_icons(): array
    {
        return array('gauge', 'chat', 'console', 'server', 'shield', 'clock', 'folder', 'plug', 'edit', 'content',
            'puzzle', 'archive', 'users', 'database', 'chart', 'download', 'globe', 'support', 'star');
    }
}

if (!function_exists('billing_features_defaults')) {
    /**
     * The default feature card library. The 'capability' names a platform switch (see
     * billing_product_capabilities). A card with a capability is hidden when that switch is off.
     * Descriptions avoid claims the platform cannot back up (no unlimited AI, uptime or speed promises).
     */
    function billing_features_defaults(): array
    {
        $cards = array(
            array('id' => 'easy_expert', 'title' => 'Easy and Expert Modes', 'text' => 'Start with simple settings, or open the full configuration when you need it.', 'icon' => 'gauge', 'capability' => ''),
            array('id' => 'ai_assist', 'title' => 'AI Assist', 'text' => 'Ask in plain language about logs and settings. It proposes changes and waits for your approval.', 'icon' => 'chat', 'capability' => 'ai_assist'),
            array('id' => 'game_console', 'title' => 'Game Console', 'text' => 'Read the server log and send commands from your browser.', 'icon' => 'console', 'capability' => ''),
            array('id' => 'server_management', 'title' => 'Game Server Management', 'text' => 'Start, stop and restart your server from the control panel.', 'icon' => 'server', 'capability' => ''),
            array('id' => 'crash_recovery', 'title' => 'Automatic Crash Recovery', 'text' => 'The server is restarted after a crash, as set in your server settings.', 'icon' => 'shield', 'capability' => ''),
            array('id' => 'scheduled_tasks', 'title' => 'Scheduled Tasks', 'text' => 'Run restarts, backups and messages on a timetable you choose.', 'icon' => 'clock', 'capability' => ''),
            array('id' => 'file_manager', 'title' => 'File Manager', 'text' => 'Upload, edit and download files inside your own server folder.', 'icon' => 'folder', 'capability' => ''),
            array('id' => 'ftp_access', 'title' => 'FTP Access', 'text' => 'Connect with an FTP client to manage your server files.', 'icon' => 'plug', 'capability' => ''),
            array('id' => 'config_editor', 'title' => 'Configuration Editor', 'text' => 'Edit game configuration files with a form or as text.', 'icon' => 'edit', 'capability' => ''),
            array('id' => 'server_content', 'title' => 'Server Content', 'text' => 'Manage maps, mods and content that your game supports.', 'icon' => 'content', 'capability' => ''),
            array('id' => 'mods_plugins', 'title' => 'Mods and Plugins', 'text' => 'Add the mods and plugins that your game supports.', 'icon' => 'puzzle', 'capability' => ''),
            array('id' => 'steam_workshop', 'title' => 'Steam Workshop', 'text' => 'Subscribe to Steam Workshop content for games that support it.', 'icon' => 'download', 'capability' => ''),
            array('id' => 'backup_restore', 'title' => 'Backup and Restore', 'text' => 'Make backups of your server and restore them when you need to.', 'icon' => 'archive', 'capability' => ''),
            array('id' => 'sub_users', 'title' => 'Sub-Users', 'text' => 'Give friends or staff limited access to parts of your server.', 'icon' => 'users', 'capability' => ''),
            array('id' => 'mysql', 'title' => 'MySQL Database Management', 'text' => 'Create and manage databases for games and plugins that use them.', 'icon' => 'database', 'capability' => ''),
            array('id' => 'diagnostics', 'title' => 'Game Diagnostics', 'text' => 'See resource use and recent problems for your server.', 'icon' => 'chart', 'capability' => ''),
            array('id' => 'fastdl', 'title' => 'FastDL', 'text' => 'Serve game files over HTTP for faster client downloads, where the game supports it.', 'icon' => 'download', 'capability' => ''),
            array('id' => 'server_bots', 'title' => 'Supported Server Bots', 'text' => 'Run the bots that the game and the platform support.', 'icon' => 'star', 'capability' => ''),
            array('id' => 'named_addresses', 'title' => 'Named Server Addresses', 'text' => 'Give your server an easy-to-remember address.', 'icon' => 'globe', 'capability' => ''),
            array('id' => 'customer_support', 'title' => 'Customer Support', 'text' => 'Open a support ticket from your account. Support is best effort.', 'icon' => 'support', 'capability' => ''),
        );
        $out = array();
        foreach ($cards as $i => $card) {
            $card['enabled'] = true;
            $card['order'] = ($i + 1) * 10;
            $card['doc_url'] = '';
            $card['custom'] = false;
            $out[$card['id']] = $card;
        }
        return $out;
    }
}

if (!function_exists('billing_product_clean_card')) {
    /** One feature card. The title and icon come from the cleaned input, falling back to the default card. */
    function billing_product_clean_card(array $base, array $row): array
    {
        $icon = (string)($row['icon'] ?? $base['icon']);
        $card = $base;
        $card['enabled'] = !empty($row['enabled']);
        $card['order'] = (int)($row['order'] ?? $base['order']);
        $card['title'] = billing_website_clean_text((string)($row['title'] ?? $base['title']), 80);
        $card['text'] = billing_website_clean_text((string)($row['text'] ?? $base['text']), 240);
        $card['icon'] = in_array($icon, billing_features_icons(), true) ? $icon : 'star';
        $card['doc_url'] = billing_product_safe_url((string)($row['doc_url'] ?? $base['doc_url']));
        return $card;
    }
}

if (!function_exists('billing_product_clean_features')) {
    /**
     * Check the feature cards. Built-in cards are kept by id and can be edited or hidden, but not removed.
     * Custom cards (id "custom_..." with a title) are added after them, up to 10.
     */
    function billing_product_clean_features($input): array
    {
        $input = is_array($input) ? $input : array();
        // Keyed by card id (see billing_product_clean_featured for why).
        $cards = array();
        foreach (billing_features_defaults() as $id => $base) {
            $row = is_array($input[$id] ?? null) ? $input[$id] : array();
            $cards[$id] = billing_product_clean_card($base, $row);
        }
        $custom = 0;
        foreach ($input as $key => $row) {
            $id = billing_product_clean_key((string)$key);
            if (!is_array($row) || strpos($id, 'custom_') !== 0 || $custom >= 10 || trim((string)($row['title'] ?? '')) === '') {
                continue;
            }
            $base = array('id' => $id, 'title' => '', 'text' => '', 'icon' => 'star', 'order' => 100, 'doc_url' => '', 'capability' => '');
            $card = billing_product_clean_card($base, $row);
            $card['custom'] = true;
            $cards[$id] = $card;
            $custom++;
        }
        return $cards;
    }
}

if (!function_exists('billing_product_capabilities')) {
    /**
     * Platform switches that decide whether a feature can be advertised. They come from site configuration,
     * not from the website document, so one setting is not kept in two places. A capability that is not set
     * is on when its module is installed ('ai_assist' needs the assistant module folder).
     */
    function billing_product_capabilities(): array
    {
        $configured = $GLOBALS['billing_runtime_site_config']['capabilities'] ?? array();
        $configured = is_array($configured) ? $configured : array();
        $assistant = is_dir(dirname(__DIR__, 2) . '/assistant');
        return array(
            'ai_assist' => isset($configured['ai_assist']) ? (bool)$configured['ai_assist'] : $assistant,
        );
    }
}

if (!function_exists('billing_features_visible')) {
    /** The enabled cards, in order, that the platform can deliver. A card whose capability is off is dropped. */
    function billing_features_visible(array $cards, array $capabilities): array
    {
        $visible = array();
        foreach ($cards as $card) {
            if (empty($card['enabled'])) {
                continue;
            }
            $need = (string)($card['capability'] ?? '');
            if ($need !== '' && empty($capabilities[$need])) {
                continue;
            }
            $visible[] = $card;
        }
        return billing_product_sort_by_order($visible);
    }
}

/* ---------- Navigation and footer ---------- */

if (!function_exists('billing_nav_defaults')) {
    /** The built-in primary links. Account and login are not in this list: they always stay in menu.php. */
    function billing_nav_defaults(): array
    {
        return array(
            'home' => array('label' => 'Home', 'target' => 'index.php', 'enabled' => true, 'order' => 10),
            'games' => array('label' => 'Game Servers', 'target' => 'serverlist.php', 'enabled' => true, 'order' => 20),
            'development' => array('label' => 'Development', 'target' => 'development.php', 'enabled' => true, 'order' => 30),
            'docs' => array('label' => 'Documentation', 'target' => 'docs.php', 'enabled' => true, 'order' => 40),
            'support' => array('label' => 'Support', 'target' => 'support.php', 'enabled' => true, 'order' => 50),
            'contact' => array('label' => 'Contact', 'target' => 'contact.php', 'enabled' => true, 'order' => 60),
            'status' => array('label' => 'Server Status', 'target' => 'server_status.php', 'enabled' => false, 'order' => 70),
        );
    }
}

if (!function_exists('billing_product_clean_navigation')) {
    /** Check the links. Built-in links keep their target; only the label, order and on/off change. */
    function billing_product_clean_navigation($input): array
    {
        $input = is_array($input) ? $input : array();
        $items = array();
        foreach (billing_nav_defaults() as $id => $base) {
            $row = is_array($input['items'][$id] ?? null) ? $input['items'][$id] : array();
            $label = billing_website_clean_text((string)($row['label'] ?? $base['label']), 40);
            $items[$id] = array(
                'id' => $id,
                'label' => $label !== '' ? $label : $base['label'],
                'target' => $base['target'],
                'enabled' => array_key_exists('enabled', $row) ? !empty($row['enabled']) : $base['enabled'],
                'order' => (int)($row['order'] ?? $base['order']),
                'custom' => false,
            );
        }
        // Custom links are the rows whose id starts with "link_". Each needs a label and a safe URL.
        $custom = 0;
        foreach (is_array($input['items'] ?? null) ? $input['items'] : array() as $key => $row) {
            $id = billing_product_clean_key((string)$key);
            $label = is_array($row) ? billing_website_clean_text((string)($row['label'] ?? ''), 40) : '';
            $url = is_array($row) ? billing_product_safe_url((string)($row['target'] ?? '')) : '';
            if (strpos($id, 'link_') !== 0 || $label === '' || $url === '' || $custom >= 8) {
                continue;
            }
            $items[$id] = array('id' => $id, 'label' => $label, 'target' => $url,
                'enabled' => !empty($row['enabled']), 'order' => (int)($row['order'] ?? 100), 'custom' => true);
            $custom++;
        }
        return array('items' => $items, 'footer_social' => billing_product_clean_social($input['social'] ?? $input['footer_social'] ?? array()));
    }
}

if (!function_exists('billing_product_clean_social')) {
    /** Up to 6 social links for the footer. Each needs a label and a safe URL. */
    function billing_product_clean_social($input): array
    {
        $links = array();
        foreach (is_array($input) ? $input : array() as $row) {
            $label = is_array($row) ? billing_website_clean_text((string)($row['label'] ?? ''), 40) : '';
            $url = is_array($row) ? billing_product_safe_url((string)($row['url'] ?? '')) : '';
            if ($label !== '' && $url !== '' && count($links) < 6) {
                $links[] = array('label' => $label, 'url' => $url);
            }
        }
        return $links;
    }
}

if (!function_exists('billing_nav_items')) {
    /** The enabled primary links, in order, with a target that menu.php can print. */
    function billing_nav_items(array $navigation): array
    {
        $items = array();
        foreach ($navigation['items'] ?? array() as $item) {
            if (!empty($item['enabled'])) {
                $items[] = $item;
            }
        }
        return billing_product_sort_by_order($items);
    }
}

/* ---------- Company and legal pages ---------- */

if (!function_exists('billing_pages_keys')) {
    /** The page texts an administrator can write. Empty means the page shows its built-in content or template. */
    function billing_pages_keys(): array
    {
        return array(
            'about' => 'About us',
            'contact' => 'Contact information',
            'support' => 'Support information',
            'terms' => 'Terms of Service',
            'privacy' => 'Privacy Policy',
            'refund' => 'Refund Policy',
            'acceptable_use' => 'Acceptable Use Policy',
        );
    }
}

if (!function_exists('billing_pages_templates')) {
    /**
     * Starting text for the legal pages. These are templates with placeholders, not legal advice: the
     * administrator must review them (see billing_pages_review_notice). They are shown as hints in the editor.
     */
    function billing_pages_templates(): array
    {
        return array(
            'refund' => "Refund requests are reviewed by {company_name}. Describe here when refunds are given, how to ask, and how long a decision takes.",
            'acceptable_use' => "Do not use {site_name} to break the law, to attack other people's servers or networks, or to send spam. Describe the rules for your game servers here.",
            'about' => "{company_name} rents game servers. Describe your company here.",
            'support' => "Contact {support_email} for help with your account and your servers. Describe your support hours here.",
        );
    }
}

if (!function_exists('billing_product_clean_pages')) {
    /** Check the page texts. Text is plain text with light Markdown (see billing_pages_markdown_html). */
    function billing_product_clean_pages($input): array
    {
        $input = is_array($input) ? $input : array();
        $pages = array();
        foreach (array_keys(billing_pages_keys()) as $key) {
            $pages[$key] = billing_website_clean_text((string)($input[$key] ?? ''), 8000);
        }
        $pages['legal_reviewed'] = !empty($input['legal_reviewed']);
        return $pages;
    }
}

if (!function_exists('billing_product_clean_locations')) {
    /** Marketing text for locations, keyed by Billing Locations id. Only the text is kept; the location is not. */
    function billing_product_clean_locations($input): array
    {
        $out = array();
        foreach (is_array($input) ? $input : array() as $id => $text) {
            $id = (string)(int)$id;
            $clean = billing_website_clean_text((string)$text, 300);
            if ($id !== '0' && $clean !== '' && count($out) < 200) {
                $out[$id] = $clean;
            }
        }
        return $out;
    }
}

if (!function_exists('billing_pages_review_notice')) {
    /** The warning shown until the administrator confirms the legal pages. Payments should wait for this. */
    function billing_pages_review_notice(): string
    {
        return 'Review your Terms of Service, Privacy Policy and Refund Policy before you take customer payments. '
            . 'The templates are starting points, not legal advice for your business.';
    }
}

if (!function_exists('billing_product_clean_all')) {
    /**
     * Check every product section. $input holds the keys from billing_product_section_keys(); a missing key
     * becomes the built-in default. Also used with an empty array to build the defaults.
     */
    function billing_product_clean_all(array $input): array
    {
        return array(
            'featured' => billing_product_clean_featured($input['featured'] ?? array()),
            'features' => billing_product_clean_features($input['features'] ?? array()),
            'navigation' => billing_product_clean_navigation($input['navigation'] ?? array()),
            'pages' => billing_product_clean_pages($input['pages'] ?? array()),
            'locations' => billing_product_clean_locations($input['locations'] ?? array()),
        );
    }
}

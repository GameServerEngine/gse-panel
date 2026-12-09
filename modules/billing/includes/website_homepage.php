<?php
/*
 * Homepage layout: the hero and the list of sections on the storefront home page.
 *
 * The administrator edits this on Billing > Website > Homepage. It is stored in the website settings
 * as $settings['homepage'] (see website_settings.php). Only the values listed here are kept: text,
 * approved image slots, approved alignments, backgrounds and animation presets. No HTML, PHP or
 * JavaScript can be stored.
 *
 * Hero text that the administrator leaves empty comes from the content layers (billing_text, for
 * example 'home.hero.title'), so a site profile still sets the hero text.
 */

require_once __DIR__ . '/icons.php';

require_once __DIR__ . '/website_media.php';

if (!function_exists('billing_homepage_types')) {
    /** Section types the storefront can draw. 'games' and 'locations' use the storefront's own lists. */
    function billing_homepage_types(): array
    {
        return array(
            'story' => 'Image and text',
            'gallery' => 'Image gallery',
            'cards' => 'Feature cards',
            'showcase' => 'Product screenshots',
            'cta' => 'Call to action',
            'games' => 'Featured games',
            'locations' => 'Locations',
            'features' => 'Customer features',
        );
    }
}

if (!function_exists('billing_homepage_templates')) {
    /** The templates an administrator can add. Each one gives a section type and starting text. */
    function billing_homepage_templates(): array
    {
        return array(
            'image_text' => array('Image and Text', 'story'),
            'gallery' => array('Image Gallery', 'gallery'),
            'cards' => array('Feature Cards', 'cards'),
            'screenshot' => array('Product Screenshot', 'showcase'),
            'cta' => array('Call to Action', 'cta'),
            'customer_features' => array('Customer Features', 'features'),
        );
    }
}

if (!function_exists('billing_homepage_animations')) {
    /** The approved scroll animations. The administrator picks one per section. */
    function billing_homepage_animations(): array
    {
        return array(
            'none' => 'No animation',
            'zoom' => 'Pinned zoom (pictures zoom toward you while the page holds still)',
            'sticky' => 'Sticky heading (heading stays while screenshots scroll)',
        );
    }
}

if (!function_exists('billing_homepage_blank_section')) {
    /** A section with every field empty. Defaults and added sections start from this. */
    function billing_homepage_blank_section(string $id, string $type): array
    {
        return array(
            'id' => $id,
            'type' => $type,
            'enabled' => true,
            'title' => '',
            'subtitle' => '',
            'text' => '',
            'image' => '',
            'align' => 'left',
            'background' => 'dark',
            'animation' => 'none',
            'button_label' => '',
            'button_url' => '',
            'button2_label' => '',
            'button2_url' => '',
            'items' => array(),
        );
    }
}

if (!function_exists('billing_homepage_item')) {
    /** One card, gallery picture or screenshot. $image is an image slot id and $icon an icon name (icons.php). */
    function billing_homepage_item(string $title, string $text, string $image = '', string $icon = ''): array
    {
        return array('title' => $title, 'text' => $text, 'image' => $image, 'icon' => $icon, 'enabled' => true);
    }
}

if (!function_exists('billing_homepage_default_sections')) {
    /**
     * The default homepage after the hero, in the order of handoff section 34. Sections A to I are
     * the story sections in parts 4 to 11 (G and H share part 10).
     */
    function billing_homepage_default_sections(): array
    {
        $sections = array();
        $capabilities = function_exists('billing_product_capabilities') ? billing_product_capabilities() : array('ai_assist' => false);

        $games = billing_homepage_blank_section('games', 'games');
        $sections[] = $games;

        $benefits = billing_homepage_blank_section('benefits', 'cards');
        $benefits['items'] = array(
            // Written from the refund policy chosen in Billing > Settings, so it can never say more than the policy does.
            billing_homepage_item('{refund_headline_caps}', '{refund_claim}'),
            billing_homepage_item('REAL HELP. AI ASSISTANT.', 'Open a ticket and a real person answers. Ask the AI assistant about errors and settings.'),
            billing_homepage_item('AFFORDABLE. NEVER OVERCROWDED.', 'Low monthly prices on monitored servers that restart after a crash, on machines we never overfill.'),
        );
        $sections[] = $benefits;

        $management = billing_homepage_blank_section('management', 'cards');
        $management['title'] = 'Everything you need to run your community.';
        $management['text'] = 'Included with every game server.';
        $management['items'] = array(
            billing_homepage_item('One-Click Mod Installs', 'Pick a mod, map or plugin and install it in one click.', '', 'puzzle'),
            billing_homepage_item('Steam Workshop', 'Subscribe to Workshop items and the server downloads and updates them, for supported games.', '', 'package'),
        );
        if (!empty($capabilities['ai_assist'])) {
            $management['items'][] = billing_homepage_item('AI Assistant', 'Ask about errors and settings in plain words. You approve every change.', '', 'sparkles');
        }
        $management['items'][] = billing_homepage_item('Easy and Expert Modes', 'Simple settings to start. Every option when you want it.', '', 'sliders');
        $management['items'][] = billing_homepage_item('Files and FTP', 'Edit configs in your browser or use any FTP client.', '', 'folder');
        $management['items'][] = billing_homepage_item('Backups and Scheduled Tasks', 'Back up and restore your world, and schedule restarts and messages.', '', 'calendar-clock');
        $management['button_label'] = 'See All Features';
        $management['button_url'] = 'features.php';
        $sections[] = $management;

        // The two full-screen picture sections said one sentence each, so they are off by default.
        // They stay in the list so an administrator can turn them back on in Billing > Website > Homepage.

        $ai = billing_homepage_blank_section('ai_assist', 'story');
        $ai['title'] = 'Your game server. Your AI assistant.';
        $ai['text'] = 'Investigate errors, understand configurations and get help creating scripts and server settings. You review every proposed change before it is applied.';
        $ai['image'] = 'section_ai_assist';
        $ai['animation'] = 'zoom';
        $ai['enabled'] = false;
        // The AI section is only listed when the AI Assist capability is on for this site.
        if (!empty($capabilities['ai_assist'])) {
            $sections[] = $ai;
        }

        $community = billing_homepage_blank_section('community', 'story');
        $community['title'] = 'Better together.';
        $community['text'] = 'Invite your friends, delegate administration and create a multiplayer community that is truly your own.';
        $community['image'] = 'section_community';
        $community['align'] = 'left';
        $community['animation'] = 'zoom';
        $community['enabled'] = false;
        $sections[] = $community;

        $sections[] = billing_homepage_blank_section('locations', 'locations');

        $closing = billing_homepage_blank_section('closing', 'cta');
        $closing['title'] = 'Your next adventure starts here.';
        $closing['text'] = 'Create your world. Invite your friends. Build your community.';
        $closing['button_label'] = 'Find Your Game Server';
        $closing['button_url'] = 'serverlist.php';
        $closing['button2_label'] = 'Contact Support';
        $closing['button2_url'] = 'support.php';
        $sections[] = $closing;

        return $sections;
    }
}

if (!function_exists('billing_homepage_upgrade_old_defaults')) {
    /**
     * A saved homepage whose management cards are still exactly the ones shipped up to 2.43.0 was never
     * edited there. It gets the current defaults for the parts that changed: the management cards, the
     * AI benefit line, and the two picture sections turned off. Anything the administrator wrote is kept.
     * $homepage is the raw saved array, before billing_homepage_clean().
     */
    function billing_homepage_upgrade_old_defaults(array $homepage): array
    {
        $oldCards = array('Easy and Expert Controls', 'Mods and Custom Content', 'Files and FTP', 'Backups and Automation');
        $oldPictureTitles = array('ai_assist' => 'Your game server. Your AI assistant.', 'community' => 'Better together.');
        $sections = is_array($homepage['sections'] ?? null) ? $homepage['sections'] : array();
        $managementIndex = null;
        foreach ($sections as $index => $section) {
            if (is_array($section) && ($section['id'] ?? '') === 'management') {
                $managementIndex = $index;
            }
        }
        if ($managementIndex === null || billing_homepage_item_titles($sections[$managementIndex]) !== $oldCards) {
            return $homepage;
        }
        $defaults = array();
        foreach (billing_homepage_default_sections() as $section) {
            $defaults[$section['id']] = $section;
        }
        foreach ($sections as $index => $section) {
            $id = is_array($section) ? (string)($section['id'] ?? '') : '';
            if ($id === 'management') {
                $sections[$index] = $defaults['management'];
            } elseif (isset($oldPictureTitles[$id]) && ($section['title'] ?? '') === $oldPictureTitles[$id]) {
                $sections[$index]['enabled'] = false;
            } elseif ($id === 'benefits' && isset($defaults['benefits'])) {
                $sections[$index]['items'] = billing_homepage_replace_item($section['items'] ?? array(), 'REAL HELP. SMARTER TOOLS.', $defaults['benefits']['items'][1]);
            }
        }
        $homepage['sections'] = $sections;
        return $homepage;
    }
}

if (!function_exists('billing_homepage_upgrade_pitch_copy')) {
    /**
     * Homepage cards saved with the exact text shipped up to 2.48.0 were never edited, so they get the
     * shorter sales text and the icons of 2.48.1. A card the administrator changed (title or text) is kept.
     * $homepage is the raw saved array, before billing_homepage_clean().
     */
    function billing_homepage_upgrade_pitch_copy(array $homepage): array
    {
        $oldBenefits = array(
            'REAL HELP. AI ASSISTANT.' => 'Real people for support, plus an AI assistant in your control panel for errors and settings.',
            'AFFORDABLE. NEVER OVERCROWDED.' => 'Monitored servers, responsible resource allocation and performance without premium prices.',
        );
        $oldManagement = array(
            'One-Click Mod Installs' => 'Pick a supported mod, map or plugin and install it with one click. No manual uploads.',
            'Steam Workshop' => 'Subscribe to Workshop content and the server downloads and updates it, for games that support it.',
            'Easy and Expert Modes' => 'Simple settings to start, and the full configuration when you want it.',
            'Files and FTP' => 'Edit configuration files in the browser, or connect with any FTP client.',
            'Backups and Scheduled Tasks' => 'Back up and restore your world, and schedule restarts and messages.',
        );
        $defaults = array();
        foreach (billing_homepage_default_sections() as $section) {
            $defaults[$section['id']] = $section;
        }
        $sections = is_array($homepage['sections'] ?? null) ? $homepage['sections'] : array();
        foreach ($sections as $index => $section) {
            $id = is_array($section) ? (string)($section['id'] ?? '') : '';
            if ($id === 'benefits' && isset($defaults['benefits'])) {
                $sections[$index]['items'] = billing_homepage_replace_unedited($section['items'] ?? array(), $oldBenefits, $defaults['benefits']['items']);
            } elseif ($id === 'management' && isset($defaults['management'])) {
                $oldManagement['AI Assistant'] = 'Ask about errors, logs and settings in plain language. You approve every change it suggests.';
                $sections[$index]['items'] = billing_homepage_replace_unedited($section['items'] ?? array(), $oldManagement, $defaults['management']['items']);
            }
        }
        $homepage['sections'] = $sections;
        return $homepage;
    }
}

if (!function_exists('billing_homepage_replace_unedited')) {
    /** Each saved item whose title and text are an old shipped pair ($old, title => text) becomes the new item with the same title. */
    function billing_homepage_replace_unedited($items, array $old, array $newItems): array
    {
        $items = is_array($items) ? $items : array();
        foreach ($items as $index => $item) {
            $title = is_array($item) ? (string)($item['title'] ?? '') : '';
            if (!isset($old[$title]) || ($item['text'] ?? '') !== $old[$title]) {
                continue;
            }
            foreach ($newItems as $new) {
                if ($new['title'] === $title) {
                    $new['enabled'] = !empty($item['enabled']);
                    $items[$index] = $new;
                }
            }
        }
        return $items;
    }
}

if (!function_exists('billing_homepage_item_titles')) {
    /** The card titles of one saved section, in order. */
    function billing_homepage_item_titles(array $section): array
    {
        $titles = array();
        foreach (($section['items'] ?? array()) as $item) {
            $titles[] = is_array($item) ? (string)($item['title'] ?? '') : '';
        }
        return $titles;
    }
}

if (!function_exists('billing_homepage_replace_item')) {
    /** The items with the one titled $title swapped for $new. Other items are left as they are. */
    function billing_homepage_replace_item($items, string $title, array $new): array
    {
        $items = is_array($items) ? $items : array();
        foreach ($items as $index => $item) {
            if (is_array($item) && ($item['title'] ?? '') === $title) {
                $items[$index] = $new;
            }
        }
        return $items;
    }
}

if (!function_exists('billing_homepage_hero_blank')) {
    /** Hero settings with nothing typed: the content layers give the text, and the defaults give the layout. */
    function billing_homepage_hero_blank(): array
    {
        return array(
            'headline' => '',
            'lede' => '',
            'primary_label' => '',
            'primary_url' => '',
            'secondary_show' => false,
            'secondary_label' => '',
            'secondary_url' => '',
            'image_align' => 'center',
            'image_focus' => 'center',
            'overlay' => 55,
            'text_align' => 'left',
            'intensity' => 'normal',
        );
    }
}

if (!function_exists('billing_homepage_animation_defaults')) {
    /** Site-wide animation switches. Each preset can be turned off here even if a section asks for it. */
    function billing_homepage_animation_defaults(): array
    {
        return array(
            'enabled' => true,
            'intensity' => 'normal',
            'zoom' => true,
            'sticky' => true,
            'mobile' => true,
        );
    }
}

if (!function_exists('billing_homepage_defaults')) {
    /** The whole homepage layout as shipped. */
    function billing_homepage_defaults(): array
    {
        return array(
            'hero' => billing_homepage_hero_blank(),
            'animation' => billing_homepage_animation_defaults(),
            'sections' => billing_homepage_default_sections(),
        );
    }
}

if (!function_exists('billing_homepage_find_default')) {
    /** The shipped section with this id, or null when it is not a default section. */
    function billing_homepage_find_default(string $id): ?array
    {
        foreach (billing_homepage_default_sections() as $section) {
            if ($section['id'] === $id) {
                return $section;
            }
        }
        return null;
    }
}

if (!function_exists('billing_homepage_url_ok')) {
    /** A button address must be a full https link, a page in this folder (serverlist.php) or a #section anchor. */
    function billing_homepage_url_ok(string $url): bool
    {
        if ($url === '') {
            return true;
        }
        return preg_match('#^https?://[^\s"\'<>]+$#i', $url) === 1
            || preg_match('/^[a-z0-9_\-]+\.php(\?[a-z0-9_=&\-]*)?(#[a-z0-9_\-]*)?$/i', $url) === 1
            || preg_match('/^#[a-z0-9_\-]*$/i', $url) === 1;
    }
}

if (!function_exists('billing_homepage_choice')) {
    /** The value if it is one of the allowed choices, otherwise the default given by the caller. */
    function billing_homepage_choice($value, array $allowed, string $default): string
    {
        $value = (string)$value;
        return in_array($value, $allowed, true) ? $value : $default;
    }
}

if (!function_exists('billing_homepage_clean_hero')) {
    /** Keep the hero fields that are allowed. Errors are added to $errors. */
    function billing_homepage_clean_hero(array $input, array &$errors): array
    {
        $hero = billing_homepage_hero_blank();
        $hero['headline'] = billing_website_clean_text((string)($input['headline'] ?? ''), 200);
        $hero['lede'] = billing_website_clean_text((string)($input['lede'] ?? ''), 500);
        $hero['primary_label'] = billing_website_clean_text((string)($input['primary_label'] ?? ''), 60);
        $hero['primary_url'] = billing_homepage_clean_link($input['primary_url'] ?? '', 'Main button address', $errors);
        $hero['secondary_show'] = !empty($input['secondary_show']);
        $hero['secondary_label'] = billing_website_clean_text((string)($input['secondary_label'] ?? ''), 60);
        $hero['secondary_url'] = billing_homepage_clean_link($input['secondary_url'] ?? '', 'Second button address', $errors);
        $hero['image_align'] = billing_homepage_choice($input['image_align'] ?? '', array('left', 'center', 'right'), 'center');
        $hero['image_focus'] = billing_homepage_choice($input['image_focus'] ?? '', array('top', 'center', 'bottom'), 'center');
        $hero['overlay'] = min(80, max(0, (int)($input['overlay'] ?? 55)));
        $hero['text_align'] = billing_homepage_choice($input['text_align'] ?? '', array('left', 'center', 'right'), 'left');
        $hero['intensity'] = billing_homepage_choice($input['intensity'] ?? '', array('low', 'normal', 'high'), 'normal');
        return $hero;
    }
}

if (!function_exists('billing_homepage_clean_link')) {
    /** A checked address, or '' with an error message when the address is not allowed. */
    function billing_homepage_clean_link($value, string $label, array &$errors): string
    {
        $url = billing_website_clean_text((string)$value, 300);
        if (!billing_homepage_url_ok($url)) {
            $errors[] = $label . ' must be a page such as serverlist.php, a #anchor or a full https:// address.';
            return '';
        }
        return $url;
    }
}

if (!function_exists('billing_homepage_clean_animation')) {
    /** The site-wide animation switches, as true or false values. */
    function billing_homepage_clean_animation(array $input): array
    {
        $clean = billing_homepage_animation_defaults();
        foreach (array('enabled', 'zoom', 'sticky', 'mobile') as $switch) {
            $clean[$switch] = !empty($input[$switch]);
        }
        $clean['intensity'] = billing_homepage_choice($input['intensity'] ?? '', array('low', 'normal', 'high'), 'normal');
        return $clean;
    }
}

if (!function_exists('billing_homepage_clean_items')) {
    /** Cards, gallery pictures and screenshots. Items with no words and no picture are dropped. */
    function billing_homepage_clean_items($raw): array
    {
        $items = array();
        if (!is_array($raw)) {
            return $items;
        }
        foreach (array_slice(array_values($raw), 0, 12) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $item = array(
                'title' => billing_website_clean_text((string)($row['title'] ?? ''), 120),
                'text' => billing_website_clean_text((string)($row['text'] ?? ''), 400),
                'image' => billing_homepage_clean_slot($row['image'] ?? ''),
                'icon' => ($row['icon'] ?? '') === '' ? '' : billing_icon_name((string)$row['icon']),
                'enabled' => !empty($row['enabled']),
            );
            if ($item['title'] !== '' || $item['text'] !== '' || $item['image'] !== '') {
                $items[] = $item;
            }
        }
        return $items;
    }
}

if (!function_exists('billing_homepage_clean_slot')) {
    /** An image slot id from the approved list, or '' (the slot's default picture is used). */
    function billing_homepage_clean_slot($value): string
    {
        $slot = (string)$value;
        return isset(billing_media_slots()[$slot]) ? $slot : '';
    }
}

if (!function_exists('billing_homepage_clean_section')) {
    /** One section, with every field checked. $row comes from the form or from the database. */
    function billing_homepage_clean_section(string $id, array $row, array &$errors): array
    {
        $type = billing_homepage_choice($row['type'] ?? '', array_keys(billing_homepage_types()), 'story');
        $section = billing_homepage_blank_section($id, $type);
        $section['enabled'] = !empty($row['enabled']);
        $section['title'] = billing_website_clean_text((string)($row['title'] ?? ''), 200);
        $section['subtitle'] = billing_website_clean_text((string)($row['subtitle'] ?? ''), 200);
        $section['text'] = billing_website_clean_text((string)($row['text'] ?? ''), 1000);
        $section['image'] = billing_homepage_clean_slot($row['image'] ?? '');
        $section['align'] = billing_homepage_choice($row['align'] ?? '', array('left', 'right'), 'left');
        $section['background'] = billing_homepage_choice($row['background'] ?? '', array('dark', 'light', 'accent'), 'dark');
        // Parallax, reveal and layered movement were replaced by the pinned zoom; saved sections that used them keep a moving picture.
        $savedAnimation = in_array(($row['animation'] ?? ''), array('parallax', 'reveal', 'layered'), true) ? 'zoom' : ($row['animation'] ?? '');
        $section['animation'] = billing_homepage_choice($savedAnimation, array_keys(billing_homepage_animations()), 'none');
        $section['button_label'] = billing_website_clean_text((string)($row['button_label'] ?? ''), 60);
        $section['button_url'] = billing_homepage_clean_link($row['button_url'] ?? '', $section['title'] . ' button address', $errors);
        $section['button2_label'] = billing_website_clean_text((string)($row['button2_label'] ?? ''), 60);
        $section['button2_url'] = billing_homepage_clean_link($row['button2_url'] ?? '', $section['title'] . ' second button address', $errors);
        $section['items'] = billing_homepage_clean_items($row['items'] ?? array());
        return $section;
    }
}

if (!function_exists('billing_homepage_clean_sections')) {
    /** The section list in the order it was sent. Ids must be simple words and types must be approved. */
    function billing_homepage_clean_sections($raw, array &$errors): array
    {
        $sections = array();
        if (!is_array($raw)) {
            return $sections;
        }
        foreach (array_slice($raw, 0, 30, true) as $id => $row) {
            $id = (string)$id;
            if (!preg_match('/^[a-z0-9_]{1,40}$/', $id) || !is_array($row)) {
                continue;
            }
            $sections[] = billing_homepage_clean_section($id, $row, $errors);
        }
        return $sections;
    }
}

if (!function_exists('billing_homepage_clean')) {
    /**
     * Check the homepage settings sent by the form or read from the database.
     * Returns array('homepage' => array, 'errors' => array of messages).
     */
    function billing_homepage_clean($input): array
    {
        $input = is_array($input) ? $input : array();
        $errors = array();
        $homepage = array(
            'hero' => billing_homepage_clean_hero(is_array($input['hero'] ?? null) ? $input['hero'] : array(), $errors),
            'animation' => billing_homepage_clean_animation(is_array($input['animation'] ?? null) ? $input['animation'] : array()),
            'sections' => billing_homepage_clean_sections($input['sections'] ?? null, $errors),
        );
        if (!isset($input['sections'])) {
            $homepage['sections'] = billing_homepage_default_sections();
        }
        return array('homepage' => $homepage, 'errors' => $errors);
    }
}

if (!function_exists('billing_homepage_move')) {
    /** Move a section one place up or down. Returns the list in its new order. */
    function billing_homepage_move(array $sections, string $id, string $direction): array
    {
        foreach ($sections as $index => $section) {
            if ($section['id'] !== $id) {
                continue;
            }
            $other = $direction === 'up' ? $index - 1 : $index + 1;
            if (isset($sections[$other])) {
                $sections[$index] = $sections[$other];
                $sections[$other] = $section;
            }
            break;
        }
        return $sections;
    }
}

if (!function_exists('billing_homepage_add')) {
    /** Add a section from an approved template, at the end of the list. Returns the new list. */
    function billing_homepage_add(array $sections, string $template): array
    {
        $templates = billing_homepage_templates();
        if (!isset($templates[$template])) {
            return $sections;
        }
        $type = $templates[$template][1];
        $section = billing_homepage_blank_section('added_' . bin2hex(random_bytes(4)), $type);
        $section['title'] = $templates[$template][0];
        $section['text'] = 'Describe what your customers get here.';
        if ($type === 'story') {
            $section['image'] = 'section_build';
        }
        if ($type === 'gallery' || $type === 'cards' || $type === 'showcase') {
            $section['items'] = array(
                billing_homepage_item('First item', 'Describe this item.', 'section_build'),
                billing_homepage_item('Second item', 'Describe this item.', 'section_community'),
                billing_homepage_item('Third item', 'Describe this item.', 'section_modes'),
            );
        }
        if ($type === 'cta') {
            $section['button_label'] = 'Find Your Game Server';
            $section['button_url'] = 'serverlist.php';
        }
        $sections[] = $section;
        return $sections;
    }
}

if (!function_exists('billing_homepage_remove')) {
    /** Remove a section that was added from a template. The shipped sections are disabled, not removed. */
    function billing_homepage_remove(array $sections, string $id): array
    {
        $kept = array();
        foreach ($sections as $section) {
            if ($section['id'] !== $id || strpos($id, 'added_') !== 0) {
                $kept[] = $section;
            }
        }
        return $kept;
    }
}

if (!function_exists('billing_homepage_restore_section')) {
    /** Put a shipped section back to its default text, picture and settings. Its place stays the same. */
    function billing_homepage_restore_section(array $sections, string $id): array
    {
        $default = billing_homepage_find_default($id);
        if ($default === null) {
            return $sections;
        }
        foreach ($sections as $index => $section) {
            if ($section['id'] === $id) {
                $sections[$index] = $default;
            }
        }
        return $sections;
    }
}

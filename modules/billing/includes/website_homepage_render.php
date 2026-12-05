<?php
/*
 * Storefront home page: the HTML for the hero and each section, from the published homepage layout.
 *
 * Everything the page shows is escaped here. The page works without JavaScript: no content is hidden
 * by CSS, and the scroll motion (js/homepage_motion.js) only moves things that are already visible.
 */

require_once __DIR__ . '/website_homepage.php';
require_once __DIR__ . '/website_placeholders.php';
require_once __DIR__ . '/website_product.php';
require_once __DIR__ . '/website_pages.php';
require_once __DIR__ . '/catalog_storefront.php';
require_once __DIR__ . '/storefront_locations.php';
require_once __DIR__ . '/configuration_quote.php';
require_once __DIR__ . '/content.php';

if (!function_exists('billing_homepage_e')) {
    function billing_homepage_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_homepage_text')) {
    /** Placeholders filled ({site_name} and so on), then escaped. Line breaks become <br>. */
    function billing_homepage_text(string $value): string
    {
        return nl2br(billing_homepage_e(billing_placeholder_fill($value)));
    }
}

if (!function_exists('billing_homepage_hero_text')) {
    /** The hero text the administrator typed, or the content text when the field is empty. */
    function billing_homepage_hero_text(array $hero, string $field): string
    {
        $contentKeys = array(
            'headline' => 'home.hero.title',
            'lede' => 'home.hero.lede',
            'primary_label' => 'home.hero.primary',
            'secondary_label' => 'home.hero.secondary',
        );
        $typed = trim((string)($hero[$field] ?? ''));
        if ($typed !== '') {
            return $typed;
        }
        return isset($contentKeys[$field]) ? billing_text($contentKeys[$field]) : '';
    }
}

if (!function_exists('billing_homepage_animation')) {
    /**
     * The animation to use for one preset: the preset itself, or 'none' when the site-wide switch for it
     * is off or animations are off. The page script and the CSS read this value.
     */
    function billing_homepage_animation(array $animation, string $preset): string
    {
        if (empty($animation['enabled'])) {
            return 'none';
        }
        $switch = $preset === 'zoom' || $preset === 'sticky' ? $preset : '';
        if ($switch !== '' && empty($animation[$switch])) {
            return 'none';
        }
        return $preset;
    }
}

if (!function_exists('billing_homepage_slot_size')) {
    /** Width and height of a slot, taken from its recommended size in billing_media_slots(). Used for the img attributes. */
    function billing_homepage_slot_size(string $slot): array
    {
        $slots = billing_media_slots();
        $description = (string)($slots[$slot][1] ?? '');
        if (preg_match('/(\d+) x (\d+)/', $description, $m) === 1) {
            return array((int)$m[1], (int)$m[2]);
        }
        return array(1600, 1200);
    }
}

if (!function_exists('billing_homepage_image_url')) {
    /** The address of a slot's picture: the uploaded file, or the bundled placeholder. Always built with billing_url(). */
    function billing_homepage_image_url(array $settings, string $slot, string $variant = 'm'): string
    {
        $chosen = (string)($settings['images'][$slot] ?? '');
        if ($chosen !== '') {
            return billing_url('website_media.php?f=' . rawurlencode(billing_media_variant($chosen, $variant)));
        }
        return billing_url('website_media.php?d=' . rawurlencode($slot) . (in_array($slot, array('hero_background', 'hero_mobile'), true) ? '&v=tactical1' : ''));
    }
}

if (!function_exists('billing_homepage_img')) {
    /**
     * A picture with its size set, so the page does not jump while it loads. The hero is loaded first;
     * everything else is loaded when it nears the screen.
     */
    function billing_homepage_img(array $settings, string $slot, string $alt, bool $priority = false, string $variant = 'm'): string
    {
        list($width, $height) = billing_homepage_slot_size($slot);
        // The hero is fetched at once with high priority. Other pictures wait until they are near the screen.
        $loadAttributes = $priority ? 'loading="eager" fetchpriority="high"' : 'loading="lazy"';
        return '<img src="' . billing_homepage_e(billing_homepage_image_url($settings, $slot, $variant))
            . '" width="' . $width . '" height="' . $height . '" alt="' . billing_homepage_e($alt)
            . '" ' . $loadAttributes . ' decoding="async">';
    }
}

if (!function_exists('billing_homepage_href')) {
    /** A button address for the page. Full links and #anchors are used as they are; pages go through billing_url(). */
    function billing_homepage_href(string $url): string
    {
        if ($url === '' || $url[0] === '#' || preg_match('#^https?://#i', $url) === 1) {
            return billing_homepage_e($url);
        }
        return billing_homepage_e(billing_url($url));
    }
}

if (!function_exists('billing_homepage_buttons')) {
    /** Up to two buttons. A button without a label or address is left out. */
    function billing_homepage_buttons(string $label, string $url, string $label2 = '', string $url2 = '', string $class = 'gsw-btn'): string
    {
        $html = '';
        if ($label !== '' && $url !== '') {
            $html .= '<a class="' . $class . '" href="' . billing_homepage_href($url) . '">' . billing_homepage_text($label) . '</a>';
        }
        if ($label2 !== '' && $url2 !== '') {
            $html .= '<a class="gsw-btn-secondary" href="' . billing_homepage_href($url2) . '">' . billing_homepage_text($label2) . '</a>';
        }
        return $html === '' ? '' : '<div class="gsw-hero-actions">' . $html . '</div>';
    }
}

if (!function_exists('billing_homepage_hero_html')) {
    /** The cinematic hero: a large picture behind the headline, with a darkening layer that the administrator sets. */
    function billing_homepage_hero_html(array $hero, array $animation, array $settings): string
    {
        $align = billing_homepage_choice($hero['image_align'] ?? '', array('left', 'center', 'right'), 'center');
        $focus = billing_homepage_choice($hero['image_focus'] ?? '', array('top', 'center', 'bottom'), 'center');
        $overlay = number_format(min(80, max(0, (int)($hero['overlay'] ?? 55))) / 100, 2, '.', '');
        $textAlign = billing_homepage_choice($hero['text_align'] ?? '', array('left', 'center', 'right'), 'left');
        $secondary = !empty($hero['secondary_show']) && trim((string)$hero['secondary_url']) !== '';
        $html = '<section class="gsw-hero-cinematic" aria-labelledby="home-title" data-anim="'
            . billing_homepage_animation($animation, 'zoom') . '" style="--gsw-overlay:' . $overlay . '">' . "\n";
        $html .= '  <picture class="gsw-hero-media" style="object-position:' . $align . ' ' . $focus . '">' . "\n";
        $html .= '    <source media="(max-width: 760px)" srcset="' . billing_homepage_e(billing_homepage_image_url($settings, 'hero_mobile', '')) . '">' . "\n";
        $html .= '    ' . billing_homepage_img($settings, 'hero_background', '', true, '') . "\n";
        $html .= '  </picture>' . "\n";
        $html .= '  <div class="gsw-hero-overlay" aria-hidden="true"></div>' . "\n";
        $html .= '  <div class="gsw-hero-content gsw-align-' . $textAlign . '">' . "\n";
        $html .= '    <h1 id="home-title">' . nl2br(billing_homepage_e(billing_placeholder_fill(billing_homepage_hero_text($hero, 'headline')))) . '</h1>' . "\n";
        $html .= '    <p class="gsw-hero-lede">' . billing_homepage_text(billing_homepage_hero_text($hero, 'lede')) . '</p>' . "\n";
        $html .= '    ' . billing_homepage_buttons(
            billing_homepage_hero_text($hero, 'primary_label'),
            trim((string)$hero['primary_url']) !== '' ? (string)$hero['primary_url'] : 'serverlist.php',
            $secondary ? billing_homepage_hero_text($hero, 'secondary_label') : '',
            $secondary ? (string)$hero['secondary_url'] : ''
        ) . "\n";
        $html .= '  </div>' . "\n";
        return $html . '</section>' . "\n";
    }
}

if (!function_exists('billing_homepage_section_open')) {
    /** The opening tag of a section, with the attributes the page script and the CSS read. */
    function billing_homepage_section_open(array $section, string $anim, string $className = ''): string
    {
        $id = 'sec-' . $section['id'];
        $labelled = $section['title'] !== '' ? ' aria-labelledby="' . $id . '-title"' : '';
        return '<section id="' . $id . '" class="gsw-block ' . $className . '" data-align="' . billing_homepage_e($section['align'])
            . '" data-bg="' . billing_homepage_e($section['background']) . '" data-anim="' . $anim . '"' . $labelled . '>' . "\n";
    }
}

if (!function_exists('billing_homepage_heading')) {
    /** The eyebrow line, heading and paragraph of a section. The heading gets the id the section names itself with. */
    function billing_homepage_heading(array $section, string $class = 'gsw-section-title'): string
    {
        $html = '';
        if ($section['subtitle'] !== '') {
            $html .= '<p class="gsw-section-eyebrow">' . billing_homepage_text($section['subtitle']) . '</p>';
        }
        if ($section['title'] !== '') {
            $html .= '<h2 class="' . $class . '" id="sec-' . $section['id'] . '-title">' . billing_homepage_text($section['title']) . '</h2>';
        }
        if ($section['text'] !== '') {
            $html .= '<p class="gsw-section-copy">' . billing_homepage_text($section['text']) . '</p>';
        }
        return $html;
    }
}

if (!function_exists('billing_homepage_story_html')) {
    /** Image and text. The picture side changes with the alignment setting. */
    function billing_homepage_story_html(array $section, array $settings, string $anim): string
    {
        $html = billing_homepage_section_open($section, $anim, 'gsw-story');
        $html .= '  <div class="gsw-story-inner">' . "\n";
        if ($section['image'] !== '') {
            $html .= '    <figure class="gsw-story-media">' . billing_homepage_img($settings, $section['image'], $section['title']) . '</figure>' . "\n";
        }
        $html .= '    <div class="gsw-story-text">' . billing_homepage_heading($section);
        $html .= billing_homepage_buttons($section['button_label'], $section['button_url'], $section['button2_label'], $section['button2_url']);
        return $html . '</div>' . "\n  </div>\n</section>\n";
    }
}

if (!function_exists('billing_homepage_pin_html')) {
    /**
     * Pinned zoom: consecutive picture sections share one tall track. A full-screen stage stays on screen
     * (CSS position: sticky) while the script moves through the slides: each picture arrives small, zooms toward
     * the visitor and gives way to the next. Without the script the slides are an ordinary stacked list.
     */
    function billing_homepage_pin_html(array $stories, array $settings): string
    {
        $html = '<div class="gsw-pin" data-pin style="--slides:' . count($stories) . '">' . "\n";
        $html .= '  <div class="gsw-pin-stage">' . "\n";
        foreach ($stories as $section) {
            $html .= billing_homepage_section_open($section, 'zoom', 'gsw-pin-slide');
            $html .= '    <figure class="gsw-pin-media">' . billing_homepage_img($settings, $section['image'], $section['title']) . '</figure>' . "\n";
            $html .= '    <div class="gsw-pin-text">' . billing_homepage_heading($section);
            $html .= billing_homepage_buttons($section['button_label'], $section['button_url'], $section['button2_label'], $section['button2_url']);
            $html .= '</div>' . "\n</section>\n";
        }
        return $html . "  </div>\n</div>\n";
    }
}

if (!function_exists('billing_homepage_gallery_html')) {
    /** A grid of pictures, each with a short caption. */
    function billing_homepage_gallery_html(array $section, array $settings, string $anim): string
    {
        $html = billing_homepage_section_open($section, $anim, 'gsw-gallery');
        $html .= '  <div class="gsw-section">' . billing_homepage_heading($section) . '<div class="gsw-grid mt-20">' . "\n";
        foreach ($section['items'] as $item) {
            if (!$item['enabled'] || $item['image'] === '') {
                continue;
            }
            $html .= '    <figure class="gsw-gallery-item">' . billing_homepage_img($settings, $item['image'], $item['title'])
                . '<figcaption>' . billing_homepage_text($item['title']) . '</figcaption></figure>' . "\n";
        }
        return $html . '  </div></div>' . "\n</section>\n";
    }
}

if (!function_exists('billing_homepage_cards_html')) {
    /** Feature cards in a grid, using the storefront's card style. */
    function billing_homepage_cards_html(array $section, string $anim): string
    {
        $html = billing_homepage_section_open($section, $anim);
        $html .= '  <div class="gsw-section">' . billing_homepage_heading($section) . '<div class="gsw-card-row">' . "\n";
        foreach ($section['items'] as $item) {
            if (!$item['enabled']) {
                continue;
            }
            $icon = ($item['icon'] ?? '') !== '' ?billing_icon_html($item['icon']) : '';
            $html .= '    <article class="gsw-feature-card">' . $icon . '<h3>' . billing_homepage_text($item['title']) . '</h3><p>'
                . billing_homepage_text($item['text']) . '</p></article>' . "\n";
        }
        $html .= '  </div>' . billing_homepage_buttons($section['button_label'], $section['button_url'], $section['button2_label'], $section['button2_url']);
        return $html . '</div>' . "\n</section>\n";
    }
}

if (!function_exists('billing_homepage_showcase_html')) {
    /**
     * Sticky screenshot showcase: the heading stays on screen (CSS position: sticky) while the
     * screenshots with their captions scroll past on the other side.
     */
    function billing_homepage_showcase_html(array $section, array $settings, string $anim): string
    {
        $html = billing_homepage_section_open($section, $anim, 'gsw-showcase');
        $html .= '  <div class="gsw-showcase-inner">' . "\n";
        $html .= '    <div class="gsw-showcase-head">' . billing_homepage_heading($section) . '</div>' . "\n";
        $html .= '    <div class="gsw-showcase-list">' . "\n";
        foreach ($section['items'] as $item) {
            if (!$item['enabled'] || $item['image'] === '') {
                continue;
            }
            $html .= '      <figure class="gsw-shot">' . billing_homepage_img($settings, $item['image'], $item['title'])
                . '<figcaption><strong>' . billing_homepage_text($item['title']) . '</strong> '
                . billing_homepage_text($item['text']) . '</figcaption></figure>' . "\n";
        }
        return $html . '    </div>' . "\n  </div>\n</section>\n";
    }
}

if (!function_exists('billing_homepage_cta_html')) {
    /** A closing call to action panel with up to two buttons. */
    function billing_homepage_cta_html(array $section, string $anim): string
    {
        $html = billing_homepage_section_open($section, $anim);
        $html .= '  <div class="gsw-callout-panel gsw-final-cta">' . billing_homepage_heading($section, '') . "\n";
        $html .= billing_homepage_buttons($section['button_label'], $section['button_url'], $section['button2_label'], $section['button2_url'], 'gsw-btn');
        return $html . "\n  </div>\n</section>\n";
    }
}

if (!function_exists('billing_homepage_games_html')) {
    /** The featured games row. It uses the games list from the content layers. */
    function billing_homepage_games_html(array $settings): string
    {
        $cards = array_slice(billing_homepage_featured_cards($settings), 0, 3);
        if ($cards === array()) {
            return '';
        }
        $html = '<section id="sec-games" class="gsw-supported-games-banner" aria-label="Featured game servers">' . "\n";
        $html .= '  <div class="gsw-supported-games-inner">' . "\n";
        foreach ($cards as $card) {
            $html .= billing_homepage_featured_card_html($card);
        }
        $html .= "  </div>\n";
        $html .= '  <div class="gsw-games-more">' . billing_homepage_buttons('Browse All Game Servers', 'serverlist.php') . "</div>\n";
        return $html . "</section>\n";
    }
}

if (!function_exists('billing_homepage_featured_cards')) {
    /**
     * The featured games for the homepage, read from the live catalog every time. Prices, slots and the
     * order link come from the catalog. Empty when there is no database or the catalog cannot be read.
     */
    function billing_homepage_featured_cards(array $settings): array
    {
        $db = billing_website_connection();
        if (!$db instanceof mysqli) {
            return array();
        }
        $prefix = (string)($GLOBALS['table_prefix'] ?? '');
        try {
            $rows = catalog_load_enabled_games($db, $prefix);
        } catch (Throwable $e) {
            return array();
        }
        return billing_featured_cards($rows, $settings['featured'], function (array $row) use ($db, $prefix) {
            return storefront_available_variant($db, $prefix, $row['variant_ids'] ?? array());
        });
    }
}

if (!function_exists('billing_homepage_featured_card_html')) {
    /** One featured game. An unavailable game shows its name and "Unavailable", with no order link. */
    function billing_homepage_featured_card_html(array $card): string
    {
        $html = '    <article class="gsw-supported-game-card">';
        if ($card['image'] !== '') {
            $html .= '<img src="' . billing_homepage_e(game_image_url($card['image'])) . '" width="460" height="215" alt="" loading="lazy" decoding="async">';
        }
        $html .= '<h3>' . billing_homepage_e($card['name']) . '</h3>';
        if ($card['label'] !== '') {
            $html .= '<p class="gsw-chip-price">' . billing_homepage_e($card['label']) . '</p>';
        }
        if ($card['description'] !== '') {
            $html .= '<p>' . billing_homepage_e($card['description']) . '</p>';
        }
        if ($card['price'] !== '' || $card['slots'] !== '') {
            $html .= '<p class="gsw-catalog-meta"><span>' . billing_homepage_e($card['slots']) . '</span> <span>' . billing_homepage_e($card['price']) . '</span></p>';
        }
        if ($card['available']) {
            $html .= '<a class="gsw-btn" href="' . billing_homepage_e(billing_url('order.php?home_cfg_id=' . urlencode((string)$card['order_id']))) . '">Configure Server</a>';
        } else {
            $html .= '<span class="muted">Unavailable</span>';
        }
        return $html . "</article>\n";
    }
}

if (!function_exists('billing_homepage_features_html')) {
    /** The customer feature cards. Only enabled cards whose platform capability is on are shown. */
    function billing_homepage_features_html(array $settings): string
    {
        $cards = billing_features_visible($settings['features'], billing_product_capabilities());
        if ($cards === array()) {
            return '';
        }
        $html = '<section id="sec-features" class="gsw-section" aria-labelledby="features-title">' . "\n";
        $html .= '  <h2 class="gsw-section-title" id="features-title">Everything you need to run your community.</h2>' . "\n";
        $html .= '  <div class="gsw-feature-grid">' . "\n";
        foreach ($cards as $card) {
            $html .= '    <article class="gsw-feature-card">';
            $html .= billing_icon_html($card['icon']);
            $html .= '<h3>' . billing_homepage_e($card['title']) . '</h3>';
            $html .= '<p>' . billing_homepage_e($card['text']) . '</p>';
            if ($card['doc_url'] !== '') {
                $html .= '<a href="' . billing_homepage_e(billing_pages_href($card['doc_url'])) . '">Documentation</a>';
            }
            $html .= "</article>\n";
        }
        return $html . "  </div>\n</section>\n";
    }
}

if (!function_exists('billing_homepage_locations_html')) {
    /**
     * The hosting locations, read from Billing Locations (enabled cities only). The marketing text
     * for each one is optional and comes from the website settings. Nothing is hardcoded here.
     */
    function billing_homepage_locations_html(array $settings): string
    {
        $cities = billing_homepage_city_rows();
        if ($cities === array()) {
            return '';
        }
        $html = '<section id="sec-locations" class="gsw-section" aria-labelledby="locations-title">' . "\n";
        $html .= '  <p class="gsw-section-eyebrow">' . billing_text_e('home.locations.eyebrow') . '</p>' . "\n";
        $html .= '  <h2 class="gsw-section-title" id="locations-title">' . billing_text_e('home.locations.title') . '</h2>' . "\n";
        $html .= '  <p class="gsw-section-copy">' . billing_text_e('home.locations.copy') . '</p>' . "\n";
        $html .= '  <ul class="gsw-location-list" aria-label="Hosting locations">' . "\n";
        foreach ($cities as $city) {
            $id = (string)(int)$city['location_id'];
            $text = (string)($settings['locations'][$id] ?? '');
            $html .= '    <li><strong>' . billing_homepage_e($city['name']) . '</strong>';
            if (!empty($city['region_name'])) {
                $html .= ' <span class="muted">' . billing_homepage_e($city['region_name']) . '</span>';
            }
            if ($text !== '') {
                $html .= '<br>' . billing_homepage_e($text);
            }
            $html .= "</li>\n";
        }
        return $html . "  </ul>\n</section>\n";
    }
}

if (!function_exists('billing_homepage_city_rows')) {
    /** The enabled Billing Locations (cities with an enabled region). Empty when there is no database. */
    function billing_homepage_city_rows(): array
    {
        $db = billing_website_connection();
        if (!$db instanceof mysqli) {
            return array();
        }
        try {
            return storefront_load_enabled_cities($db, (string)($GLOBALS['table_prefix'] ?? ''));
        } catch (Throwable $e) {
            return array();
        }
    }
}

if (!function_exists('billing_homepage_section_html')) {
    /** One section, drawn by its type. Returns '' for a section that is turned off. */
    function billing_homepage_section_html(array $section, array $settings, array $animation): string
    {
        if (!$section['enabled']) {
            return '';
        }
        $anim = billing_homepage_animation($animation, $section['animation']);
        switch ($section['type']) {
            case 'story':
                return billing_homepage_story_html($section, $settings, $anim);
            case 'gallery':
                return billing_homepage_gallery_html($section, $settings, $anim);
            case 'cards':
                return billing_homepage_cards_html($section, $anim);
            case 'showcase':
                return billing_homepage_showcase_html($section, $settings, $anim);
            case 'cta':
                return billing_homepage_cta_html($section, $anim);
            case 'games':
                return billing_homepage_games_html($settings);
            case 'locations':
                return billing_homepage_locations_html($settings);
            case 'features':
                return billing_homepage_features_html($settings);
        }
        return '';
    }
}

if (!function_exists('billing_homepage_body_attributes')) {
    /**
     * The attributes on <body> that the scroll script reads: whether motion is on, its intensity, and
     * whether it may run on small screens. The script still stops when visitors ask for reduced motion.
     */
    function billing_homepage_body_attributes(array $animation): string
    {
        return 'data-gsw-motion="' . (!empty($animation['enabled']) ? '1' : '0') . '" data-gsw-intensity="'
            . billing_homepage_e($animation['intensity']) . '" data-gsw-mobile="' . (!empty($animation['mobile']) ? '1' : '0') . '"';
    }
}

if (!function_exists('billing_homepage_sections_html')) {
    /** Every section after the hero, in order. $settings is the published website settings (it holds the chosen pictures). */
    function billing_homepage_sections_html(array $homepage, array $settings): string
    {
        $html = '';
        $run = array();
        foreach ($homepage['sections'] as $section) {
            if ($section['enabled'] && $section['type'] === 'story' && $section['image'] !== ''
                && billing_homepage_animation($homepage['animation'], $section['animation']) === 'zoom') {
                $run[] = $section;
                continue;
            }
            if ($run !== array()) {
                $html .= billing_homepage_pin_html($run, $settings);
                $run = array();
            }
            $html .= billing_homepage_section_html($section, $settings, $homepage['animation']);
        }
        if ($run !== array()) {
            $html .= billing_homepage_pin_html($run, $settings);
        }
        return $html;
    }
}

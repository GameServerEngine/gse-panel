<?php
/*
 * Billing > Website > Homepage: the admin form for the hero, the scroll animation and the section list.
 *
 * Every action is a POST with the session CSRF token (checked by admin_website.php before this runs).
 * Move, add, remove and restore are small forms of their own. The editors are one form that saves
 * the whole homepage as a draft, so nothing is saved until the administrator presses Save.
 */

require_once __DIR__ . '/website_homepage_render.php';

if (!function_exists('billing_homepage_admin_is_action')) {
    /** True for the POST actions that change the homepage layout. */
    function billing_homepage_admin_is_action(string $do): bool
    {
        return in_array($do, array('home_save', 'home_move', 'home_add', 'home_remove', 'home_restore_section', 'home_restore_hero', 'home_restore_all'), true);
    }
}

if (!function_exists('billing_homepage_keyed')) {
    /** The section list keyed by section id, the shape the form sends. Clean code then checks each one by its id. */
    function billing_homepage_keyed(array $homepage): array
    {
        $keyed = array();
        foreach ($homepage['sections'] as $section) {
            $keyed[$section['id']] = $section;
        }
        $homepage['sections'] = $keyed;
        return $homepage;
    }
}

if (!function_exists('billing_homepage_admin_input')) {
    /**
     * The homepage to check and save for one action. Returns the raw form data for 'home_save', or the
     * current layout with the one change applied for the other actions.
     */
    function billing_homepage_admin_input(string $do, array $post, array $homepage): array
    {
        if ($do === 'home_save') {
            return is_array($post['homepage'] ?? null) ? $post['homepage'] : array();
        }
        $id = (string)($post['id'] ?? '');
        $sections = $homepage['sections'];
        if ($do === 'home_move') {
            $sections = billing_homepage_move($sections, $id, (string)($post['dir'] ?? '') === 'up' ? 'up' : 'down');
        } elseif ($do === 'home_add') {
            $sections = billing_homepage_add($sections, (string)($post['template'] ?? ''));
        } elseif ($do === 'home_remove') {
            $sections = billing_homepage_remove($sections, $id);
        } elseif ($do === 'home_restore_section') {
            $sections = billing_homepage_restore_section($sections, $id);
        } elseif ($do === 'home_restore_hero') {
            $homepage['hero'] = billing_homepage_hero_blank();
            $homepage['animation'] = billing_homepage_animation_defaults();
        } elseif ($do === 'home_restore_all') {
            $homepage = billing_homepage_defaults();
            $sections = $homepage['sections'];
        }
        $homepage['sections'] = $sections;
        return billing_homepage_keyed($homepage);
    }
}

if (!function_exists('billing_homepage_admin_select')) {
    /** A labelled dropdown. $options maps the saved value to the text shown. */
    function billing_homepage_admin_select(string $name, array $options, string $selected, string $label): string
    {
        $html = '<label class="homepage-field">' . billing_homepage_e($label) . ' <select name="' . billing_homepage_e($name) . '">';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . billing_homepage_e($value) . '"' . ((string)$value === $selected ? ' selected' : '') . '>'
                . billing_homepage_e($text) . '</option>';
        }
        return $html . '</select></label>';
    }
}

if (!function_exists('billing_homepage_admin_text')) {
    /** A labelled text box or text area. */
    function billing_homepage_admin_text(string $name, string $value, string $label, int $max, bool $multiline = false): string
    {
        $control = $multiline
            ? '<textarea name="' . billing_homepage_e($name) . '" rows="3" maxlength="' . $max . '">' . billing_homepage_e($value) . '</textarea>'
            : '<input type="text" name="' . billing_homepage_e($name) . '" maxlength="' . $max . '" value="' . billing_homepage_e($value) . '">';
        return '<label class="homepage-field">' . billing_homepage_e($label) . $control . '</label>';
    }
}

if (!function_exists('billing_homepage_admin_check')) {
    /** A labelled checkbox. */
    function billing_homepage_admin_check(string $name, bool $checked, string $label): string
    {
        return '<label class="homepage-field homepage-check"><input type="checkbox" name="' . billing_homepage_e($name) . '" value="1"'
            . ($checked ? ' checked' : '') . '> ' . billing_homepage_e($label) . '</label>';
    }
}

if (!function_exists('billing_homepage_admin_slot_options')) {
    /** Image slots for a dropdown. The empty choice means the slot's bundled placeholder. */
    function billing_homepage_admin_slot_options(bool $withDefault): array
    {
        $options = $withDefault ? array('' => 'Bundled placeholder') : array();
        foreach (billing_media_slots() as $slot => $info) {
            $options[$slot] = $info[0] . ' (' . $info[1] . ')';
        }
        return $options;
    }
}

if (!function_exists('billing_homepage_admin_small_form')) {
    /** A one-button form (outside the editor form) that sends an action with some hidden fields. */
    function billing_homepage_admin_small_form(string $csrf, string $do, array $fields, string $label, string $aria = ''): string
    {
        $html = '<form method="POST" class="homepage-inline"><input type="hidden" name="csrf" value="' . billing_homepage_e($csrf) . '">'
            . '<input type="hidden" name="do" value="' . billing_homepage_e($do) . '">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . billing_homepage_e($name) . '" value="' . billing_homepage_e($value) . '">';
        }
        $ariaAttr = $aria !== '' ? ' aria-label="' . billing_homepage_e($aria) . '"' : '';
        return $html . '<button type="submit"' . $ariaAttr . '>' . billing_homepage_e($label) . '</button></form>';
    }
}

if (!function_exists('billing_homepage_admin_table')) {
    /** The overview: order, name, on or off, and the buttons that move, remove or restore a section. */
    function billing_homepage_admin_table(array $sections, string $csrf): string
    {
        $types = billing_homepage_types();
        $last = count($sections) - 1;
        $html = '<table class="homepage-table"><thead><tr><th>Order</th><th>Section</th><th>Shown</th><th>Move</th><th>Edit</th><th>Restore or remove</th></tr></thead><tbody>' . "\n";
        foreach ($sections as $index => $section) {
            $name = $section['title'] !== '' ? $section['title'] : ($types[$section['type']] ?? $section['type']);
            $html .= '<tr><td>' . ($index + 1) . '</td><td>' . billing_homepage_e($name) . '<br><span class="muted">' . billing_homepage_e($types[$section['type']] ?? '') . '</span></td>';
            $html .= '<td>' . ($section['enabled'] ? 'On' : 'Off') . '</td><td>';
            if ($index > 0) {
                $html .= billing_homepage_admin_small_form($csrf, 'home_move', array('id' => $section['id'], 'dir' => 'up'), 'Move Up', 'Move ' . $name . ' up');
            }
            if ($index < $last) {
                $html .= billing_homepage_admin_small_form($csrf, 'home_move', array('id' => $section['id'], 'dir' => 'down'), 'Move Down', 'Move ' . $name . ' down');
            }
            $html .= '</td><td><a href="#edit-' . billing_homepage_e($section['id']) . '">Edit</a></td><td>';
            if (billing_homepage_find_default($section['id']) !== null) {
                $html .= billing_homepage_admin_small_form($csrf, 'home_restore_section', array('id' => $section['id']), 'Restore default');
            } else {
                $html .= billing_homepage_admin_small_form($csrf, 'home_remove', array('id' => $section['id']), 'Remove');
            }
            $html .= '</td></tr>' . "\n";
        }
        return $html . '</tbody></table>' . "\n";
    }
}

if (!function_exists('billing_homepage_admin_item_editor')) {
    /** The fields of one card, gallery picture or screenshot. $withImage is false for cards. */
    function billing_homepage_admin_item_editor(string $prefix, array $item, bool $withImage): string
    {
        $html = '<fieldset class="homepage-item"><legend>Item</legend>';
        $html .= billing_homepage_admin_text($prefix . '[title]', $item['title'], 'Title', 120);
        $html .= billing_homepage_admin_text($prefix . '[text]', $item['text'], 'Text', 400, true);
        if ($withImage) {
            $html .= billing_homepage_admin_select($prefix . '[image]', billing_homepage_admin_slot_options(true), $item['image'], 'Picture');
        } else {
            $icons = array('' => 'No icon') + array_combine(billing_features_icons(), billing_features_icons());
            $html .= billing_homepage_admin_select($prefix . '[icon]', $icons, (string)($item['icon'] ?? ''), 'Icon');
        }
        return $html . billing_homepage_admin_check($prefix . '[enabled]', !empty($item['enabled']), 'Show this item') . '</fieldset>';
    }
}

if (!function_exists('billing_homepage_admin_section_editor')) {
    /** The editor for one section, inside the save form. Buttons and pictures are picked here. */
    function billing_homepage_admin_section_editor(array $section, array $animation): string
    {
        $id = $section['id'];
        $prefix = 'homepage[sections][' . $id . ']';
        $types = billing_homepage_types();
        $name = $section['title'] !== '' ? $section['title'] : ($types[$section['type']] ?? $section['type']);
        $html = '<details class="homepage-editor" id="edit-' . billing_homepage_e($id) . '"><summary>' . billing_homepage_e($name)
            . ' <span class="muted">(' . billing_homepage_e($types[$section['type']] ?? '') . ')</span></summary>' . "\n";
        $html .= '<input type="hidden" name="' . $prefix . '[type]" value="' . billing_homepage_e($section['type']) . '">';
        $html .= billing_homepage_admin_check($prefix . '[enabled]', $section['enabled'], 'Show this section on the homepage');
        if (in_array($section['type'], array('games', 'locations'), true)) {
            return $html . '<p class="muted">This section shows the storefront game and location lists. Their text is set in the content files.</p></details>' . "\n";
        }
        $html .= billing_homepage_admin_text($prefix . '[subtitle]', $section['subtitle'], 'Small line above the heading', 200);
        $html .= billing_homepage_admin_text($prefix . '[title]', $section['title'], 'Heading', 200);
        $html .= billing_homepage_admin_text($prefix . '[text]', $section['text'], 'Description', 1000, true);
        if (in_array($section['type'], array('story', 'showcase'), true)) {
            $html .= billing_homepage_admin_select($prefix . '[image]', billing_homepage_admin_slot_options(true), $section['image'], 'Picture');
            $html .= '<p class="muted">To change the picture, upload or choose one in Images &amp; Media.</p>';
        }
        if ($section['type'] === 'story') {
            $html .= billing_homepage_admin_select($prefix . '[align]', array('left' => 'Picture on the left', 'right' => 'Picture on the right'), $section['align'], 'Picture side');
        }
        $html .= billing_homepage_admin_select($prefix . '[background]', array('dark' => 'Dark', 'light' => 'Light', 'accent' => 'Accent colour'), $section['background'], 'Background');
        $html .= billing_homepage_admin_select($prefix . '[animation]', billing_homepage_animations(), $section['animation'], 'Scroll animation');
        $html .= billing_homepage_admin_text($prefix . '[button_label]', $section['button_label'], 'Button text', 60);
        $html .= billing_homepage_admin_text($prefix . '[button_url]', $section['button_url'], 'Button address (a page such as serverlist.php, or https://)', 300);
        $html .= billing_homepage_admin_text($prefix . '[button2_label]', $section['button2_label'], 'Second button text', 60);
        $html .= billing_homepage_admin_text($prefix . '[button2_url]', $section['button2_url'], 'Second button address', 300);
        foreach ($section['items'] as $index => $item) {
            $html .= billing_homepage_admin_item_editor($prefix . '[items][' . $index . ']', $item, $section['type'] !== 'cards');
        }
        return $html . '</details>' . "\n";
    }
}

if (!function_exists('billing_homepage_admin_hero')) {
    /** The hero fields. Empty text fields show the text the storefront uses, so the administrator sees what is live. */
    function billing_homepage_admin_hero(array $hero): string
    {
        $html = '<fieldset class="homepage-group"><legend>Hero (top of the homepage)</legend>';
        $html .= billing_homepage_admin_text('homepage[hero][headline]', billing_homepage_hero_text($hero, 'headline'), 'Headline (one line per line break)', 200, true);
        $html .= billing_homepage_admin_text('homepage[hero][lede]', billing_homepage_hero_text($hero, 'lede'), 'Supporting text', 500, true);
        $html .= billing_homepage_admin_text('homepage[hero][primary_label]', billing_homepage_hero_text($hero, 'primary_label'), 'Main button text', 60);
        $html .= billing_homepage_admin_text('homepage[hero][primary_url]', (string)$hero['primary_url'], 'Main button destination (blank = serverlist.php)', 300);
        $html .= billing_homepage_admin_check('homepage[hero][secondary_show]', !empty($hero['secondary_show']), 'Show a second button (only when it has a destination)');
        $html .= billing_homepage_admin_text('homepage[hero][secondary_label]', billing_homepage_hero_text($hero, 'secondary_label'), 'Second button text', 60);
        $html .= billing_homepage_admin_text('homepage[hero][secondary_url]', (string)$hero['secondary_url'], 'Second button destination (for example a demo page)', 300);
        $html .= billing_homepage_admin_select('homepage[hero][image_align]', array('left' => 'Left', 'center' => 'Centre', 'right' => 'Right'), $hero['image_align'], 'Image alignment');
        $html .= billing_homepage_admin_select('homepage[hero][image_focus]', array('top' => 'Top', 'center' => 'Middle', 'bottom' => 'Bottom'), $hero['image_focus'], 'Focal point (which part of the picture stays in view)');
        $html .= '<label class="homepage-field">Overlay darkness (0 to 80 percent) <input type="number" name="homepage[hero][overlay]" min="0" max="80" value="' . (int)$hero['overlay'] . '"></label>';
        $html .= billing_homepage_admin_select('homepage[hero][text_align]', array('left' => 'Left', 'center' => 'Centre', 'right' => 'Right'), $hero['text_align'], 'Text alignment');
        $html .= billing_homepage_admin_select('homepage[hero][intensity]', array('low' => 'Low', 'normal' => 'Normal', 'high' => 'High'), $hero['intensity'], 'Animation intensity');
        return $html . '<p class="muted">Pictures: the hero background and the mobile hero picture are set in Images &amp; Media.</p></fieldset>' . "\n";
    }
}

if (!function_exists('billing_homepage_admin_animation')) {
    /** The site-wide animation switches. A switch that is off stops that effect everywhere. */
    function billing_homepage_admin_animation(array $animation): string
    {
        $html = '<fieldset class="homepage-group"><legend>Scroll animation (all sections)</legend>';
        $html .= billing_homepage_admin_check('homepage[animation][enabled]', !empty($animation['enabled']), 'Animations on');
        $html .= billing_homepage_admin_check('homepage[animation][zoom]', !empty($animation['zoom']), 'Pinned zoom');
        $html .= billing_homepage_admin_check('homepage[animation][sticky]', !empty($animation['sticky']), 'Sticky headings');
        $html .= billing_homepage_admin_check('homepage[animation][mobile]', !empty($animation['mobile']), 'Animations on small screens');
        $html .= billing_homepage_admin_select('homepage[animation][intensity]', array('low' => 'Low', 'normal' => 'Normal', 'high' => 'High'), $animation['intensity'], 'Intensity');
        return $html . '<p class="muted">Visitors who ask their device for less motion never see animation, whatever is set here.</p></fieldset>' . "\n";
    }
}

if (!function_exists('billing_homepage_admin_page')) {
    /** The whole Homepage tab. $homepage is the draft layout, $settings the draft (for the picture choices). */
    function billing_homepage_admin_page(array $homepage, string $csrf): string
    {
        $html = '<h4>Sections</h4>' . "\n";
        $html .= '<p class="muted">Order, show or hide and restore sections here. Edit the wording and pictures below, then press Save homepage.</p>' . "\n";
        $html .= billing_homepage_admin_table($homepage['sections'], $csrf);
        $html .= '<form method="POST" class="homepage-inline"><input type="hidden" name="csrf" value="' . billing_homepage_e($csrf) . '">'
            . '<input type="hidden" name="do" value="home_add"><label class="homepage-field">Add a section from a template '
            . '<select name="template">';
        foreach (billing_homepage_templates() as $key => $template) {
            $html .= '<option value="' . billing_homepage_e($key) . '">' . billing_homepage_e($template[0]) . '</option>';
        }
        $html .= '</select></label> <button type="submit">Add section</button></form>' . "\n";

        $html .= '<form method="POST" class="homepage-form" id="homepage-form"><input type="hidden" name="csrf" value="' . billing_homepage_e($csrf) . '">' . "\n";
        $html .= billing_homepage_admin_hero($homepage['hero']);
        $html .= billing_homepage_admin_animation($homepage['animation']);
        $html .= '<h4>Section text and pictures</h4>' . "\n";
        foreach ($homepage['sections'] as $section) {
            $html .= billing_homepage_admin_section_editor($section, $homepage['animation']);
        }
        $html .= '<p><button type="submit" name="do" value="home_save">Save homepage (draft)</button></p></form>' . "\n";

        $html .= '<h4>Restore defaults</h4>' . "\n";
        $html .= '<p>' . billing_homepage_admin_small_form($csrf, 'home_restore_hero', array(), 'Restore default hero')
            . ' ' . billing_homepage_admin_small_form($csrf, 'home_restore_all', array(), 'Restore the whole default homepage') . '</p>' . "\n";
        return $html . '<p class="muted"><a href="modules/billing/index.php">Open the published homepage</a>. Drafts show there only after you publish.</p>' . "\n";
    }
}

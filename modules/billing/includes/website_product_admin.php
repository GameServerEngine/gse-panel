<?php
/*
 * Billing > Website: the admin forms for Featured Games, Customer Features, Navigation & Footer,
 * Company & Contact, and Legal Pages. Each form posts one "do" action. billing_product_admin_input()
 * turns the posted form into the full draft, keeping every other section as it is in the draft.
 * Only panel administrators reach these functions (admin_website.php checks that and the CSRF token).
 */

require_once __DIR__ . '/website_product.php';

if (!function_exists('billing_product_admin_is_action')) {
    /** True for the actions that save a product section. */
    function billing_product_admin_is_action(string $do): bool
    {
        return in_array($do, array('save_featured', 'save_features', 'save_navigation', 'save_company', 'save_legal'), true);
    }
}

if (!function_exists('billing_product_admin_e')) {
    function billing_product_admin_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_product_admin_features_input')) {
    /** The posted feature cards, plus a new custom card when the "add" row has a title. */
    function billing_product_admin_features_input(array $post): array
    {
        $features = is_array($post['features'] ?? null) ? $post['features'] : array();
        $new = is_array($post['new_card'] ?? null) ? $post['new_card'] : array();
        if (trim((string)($new['title'] ?? '')) !== '') {
            $id = 'custom_' . bin2hex(random_bytes(4));
            $features[$id] = array('enabled' => 1, 'order' => 100, 'title' => $new['title'], 'text' => $new['text'] ?? '',
                'icon' => $new['icon'] ?? 'star', 'doc_url' => $new['doc_url'] ?? '');
        }
        return $features;
    }
}

if (!function_exists('billing_product_admin_nav_input')) {
    /** The posted links and footer social links, plus a new custom link when the "add" row is filled in. */
    function billing_product_admin_nav_input(array $post): array
    {
        $items = is_array($post['items'] ?? null) ? $post['items'] : array();
        $new = is_array($post['new_link'] ?? null) ? $post['new_link'] : array();
        if (trim((string)($new['label'] ?? '')) !== '') {
            $items['link_' . bin2hex(random_bytes(4))] = array('enabled' => 1, 'order' => 100,
                'label' => $new['label'], 'target' => $new['url'] ?? '');
        }
        return array('items' => $items, 'social' => is_array($post['social'] ?? null) ? $post['social'] : array());
    }
}

if (!function_exists('billing_product_admin_input')) {
    /**
     * The whole draft with one product section replaced by what the form posted. The other sections, the
     * general fields and the homepage are kept from the draft.
     */
    function billing_product_admin_input(string $do, array $post, array $draft): array
    {
        $input = $draft;
        if ($do === 'save_featured') {
            $featured = is_array($post['featured'] ?? null) ? $post['featured'] : array();
            // Games missing from the form (for example, no longer in the catalog) keep their saved choice.
            // array_replace keeps numeric game keys as they are (array_merge would renumber them).
            $featured['games'] = array_replace($draft['featured']['games'], is_array($featured['games'] ?? null) ? $featured['games'] : array());
            $input['featured'] = $featured;
        }
        if ($do === 'save_features') {
            $input['features'] = billing_product_admin_features_input($post);
        }
        if ($do === 'save_navigation') {
            $input['navigation'] = billing_product_admin_nav_input($post);
        }
        if ($do === 'save_company') {
            $input['pages'] = array_merge($draft['pages'], is_array($post['pages'] ?? null) ? $post['pages'] : array());
            $input['locations'] = is_array($post['locations'] ?? null) ? $post['locations'] : array();
        }
        if ($do === 'save_legal') {
            $input['pages'] = array_merge($draft['pages'], is_array($post['pages'] ?? null) ? $post['pages'] : array());
            $input['pages']['legal_reviewed'] = !empty($post['legal_reviewed']);
        }
        return $input;
    }
}

if (!function_exists('billing_product_admin_save_button')) {
    /** The submit button of a product form. The "do" value tells billing_product_admin_input() which form was sent. */
    function billing_product_admin_save_button(string $do, string $csrf, string $label = 'Save draft'): string
    {
        return '<input type="hidden" name="csrf" value="' . billing_product_admin_e($csrf) . '">'
            . '<button type="submit" name="do" value="' . billing_product_admin_e($do) . '">' . billing_product_admin_e($label) . '</button>';
    }
}

if (!function_exists('billing_product_admin_featured_page')) {
    /** The Featured Games form. Rows come from the enabled catalog; prices are shown for reference only. */
    function billing_product_admin_featured_page(array $featured, array $catalogRows, string $csrf): string
    {
        $e = 'billing_product_admin_e';
        $html = '<h4>Featured Games</h4>';
        $html .= '<p class="muted">Games come from the enabled game catalog. Prices, slots and offers are read from the catalog and cannot be typed here.</p>';
        $html .= '<form method="POST" class="coupon-form">';
        $html .= '<label>Mode <select name="featured[mode]">'
            . '<option value="auto"' . ($featured['mode'] === 'auto' ? ' selected' : '') . '>Automatic: first games from the catalog</option>'
            . '<option value="manual"' . ($featured['mode'] === 'manual' ? ' selected' : '') . '>Manual: only the games I tick</option></select></label> ';
        $html .= '<label>Unavailable games <select name="featured[when_unavailable]">'
            . '<option value="hide"' . ($featured['when_unavailable'] === 'hide' ? ' selected' : '') . '>Hide them</option>'
            . '<option value="show"' . ($featured['when_unavailable'] === 'show' ? ' selected' : '') . '>Show as Unavailable</option></select></label> ';
        $html .= '<label>Maximum <input type="number" name="featured[limit]" min="1" max="8" value="' . $e($featured['limit']) . '" style="width:70px;"></label>';
        $html .= '<table><thead><tr><th>Show</th><th>Game</th><th>Starting price (catalog)</th><th>Order</th><th>Promo label</th><th>Marketing description</th></tr></thead><tbody>';
        foreach ($catalogRows as $row) {
            $key = billing_product_game_identity($row);
            $saved = $featured['games'][$key] ?? array('enabled' => false, 'order' => 0, 'label' => '', 'description' => '');
            $name = 'featured[games][' . $key . ']';
            $html .= '<tr><td><input type="checkbox" name="' . $name . '[enabled]" value="1"' . ($saved['enabled'] ? ' checked' : '') . '></td>'
                . '<td>' . $e((string)($row['display_name'] ?? $row['game_name'] ?? $key)) . '</td>'
                . '<td>' . $e(billing_product_price_label($row['starting_price_monthly'] ?? null)) . '</td>'
                . '<td><input type="number" name="' . $name . '[order]" value="' . $e($saved['order']) . '" style="width:70px;"></td>'
                . '<td><input type="text" name="' . $name . '[label]" maxlength="40" value="' . $e($saved['label']) . '"></td>'
                . '<td><input type="text" name="' . $name . '[description]" maxlength="240" value="' . $e($saved['description']) . '"></td></tr>';
        }
        $html .= '</tbody></table>';
        if ($catalogRows === array()) {
            $html .= '<p class="muted">No game is enabled in the catalog, so nothing can be featured yet.</p>';
        }
        return $html . '<div style="margin:10px 0 18px;">' . billing_product_admin_save_button('save_featured', $csrf) . '</div></form>';
    }
}

if (!function_exists('billing_product_admin_features_page')) {
    /** The Customer Features form: one row per card, plus a row to add a custom card. */
    function billing_product_admin_features_page(array $cards, string $csrf): string
    {
        $e = 'billing_product_admin_e';
        $html = '<h4>Customer Features</h4>';
        $html .= '<p class="muted">Turn a card off to hide it. A card for a platform feature (AI Assist) also hides itself when that feature is switched off in site configuration.</p>';
        $html .= '<form method="POST" class="coupon-form"><table><thead><tr><th>On</th><th>Order</th><th>Title</th><th>Description</th><th>Icon</th><th>Documentation link</th></tr></thead><tbody>';
        foreach ($cards as $id => $card) {
            $name = 'features[' . $id . ']';
            $html .= '<tr><td><input type="checkbox" name="' . $name . '[enabled]" value="1"' . ($card['enabled'] ? ' checked' : '') . '></td>'
                . '<td><input type="number" name="' . $name . '[order]" value="' . $e($card['order']) . '" style="width:60px;"></td>'
                . '<td><input type="text" name="' . $name . '[title]" maxlength="80" value="' . $e($card['title']) . '"></td>'
                . '<td><input type="text" name="' . $name . '[text]" maxlength="240" value="' . $e($card['text']) . '" style="width:280px;"></td>'
                . '<td>' . billing_product_admin_icon_select($name . '[icon]', (string)$card['icon']) . '</td>'
                . '<td><input type="text" name="' . $name . '[doc_url]" maxlength="300" value="' . $e($card['doc_url']) . '"></td></tr>';
        }
        $html .= '</tbody></table>';
        $html .= '<h4>Add a custom card</h4>';
        $html .= '<label>Title <input type="text" name="new_card[title]" maxlength="80"></label> <label>Description <input type="text" name="new_card[text]" maxlength="240"></label> ';
        $html .= billing_product_admin_icon_select('new_card[icon]', 'star') . ' <label>Documentation link <input type="text" name="new_card[doc_url]" maxlength="300"></label>';
        return $html . '<div style="margin:10px 0 18px;">' . billing_product_admin_save_button('save_features', $csrf, 'Save cards') . '</div></form>';
    }
}

if (!function_exists('billing_product_admin_icon_select')) {
    /** A drop-down of the approved icon names. */
    function billing_product_admin_icon_select(string $name, string $selected): string
    {
        $html = '<select name="' . billing_product_admin_e($name) . '">';
        foreach (billing_features_icons() as $icon) {
            $html .= '<option value="' . billing_product_admin_e($icon) . '"' . ($icon === $selected ? ' selected' : '') . '>' . billing_product_admin_e($icon) . '</option>';
        }
        return $html . '</select>';
    }
}

if (!function_exists('billing_product_admin_navigation_page')) {
    /** The navigation and footer form. Built-in links keep their page; only the wording, order and on/off change. */
    function billing_product_admin_navigation_page(array $navigation, string $csrf): string
    {
        $e = 'billing_product_admin_e';
        $html = '<h4>Navigation</h4><p class="muted">Account and login always stay in the menu. Links only go to this site or to safe http, https and mailto addresses.</p>';
        $html .= '<form method="POST" class="coupon-form"><table><thead><tr><th>On</th><th>Order</th><th>Label</th><th>Goes to</th></tr></thead><tbody>';
        foreach ($navigation['items'] as $id => $item) {
            $name = 'items[' . $id . ']';
            $html .= '<tr><td><input type="hidden" name="' . $name . '[enabled]" value="0"><input type="checkbox" name="' . $name . '[enabled]" value="1"' . ($item['enabled'] ? ' checked' : '') . '></td>'
                . '<td><input type="number" name="' . $name . '[order]" value="' . $e($item['order']) . '" style="width:60px;"></td>'
                . '<td><input type="text" name="' . $name . '[label]" maxlength="40" value="' . $e($item['label']) . '"></td>'
                . '<td>' . $e($item['target']) . ($item['custom'] ? '<input type="hidden" name="' . $name . '[target]" value="' . $e($item['target']) . '">' : '') . '</td></tr>';
        }
        $html .= '</tbody></table><h4>Footer social links</h4>';
        for ($i = 0; $i < 6; $i++) {
            $social = $navigation['footer_social'][$i] ?? array('label' => '', 'url' => '');
            $html .= '<label>Label <input type="text" name="social[' . $i . '][label]" maxlength="40" value="' . $e($social['label']) . '"></label> '
                . '<label>Address <input type="text" name="social[' . $i . '][url]" maxlength="300" value="' . $e($social['url']) . '" style="width:320px;"></label><br>';
        }
        $html .= '<h4>Add a link</h4><label>Label <input type="text" name="new_link[label]" maxlength="40"></label> '
            . '<label>Address <input type="text" name="new_link[url]" maxlength="300" placeholder="e.g. /docs.php or https://example.com"></label>';
        return $html . '<div style="margin:10px 0 18px;">' . billing_product_admin_save_button('save_navigation', $csrf) . '</div></form>';
    }
}

if (!function_exists('billing_product_admin_company_page')) {
    /** About, contact and support text, plus marketing text for each enabled Billing Location. */
    function billing_product_admin_company_page(array $pages, array $locations, array $cities, string $csrf): string
    {
        $e = 'billing_product_admin_e';
        $html = '<h4>Company and contact</h4><p class="muted">Plain text with light Markdown: a line starting with "## " is a heading, "- " starts a list, **bold** and [text](address) are allowed. Other HTML is shown as text.</p>';
        $html .= '<form method="POST" class="coupon-form">';
        foreach (array('about', 'contact', 'support') as $key) {
            $label = billing_pages_keys()[$key];
            $html .= '<label style="display:block;margin-bottom:8px;">' . $e($label)
                . '<textarea name="pages[' . $key . ']" rows="4" maxlength="8000" style="width:100%;">' . $e($pages[$key]) . '</textarea></label>';
        }
        $html .= '<h4>Location descriptions</h4><p class="muted">Locations come from Billing Locations. Only the marketing text is kept here.</p>';
        foreach ($cities as $city) {
            $id = (string)(int)$city['location_id'];
            $text = $locations[$id] ?? '';
            $html .= '<label style="display:block;margin-bottom:8px;">' . $e($city['name']) . ' ' . $e($city['region_name'] ?? '')
                . '<input type="text" name="locations[' . $id . ']" maxlength="300" style="width:100%;" value="' . $e($text) . '"></label>';
        }
        return $html . '<div style="margin:10px 0 18px;">' . billing_product_admin_save_button('save_company', $csrf) . '</div></form>';
    }
}

if (!function_exists('billing_product_admin_legal_page')) {
    /** Legal text with templates as hints, the review notice, and the confirmation checkbox. */
    function billing_product_admin_legal_page(array $pages, string $csrf): string
    {
        $e = 'billing_product_admin_e';
        $templates = billing_pages_templates();
        $html = '<h4>Legal pages</h4>';
        $html .= '<div class="' . ($pages['legal_reviewed'] ? 'muted' : 'failure') . '">'
            . $e($pages['legal_reviewed'] ? 'You confirmed the legal pages were reviewed.' : billing_pages_review_notice()) . '</div>';
        $html .= '<form method="POST" class="coupon-form">';
        foreach (array('terms', 'privacy', 'refund', 'acceptable_use') as $key) {
            $label = billing_pages_keys()[$key];
            $hint = $templates[$key] ?? 'Write the policy here. Empty shows the built-in page.';
            $html .= '<label style="display:block;margin-bottom:8px;">' . $e($label)
                . '<textarea name="pages[' . $key . ']" rows="6" maxlength="8000" style="width:100%;" placeholder="' . $e($hint) . '">' . $e($pages[$key]) . '</textarea></label>';
        }
        $html .= '<label><input type="checkbox" name="legal_reviewed" value="1"' . ($pages['legal_reviewed'] ? ' checked' : '') . '> '
            . 'I have reviewed these policies for my business and understand they are not legal advice.</label><br>';
        return $html . '<div style="margin:10px 0 18px;">' . billing_product_admin_save_button('save_legal', $csrf) . '</div></form>';
    }
}

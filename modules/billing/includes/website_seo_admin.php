<?php
/*
 * Billing > Website > SEO: the form that saves the SEO settings to the draft, and the page that shows it.
 * Called from admin_website.php after the admin and CSRF checks.
 */

if (!function_exists('billing_seo_admin_post')) {
    /** Save the SEO form to the draft. Every other section of the draft is kept as it is. */
    function billing_seo_admin_post(mysqli $db, string $prefix, array $post, int $userId): array
    {
        $input = billing_website_load($db, $prefix, 'draft');
        $input['seo'] = is_array($post['seo'] ?? null) ? $post['seo'] : array();
        $clean = billing_website_clean($input);
        return billing_publish_admin_save($db, $prefix, $clean['settings'], $userId, 'SEO settings saved to the draft. Publish to show them.');
    }
}

if (!function_exists('billing_seo_admin_page')) {
    /** The SEO form: site title and description, social sharing text, indexing, and the per-page overrides. */
    function billing_seo_admin_page(array $settings, string $csrf): string
    {
        $seo = $settings['seo'];
        $e = 'billing_publish_admin_e';
        $html = '';
        if (trim((string)$settings['general']['website_url']) === '') {
            $html .= '<div class="failure">Set the website address on General &amp; Branding first. Canonical links and the sitemap are built from it.</div>';
        }
        $html .= '<p class="muted">Search results and social shares use these texts. Leave a field empty to use the built-in text. '
            . 'Drafts and previews are never indexed. The social sharing picture is the "Social sharing image" slot on Images &amp; Media (1200 x 630).</p>'
            . '<form method="POST" class="coupon-form" style="margin-bottom:18px;">'
            . '<input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="do" value="save_seo">'
            . '<label style="display:block;margin-bottom:8px;">Website title (homepage, max 70)'
            . '<input type="text" name="seo[site_title]" maxlength="70" style="width:100%;" value="' . $e($seo['site_title']) . '"></label>'
            . '<label style="display:block;margin-bottom:8px;">Homepage meta description (max 160)'
            . '<textarea name="seo[description]" rows="2" maxlength="160" style="width:100%;">' . $e($seo['description']) . '</textarea></label>'
            . '<label style="display:block;margin-bottom:8px;">Social sharing title (max 90)'
            . '<input type="text" name="seo[social_title]" maxlength="90" style="width:100%;" value="' . $e($seo['social_title']) . '"></label>'
            . '<label style="display:block;margin-bottom:8px;">Social sharing description (max 200)'
            . '<textarea name="seo[social_description]" rows="2" maxlength="200" style="width:100%;">' . $e($seo['social_description']) . '</textarea></label>'
            . '<label style="display:block;margin-bottom:8px;">Search engine indexing'
            . '<select name="seo[indexing]">'
            . '<option value="index"' . ($seo['indexing'] === 'index' ? ' selected' : '') . '>Allow search engines to list the website</option>'
            . '<option value="noindex"' . ($seo['indexing'] === 'noindex' ? ' selected' : '') . '>Ask search engines not to list the website (no sitemap)</option>'
            . '</select></label>'
            . '<h4>Per-page titles and descriptions</h4>'
            . '<p class="muted">Optional. A page with its own text uses it instead of the website text.</p>'
            . '<table><thead><tr><th>Page</th><th>Title (max 70)</th><th>Description (max 160)</th></tr></thead><tbody>';
        foreach (billing_seo_page_keys() as $key => $label) {
            $title = (string)($seo['pages'][$key]['title'] ?? '');
            $description = (string)($seo['pages'][$key]['description'] ?? '');
            $html .= '<tr><td>' . $e($label) . '</td>'
                . '<td><input type="text" name="seo[pages][' . $e($key) . '][title]" maxlength="70" value="' . $e($title) . '"></td>'
                . '<td><input type="text" name="seo[pages][' . $e($key) . '][description]" maxlength="160" value="' . $e($description) . '"></td></tr>';
        }
        $html .= '</tbody></table>'
            . '<div style="margin:12px 0;"><button type="submit">Save draft</button></div></form>'
            . '<h4>Sitemap</h4>'
            . '<p class="muted">The sitemap lists the public pages only: the homepage, game list, company page and any legal page with text. '
            . 'Account, cart, checkout, order, login and admin pages are never listed. It is served at <code>sitemap.php</code> on the storefront.</p>';
        return $html;
    }
}

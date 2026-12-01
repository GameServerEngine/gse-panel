<?php
/*
 * Billing > Website > Preview & Publish: publish, discard the draft, restore section or website defaults,
 * restore a revision, the revision limit, and the page that shows them. Only the admin admin_website.php
 * page calls these, after the admin check and the CSRF check.
 */

if (!function_exists('billing_publish_admin_is_action')) {
    function billing_publish_admin_is_action(string $do): bool
    {
        return in_array($do, array('publish', 'discard_draft', 'restore_section', 'restore_defaults', 'restore_revision', 'save_publishing'), true);
    }
}

if (!function_exists('billing_publish_admin_e')) {
    function billing_publish_admin_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_publish_admin_result')) {
    /** The shape the Website page reads: a message, the error list, and the settings to show. */
    function billing_publish_admin_result(string $status, array $errors, array $settings): array
    {
        return array('status' => $status, 'errors' => $errors, 'settings' => $settings);
    }
}

if (!function_exists('billing_publish_admin_save')) {
    /** Save $settings as the draft and say what happened. Nothing is published here. */
    function billing_publish_admin_save(mysqli $db, string $prefix, array $settings, int $userId, string $message): array
    {
        $saved = billing_website_save_draft($db, $prefix, $settings, $userId);
        return billing_publish_admin_result(
            $saved ? $message : '',
            $saved ? array() : array('The draft could not be saved. Try again.'),
            $settings
        );
    }
}

if (!function_exists('billing_publish_admin_publish')) {
    /** Publish the draft. A refused publish keeps the live website and shows why. */
    function billing_publish_admin_publish(mysqli $db, string $prefix, array $draft, int $userId): array
    {
        $error = billing_website_publish($db, $prefix, $userId);
        $status = 'Published. The public website now shows the saved draft.';
        if (empty($draft['pages']['legal_reviewed'])) {
            $status .= ' ' . billing_pages_review_notice();
        }
        return billing_publish_admin_result($error === '' ? $status : '', $error === '' ? array() : array($error), $draft);
    }
}

if (!function_exists('billing_publish_admin_post')) {
    /** Handle one publish action. $do is the button that was pressed (see billing_publish_admin_is_action). */
    function billing_publish_admin_post(mysqli $db, string $prefix, string $do, array $post, int $userId): array
    {
        $draft = billing_website_load($db, $prefix, 'draft');
        if ($do === 'publish') {
            return billing_publish_admin_publish($db, $prefix, $draft, $userId);
        }
        if ($do === 'discard_draft') {
            $ok = billing_website_discard_draft($db, $prefix, $userId);
            return billing_publish_admin_result(
                $ok ? 'The draft was discarded. It now matches the live website.' : '',
                $ok ? array() : array('The draft could not be discarded. Try again.'),
                billing_website_load($db, $prefix, 'draft')
            );
        }
        if ($do === 'restore_section') {
            $section = (string)($post['section'] ?? '');
            $changed = billing_website_restore_section($draft, $section);
            return billing_publish_admin_save($db, $prefix, $changed, $userId, 'The section was reset to its default in the draft. Publish to show it.');
        }
        if ($do === 'restore_defaults') {
            return billing_publish_admin_save($db, $prefix, billing_website_defaults(), $userId, 'The draft was reset to the website defaults. Publish to show them.');
        }
        if ($do === 'restore_revision') {
            $error = billing_website_restore_revision($db, $prefix, (int)($post['revision_id'] ?? 0), $userId);
            return billing_publish_admin_result(
                $error === '' ? 'The revision was restored and published.' : '',
                $error === '' ? array() : array($error),
                billing_website_load($db, $prefix, 'draft')
            );
        }
        // save_publishing: the revision limit is the only value on this form.
        $draft['publishing'] = billing_publishing_clean($post['publishing'] ?? array());
        return billing_publish_admin_save($db, $prefix, $draft, $userId, 'The revision limit was saved.');
    }
}

if (!function_exists('billing_publish_admin_sections')) {
    /** Sections that can be reset on their own, with the names the administrator sees. */
    function billing_publish_admin_sections(): array
    {
        return array(
            'general' => 'General & Branding',
            'theme' => 'Colours and theme',
            'homepage' => 'Homepage',
            'content' => 'Text content',
            'featured' => 'Featured games',
            'features' => 'Customer features',
            'navigation' => 'Navigation & footer',
            'pages' => 'Company and legal pages',
            'locations' => 'Location text',
            'seo' => 'SEO',
            'images' => 'Image choices (files stay in the library)',
        );
    }
}

if (!function_exists('billing_publish_admin_revisions_html')) {
    /** The history table. Each row has a Restore button; restoring publishes that revision. */
    function billing_publish_admin_revisions_html(array $revisions, string $csrf): string
    {
        if ($revisions === array()) {
            return '<p class="muted">No revisions yet. Each publish adds one.</p>';
        }
        $html = '<table><thead><tr><th>Revision</th><th>Published</th><th>Note</th><th>Administrator (user ID)</th><th></th></tr></thead><tbody>';
        foreach ($revisions as $row) {
            $id = (int)$row['revision_id'];
            $html .= '<tr><td>#' . $id . '</td><td>' . billing_publish_admin_e($row['created_at']) . '</td>'
                . '<td>' . billing_publish_admin_e($row['note']) . '</td><td>' . (int)$row['created_by'] . '</td>'
                . '<td><form method="POST" onsubmit="return confirm(\'Restore revision #' . $id . ' and publish it? The current draft is replaced.\');">'
                . '<input type="hidden" name="csrf" value="' . billing_publish_admin_e($csrf) . '">'
                . '<input type="hidden" name="do" value="restore_revision"><input type="hidden" name="revision_id" value="' . $id . '">'
                . '<button type="submit">Restore</button></form></td></tr>';
        }
        return $html . '</tbody></table>';
    }
}

if (!function_exists('billing_publish_admin_page')) {
    /** The Preview & Publish page. */
    function billing_publish_admin_page(array $settings, bool $hasUnpublished, array $revisions, string $csrf): string
    {
        $keep = (int)$settings['publishing']['revisions_keep'];
        $html = '<h4>Preview</h4>'
            . '<p class="muted">The preview uses the real storefront pages with the draft. Only signed-in administrators can open it, and it is never indexed.</p>'
            . '<p><a class="billing-admin-tab" target="_blank" rel="noopener" href="website_preview.php?device=desktop">Preview desktop</a> '
            . '<a class="billing-admin-tab" target="_blank" rel="noopener" href="website_preview.php?device=mobile">Preview mobile</a></p>'
            . '<h4>Publish</h4>'
            . '<p class="muted">' . ($hasUnpublished ? 'The draft has changes that are not published yet.' : 'The draft matches the live website.') . ' '
            . 'Publishing checks the whole draft first. If a check fails, the live website is not changed.</p>'
            . '<form method="POST" style="display:inline-block;margin-right:12px;" onsubmit="return confirm(\'Publish the draft? Visitors will see it straight away.\');">'
            . '<input type="hidden" name="csrf" value="' . billing_publish_admin_e($csrf) . '"><input type="hidden" name="do" value="publish"><button type="submit">Publish draft</button></form>'
            . '<form method="POST" style="display:inline-block;" onsubmit="return confirm(\'Discard the draft? Unpublished changes are lost.\');">'
            . '<input type="hidden" name="csrf" value="' . billing_publish_admin_e($csrf) . '"><input type="hidden" name="do" value="discard_draft"><button type="submit">Discard draft</button></form>'
            . '<h4>Restore defaults</h4>'
            . '<p class="muted">These change the draft only. Publish afterwards to show them.</p>'
            . '<form method="POST" style="margin-bottom:12px;">'
            . '<input type="hidden" name="csrf" value="' . billing_publish_admin_e($csrf) . '"><input type="hidden" name="do" value="restore_section">'
            . '<label>Section <select name="section">';
        foreach (billing_publish_admin_sections() as $key => $label) {
            $html .= '<option value="' . billing_publish_admin_e($key) . '">' . billing_publish_admin_e($label) . '</option>';
        }
        $html .= '</select></label> <button type="submit">Restore section default</button></form>'
            . '<form method="POST" style="margin-bottom:18px;" onsubmit="return confirm(\'Reset the whole draft to the website defaults?\');">'
            . '<input type="hidden" name="csrf" value="' . billing_publish_admin_e($csrf) . '"><input type="hidden" name="do" value="restore_defaults">'
            . '<button type="submit">Restore website defaults</button></form>'
            . '<h4>Revision history</h4>'
            . '<p class="muted">Each publish keeps a copy of the website. Restoring a revision copies it to the draft and publishes it. Revisions hold presentation only: no prices, customers, orders or payment settings.</p>'
            . '<form method="POST" style="margin-bottom:12px;">'
            . '<input type="hidden" name="csrf" value="' . billing_publish_admin_e($csrf) . '"><input type="hidden" name="do" value="save_publishing">'
            . '<label>Revisions to keep (5 to 100) <input type="number" name="publishing[revisions_keep]" min="5" max="100" value="' . $keep . '"></label> '
            . '<button type="submit">Save limit</button></form>'
            . billing_publish_admin_revisions_html($revisions, $csrf);
        return $html;
    }
}

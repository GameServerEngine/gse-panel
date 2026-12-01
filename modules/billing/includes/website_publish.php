<?php
/*
 * Billing > Website publishing: the checks before a publish, the revision history (how many are kept,
 * list, restore), discarding the draft and restoring defaults. Revisions hold presentation settings only:
 * no prices, customers, orders or payment settings are stored in them.
 */

require_once __DIR__ . '/website_placeholders.php';
require_once __DIR__ . '/website_media.php';

if (!function_exists('billing_publishing_defaults')) {
    /** How many published revisions are kept. The administrator can change this on the Preview & Publish page. */
    function billing_publishing_defaults(): array
    {
        return array('revisions_keep' => 20);
    }
}

if (!function_exists('billing_publishing_clean')) {
    /** The revision limit must be between 5 and 100. Anything else gives the default. */
    function billing_publishing_clean($input): array
    {
        $input = is_array($input) ? $input : array();
        $keep = (int)($input['revisions_keep'] ?? 20);
        return array('revisions_keep' => ($keep >= 5 && $keep <= 100) ? $keep : 20);
    }
}

if (!function_exists('billing_website_collect_text')) {
    /** Collect every text value in a settings tree, keyed by a readable path such as "pages > about". */
    function billing_website_collect_text($value, string $label, array &$found): void
    {
        if (is_string($value)) {
            $found[$label] = $value;
            return;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                billing_website_collect_text($item, $label === '' ? (string)$key : $label . ' > ' . $key, $found);
            }
        }
    }
}

if (!function_exists('billing_website_publish_problems')) {
    /**
     * Everything that stops a publish. Returns messages; an empty list means the draft may go live.
     * Checks: the section settings (colours, addresses, homepage), unknown {placeholders} in any text,
     * and that every chosen image is still in the media library and on disk.
     */
    function billing_website_publish_problems(mysqli $db, string $prefix, array $draft): array
    {
        $problems = billing_website_clean($draft)['errors'];
        $texts = array();
        billing_website_collect_text(array_diff_key($draft, array('images' => true, 'theme' => true)), '', $texts);
        foreach ($texts as $label => $text) {
            foreach (billing_placeholder_unknown($text) as $token) {
                $problems[] = $label . ' uses {' . $token . '}, which is not a placeholder. Remove it or correct the name.';
            }
        }
        foreach ($draft['images'] as $slot => $storedName) {
            $inLibrary = billing_media_find_by_name($db, $prefix, $storedName) !== null;
            if (!$inLibrary || !is_file(billing_media_dir() . '/' . $storedName)) {
                $problems[] = 'The image for "' . $slot . '" is missing from the media library. Choose the image again.';
            }
        }
        return $problems;
    }
}

if (!function_exists('billing_website_restore_section')) {
    /**
     * Put one section of the draft back to its built-in default. Other sections are left as they are.
     * Returns the changed draft. Unknown section names change nothing.
     */
    function billing_website_restore_section(array $draft, string $section): array
    {
        $defaults = billing_website_defaults();
        if ($section !== 'schema' && array_key_exists($section, $defaults)) {
            $draft[$section] = $defaults[$section];
        }
        return $draft;
    }
}

if (!function_exists('billing_website_revision_list')) {
    /** The newest revisions first, for the history table. Only id, note, time and the administrator id. */
    function billing_website_revision_list(mysqli $db, string $prefix): array
    {
        $rows = array();
        try {
            $result = $db->query("SELECT revision_id, note, created_at, created_by FROM `{$prefix}billing_website_revisions` ORDER BY revision_id DESC LIMIT 100");
            while ($row = $result->fetch_assoc()) {
                $rows[] = $row;
            }
        } catch (Throwable $e) {
            return array();
        }
        return $rows;
    }
}

if (!function_exists('billing_website_restore_revision')) {
    /**
     * Copy an old revision into the draft and publish it. The public site changes only if the publish checks pass.
     * Returns '' on success, or the message to show.
     */
    function billing_website_restore_revision(mysqli $db, string $prefix, int $revisionId, int $userId): string
    {
        $stmt = $db->prepare("SELECT body FROM `{$prefix}billing_website_revisions` WHERE revision_id = ?");
        $stmt->bind_param('i', $revisionId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return 'That revision does not exist.';
        }
        $settings = billing_website_read_body((string)$row['body']);
        if (!billing_website_save_draft($db, $prefix, $settings, $userId)) {
            return 'The revision could not be copied to the draft. Try again.';
        }
        $error = billing_website_publish($db, $prefix, $userId, 'Restored revision ' . $revisionId);
        if ($error !== '') {
            return 'The revision is now the draft but was not published. ' . $error;
        }
        return '';
    }
}

if (!function_exists('billing_website_discard_draft')) {
    /** Throw away the draft and start again from the published website. */
    function billing_website_discard_draft(mysqli $db, string $prefix, int $userId): bool
    {
        $published = billing_website_load($db, $prefix, 'published');
        return billing_website_save_draft($db, $prefix, $published, $userId);
    }
}

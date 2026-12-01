<?php
/*
 * Billing > Website > Import & Export: a versioned JSON file with the presentation settings and the images
 * they use. Nothing else leaves the installation: no payment or agent credentials, no database settings,
 * no customers, orders or invoices, no prices, and no paths on this server.
 *
 * Format (version 1):
 *   { "format": "website-export", "version": 1, "exported_at": "...",
 *     "settings": { general, theme, homepage, content, featured, features, navigation, pages, locations, seo },
 *     "media": [ { "slot", "data" (base64 image), display_name, category, alt_text, caption, license_info,
 *                  focal_x, focal_y }, ... ] }
 *
 * Import never runs anything from the file. It reads JSON, checks every value with the same rules as the
 * admin form, re-encodes each image through the media library, and saves to the DRAFT only.
 */

require_once __DIR__ . '/website_settings.php';
require_once __DIR__ . '/website_media.php';

if (!function_exists('billing_transfer_format')) {
    function billing_transfer_format(): string
    {
        return 'website-export';
    }
}

if (!function_exists('billing_transfer_version')) {
    function billing_transfer_version(): int
    {
        return 1;
    }
}

if (!function_exists('billing_transfer_max_bytes')) {
    /** The largest export file accepted on import (about 20 MB, enough for the image limits of several slots). */
    function billing_transfer_max_bytes(): int
    {
        return 20 * 1048576;
    }
}

if (!function_exists('billing_transfer_presentation')) {
    /**
     * Only the presentation keys. Images are not copied as stored names (they are exported as media with
     * their slot). The legal review flag is cleared, so the new owner must review the policy text.
     */
    function billing_transfer_presentation(array $settings): array
    {
        $out = array();
        foreach (array('general', 'theme', 'homepage', 'content', 'featured', 'features', 'navigation', 'pages', 'locations', 'seo') as $key) {
            if (array_key_exists($key, $settings)) {
                $out[$key] = $settings[$key];
            }
        }
        $out['pages']['legal_reviewed'] = false;
        return $out;
    }
}

if (!function_exists('billing_transfer_collect_media')) {
    /** The images the website uses, one entry per slot, read from the media library. Unknown or missing files are skipped. */
    function billing_transfer_collect_media(mysqli $db, string $prefix, array $images): array
    {
        $media = array();
        foreach ($images as $slot => $storedName) {
            $row = billing_media_find_by_name($db, $prefix, (string)$storedName);
            $path = billing_media_dir() . '/' . (string)$storedName;
            if ($row === null || !is_file($path)) {
                continue;
            }
            $media[] = array(
                'slot' => (string)$slot,
                'data' => base64_encode((string)file_get_contents($path)),
                'display_name' => (string)$row['display_name'],
                'category' => (string)$row['category'],
                'alt_text' => (string)$row['alt_text'],
                'caption' => (string)$row['caption'],
                'license_info' => (string)$row['license_info'],
                'focal_x' => (int)$row['focal_x'],
                'focal_y' => (int)$row['focal_y'],
            );
        }
        return $media;
    }
}

if (!function_exists('billing_transfer_export_json')) {
    /** The whole export file as JSON text. Reads the settings and the images only; no other table is read. */
    function billing_transfer_export_json(mysqli $db, string $prefix, array $settings): string
    {
        $document = array(
            'format' => billing_transfer_format(),
            'version' => billing_transfer_version(),
            'exported_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'settings' => billing_transfer_presentation($settings),
            'media' => billing_transfer_collect_media($db, $prefix, $settings['images']),
        );
        return (string)json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

if (!function_exists('billing_transfer_read')) {
    /** Parse an uploaded export. Returns array('error' => '', 'document' => array) or an error message. */
    function billing_transfer_read(string $json): array
    {
        if ($json === '' || strlen($json) > billing_transfer_max_bytes()) {
            return array('error' => 'The file is empty or larger than 20 MB.', 'document' => array());
        }
        $document = json_decode($json, true);
        if (!is_array($document) || ($document['format'] ?? '') !== billing_transfer_format()) {
            return array('error' => 'This file is not a website export.', 'document' => array());
        }
        if ((int)($document['version'] ?? 0) !== billing_transfer_version()) {
            return array('error' => 'This export version is not supported by this panel.', 'document' => array());
        }
        if (!is_array($document['settings'] ?? null) || !is_array($document['media'] ?? null)) {
            return array('error' => 'The export file is incomplete.', 'document' => array());
        }
        return array('error' => '', 'document' => $document);
    }
}

if (!function_exists('billing_transfer_catalog_keys')) {
    /** The game keys of the enabled catalog rows, as featured games use them. */
    function billing_transfer_catalog_keys(array $catalogRows): array
    {
        $keys = array();
        foreach ($catalogRows as $row) {
            $keys[billing_product_game_identity($row)] = true;
        }
        return $keys;
    }
}

if (!function_exists('billing_transfer_plan')) {
    /**
     * Check an export against this installation. Nothing is written here. Returns:
     *   settings: the cleaned settings (images are added later by billing_transfer_apply),
     *   media: the image entries whose slot exists on this installation,
     *   notes: messages for the preview (corrections, dropped games, dropped locations, skipped images).
     * Featured games are reconciled to the local catalog: a game that is not enabled here is dropped.
     */
    function billing_transfer_plan(array $document, array $catalogRows, array $localLocationIds): array
    {
        $notes = array();
        $cleaned = billing_website_clean($document['settings']);
        foreach ($cleaned['errors'] as $error) {
            $notes[] = 'Corrected on import: ' . $error;
        }
        $settings = $cleaned['settings'];
        // An imported file can never mark the legal pages as reviewed; the admin reviews them here.
        $settings['pages']['legal_reviewed'] = false;
        $catalogKeys = billing_transfer_catalog_keys($catalogRows);
        foreach ($settings['featured']['games'] as $gameKey => $game) {
            if (!isset($catalogKeys[$gameKey])) {
                unset($settings['featured']['games'][$gameKey]);
                $notes[] = 'Featured game "' . $gameKey . '" is not an enabled game on this installation and was removed.';
            }
        }
        $localIds = array_flip(array_map('strval', $localLocationIds));
        $droppedLocations = 0;
        foreach (array_keys($settings['locations']) as $locationId) {
            if (!isset($localIds[(string)$locationId])) {
                unset($settings['locations'][$locationId]);
                $droppedLocations++;
            }
        }
        if ($droppedLocations > 0) {
            $notes[] = $droppedLocations . ' location text(s) did not match a location on this installation and were removed.';
        }
        $media = array();
        foreach ($document['media'] as $item) {
            $slot = is_array($item) ? (string)($item['slot'] ?? '') : '';
            if (isset(billing_media_slots()[$slot]) && is_string($item['data'] ?? null)) {
                $media[] = $item;
            } else {
                $notes[] = 'An image for an unknown slot was skipped.';
            }
        }
        $notes[] = 'Legal page text is imported unreviewed. Review it before you publish.';
        return array('settings' => $settings, 'media' => $media, 'notes' => $notes);
    }
}

if (!function_exists('billing_transfer_store_media')) {
    /** Store one imported image through the media library. Returns the new stored name, or '' when it is refused. */
    function billing_transfer_store_media(mysqli $db, string $prefix, array $item, int $userId): string
    {
        $bytes = base64_decode((string)$item['data'], true);
        if ($bytes === false || $bytes === '') {
            return '';
        }
        $tmp = tempnam(sys_get_temp_dir(), 'wsimg');
        if ($tmp === false) {
            return '';
        }
        file_put_contents($tmp, $bytes);
        $file = array('name' => (string)($item['display_name'] ?? 'image'), 'error' => UPLOAD_ERR_OK, 'tmp_name' => $tmp);
        $result = billing_media_upload($db, $prefix, billing_media_dir(), $file, $item, $userId);
        @unlink($tmp);
        if ($result['error'] !== '') {
            return '';
        }
        $row = billing_media_find($db, $prefix, (int)$result['media_id']);
        return $row ? (string)$row['stored_name'] : '';
    }
}

if (!function_exists('billing_transfer_apply')) {
    /**
     * Save a checked import to the DRAFT. The published website is not changed until an administrator publishes.
     * Returns array('error' => '', 'skipped' => array of image slots that were refused).
     */
    function billing_transfer_apply(mysqli $db, string $prefix, array $plan, int $userId): array
    {
        $settings = $plan['settings'];
        $settings['images'] = array();
        $skipped = array();
        foreach ($plan['media'] as $item) {
            $storedName = billing_transfer_store_media($db, $prefix, $item, $userId);
            if ($storedName === '') {
                $skipped[] = (string)$item['slot'];
                continue;
            }
            $settings['images'][(string)$item['slot']] = $storedName;
        }
        $saved = billing_website_save_draft($db, $prefix, $settings, $userId);
        return array('error' => $saved ? '' : 'The import could not be saved to the draft. Try again.', 'skipped' => $skipped);
    }
}

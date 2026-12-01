<?php
/*
 * Billing > Website > Images & Media: upload, store and look up website images.
 *
 * Files live in uploads/website/ under the panel root. The panel updater never replaces uploads/, so
 * images survive updates, and the update backup copies the whole panel folder, so backups include them.
 * Every upload is decoded and written again with GD. That removes anything hidden inside the file
 * (PHP code, polyglots, metadata). Stored names are random hex made by the server; the name the
 * administrator uploaded is kept only for display.
 *
 * One upload makes three files: <hex>.<ext> (full size), <hex>_m.<ext> (medium) and <hex>_t.<ext> (thumbnail).
 */

if (!function_exists('billing_media_slots')) {
    /** Image slots: id => array(label, recommended size). The ids match docs/storefront/IMAGE_SLOTS.md. */
    function billing_media_slots(): array
    {
        return array(
            'logo_main' => array('Main logo', '600 x 150, transparent PNG or WebP'),
            'logo_header' => array('Header logo', '320 x 80, transparent'),
            'logo_footer' => array('Footer logo', '320 x 80, transparent'),
            'logo_light_bg' => array('Logo for light backgrounds', '320 x 80, transparent'),
            'logo_dark_bg' => array('Logo for dark backgrounds', '320 x 80, transparent'),
            'favicon' => array('Favicon', '512 x 512, square PNG'),
            'social_share' => array('Social sharing image', '1200 x 630'),
            'hero_background' => array('Homepage hero background', '2400 x 1350 (16:9)'),
            'hero_mobile' => array('Homepage hero on small screens', '1080 x 1350 (4:5)'),
            'section_build' => array('Section A: Build', '1600 x 1200 (4:3)'),
            'section_customize' => array('Section B: Customize', '1600 x 1200 (4:3)'),
            'section_management' => array('Section C: Management', '1600 x 1200 (4:3)'),
            'section_files' => array('Section D: Files', '1600 x 1200 (4:3)'),
            'section_ai_assist' => array('Section E: AI Assist', '1600 x 1200 (4:3)'),
            'section_modes' => array('Section F: Easy and Expert modes', '1600 x 1200 (4:3)'),
            'section_backup' => array('Section G: Backup and Restore', '1600 x 1200 (4:3)'),
            'section_automation' => array('Section H: Automation', '1600 x 1200 (4:3)'),
            'section_community' => array('Section I: Community', '1600 x 1200 (4:3)'),
            'shot_ai' => array('Screenshot: AI Assist', '1600 x 1000 (16:10), real product screenshot'),
            'shot_files' => array('Screenshot: File Manager', '1600 x 1000 (16:10), real product screenshot'),
            'shot_config' => array('Screenshot: Configuration Editor', '1600 x 1000 (16:10), real product screenshot'),
            'shot_modes' => array('Screenshot: Easy and Expert settings', '1600 x 1000 (16:10), real product screenshot'),
            'shot_content' => array('Screenshot: Server Content', '1600 x 1000 (16:10), real product screenshot'),
            'shot_backups' => array('Screenshot: Backups', '1600 x 1000 (16:10), real product screenshot'),
            'shot_schedule' => array('Screenshot: Scheduled Tasks', '1600 x 1000 (16:10), real product screenshot'),
            'shot_subusers' => array('Screenshot: Sub-Users', '1600 x 1000 (16:10), real product screenshot'),
            'shot_resources' => array('Screenshot: Resource Monitoring', '1600 x 1000 (16:10), real product screenshot'),
        );
    }
}

if (!function_exists('billing_media_categories')) {
    function billing_media_categories(): array
    {
        return array(
            'branding' => 'Branding',
            'hero' => 'Hero images',
            'gaming' => 'Gaming imagery',
            'screenshot' => 'Product screenshots',
            'promo' => 'Promotional images',
            'background' => 'Backgrounds',
            'social' => 'Social sharing images',
            'other' => 'Other',
        );
    }
}

if (!function_exists('billing_media_limits')) {
    /** Upload limits: file size in bytes, smallest and largest side in pixels, stored full size width. */
    function billing_media_limits(): array
    {
        return array('bytes' => 8 * 1024 * 1024, 'min_side' => 16, 'max_side' => 8000, 'full_width' => 2400,
            'medium_width' => 1200, 'thumb_width' => 320);
    }
}

if (!function_exists('billing_media_dir')) {
    /** The folder for uploaded website images (uploads/website/ in the panel root). */
    function billing_media_dir(): string
    {
        return dirname(__DIR__, 3) . '/uploads/website';
    }
}

if (!function_exists('billing_media_defaults_dir')) {
    /** The folder for the bundled placeholder images. It is part of the module and never holds uploads. */
    function billing_media_defaults_dir(): string
    {
        return dirname(__DIR__) . '/images/website/defaults';
    }
}

if (!function_exists('billing_media_formats')) {
    /** Image type constant => file extension, for the formats that this server can decode and write again. */
    function billing_media_formats(): array
    {
        $formats = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png');
        if (function_exists('imagewebp')) {
            $formats[IMAGETYPE_WEBP] = 'webp';
        }
        if (function_exists('imageavif') && function_exists('imagecreatefromavif') && defined('IMAGETYPE_AVIF')) {
            $formats[IMAGETYPE_AVIF] = 'avif';
        }
        return $formats;
    }
}

if (!function_exists('billing_media_stored_name_ok')) {
    /** True for a name this module could have made: 32 hex characters, an optional size suffix and a known extension. */
    function billing_media_stored_name_ok(string $name): bool
    {
        return preg_match('/^[a-f0-9]{32}(_m|_t)?\.(jpg|png|webp|avif)$/', $name) === 1;
    }
}

if (!function_exists('billing_media_check_file')) {
    /**
     * Check one uploaded file. Returns array('error' => '', 'type' => IMAGETYPE_*, 'width' => w, 'height' => h).
     * The checks: size, the real image type from the file content, whether it decodes, and the dimensions.
     * SVG, PHP and other non-image files fail because they are not a decodable JPEG, PNG, WebP or AVIF.
     */
    function billing_media_check_file(string $path): array
    {
        $limits = billing_media_limits();
        $fail = function (string $message) {
            return array('error' => $message, 'type' => 0, 'width' => 0, 'height' => 0);
        };
        $size = is_file($path) ? filesize($path) : 0;
        if ($size < 1 || $size > $limits['bytes']) {
            return $fail('The file is empty or larger than ' . ($limits['bytes'] / 1048576) . ' MB.');
        }
        $info = @getimagesize($path);
        if ($info === false || !isset(billing_media_formats()[$info[2]])) {
            return $fail('Only JPEG, PNG and WebP images are accepted (AVIF where the server supports it).');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
        if ($mime !== image_type_to_mime_type($info[2])) {
            return $fail('The file content does not match an image type.');
        }
        if (min($info[0], $info[1]) < $limits['min_side'] || max($info[0], $info[1]) > $limits['max_side']) {
            return $fail('The image must be between ' . $limits['min_side'] . ' and ' . $limits['max_side'] . ' pixels on each side.');
        }
        return array('error' => '', 'type' => $info[2], 'width' => $info[0], 'height' => $info[1]);
    }
}

if (!function_exists('billing_media_load_image')) {
    /** Decode the file into a GD image, or false when it cannot be decoded. */
    function billing_media_load_image(string $path, int $type)
    {
        $loaders = array(IMAGETYPE_JPEG => 'imagecreatefromjpeg', IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp', IMAGETYPE_AVIF => 'imagecreatefromavif');
        $loader = $loaders[$type] ?? '';
        return ($loader !== '' && function_exists($loader)) ? @$loader($path) : false;
    }
}

if (!function_exists('billing_media_write_image')) {
    /** Write a GD image to $path in the given format, scaled down to $width when it is wider. Returns true on success. */
    function billing_media_write_image($image, int $type, string $path, int $width): bool
    {
        $w = imagesx($image);
        $h = imagesy($image);
        if ($w > $width) {
            $scaled = imagescale($image, $width, (int)max(1, round($h * $width / $w)));
            if ($scaled === false) {
                return false;
            }
            $image = $scaled;
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        if ($type === IMAGETYPE_PNG) {
            return imagepng($image, $path, 6);
        }
        if ($type === IMAGETYPE_WEBP) {
            return imagewebp($image, $path, 85);
        }
        if ($type === IMAGETYPE_AVIF) {
            return imageavif($image, $path, 70);
        }
        return imagejpeg($image, $path, 85);
    }
}

if (!function_exists('billing_media_make_dir')) {
    /** Create the upload folder with a .htaccess that blocks direct requests and script execution. */
    function billing_media_make_dir(string $dir): bool
    {
        if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
            return false;
        }
        $rules = $dir . '/.htaccess';
        if (!is_file($rules)) {
            @file_put_contents($rules, "# Images are served by modules/billing/website_media.php only.\nRequire all denied\n");
        }
        return true;
    }
}

if (!function_exists('billing_media_store')) {
    /**
     * Validate the file at $tmpPath and store three sizes in $dir. Returns array('error' => '', 'info' => row fields).
     * Nothing is left behind when any step fails.
     */
    function billing_media_store(string $tmpPath, string $dir): array
    {
        $check = billing_media_check_file($tmpPath);
        if ($check['error'] !== '') {
            return array('error' => $check['error'], 'info' => array());
        }
        $image = billing_media_load_image($tmpPath, $check['type']);
        if ($image === false) {
            return array('error' => 'The image could not be decoded. It may be damaged.', 'info' => array());
        }
        if (!billing_media_make_dir($dir)) {
            return array('error' => 'The media folder cannot be created.', 'info' => array());
        }
        $limits = billing_media_limits();
        $base = bin2hex(random_bytes(16));
        $ext = billing_media_formats()[$check['type']];
        $files = array(
            $base . '.' . $ext => $limits['full_width'],
            $base . '_m.' . $ext => $limits['medium_width'],
            $base . '_t.' . $ext => $limits['thumb_width'],
        );
        foreach ($files as $name => $width) {
            if (!billing_media_write_image($image, $check['type'], $dir . '/' . $name, $width)) {
                billing_media_remove_files($dir, $base . '.' . $ext);
                return array('error' => 'The image could not be saved.', 'info' => array());
            }
        }
        $full = getimagesize($dir . '/' . $base . '.' . $ext);
        return array('error' => '', 'info' => array(
            'stored_name' => $base . '.' . $ext,
            'mime' => image_type_to_mime_type($check['type']),
            'width' => (int)$full[0],
            'height' => (int)$full[1],
            'size_bytes' => (int)filesize($dir . '/' . $base . '.' . $ext),
        ));
    }
}

if (!function_exists('billing_media_variant')) {
    /** The stored name of a smaller size: '' (full), 'm' (medium) or 't' (thumbnail). */
    function billing_media_variant(string $storedName, string $variant): string
    {
        if ($variant !== 'm' && $variant !== 't') {
            return $storedName;
        }
        return preg_replace('/\.(\w+)$/', '_' . $variant . '.$1', $storedName);
    }
}

if (!function_exists('billing_media_remove_files')) {
    /** Delete the three files of one image. Only names this module could have made are touched. */
    function billing_media_remove_files(string $dir, string $storedName): void
    {
        if (!billing_media_stored_name_ok($storedName)) {
            return;
        }
        foreach (array('', 'm', 't') as $variant) {
            @unlink($dir . '/' . billing_media_variant($storedName, $variant));
        }
    }
}

if (!function_exists('billing_media_url')) {
    /** The public address of an image (a size) or of a slot's bundled default. No file path is ever shown. */
    function billing_media_url(string $storedName, string $variant = ''): string
    {
        return 'modules/billing/website_media.php?f=' . rawurlencode(billing_media_variant($storedName, $variant));
    }
}

if (!function_exists('billing_media_default_url')) {
    function billing_media_default_url(string $slot): string
    {
        return 'modules/billing/website_media.php?d=' . rawurlencode($slot);
    }
}

if (!function_exists('billing_media_slot_url')) {
    /** The address to show for a slot: the chosen upload, or the bundled placeholder when none is chosen. */
    function billing_media_slot_url(array $settings, string $slot, string $variant = ''): string
    {
        $chosen = (string)($settings['images'][$slot] ?? '');
        return $chosen !== '' ? billing_media_url($chosen, $variant) : billing_media_default_url($slot);
    }
}

if (!function_exists('billing_media_clean_text')) {
    /** Trim and cut a text field and remove control characters. */
    function billing_media_clean_text(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value);
        return mb_substr(trim((string)$value), 0, $max);
    }
}

if (!function_exists('billing_media_clean_meta')) {
    /** Clean the fields the administrator types for one image. The focal point is a percentage from 0 to 100. */
    function billing_media_clean_meta(array $input): array
    {
        $categories = billing_media_categories();
        $category = (string)($input['category'] ?? 'other');
        return array(
            'display_name' => billing_media_clean_text((string)($input['display_name'] ?? ''), 120),
            'category' => isset($categories[$category]) ? $category : 'other',
            'alt_text' => billing_media_clean_text((string)($input['alt_text'] ?? ''), 200),
            'caption' => billing_media_clean_text((string)($input['caption'] ?? ''), 300),
            'license_info' => billing_media_clean_text((string)($input['license_info'] ?? ''), 300),
            'focal_x' => max(0, min(100, (int)($input['focal_x'] ?? 50))),
            'focal_y' => max(0, min(100, (int)($input['focal_y'] ?? 50))),
        );
    }
}

if (!function_exists('billing_media_insert')) {
    /** Add one row for a stored image. Returns the new media id, or 0 on failure. */
    function billing_media_insert(mysqli $db, string $prefix, array $info, array $meta, string $originalName, int $userId): int
    {
        $original = billing_media_clean_text(basename($originalName), 200);
        if ($meta['display_name'] === '') {
            $meta['display_name'] = $original !== '' ? $original : 'Image';
        }
        $stmt = $db->prepare("INSERT INTO `{$prefix}billing_website_media`
            (stored_name, display_name, original_name, category, mime, width, height, size_bytes, alt_text, caption, license_info, focal_x, focal_y, uploaded_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $stmt->bind_param('sssssiiisssiii', $info['stored_name'], $meta['display_name'], $original, $meta['category'],
            $info['mime'], $info['width'], $info['height'], $info['size_bytes'], $meta['alt_text'], $meta['caption'],
            $meta['license_info'], $meta['focal_x'], $meta['focal_y'], $userId);
        $ok = $stmt->execute();
        $id = $ok ? (int)$stmt->insert_id : 0;
        $stmt->close();
        return $id;
    }
}

if (!function_exists('billing_media_upload')) {
    /** Store an uploaded file and add it to the library. Returns array('error' => '', 'media_id' => id). */
    function billing_media_upload(mysqli $db, string $prefix, string $dir, array $file, array $input, int $userId): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            return array('error' => 'The upload failed or no file was chosen.', 'media_id' => 0);
        }
        $stored = billing_media_store((string)$file['tmp_name'], $dir);
        if ($stored['error'] !== '') {
            return array('error' => $stored['error'], 'media_id' => 0);
        }
        $id = billing_media_insert($db, $prefix, $stored['info'], billing_media_clean_meta($input), (string)($file['name'] ?? ''), $userId);
        if ($id === 0) {
            billing_media_remove_files($dir, $stored['info']['stored_name']);
            return array('error' => 'The image could not be added to the library.', 'media_id' => 0);
        }
        return array('error' => '', 'media_id' => $id);
    }
}

if (!function_exists('billing_media_update')) {
    /** Save the typed fields (name, category, alt text, caption, licence, focal point) of one image. */
    function billing_media_update(mysqli $db, string $prefix, int $mediaId, array $input): bool
    {
        $m = billing_media_clean_meta($input);
        if ($m['display_name'] === '') {
            $m['display_name'] = 'Image';
        }
        $stmt = $db->prepare("UPDATE `{$prefix}billing_website_media`
            SET display_name=?, category=?, alt_text=?, caption=?, license_info=?, focal_x=?, focal_y=? WHERE media_id=?");
        $stmt->bind_param('sssssiii', $m['display_name'], $m['category'], $m['alt_text'], $m['caption'], $m['license_info'],
            $m['focal_x'], $m['focal_y'], $mediaId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok;
    }
}

if (!function_exists('billing_media_list')) {
    /** All images, newest first. $search matches the name, alt text and caption; $category '' means all. */
    function billing_media_list(mysqli $db, string $prefix, string $search = '', string $category = ''): array
    {
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $stmt = $db->prepare("SELECT * FROM `{$prefix}billing_website_media`
            WHERE (? = '' OR category = ?) AND (display_name LIKE ? OR alt_text LIKE ? OR caption LIKE ?)
            ORDER BY media_id DESC");
        $stmt->bind_param('sssss', $category, $category, $like, $like, $like);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }
}

if (!function_exists('billing_media_find')) {
    function billing_media_find(mysqli $db, string $prefix, int $mediaId): ?array
    {
        $stmt = $db->prepare("SELECT * FROM `{$prefix}billing_website_media` WHERE media_id = ?");
        $stmt->bind_param('i', $mediaId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('billing_media_find_by_name')) {
    function billing_media_find_by_name(mysqli $db, string $prefix, string $storedName): ?array
    {
        $stmt = $db->prepare("SELECT * FROM `{$prefix}billing_website_media` WHERE stored_name = ?");
        $stmt->bind_param('s', $storedName);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ?: null;
    }
}

if (!function_exists('billing_media_is_referenced')) {
    /**
     * True when the stored name appears in the draft, the published document or any retained revision.
     * Names are 32 random hex characters, so a plain text search of the JSON is exact.
     */
    function billing_media_is_referenced(mysqli $db, string $prefix, string $storedName): bool
    {
        $needle = '%' . $storedName . '%';
        foreach (array('billing_website_documents', 'billing_website_revisions') as $table) {
            $stmt = $db->prepare("SELECT COUNT(*) FROM `{$prefix}{$table}` WHERE body LIKE ?");
            $stmt->bind_param('s', $needle);
            $stmt->execute();
            $count = (int)$stmt->get_result()->fetch_row()[0];
            $stmt->close();
            if ($count > 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('billing_media_delete')) {
    /** Delete an image and its files. Returns an error message, or '' when deleted. Referenced images are kept. */
    function billing_media_delete(mysqli $db, string $prefix, string $dir, int $mediaId): string
    {
        $row = billing_media_find($db, $prefix, $mediaId);
        if ($row === null) {
            return 'That image no longer exists.';
        }
        if (billing_media_is_referenced($db, $prefix, $row['stored_name'])) {
            return 'This image is used by the draft, the published website or a saved revision, so it cannot be deleted. Remove it from the website first.';
        }
        $stmt = $db->prepare("DELETE FROM `{$prefix}billing_website_media` WHERE media_id = ?");
        $stmt->bind_param('i', $mediaId);
        $stmt->execute();
        $stmt->close();
        billing_media_remove_files($dir, $row['stored_name']);
        return '';
    }
}

<?php
/*
 * Billing > Website settings: what the administrator sets for the public storefront.
 *
 * Storage: two rows in billing_website_documents, one for 'draft' (being edited) and one for
 * 'published' (what visitors see). Each row holds one JSON document (schema version 1). Publishing
 * copies the draft to the published row and writes a revision, inside one transaction.
 *
 * Only validated values are stored. Anything the form sends that is not on the list below is dropped.
 * Precedence for the public site is in content.php (billing_content_stack) and brand.php.
 * The homepage layout (hero, sections, animation) is the 'homepage' key, checked by website_homepage.php.
 */

require_once __DIR__ . '/website_homepage.php';
require_once __DIR__ . '/website_product.php';
require_once __DIR__ . '/website_seo.php';
require_once __DIR__ . '/website_publish.php';

if (!function_exists('billing_website_schema_version')) {
    function billing_website_schema_version(): int
    {
        return 1;
    }
}

if (!function_exists('billing_website_theme_presets')) {
    /** The approved themes. Each one is a set of colours; the administrator can change any colour after. */
    function billing_website_theme_presets(): array
    {
        return array(
            'cinematic_dark' => array(
                'label' => 'Cinematic Dark',
                'colors' => array(
                    'primary' => '#ff8a00', 'secondary' => '#6ddcff', 'accent' => '#ffb14d',
                    'header_bg' => '#07080c', 'footer_bg' => '#0f1117', 'page_bg' => '#f7f9fc',
                    'button' => '#ff8a00', 'text' => '#0f1117',
                ),
            ),
            'modern_light' => array(
                'label' => 'Modern Light',
                'colors' => array(
                    'primary' => '#1f6feb', 'secondary' => '#0ea5e9', 'accent' => '#f97316',
                    'header_bg' => '#ffffff', 'footer_bg' => '#111827', 'page_bg' => '#f8fafc',
                    'button' => '#1f6feb', 'text' => '#111827',
                ),
            ),
            'enterprise_blue' => array(
                'label' => 'Enterprise Blue',
                'colors' => array(
                    'primary' => '#1e3a8a', 'secondary' => '#3b82f6', 'accent' => '#facc15',
                    'header_bg' => '#0b1f3a', 'footer_bg' => '#0b1f3a', 'page_bg' => '#f3f6fb',
                    'button' => '#1e3a8a', 'text' => '#1e293b',
                ),
            ),
        );
    }
}

if (!function_exists('billing_website_general_fields')) {
    /** The General fields: type is text, email or url. max is the longest value allowed. */
    function billing_website_general_fields(): array
    {
        return array(
            'site_name' => array('type' => 'text', 'max' => 80),
            'company_name' => array('type' => 'text', 'max' => 120),
            'company_description' => array('type' => 'text', 'max' => 500),
            'tagline' => array('type' => 'text', 'max' => 160),
            'support_email' => array('type' => 'email', 'max' => 120),
            'sales_email' => array('type' => 'email', 'max' => 120),
            'discord_invite' => array('type' => 'url', 'max' => 200),
            'discord_guild_id' => array('type' => 'id', 'max' => 25),
            'discord_channel_id' => array('type' => 'id', 'max' => 25),
            'public_contact' => array('type' => 'text', 'max' => 300),
            'website_url' => array('type' => 'url', 'max' => 200),
            'copyright' => array('type' => 'text', 'max' => 200),
        );
    }
}

if (!function_exists('billing_website_defaults')) {
    /** Empty General fields (they inherit the brand or content defaults) and the first theme. */
    function billing_website_defaults(): array
    {
        $general = array();
        foreach (billing_website_general_fields() as $key => $rule) {
            $general[$key] = '';
        }
        $presets = billing_website_theme_presets();
        return array_merge(array(
            'schema' => billing_website_schema_version(),
            'general' => $general,
            'theme' => array('preset' => 'cinematic_dark', 'colors' => $presets['cinematic_dark']['colors']),
            'images' => array(),
            'homepage' => billing_homepage_defaults(),
            'content' => array(),
            'seo' => billing_seo_defaults(),
            'publishing' => billing_publishing_defaults(),
        ), billing_product_clean_all(array()));
    }
}

if (!function_exists('billing_website_clean_text')) {
    /** Trim the text, cut it to $max characters and remove control characters (tabs and new lines stay). */
    function billing_website_clean_text(string $value, int $max): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        return mb_substr(trim((string)$value), 0, $max, 'UTF-8');
    }
}

if (!function_exists('billing_website_field_error')) {
    /** An error message for a General field that is not valid, or '' when it is fine. Empty is always fine. */
    function billing_website_field_error(string $label, string $type, string $value): string
    {
        if ($value === '') {
            return '';
        }
        if ($type === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return $label . ' must be an email address.';
        }
        if ($type === 'id' && preg_match('/^[0-9]+$/', $value) !== 1) {
            return $label . ' must be a number (a Discord id).';
        }
        if ($type === 'url') {
            $ok = filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $value);
            if (!$ok) {
                return $label . ' must start with http:// or https://.';
            }
        }
        return '';
    }
}

if (!function_exists('billing_website_clean_content')) {
    /** Keep only text inside the content tree. Numbers, booleans and objects are dropped. */
    function billing_website_clean_content($value, int $depth = 0)
    {
        if ($depth > 8) {
            return null;
        }
        if (is_array($value)) {
            $out = array();
            foreach ($value as $key => $item) {
                $clean = billing_website_clean_content($item, $depth + 1);
                if ($clean !== null) {
                    $out[$key] = $clean;
                }
            }
            return $out;
        }
        return is_string($value) ? billing_website_clean_text($value, 2000) : null;
    }
}

if (!function_exists('billing_website_clean')) {
    /**
     * Check and tidy the settings sent by the form or read from the database.
     * Returns array('settings' => array, 'errors' => array of messages). Nothing is saved when there are errors.
     */
    function billing_website_clean(array $input): array
    {
        $settings = billing_website_defaults();
        $errors = array();
        $general = is_array($input['general'] ?? null) ? $input['general'] : array();
        foreach (billing_website_general_fields() as $key => $rule) {
            $value = billing_website_clean_text((string)($general[$key] ?? ''), $rule['max']);
            $label = ucfirst(str_replace('_', ' ', $key));
            $error = billing_website_field_error($label, $rule['type'], $value);
            if ($error !== '') {
                $errors[] = $error;
            }
            $settings['general'][$key] = $value;
        }
        $theme = is_array($input['theme'] ?? null) ? $input['theme'] : array();
        $errors = array_merge($errors, billing_website_clean_theme($theme, $settings));
        $settings['images'] = billing_website_clean_images($input['images'] ?? array());
        $rawHomepage = is_array($input['homepage'] ?? null) ? $input['homepage'] : array();
        $legacyIds = array('games', 'benefits', 'build', 'customize', 'management', 'ai_assist', 'modes', 'files', 'backup', 'community', 'locations', 'ordering', 'closing');
        $savedIds = array();
        foreach (($rawHomepage['sections'] ?? array()) as $section) {
            if (is_array($section) && isset($section['id'])) $savedIds[] = (string)$section['id'];
        }
        if ($savedIds === $legacyIds) $rawHomepage = billing_homepage_defaults();
        $rawHomepage = billing_homepage_upgrade_old_defaults($rawHomepage);
        $rawHomepage = billing_homepage_upgrade_pitch_copy($rawHomepage);
        $homepage = billing_homepage_clean($rawHomepage);
        $settings['homepage'] = $homepage['homepage'];
        $errors = array_merge($errors, $homepage['errors']);
        $settings['content'] = is_array($input['content'] ?? null) ? billing_website_clean_content($input['content']) : array();
        // Product sections (featured games, features, navigation, pages, locations) are in website_product.php.
        $settings = array_merge($settings, billing_product_clean_all($input));
        if (($settings['featured']['mode'] ?? '') === 'auto' && (int)($settings['featured']['limit'] ?? 0) === 4) $settings['featured']['limit'] = 3;
        $settings['seo'] = billing_seo_clean($input['seo'] ?? array());
        $settings['publishing'] = billing_publishing_clean($input['publishing'] ?? array());
        return array('settings' => $settings, 'errors' => $errors);
    }
}

if (!function_exists('billing_website_clean_images')) {
    /** Keep only known slot ids with a stored file name this module could have made. An empty value means the default. */
    function billing_website_clean_images($images): array
    {
        require_once(__DIR__ . '/website_media.php');
        $clean = array();
        foreach (billing_media_slots() as $slot => $slotInfo) {
            $name = is_array($images) ? (string)($images[$slot] ?? '') : '';
            if ($name !== '' && billing_media_stored_name_ok($name) && preg_match('/_[mt]\./', $name) !== 1) {
                $clean[$slot] = $name;
            }
        }
        return $clean;
    }
}

if (!function_exists('billing_website_clean_theme')) {
    /** Fills $settings['theme'] from the form. Returns the error messages. */
    function billing_website_clean_theme(array $theme, array &$settings): array
    {
        $errors = array();
        $presets = billing_website_theme_presets();
        $preset = (string)($theme['preset'] ?? 'cinematic_dark');
        if (!isset($presets[$preset])) {
            $errors[] = 'Choose one of the approved themes.';
            $preset = 'cinematic_dark';
        }
        $colors = array();
        $given = is_array($theme['colors'] ?? null) ? $theme['colors'] : array();
        foreach ($presets[$preset]['colors'] as $key => $fallback) {
            $value = trim((string)($given[$key] ?? ''));
            if ($value === '') {
                $value = $fallback;
            } elseif (!preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
                $errors[] = 'Colour ' . str_replace('_', ' ', $key) . ' must look like #1a2b3c.';
                $value = $fallback;
            }
            $colors[$key] = strtolower($value);
        }
        $settings['theme'] = array('preset' => $preset, 'colors' => $colors);
        return $errors;
    }
}

if (!function_exists('billing_website_can_manage')) {
    /** Only a panel administrator may change website settings. Ordinary customers and visitors may not. */
    function billing_website_can_manage(array $session): bool
    {
        return !empty($session['user_id']) && strtolower((string)($session['users_role'] ?? '')) === 'admin';
    }
}

if (!function_exists('billing_website_csrf_ok')) {
    /** True when the form token matches the session token. Both must be present. */
    function billing_website_csrf_ok(string $sessionToken, string $formToken): bool
    {
        return $sessionToken !== '' && hash_equals($sessionToken, $formToken);
    }
}

if (!function_exists('billing_website_read_body')) {
    /** Turn a stored JSON body into clean settings. A body that is not valid gives the defaults. */
    function billing_website_read_body(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data) || (int)($data['schema'] ?? 0) !== billing_website_schema_version()) {
            return billing_website_defaults();
        }
        return billing_website_clean($data)['settings'];
    }
}

if (!function_exists('billing_website_load')) {
    /** Settings for 'draft' or 'published' from the database. Defaults when nothing is stored yet. */
    function billing_website_load(mysqli $db, string $prefix, string $state): array
    {
        // A missing table (before the upgrade ran) must not break the storefront, so any error gives the defaults.
        try {
            $stmt = $db->prepare("SELECT body FROM `{$prefix}billing_website_documents` WHERE doc_state = ?");
            $stmt->bind_param('s', $state);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (Throwable $e) {
            return billing_website_defaults();
        }
        return $row ? billing_website_read_body((string)$row['body']) : billing_website_defaults();
    }
}

if (!function_exists('billing_website_save_draft')) {
    /** Store the cleaned settings as the draft. The public site does not read the draft. */
    function billing_website_save_draft(mysqli $db, string $prefix, array $settings, int $userId): bool
    {
        return billing_website_write_row($db, $prefix, 'draft', $settings, $userId);
    }
}

if (!function_exists('billing_website_write_row')) {
    /** Insert or replace one state row ('draft' or 'published'). */
    function billing_website_write_row(mysqli $db, string $prefix, string $state, array $settings, int $userId): bool
    {
        $json = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            return false;
        }
        $version = billing_website_schema_version();
        try {
            $stmt = $db->prepare("INSERT INTO `{$prefix}billing_website_documents` (doc_state, schema_version, body, updated_by)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE schema_version = VALUES(schema_version), body = VALUES(body), updated_by = VALUES(updated_by)");
            $stmt->bind_param('sisi', $state, $version, $json, $userId);
            $ok = $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            return false;
        }
        return $ok;
    }
}

if (!function_exists('billing_website_publish')) {
    /**
     * Copy the draft to the published row and keep a revision. All or nothing: if any step fails the
     * transaction is rolled back and the previous published website stays. Returns '' on success.
     */
    function billing_website_publish(mysqli $db, string $prefix, int $userId, string $note = 'Published'): string
    {
        $draft = billing_website_load($db, $prefix, 'draft');
        // The checks run before anything is written, so a refused publish leaves the live site untouched.
        $problems = billing_website_publish_problems($db, $prefix, $draft);
        if ($problems !== array()) {
            return 'The website was not published. ' . implode(' ', $problems) . ' The previous version is still live.';
        }
        $failed = 'The website could not be published. The previous version is still live.';
        try {
            $db->begin_transaction();
            billing_website_write_or_fail($db, $prefix, 'published', $draft, $userId);
            billing_website_add_revision($db, $prefix, $draft, $userId, $note);
            billing_website_keep_newest_revisions($db, $prefix, $draft['publishing']['revisions_keep']);
            $db->commit();
            return '';
        } catch (Throwable $e) {
            @$db->rollback();
            return $failed;
        }
    }
}

if (!function_exists('billing_website_write_or_fail')) {
    /** Like billing_website_write_row, but throws so a publish transaction rolls back. */
    function billing_website_write_or_fail(mysqli $db, string $prefix, string $state, array $settings, int $userId): void
    {
        if (!billing_website_write_row($db, $prefix, $state, $settings, $userId)) {
            throw new RuntimeException('The ' . $state . ' row could not be written.');
        }
    }
}

if (!function_exists('billing_website_add_revision')) {
    /** Keep a copy of the published settings. Throws on error so the publish transaction rolls back. */
    function billing_website_add_revision(mysqli $db, string $prefix, array $settings, int $userId, string $note): void
    {
        $json = json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $version = billing_website_schema_version();
        $stmt = $db->prepare("INSERT INTO `{$prefix}billing_website_revisions` (schema_version, body, note, created_by) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('issi', $version, $json, $note, $userId);
        $stmt->execute();
        $stmt->close();
    }
}

if (!function_exists('billing_website_keep_newest_revisions')) {
    /** Delete every revision except the newest $keep. */
    function billing_website_keep_newest_revisions(mysqli $db, string $prefix, int $keep): void
    {
        $db->query("DELETE FROM `{$prefix}billing_website_revisions` WHERE revision_id NOT IN (
            SELECT revision_id FROM (SELECT revision_id FROM `{$prefix}billing_website_revisions` ORDER BY revision_id DESC LIMIT {$keep}) AS keep_rows)");
    }
}

if (!function_exists('billing_website_connection')) {
    /**
     * A MySQL connection for the website code. Reuses the connection the page already has; otherwise opens one
     * from the panel database settings (not every page loads bootstrap.php). Null when there is none.
     */
    function billing_website_connection(): ?mysqli
    {
        foreach (array('billing_db', 'db') as $name) {
            if (isset($GLOBALS[$name]) && $GLOBALS[$name] instanceof mysqli) {
                return $GLOBALS[$name];
            }
        }
        if (empty($GLOBALS['db_host']) || empty($GLOBALS['db_name'])) {
            return null;
        }
        try {
            $port = isset($GLOBALS['db_port']) ? (int)$GLOBALS['db_port'] : 3306;
            $db = mysqli_connect($GLOBALS['db_host'], (string)($GLOBALS['db_user'] ?? ''), (string)($GLOBALS['db_pass'] ?? ''), $GLOBALS['db_name'], $port);
            return $db instanceof mysqli ? $db : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('billing_website_published')) {
    /**
     * The published settings for the public site. Cached for the request. Returns the defaults when there is
     * no database or no published website, so the storefront keeps working without this feature.
     */
    function billing_website_published(): array
    {
        // The administrator's preview shows the draft through the same templates (see website_preview.php).
        if (isset($GLOBALS['billing_website_preview_settings'])) {
            return $GLOBALS['billing_website_preview_settings'];
        }
        static $published = null;
        if ($published !== null) {
            return $published;
        }
        $db = billing_website_connection();
        $prefix = (string)($GLOBALS['table_prefix'] ?? '');
        $published = ($db instanceof mysqli) ? billing_website_load($db, $prefix, 'published') : billing_website_defaults();
        return $published;
    }
}

if (!function_exists('billing_website_use_for_preview')) {
    /** Make every storefront part read these settings instead of the published ones. Only the preview page calls this. */
    function billing_website_use_for_preview(array $settings): void
    {
        $GLOBALS['billing_website_preview_settings'] = $settings;
    }
}

if (!function_exists('billing_website_theme_style')) {
    /**
     * One <style> block that sets the storefront colour variables from the published theme.
     * Only checked hex values go in, so no text from the form can break out of the style block.
     */
    function billing_website_theme_style(array $settings): string
    {
        // Website colour name => the variable in css/header.css it changes.
        $variables = array(
            'primary' => '--orange',
            'secondary' => '--cyan',
            'accent' => '--orange-strong',
            'header_bg' => '--midnight',
            'footer_bg' => '--ink',
            'page_bg' => '--page',
        );
        $colors = $settings['theme']['colors'] ?? array();
        $rules = '';
        foreach ($variables as $key => $variable) {
            $value = (string)($colors[$key] ?? '');
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $value)) {
                $rules .= $variable . ':' . $value . ';';
            }
        }
        return $rules === '' ? '' : '<style>:root{' . $rules . '}</style>';
    }
}

<?php
/*
 * Billing > Website > Import & Export: the upload, the preview and the confirmed import, and the page.
 * An import goes to the draft only. The file stays in the session until it is applied or replaced.
 */

if (!function_exists('billing_transfer_admin_is_action')) {
    function billing_transfer_admin_is_action(string $do): bool
    {
        return $do === 'import_preview' || $do === 'import_apply';
    }
}

if (!function_exists('billing_transfer_admin_e')) {
    function billing_transfer_admin_e($value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('billing_transfer_admin_upload_text')) {
    /** The text of the uploaded file, or '' when no file was sent. Only real uploads are read. */
    function billing_transfer_admin_upload_text(array $files): string
    {
        $file = $files['import_file'] ?? array();
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            return '';
        }
        $text = file_get_contents((string)$file['tmp_name'], false, null, 0, billing_transfer_max_bytes() + 1);
        return $text === false ? '' : $text;
    }
}

if (!function_exists('billing_transfer_pending_save')) {
    /** Keep the checked file in a temp file outside the web root; the session holds only its random name. */
    function billing_transfer_pending_save(string $json): void
    {
        billing_transfer_pending_clear();
        $name = 'gse_import_' . bin2hex(random_bytes(16)) . '.json';
        if (file_put_contents(sys_get_temp_dir() . '/' . $name, $json) !== false) {
            $_SESSION['website_import_file'] = $name;
        }
    }
}

if (!function_exists('billing_transfer_pending_load')) {
    /** The waiting file's text, or an empty string when none waits. */
    function billing_transfer_pending_load(): string
    {
        $name = (string)($_SESSION['website_import_file'] ?? '');
        if (!preg_match('/^gse_import_[0-9a-f]{32}\\.json$/', $name)) {
            return '';
        }
        $text = @file_get_contents(sys_get_temp_dir() . '/' . $name);
        return $text === false ? '' : $text;
    }
}

if (!function_exists('billing_transfer_pending_clear')) {
    /** Delete the waiting file and forget it. */
    function billing_transfer_pending_clear(): void
    {
        $name = (string)($_SESSION['website_import_file'] ?? '');
        if (preg_match('/^gse_import_[0-9a-f]{32}\\.json$/', $name)) {
            @unlink(sys_get_temp_dir() . '/' . $name);
        }
        unset($_SESSION['website_import_file']);
    }
}

if (!function_exists('billing_transfer_pending_plan')) {
    /** The plan for the file waiting in the session, checked against this installation now. Null when none waits. */
    function billing_transfer_pending_plan(mysqli $db, string $prefix): ?array
    {
        $json = billing_transfer_pending_load();
        if ($json === '') {
            return null;
        }
        $read = billing_transfer_read($json);
        if ($read['error'] !== '') {
            return null;
        }
        return billing_transfer_plan($read['document'], catalog_load_enabled_games($db, $prefix), billing_transfer_location_ids($db, $prefix));
    }
}

if (!function_exists('billing_transfer_location_ids')) {
    /** The ids of the enabled cities on this installation, for matching location text. */
    function billing_transfer_location_ids(mysqli $db, string $prefix): array
    {
        $ids = array();
        foreach (storefront_load_enabled_cities($db, $prefix) as $row) {
            $ids[] = (int)$row['location_id'];
        }
        return $ids;
    }
}

if (!function_exists('billing_transfer_admin_post')) {
    /** Handle the upload (import_preview) and the confirmed import (import_apply). */
    function billing_transfer_admin_post(mysqli $db, string $prefix, string $do, array $post, array $files, int $userId): array
    {
        $draft = billing_website_load($db, $prefix, 'draft');
        if ($do === 'import_preview') {
            $json = billing_transfer_admin_upload_text($files);
            $read = billing_transfer_read($json);
            if ($read['error'] !== '') {
                return billing_publish_admin_result('', array($read['error']), $draft);
            }
            billing_transfer_pending_save($json);
            return billing_publish_admin_result('The file was checked. Read the preview below, then confirm the import.', array(), $draft);
        }
        // import_apply: nothing is written unless the confirmation box is ticked and a checked file is waiting.
        if (empty($post['confirm'])) {
            return billing_publish_admin_result('', array('Tick the box to confirm that the import replaces the draft.'), $draft);
        }
        $plan = billing_transfer_pending_plan($db, $prefix);
        if ($plan === null) {
            return billing_publish_admin_result('', array('There is no checked file to import. Upload the export again.'), $draft);
        }
        $result = billing_transfer_apply($db, $prefix, $plan, $userId);
        billing_transfer_pending_clear();
        $message = 'Imported into the draft. Publish to show it to visitors.';
        if ($result['skipped'] !== array()) {
            $message .= ' These images were refused and were not imported: ' . implode(', ', $result['skipped']) . '.';
        }
        return billing_publish_admin_result(
            $result['error'] === '' ? $message : '',
            $result['error'] === '' ? array() : array($result['error']),
            billing_website_load($db, $prefix, 'draft')
        );
    }
}

if (!function_exists('billing_transfer_admin_page')) {
    /** The Import & Export page. $pending is the plan for a checked file, or null. */
    function billing_transfer_admin_page(?array $pending, string $csrf): string
    {
        $e = 'billing_transfer_admin_e';
        $html = '<h4>Export</h4>'
            . '<p class="muted">Choose the published website (what visitors see now) or the draft (your unpublished changes). The file holds the website text, colours, homepage, featured games, customer features, navigation, legal pages and the images they use. '
            . 'It never holds payment or agent credentials, database settings, customers, orders, invoices or prices.</p>'
            . '<form method="POST" action="website_export.php" style="margin-bottom:18px;">'
            . '<input type="hidden" name="csrf" value="' . $e($csrf) . '">'
            . '<label><input type="radio" name="state" value="published" checked> Published (live)</label> '
            . '<label><input type="radio" name="state" value="draft"> Draft</label> '
            . '<button type="submit">Download website export</button></form>'
            . '<h4>Import</h4>'
            . '<p class="muted">Import a file made by another installation. It is checked first, then saved to the draft. Featured games are matched to the games enabled here; games that are not enabled are removed.</p>'
            . '<form method="POST" enctype="multipart/form-data" style="margin-bottom:18px;">'
            . '<input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="do" value="import_preview">'
            . '<input type="file" name="import_file" accept="application/json,.json"> <button type="submit">Check import file</button></form>';
        if ($pending !== null) {
            $html .= '<h4>Import preview</h4><ul>';
            foreach ($pending['notes'] as $note) {
                $html .= '<li>' . $e($note) . '</li>';
            }
            $html .= '<li>Images to import: ' . count($pending['media']) . '.</li></ul>'
                . '<form method="POST" onsubmit="return confirm(\'Replace the draft with this import?\');">'
                . '<input type="hidden" name="csrf" value="' . $e($csrf) . '"><input type="hidden" name="do" value="import_apply">'
                . '<label><input type="checkbox" name="confirm" value="1"> I understand this replaces the draft. The live website does not change until I publish.</label><br>'
                . '<button type="submit">Import into draft</button></form>';
        }
        return $html;
    }
}

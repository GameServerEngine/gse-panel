<?php
/*
 * Billing > Website > Images & Media: the admin actions and the page. Included by admin_website.php,
 * which has already checked that the user is an administrator and starts the session.
 */
require_once(__DIR__ . '/website_media.php');
require_once(__DIR__ . '/website_settings.php');

/** Put one image (or '' for the bundled default) into a slot of the draft. Returns an error message or ''. */
function billing_media_admin_set_slot(mysqli $db, string $prefix, string $slot, string $storedName, int $userId): string
{
    if (!isset(billing_media_slots()[$slot])) {
        return 'Unknown image slot.';
    }
    if ($storedName !== '' && billing_media_find_by_name($db, $prefix, $storedName) === null) {
        return 'That image is not in the library.';
    }
    $draft = billing_website_load($db, $prefix, 'draft');
    $draft['images'][$slot] = $storedName;
    $clean = billing_website_clean($draft);
    return billing_website_save_draft($db, $prefix, $clean['settings'], $userId) ? '' : 'The draft could not be saved. Try again.';
}

/** Run one media action. Returns array('status' => message, 'errors' => list of messages). */
function billing_media_admin_post(mysqli $db, string $prefix, array $post, array $files, int $userId): array
{
    $do = (string)($post['do'] ?? '');
    $mediaId = (int)($post['media_id'] ?? 0);
    $error = '';
    $status = '';
    if ($do === 'upload' || $do === 'upload_to_slot') {
        $result = billing_media_upload($db, $prefix, billing_media_dir(), $files['image'] ?? array(), $post, $userId);
        $error = $result['error'];
        $status = 'Image uploaded.';
        if ($error === '' && $do === 'upload_to_slot') {
            $row = billing_media_find($db, $prefix, $result['media_id']);
            $error = billing_media_admin_set_slot($db, $prefix, (string)($post['slot'] ?? ''), (string)$row['stored_name'], $userId);
            $status = 'Image uploaded and chosen for the slot. Publish to show it to visitors.';
        }
    } elseif ($do === 'update_meta') {
        $error = billing_media_update($db, $prefix, $mediaId, $post) ? '' : 'The details could not be saved.';
        $status = 'Image details saved.';
    } elseif ($do === 'delete') {
        $error = billing_media_delete($db, $prefix, billing_media_dir(), $mediaId);
        $status = 'Image deleted.';
    } elseif ($do === 'set_slot') {
        $error = billing_media_admin_set_slot($db, $prefix, (string)($post['slot'] ?? ''), (string)($post['stored_name'] ?? ''), $userId);
        $status = 'Slot saved to the draft. Publish to show it to visitors.';
    } else {
        $error = 'Unknown action.';
    }
    return array('status' => $error === '' ? $status : '', 'errors' => $error === '' ? array() : array($error));
}

/** The upload form with a drag-and-drop area. */
function billing_media_admin_upload_form(string $csrf): string
{
    $html = '<form method="POST" enctype="multipart/form-data" class="coupon-form media-upload" style="margin-bottom:18px;">';
    $html .= '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="do" value="upload">';
    $html .= '<div class="media-drop" style="border:2px dashed #666;padding:18px;text-align:center;margin-bottom:8px;">Drag an image here or choose a file: ';
    $html .= '<input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/avif" required></div>';
    $html .= '<label>Name <input type="text" name="display_name" maxlength="120"></label> ';
    $html .= '<label>Category <select name="category">';
    foreach (billing_media_categories() as $key => $label) {
        $html .= '<option value="' . h($key) . '">' . h($label) . '</option>';
    }
    $html .= '</select></label> ';
    $html .= '<label>Alt text <input type="text" name="alt_text" maxlength="200"></label> ';
    $html .= '<button type="submit">Upload</button>';
    $html .= '<p class="muted">JPEG, PNG or WebP, up to 8 MB. The image is re-saved by the server in three sizes.</p></form>';
    return $html;
}

/** One gallery card: thumbnail, details form and delete button. */
function billing_media_admin_card(array $m, string $csrf): string
{
    $html = '<div class="media-card" style="border:1px solid #444;padding:8px;width:260px;">';
    $html .= '<img src="' . h(billing_media_url($m['stored_name'], 't')) . '" alt="' . h($m['alt_text']) . '" loading="lazy" style="max-width:100%;">';
    $html .= '<div class="muted">' . (int)$m['width'] . ' x ' . (int)$m['height'] . ', ' . round($m['size_bytes'] / 1024) . ' KB, ' . h($m['uploaded_at']) . '</div>';
    $html .= '<form method="POST"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="media_id" value="' . (int)$m['media_id'] . '">';
    $html .= '<label>Name <input type="text" name="display_name" maxlength="120" value="' . h($m['display_name']) . '"></label>';
    $html .= '<label>Category <select name="category">';
    foreach (billing_media_categories() as $key => $label) {
        $html .= '<option value="' . h($key) . '"' . ($m['category'] === $key ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $html .= '</select></label>';
    $html .= '<label>Alt text <input type="text" name="alt_text" maxlength="200" value="' . h($m['alt_text']) . '"></label>';
    $html .= '<label>Caption <input type="text" name="caption" maxlength="300" value="' . h($m['caption']) . '"></label>';
    $html .= '<label>Source or licence <input type="text" name="license_info" maxlength="300" value="' . h($m['license_info']) . '"></label>';
    $html .= '<label>Focal point across (%) <input type="number" name="focal_x" min="0" max="100" value="' . (int)$m['focal_x'] . '"></label>';
    $html .= '<label>Focal point down (%) <input type="number" name="focal_y" min="0" max="100" value="' . (int)$m['focal_y'] . '"></label>';
    $html .= '<button type="submit" name="do" value="update_meta">Save details</button> ';
    $html .= '<button type="submit" name="do" value="delete" onclick="return confirm(\'Delete this image?\');">Delete</button></form></div>';
    return $html;
}

/** The slot table. Each row has a Choose button (opens the picker), an upload box and a default button. */
function billing_media_admin_slots(array $settings, string $csrf): string
{
    $html = '<table><thead><tr><th>Slot</th><th>Recommended</th><th>Now showing</th><th>Change</th></tr></thead><tbody>';
    foreach (billing_media_slots() as $slot => $info) {
        $chosen = (string)($settings['images'][$slot] ?? '');
        $html .= '<tr><td>' . h($info[0]) . '<br><code>' . h($slot) . '</code></td><td>' . h($info[1]) . '</td>';
        $html .= '<td><img src="' . h(billing_media_slot_url($settings, $slot, 't')) . '" alt="" width="120"><br>' . ($chosen === '' ? 'Default placeholder' : 'Uploaded image') . '</td>';
        $html .= '<td><button type="button" class="media-choose" data-slot="' . h($slot) . '">Choose existing</button> ';
        $html .= '<form method="POST" style="display:inline"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="do" value="set_slot"><input type="hidden" name="slot" value="' . h($slot) . '"><input type="hidden" name="stored_name" value="">';
        $html .= '<button type="submit">Use default / remove</button></form>';
        $html .= '<form method="POST" enctype="multipart/form-data" style="margin-top:4px"><input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="do" value="upload_to_slot"><input type="hidden" name="slot" value="' . h($slot) . '">';
        $html .= '<input type="hidden" name="category" value="other"><input type="file" name="image" accept="image/jpeg,image/png,image/webp,image/avif" required> <button type="submit">Upload new</button></form></td></tr>';
    }
    return $html . '</tbody></table>';
}

/** The picker dialog: every image in the library; clicking one sets the slot. */
function billing_media_admin_picker(array $items, string $csrf): string
{
    $html = '<dialog id="media-picker"><form method="POST"><input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $html .= '<input type="hidden" name="do" value="set_slot"><input type="hidden" name="slot" id="media-picker-slot" value="">';
    $html .= '<p>Choose an image for this slot.</p><div style="display:flex;flex-wrap:wrap;gap:8px;max-width:720px;">';
    foreach ($items as $m) {
        $html .= '<button type="submit" name="stored_name" value="' . h($m['stored_name']) . '" title="' . h($m['display_name']) . '">';
        $html .= '<img src="' . h(billing_media_url($m['stored_name'], 't')) . '" alt="' . h($m['alt_text'] !== '' ? $m['alt_text'] : $m['display_name']) . '" width="120"></button>';
    }
    if ($items === array()) {
        $html .= '<span class="muted">The library is empty. Upload an image first.</span>';
    }
    $html .= '</div><p><button type="button" id="media-picker-close">Cancel</button></p></form></dialog>';
    return $html;
}

/** Small script: drag a file onto the drop area, and open and close the picker. */
function billing_media_admin_script(): string
{
    return '<script>
(function () {
  var drop = document.querySelector(".media-drop");
  if (drop) {
    var input = drop.querySelector("input[type=file]");
    drop.addEventListener("dragover", function (e) { e.preventDefault(); });
    drop.addEventListener("drop", function (e) { e.preventDefault(); input.files = e.dataTransfer.files; });
  }
  var picker = document.getElementById("media-picker");
  document.querySelectorAll(".media-choose").forEach(function (b) {
    b.addEventListener("click", function () {
      document.getElementById("media-picker-slot").value = b.getAttribute("data-slot");
      picker.showModal();
    });
  });
  document.getElementById("media-picker-close").addEventListener("click", function () { picker.close(); });
})();
</script>';
}

/** The whole Images & Media page. */
function billing_media_admin_page(mysqli $db, string $prefix, array $settings, string $csrf, string $search, string $category): string
{
    $items = billing_media_list($db, $prefix, $search, $category);
    $html = '<h4>Upload an image</h4>' . billing_media_admin_upload_form($csrf);
    $html .= '<h4>Image slots</h4><p class="muted">Pick the image for each place on the storefront. Changes go to the draft; press Publish on the General page to show them to visitors. A slot without an upload shows a neutral placeholder.</p>';
    $html .= billing_media_admin_slots($settings, $csrf);
    $html .= '<h4>Library</h4><form method="GET" style="margin-bottom:10px;"><input type="hidden" name="m" value="billing"><input type="hidden" name="p" value="billing"><input type="hidden" name="s" value="website"><input type="hidden" name="w" value="media">';
    $html .= '<input type="search" name="q" placeholder="Search name, alt text, caption" value="' . h($search) . '"> <select name="cat"><option value="">All categories</option>';
    foreach (billing_media_categories() as $key => $label) {
        $html .= '<option value="' . h($key) . '"' . ($category === $key ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    $html .= '</select> <button type="submit">Filter</button></form><div style="display:flex;flex-wrap:wrap;gap:12px;">';
    foreach ($items as $m) {
        $html .= billing_media_admin_card($m, $csrf);
    }
    if ($items === array()) {
        $html .= '<p class="muted">No images found.</p>';
    }
    return $html . '</div>' . billing_media_admin_picker(billing_media_list($db, $prefix), $csrf) . billing_media_admin_script();
}

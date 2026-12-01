<?php
// Admin only: preview the website draft with the real storefront pages (index.php and the shared parts).
// The outer page is a toolbar with a desktop or mobile frame. The frame (frame=1) renders the draft.
// Visitors and customers get a 403, and every response says noindex.
require_once(__DIR__ . '/includes/login_required.php');
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/website_settings.php');

header('X-Robots-Tag: noindex, nofollow');
if (!billing_website_can_manage($_SESSION ?? array())) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Only panel administrators can preview the website.';
    exit;
}
$device = ($_GET['device'] ?? '') === 'mobile' ? 'mobile' : 'desktop';
if (empty($_GET['frame'])) {
    $frameUrl = 'website_preview.php?frame=1&amp;device=' . $device;
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="robots" content="noindex, nofollow">
    <title>Website preview (draft) - not public</title>
    <style>
        body { margin: 0; font-family: sans-serif; background: #1d2330; color: #f2f4f8; }
        .preview-bar { padding: 10px 14px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap; }
        .preview-bar a { color: #ffb14d; }
        .preview-frame { display: block; margin: 0 auto; border: 0; background: #fff; height: calc(100vh - 56px); width: 100%; }
        .preview-frame.is-mobile { width: 390px; max-width: 100%; }
    </style>
</head>
<body>
<div class="preview-bar">
  <strong>Draft preview, not public.</strong>
  <a href="website_preview.php?device=desktop">Desktop</a>
  <a href="website_preview.php?device=mobile">Mobile</a>
  <a href="home.php?m=billing&amp;p=billing&amp;s=website&amp;w=publish">Back to Preview &amp; Publish</a>
</div>
<iframe class="preview-frame<?php echo $device === 'mobile' ? ' is-mobile' : ''; ?>" title="Draft website preview" src="<?php echo $frameUrl; ?>"></iframe>
</body>
</html>
<?php
    exit;
}

// The frame: the same storefront templates, reading the draft instead of the published website.
$db = billing_website_connection();
$prefix = (string)($GLOBALS['table_prefix'] ?? '');
$draft = $db ? billing_website_load($db, $prefix, 'draft') : billing_website_defaults();
billing_website_use_for_preview($draft);
$GLOBALS['billing_seo_preview'] = true;
include(__DIR__ . '/index.php');

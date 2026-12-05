<?php
// Admin: Billing > Website. The General & Branding subsection is built here. The other subsections
// are listed so the layout is in place; they are built in later steps.
require_once(__DIR__ . '/includes/admin_auth.php');
require_once(__DIR__ . '/includes/config_loader.php');
require_once(__DIR__ . '/includes/website_settings.php');
require_once(__DIR__ . '/includes/website_placeholders.php');
require_once(__DIR__ . '/includes/website_media_admin.php');
require_once(__DIR__ . '/includes/website_homepage_admin.php');
require_once(__DIR__ . '/includes/website_product_admin.php');
require_once(__DIR__ . '/includes/website_seo_admin.php');
require_once(__DIR__ . '/includes/website_publish_admin.php');
require_once(__DIR__ . '/includes/website_transfer.php');
require_once(__DIR__ . '/includes/website_transfer_admin.php');
require_once(__DIR__ . '/includes/website_setup_admin.php');
require_once(__DIR__ . '/includes/catalog_storefront.php');
require_once(__DIR__ . '/includes/storefront_locations.php');

if (session_status() === PHP_SESSION_NONE) session_start();
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['admin_csrf'];
if (!function_exists('h')) {
    function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
}

// Second row of subsections (handoff section 4). General & Branding and Images & Media have pages so far.
$subsections = array(
    'setup' => 'First-time setup',
    'general' => 'General & Branding',
    'homepage' => 'Homepage',
    'media' => 'Images & Media',
    'featured' => 'Featured Games',
    'customer' => 'Customer Features',
    'navigation' => 'Navigation & Footer',
    'company' => 'Company & Contact',
    'legal' => 'Legal Pages',
    'seo' => 'SEO',
    'publish' => 'Preview & Publish',
    'transfer' => 'Import & Export',
);
$subsection = (string)($_GET['w'] ?? 'general');
if (!isset($subsections[$subsection])) {
    $subsection = 'general';
}

// Labels for the General fields, in the order they are shown.
$generalLabels = array(
    'site_name' => 'Website display name',
    'company_name' => 'Company legal name',
    'company_description' => 'Company description',
    'tagline' => 'Tagline',
    'support_email' => 'Support email',
    'sales_email' => 'Sales email',
    'discord_invite' => 'Discord invite link (default https://discord.gg/vStZSvcM)',
    'discord_guild_id' => 'Discord server id (turns on the chat box on the Support page, with the channel id)',
    'discord_channel_id' => 'Discord channel id',
    'public_contact' => 'Public contact information',
    'website_url' => 'Website address',
    'copyright' => 'Copyright text',
);

/**
 * Save or publish what the form sent. Returns the status message, the error messages and the settings
 * to show again in the form. Only panel administrators reach this (checked by the page).
 */
function billing_website_admin_post(mysqli $db, string $prefix, array $post, int $userId): array
{
    $do = (string)($post['do'] ?? '');
    if (billing_publish_admin_is_action($do)) {
        return billing_publish_admin_post($db, $prefix, $do, $post, $userId);
    }
    if ($do === 'save_seo') {
        return billing_seo_admin_post($db, $prefix, $post, $userId);
    }
    $input = $post;
    // Apply theme: throw away the typed colours so the chosen theme's colours are used.
    if ($do === 'apply_theme') {
        $input['theme']['colors'] = array();
    }
    // The General form does not send page content. Keep the draft's content instead of erasing it.
    $draft = billing_website_load($db, $prefix, 'draft');
    // The homepage actions change only the homepage: everything else is kept from the draft.
    if (billing_homepage_admin_is_action($do)) {
        $input = $draft;
        $input['homepage'] = billing_homepage_admin_input($do, $post, $draft['homepage']);
    }
    // The product forms change one section each; every other section is kept from the draft.
    if (billing_product_admin_is_action($do)) {
        $input = billing_product_admin_input($do, $post, $draft);
    }
    foreach (billing_product_section_keys() as $key) {
        if (!isset($input[$key])) {
            $input[$key] = $draft[$key];
        }
    }
    if (!isset($input['content'])) {
        $input['content'] = $draft['content'];
    }
    // Nor does it send the image slots.
    if (!isset($input['images'])) {
        $input['images'] = $draft['images'];
    }
    // Nor does the General form send the homepage layout, the SEO settings or the revision limit.
    foreach (array('homepage', 'seo', 'publishing') as $key) {
        if (!isset($input[$key])) {
            $input[$key] = $draft[$key];
        }
    }
    $clean = billing_website_clean($input);
    if ($clean['errors'] !== array()) {
        return array('status' => '', 'errors' => $clean['errors'], 'settings' => $clean['settings']);
    }
    $saved = billing_website_save_draft($db, $prefix, $clean['settings'], $userId);
    return array(
        'status' => $saved ? 'Draft saved. Visitors will not see it until you publish.' : '',
        'errors' => $saved ? array() : array('The draft could not be saved. Try again.'),
        'settings' => $clean['settings'],
    );
}

/** A small preview of the header, page and footer colours. Colours are already checked hex values. */
function billing_website_admin_preview(array $settings): string
{
    $c = $settings['theme']['colors'];
    $general = $settings['general'];
    $name = $general['site_name'] !== '' ? $general['site_name'] : 'Your website name';
    $tagline = $general['tagline'] !== '' ? $general['tagline'] : 'Your tagline appears here.';
    $footer = $general['copyright'] !== '' ? $general['copyright'] : $general['company_name'];
    $html = '<div class="website-preview" aria-label="Colour preview" style="border:1px solid #ccc;border-radius:6px;overflow:hidden;max-width:640px;">';
    $html .= '<div style="background:' . h($c['header_bg']) . ';color:#fff;padding:10px 14px;display:flex;justify-content:space-between;align-items:center;">'
        . '<strong>' . h($name) . '</strong>'
        . '<span style="background:' . h($c['button']) . ';color:#fff;padding:4px 10px;border-radius:4px;">Order now</span></div>';
    $html .= '<div style="background:' . h($c['page_bg']) . ';color:' . h($c['text']) . ';padding:14px;">'
        . '<strong style="color:' . h($c['primary']) . ';">' . h($tagline) . '</strong>'
        . '<p style="margin:6px 0 0;">Accent: <span style="color:' . h($c['accent']) . ';">this colour</span>, links and highlights: <span style="color:' . h($c['secondary']) . ';">this colour</span>.</p></div>';
    $html .= '<div style="background:' . h($c['footer_bg']) . ';color:#fff;padding:8px 14px;">' . h($footer) . '</div>';
    return $html . '</div>';
}

/** Warnings for text fields that use a {token} which is not on the placeholder list. */
function billing_website_admin_warnings(array $general, array $labels): array
{
    $warnings = array();
    foreach ($labels as $key => $label) {
        foreach (billing_placeholder_unknown((string)$general[$key]) as $token) {
            $warnings[] = $label . ' uses {' . $token . '}, which is not a placeholder. It will show as written.';
        }
    }
    return $warnings;
}

$db = billing_website_connection();
$prefix = (string)($table_prefix ?? '');
$status = '';
$errors = array();
$settings = billing_website_defaults();

if (!$db) {
    $errors[] = 'Database connection failed.';
} else {
    $db->set_charset('utf8mb4');
    $settings = billing_website_load($db, $prefix, 'draft');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!billing_website_csrf_ok($csrf, (string)($_POST['csrf'] ?? ''))) {
            $errors[] = 'Invalid CSRF token.';
        } else {
            $userId = (int)$_SESSION['user_id'];
            if (billing_transfer_admin_is_action((string)($_POST['do'] ?? ''))) {
                $result = billing_transfer_admin_post($db, $prefix, (string)$_POST['do'], $_POST, $_FILES, $userId);
            } elseif ($subsection === 'media') {
                $result = billing_media_admin_post($db, $prefix, $_POST, $_FILES, $userId);
            } else {
                $result = billing_website_admin_post($db, $prefix, $_POST, $userId);
            }
            $result += array('settings' => billing_website_load($db, $prefix, 'draft'));
            $status = $result['status'];
            $errors = $result['errors'];
            $settings = $result['settings'];
        }
    }
}

$published = $db ? billing_website_load($db, $prefix, 'published') : billing_website_defaults();
$hasUnpublished = json_encode($published) !== json_encode($settings);
$warnings = billing_website_admin_warnings($settings['general'], $generalLabels);
$presets = billing_website_theme_presets();
// Rows for the product forms. Both come from the live catalog and Billing Locations, never from the settings.
$catalogRows = array();
$cities = array();
if ($db && $subsection === 'featured') {
    $catalogRows = catalog_load_enabled_games($db, $prefix);
}
if ($db && $subsection === 'company') {
    $cities = storefront_load_enabled_cities($db, $prefix);
}
// The checked import waiting in the session, shown on the Import & Export page until it is applied.
$pendingImport = ($db && $subsection === 'transfer') ? billing_transfer_pending_plan($db, $prefix) : null;
$revisions = ($db && $subsection === 'publish') ? billing_website_revision_list($db, $prefix) : array();
$hasPublished = ($db && $subsection === 'setup') ? billing_setup_has_published($db, $prefix) : false;
$colorLabels = array(
    'primary' => 'Primary brand colour',
    'secondary' => 'Secondary brand colour',
    'accent' => 'Accent colour',
    'header_bg' => 'Header background',
    'footer_bg' => 'Footer background',
    'page_bg' => 'Page background',
    'button' => 'Primary button colour',
    'text' => 'Text colour',
);
?>
<h3>Website</h3>
<p class="muted">Change how the public storefront looks and reads. Changes are saved as a draft first. Visitors see them only after you press Publish.</p>

<nav class="billing-admin-tabs" aria-label="Website sections">
<?php foreach ($subsections as $key => $label): ?>
  <?php if ($key === $subsection): ?>
    <a class="billing-admin-tab is-active" aria-current="page" href="home.php?m=billing&amp;p=billing&amp;s=website&amp;w=<?php echo h($key); ?>"><?php echo h($label); ?></a>
  <?php else: ?>
    <a class="billing-admin-tab" href="home.php?m=billing&amp;p=billing&amp;s=website&amp;w=<?php echo h($key); ?>"><?php echo h($label); ?></a>
  <?php endif; ?>
<?php endforeach; ?>
</nav>

<?php if ($errors !== array()): ?>
  <?php foreach ($errors as $message): ?><div class="failure"><?php echo h($message); ?></div><?php endforeach; ?>
<?php endif; ?>
<?php if ($status !== ''): ?><div class="success"><?php echo h($status); ?></div><?php endif; ?>
<?php if ($hasUnpublished): ?><div class="muted">The draft has changes that are not published yet.</div><?php endif; ?>
<?php foreach ($warnings as $warning): ?><div class="failure"><?php echo h($warning); ?></div><?php endforeach; ?>

<?php if ($subsection === 'media'): ?>
  <?php echo $db ? billing_media_admin_page($db, $prefix, $settings, $csrf, trim((string)($_GET['q'] ?? '')), (string)($_GET['cat'] ?? '')) : ''; ?>
<?php elseif ($subsection === 'homepage'): ?>
  <?php echo billing_homepage_admin_page($settings['homepage'], $csrf); ?>
  <?php echo billing_homepage_admin_small_form($csrf, 'publish', array(), 'Publish draft'); ?>
<?php elseif ($subsection === 'featured'): ?>
  <?php echo billing_product_admin_featured_page($settings['featured'], $catalogRows, $csrf); ?>
<?php elseif ($subsection === 'customer'): ?>
  <?php echo billing_product_admin_features_page($settings['features'], $csrf); ?>
<?php elseif ($subsection === 'navigation'): ?>
  <?php echo billing_product_admin_navigation_page($settings['navigation'], $csrf); ?>
<?php elseif ($subsection === 'company'): ?>
  <?php echo billing_product_admin_company_page($settings['pages'], $settings['locations'], $cities, $csrf); ?>
<?php elseif ($subsection === 'legal'): ?>
  <?php echo billing_product_admin_legal_page($settings['pages'], $csrf); ?>
<?php elseif ($subsection === 'seo'): ?>
  <?php echo billing_seo_admin_page($settings, $csrf); ?>
<?php elseif ($subsection === 'publish'): ?>
  <?php echo billing_publish_admin_page($settings, $hasUnpublished, $revisions, $csrf); ?>
<?php elseif ($subsection === 'transfer'): ?>
  <?php echo billing_transfer_admin_page($pendingImport, $csrf); ?>
<?php elseif ($subsection === 'setup'): ?>
  <?php echo billing_setup_page($settings, $hasPublished); ?>
<?php elseif ($subsection !== 'general'): ?>
  <p>This section is built in a later step. Its settings are listed in docs/plans/STOREFRONT_WEBSITE.md.</p>
<?php else: ?>

<h4>Company and contact</h4>
<p class="muted">Enter this once. Placeholders such as {site_name} and {support_email} use these values everywhere on the storefront.</p>
<form method="POST" class="coupon-form" style="margin-bottom:18px;">
  <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
  <?php foreach ($generalLabels as $key => $label): ?>
    <label style="display:block;margin-bottom:8px;"><?php echo h($label); ?>
      <?php if ($key === 'company_description'): ?>
        <textarea name="general[<?php echo h($key); ?>]" rows="3" maxlength="500" style="width:100%;"><?php echo h($settings['general'][$key]); ?></textarea>
      <?php else: ?>
        <input type="<?php echo $key === 'support_email' || $key === 'sales_email' ? 'email' : 'text'; ?>" name="general[<?php echo h($key); ?>]" maxlength="300" style="width:100%;" value="<?php echo h($settings['general'][$key]); ?>">
      <?php endif; ?>
    </label>
  <?php endforeach; ?>

  <h4>Colours and theme</h4>
  <p class="muted">Pick an approved theme, then change any colour. "Apply theme colours" puts the theme's colours back.</p>
  <label style="display:block;margin-bottom:8px;">Theme
    <select name="theme[preset]">
      <?php foreach ($presets as $presetKey => $preset): ?>
        <option value="<?php echo h($presetKey); ?>" <?php echo $settings['theme']['preset'] === $presetKey ? 'selected' : ''; ?>><?php echo h($preset['label']); ?></option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php foreach ($colorLabels as $key => $label): ?>
    <label style="display:inline-block;margin:0 16px 8px 0;"><?php echo h($label); ?>
      <input type="color" name="theme[colors][<?php echo h($key); ?>]" value="<?php echo h($settings['theme']['colors'][$key]); ?>">
    </label>
  <?php endforeach; ?>
  <div style="margin:10px 0 18px;">
    <button type="submit" name="do" value="save_general">Save draft</button>
    <button type="submit" name="do" value="apply_theme">Apply theme colours and save</button>
  </div>
</form>

<h4>Preview</h4>
<?php echo billing_website_admin_preview($settings); ?>
<p class="muted">The preview uses the draft. The logo and images come in a later step.</p>

<h4>Placeholders</h4>
<p class="muted">Type these in any text field. They are replaced when the page is shown. A {token} that is not in this list shows as written and gets a warning above.</p>
<table>
  <thead><tr><th>Placeholder</th><th>Shows</th></tr></thead>
  <tbody>
  <?php foreach (billing_placeholder_names() as $token => $description): ?>
    <tr><td><code>{<?php echo h($token); ?>}</code></td><td><?php echo h($description); ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>

<h4>Publish</h4>
<form method="POST" style="margin-bottom:18px;" onsubmit="return confirm('Publish the draft? Visitors will see it straight away.');">
  <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
  <input type="hidden" name="do" value="publish">
  <button type="submit">Publish draft</button>
</form>
<?php endif; ?>

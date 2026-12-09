<?php
/**
 * Admin Config Editor
 *
 * Provides billing configuration controls for PayPal and related settings.
 *
 * Database settings remain internal to the panel and are never rendered here.
 */

require_once(__DIR__ . '/includes/admin_auth.php');
require_once(__DIR__ . '/includes/config_loader.php');
require_once(__DIR__ . '/includes/action_security.php');
require_once(__DIR__ . '/includes/paypal_credentials.php');
if (!billing_is_panel_context()) {
    include(__DIR__ . '/includes/top.php');
    include(__DIR__ . '/includes/menu.php');
}

if (session_status() === PHP_SESSION_NONE) {
    session_name('gameserverpanel_web');
    session_start();
}
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['admin_csrf'];

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------------------
// Read current values from config (already loaded by config_loader above).
// ---------------------------------------------------------------------------
$cfgVals = [
    'SITE_BASE_URL'                  => $SITE_BASE_URL          ?? '',
    'SITE_BACKGROUND'                => $SITE_BACKGROUND         ?? 'images/dark.jpg',
    'SITE_DATA_DIR'                  => $SITE_DATA_DIR           ?? '',
    'paypal_mode'                    => $paypal_mode             ?? 'sandbox',
    'paypal_sandbox_client_id'       => $paypal_sandbox_client_id       ?? '',
    'paypal_sandbox_client_secret'   => '',
    'paypal_sandbox_webhook_id'      => $paypal_sandbox_webhook_id      ?? '',
    'paypal_live_client_id'          => $paypal_live_client_id          ?? '',
    'paypal_live_client_secret'      => '',
    'paypal_live_webhook_id'         => $paypal_live_webhook_id         ?? '',
    'paypal_webhook_path'            => $paypal_webhook_path            ?? '/paypal/webhook.php',
];

// Computed full webhook URL for display
$computedWebhookUrl = function_exists('paypal_get_full_webhook_url')
    ? paypal_get_full_webhook_url()
    : rtrim($cfgVals['SITE_BASE_URL'], '/') . $cfgVals['paypal_webhook_path'];

// Detect panel-mode (DB settings are managed by the panel)
$panelMode     = defined('BILLING_PANEL_CONFIG_PATH');
$panelCfgPath  = $panelMode ? BILLING_PANEL_CONFIG_PATH : null;

$status = '';
$statusType = 'info';   // 'success' | 'error' | 'info'
$paypalDb = billing_get_paypal_db_config();
$paypalCsrf = billing_action_csrf_token('billing_paypal_config_csrf');
$cfgVals['paypal_mode'] = ($paypalDb['paypal_mode'] ?? $cfgVals['paypal_mode']) === 'live' ? 'live' : 'sandbox';
if (($paypalDb['paypal_client_id'] ?? '') !== '') {
    if ($cfgVals['paypal_mode'] === 'live') {
        $cfgVals['paypal_live_client_id'] = (string)$paypalDb['paypal_client_id'];
        $cfgVals['paypal_live_client_secret'] = (string)($paypalDb['paypal_client_secret'] ?? '');
        $cfgVals['paypal_live_webhook_id'] = (string)($paypalDb['paypal_webhook_id'] ?? '');
    } else {
        $cfgVals['paypal_sandbox_client_id'] = (string)$paypalDb['paypal_client_id'];
        $cfgVals['paypal_sandbox_client_secret'] = (string)($paypalDb['paypal_client_secret'] ?? '');
        $cfgVals['paypal_sandbox_webhook_id'] = (string)($paypalDb['paypal_webhook_id'] ?? '');
    }
}

// ---------------------------------------------------------------------------
// Stripe card payments: save the settings and check the key
// ---------------------------------------------------------------------------
require_once(__DIR__ . '/includes/stripe_config.php');
$stripeMsg = null;
$stripeDb = @mysqli_connect($db_host ?? 'localhost', $db_user ?? '', $db_pass ?? '', $db_name ?? '', intval($db_port ?? 3306) ?: 3306);
if ($stripeDb) {
    mysqli_set_charset($stripeDb, 'utf8mb4');
}
require_once(__DIR__ . '/includes/billing_autopay.php');
require_once(__DIR__ . '/includes/policy_store.php');
require_once(__DIR__ . '/includes/abuse_protection.php');
$stripeWebhookUrl = billing_stripe_site_base() . '/stripe/webhook.php';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', array('save_stripe', 'check_stripe', 'register_stripe_webhook', 'save_schedule', 'save_policies', 'save_protection', 'save_user_limit', 'save_automation'), true)) {
    $pfx = (string)($table_prefix ?? '');
    if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
        $stripeMsg = array('error', 'Your session expired. Reload the page and try again.');
    } elseif (!$stripeDb) {
        $stripeMsg = array('error', 'Database connection failed.');
    } elseif ($_POST['action'] === 'save_stripe') {
        list($ok, $text) = billing_stripe_save_settings($stripeDb, $pfx, $_POST, $stripeWebhookUrl);
        if ($ok) {
            list($ok2, $text2) = billing_stripe_check_account($stripeDb, $pfx);
            $text .= ' ' . $text2;
        }
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } elseif ($_POST['action'] === 'register_stripe_webhook') {
        list($ok, $text) = billing_stripe_register_webhook($stripeDb, $pfx, $stripeWebhookUrl);
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } elseif ($_POST['action'] === 'save_policies') {
        list($ok, $text) = policy_store_save($stripeDb, $pfx, $_POST);
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } elseif ($_POST['action'] === 'save_protection') {
        list($ok, $text) = billing_abuse_save($stripeDb, $pfx, $_POST);
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } elseif ($_POST['action'] === 'save_user_limit') {
        list($ok, $text) = billing_abuse_set_user_limit($stripeDb, $pfx, trim((string)($_POST['limit_login'] ?? '')), (int)($_POST['limit_servers'] ?? 0));
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } elseif ($_POST['action'] === 'save_automation') {
        list($ok, $text) = billing_automation_save($stripeDb, $pfx, ($_POST['automation_enabled'] ?? '') === '1');
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } elseif ($_POST['action'] === 'save_schedule') {
        list($ok, $text) = billing_schedule_save($stripeDb, $pfx, $_POST);
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    } else {
        list($ok, $text) = billing_stripe_check_account($stripeDb, $pfx);
        $stripeMsg = array($ok ? 'success' : 'error', $text);
    }
}
$stripeView = $stripeDb ? billing_stripe_config($stripeDb, (string)($table_prefix ?? '')) : array('configured' => false, 'mode' => 'test', 'publishable_key' => '', 'secret_key' => '', 'webhook_secret' => '', 'automatic_tax' => false, 'checkout_ui' => 'hosted', 'problem' => 'Database connection failed.');
$scheduleView = $stripeDb ? billing_schedule_settings($stripeDb, (string)($table_prefix ?? '')) : array('invoice_days' => 7, 'autopay_days' => 3, 'delete_days' => 7);
$automationOn = $stripeDb ? billing_automation_enabled($stripeDb, (string)($table_prefix ?? '')) : false;
$policyView = $stripeDb ? policy_store_settings($stripeDb, (string)($table_prefix ?? '')) : policy_defaults();

// ---------------------------------------------------------------------------
// POST: Save interactive form
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_form') {
    $token = $_POST['csrf'] ?? '';
    if (!hash_equals($csrf, (string)$token)) {
        $status     = 'Invalid CSRF token.';
        $statusType = 'error';
    } else {
        // Collect and validate form values
        $formVals = [
            'SITE_BACKGROUND'             => trim($_POST['SITE_BACKGROUND']             ?? 'images/dark.jpg'),
            'SITE_DATA_DIR'               => trim($_POST['SITE_DATA_DIR']               ?? ''),
            'SITE_BASE_URL'               => trim($_POST['SITE_BASE_URL']               ?? ''),
            'paypal_mode'                 => (strtolower(trim($_POST['paypal_mode'] ?? 'sandbox')) === 'live') ? 'live' : 'sandbox',
            'paypal_sandbox_client_id'    => trim($_POST['paypal_sandbox_client_id']    ?? ''),
            'paypal_live_client_id'       => trim($_POST['paypal_live_client_id']       ?? ''),
            'paypal_sandbox_webhook_id'   => trim($_POST['paypal_sandbox_webhook_id']   ?? ''),
            'paypal_live_webhook_id'      => trim($_POST['paypal_live_webhook_id']      ?? ''),
            'paypal_webhook_path'         => trim($_POST['paypal_webhook_path']         ?? '/paypal/webhook.php'),
        ];

        // Client secrets: only update if a non-blank value was submitted (never erase existing).
        $sbSecPost = trim($_POST['paypal_sandbox_client_secret'] ?? '');
        $formVals['paypal_sandbox_client_secret'] = '';

        $lvSecPost = trim($_POST['paypal_live_client_secret'] ?? '');
        $formVals['paypal_live_client_secret'] = '';

        // Validate
        $validationError = '';
        if ($validationError) {
            $status     = $validationError;
            $statusType = 'error';
        } else {
            // The visible form submits mode-specific names; persist the active mode
            // credentials in the panel database as part of this same save request.
            $paypalMode = $formVals['paypal_mode'];
            $paypalId = $paypalMode === 'live' ? $formVals['paypal_live_client_id'] : $formVals['paypal_sandbox_client_id'];
            $paypalWebhook = $paypalMode === 'live' ? $formVals['paypal_live_webhook_id'] : $formVals['paypal_sandbox_webhook_id'];
            $paypalSecret = $paypalMode === 'live' ? $lvSecPost : $sbSecPost;
            $paypalKey = billing_paypal_read_key();
            if ($paypalSecret !== '' && $paypalKey === '') {
                $status = 'Save failed: encryption key not available.';
                $statusType = 'error';
            } else {
                global $db_host, $db_user, $db_pass, $db_name, $db_port, $table_prefix;
                $paypalDbLink = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : 0);
                if (!$paypalDbLink) {
                    $status = 'Save failed: database connection unavailable.';
                    $statusType = 'error';
                } else {
                    try {
                        $encryptedSecret = $paypalSecret !== ''
                            ? billing_paypal_encrypt_secret($paypalSecret, $paypalKey)
                            : (string)($paypalDb['paypal_client_secret_enc'] ?? '');
                        $esc = static fn(string $value): string => mysqli_real_escape_string($paypalDbLink, $value);
                        $globalResult = mysqli_query($paypalDbLink, "SELECT config_id FROM `{$table_prefix}billing_config` WHERE game_key='__global__' ORDER BY config_id ASC LIMIT 1");
                        $globalRow = $globalResult ? mysqli_fetch_assoc($globalResult) : null;
                        if ($globalRow) {
                            $sql = "UPDATE `{$table_prefix}billing_config` SET paypal_mode='" . $esc($paypalMode) . "', paypal_client_id='" . $esc($paypalId) . "', paypal_client_secret_enc='" . $esc($encryptedSecret) . "', paypal_webhook_id='" . $esc($paypalWebhook) . "' WHERE config_id=" . (int)$globalRow['config_id'];
                        } else {
                            $sql = "INSERT INTO `{$table_prefix}billing_config` (game_key, paypal_mode, paypal_client_id, paypal_client_secret_enc, paypal_webhook_id) VALUES ('__global__','" . $esc($paypalMode) . "','" . $esc($paypalId) . "','" . $esc($encryptedSecret) . "','" . $esc($paypalWebhook) . "')";
                        }
                        if (!mysqli_query($paypalDbLink, $sql)) {
                            throw new RuntimeException('database write failed.');
                        }
                        $paypalDb = billing_paypal_config($paypalDbLink, (string)$table_prefix);
                        $cfgVals['paypal_mode'] = $paypalMode;
                        if ($paypalMode === 'live') {
                            $cfgVals['paypal_live_client_id'] = $paypalDb['paypal_client_id'] ?? '';
                            $cfgVals['paypal_live_client_secret'] = $paypalDb['paypal_client_secret'] ?? '';
                            $cfgVals['paypal_live_webhook_id'] = $paypalDb['paypal_webhook_id'] ?? '';
                        } else {
                            $cfgVals['paypal_sandbox_client_id'] = $paypalDb['paypal_client_id'] ?? '';
                            $cfgVals['paypal_sandbox_client_secret'] = $paypalDb['paypal_client_secret'] ?? '';
                            $cfgVals['paypal_sandbox_webhook_id'] = $paypalDb['paypal_webhook_id'] ?? '';
                        }
                        billing_payment_method_set($paypalDbLink, (string)$table_prefix, 'paypal', !empty($_POST['paypal_enabled']));
                        $status = 'PayPal settings saved.';
                        $statusType = 'success';
                    } catch (Throwable $e) {
                        $status = 'Save failed: ' . $e->getMessage();
                        $statusType = 'error';
                    }
                    mysqli_close($paypalDbLink);
                }
            }
        }
    }
}

?>
<?php if (!billing_is_panel_context()): ?><!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <title>Admin — Edit Config</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="css/header.css">
  <style>
    .cfg-section { background:transparent; border:1px solid rgba(128,128,128,0.4); border-radius:6px; padding:20px 24px; margin-bottom:28px; }
    .cfg-section h2 { margin-top:0; color:inherit; border-bottom:2px solid rgba(128,128,128,0.4); padding-bottom:8px; }
    .field-group { margin-bottom:18px; }
    .field-group label { display:block; font-weight:600; color:inherit; margin-bottom:4px; }
    .field-help { font-size:0.9em; color:inherit; opacity:0.8; margin-bottom:6px; }
    .field-group input[type=text],
    .field-group input[type=password],
    .field-group input[type=number],
    .field-group select { width:100%; max-width:520px; padding:8px 10px; border:1px solid #ccc;
                           border-radius:4px; font-size:1em; box-sizing:border-box; }
    .field-group .pw-wrap { display:flex; gap:6px; align-items:center; max-width:520px; }
    .field-group .pw-wrap input { flex:1; }
    .btn-show { padding:8px 14px; font-size:0.9em; border:1px solid #aaa; border-radius:4px;
                background:#f5f5f5; color:#222; cursor:pointer; white-space:nowrap; }
    .status-box { padding:12px 16px; border-radius:4px; margin-bottom:18px; font-weight:600; }
    .status-success { background:#d4edda; color:#155724; border:1px solid #c3e6cb; }
    .status-error   { background:#f8d7da; color:#8b1e2d; border:1px solid #b21f35; }
    .status-info    { background:#d1ecf1; color:#0c5460; border:1px solid #bee5eb; }
    .panel-badge { background:#e8f4fd; border:1px solid #9ec8f0; color:#1a5276; padding:10px 14px;
                   border-radius:4px; margin-bottom:18px; font-size:0.9em; }
    .readonly-field { background:rgba(128,128,128,0.15); color:inherit; cursor:not-allowed; }
    .warn-box { background:#fff3cd; border:1px solid #ffc107; color:#856404; padding:10px 14px;
                border-radius:4px; margin-bottom:14px; font-size:0.9em; }
    .save-row { margin:14px 0; }
    .save-row button { padding:10px 24px; font-size:1em; font-weight:600; }
  </style>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php endif; ?>
<div class="container-wide panel">
  <?php
  $cfgViews = array('config' => 'Payment gateways', 'config_schedule' => 'Billing schedule',
                    'config_refunds' => 'Refund policies', 'config_protection' => 'Order protection',
                    'config_diagnostics' => 'Diagnostics');
  $cfgView = (string)($_GET['s'] ?? 'config');
  if (!isset($cfgViews[$cfgView])) {
      $cfgView = 'config';
  }
  ?>
  <h1><?php echo h($cfgViews[$cfgView]); ?></h1>

  <?php if ($status): ?>
  <div class="status-box status-<?php echo h($statusType); ?> <?php echo $statusType === 'success' ? 'success' : ($statusType === 'error' ? 'failure' : ''); ?>" style="margin-bottom:12px;"><?php echo h($status); ?></div>
  <?php endif; ?>

  <?php if (!empty($billing_config_warning)): ?>
  <div class="warn-box">⚠️ <?php echo h($billing_config_warning); ?></div>
  <?php endif; ?>

  <?php if ($stripeMsg): ?>
    <div class="<?php echo $stripeMsg[0] === 'success' ? 'success' : 'failure'; ?>" style="margin-bottom:12px;"><?php echo h($stripeMsg[1]); ?></div>
  <?php endif; ?>

  <?php if ($cfgView === 'config'): ?>
  <div class="cfg-section" style="margin-bottom:18px;">
    <form method="post" action="home.php?m=billing&amp;p=billing&amp;s=config">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_automation">
      <input type="hidden" name="automation_enabled" value="<?php echo $automationOn ? '0' : '1'; ?>">
      <h2 style="margin-top:0;">Automatic billing: <?php echo $automationOn ? '<span style="color:#3c3;">On</span>' : '<span style="color:#e55;">Off</span>'; ?></h2>
      <p class="field-help">When on, the daily billing job creates renewal invoices, charges auto-renew payments,
        suspends servers that are not paid by the due date and deletes them after the grace period
        (see Billing schedule). When off, it changes nothing. Leave it off until the store is live.</p>
      <button type="submit"<?php if (!$automationOn) echo ' onclick="return confirm(\'Turn on automatic billing? Unpaid servers will be suspended and later deleted.\');"'; ?>><?php echo $automationOn ? 'Turn automatic billing off' : 'Turn automatic billing on'; ?></button>
    </form>
  </div>
  <!-- ===================================================================
       SECTION A: Interactive form
  ==================================================================== -->
  <div class="cfg-section">
    <form method="post" action="home.php?m=billing&amp;p=billing&amp;s=config">
      <input type="hidden" name="csrf"   value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_form">



      <!-- Site Background -->
      <div class="field-group">
        <label for="cfg_bg">Site Background Image</label>
        <div class="field-help">
          Path to background image relative to the billing site root (e.g. <code>images/dark.jpg</code>).
        </div>
        <input type="text" id="cfg_bg" name="SITE_BACKGROUND"
               value="<?php echo h((string)$cfgVals['SITE_BACKGROUND']); ?>"
               placeholder="images/dark.jpg">
      </div>

      <!-- Data Directory -->
      <div class="field-group">
        <label for="cfg_datadir">Site Data Directory</label>
        <div class="field-help">
          Absolute path where payment webhook JSON files are stored.
          Leave empty to use the default: <code>modules/billing/data/</code>.
        </div>
        <input type="text" id="cfg_datadir" name="SITE_DATA_DIR"
               value="<?php echo h((string)$cfgVals['SITE_DATA_DIR']); ?>"
               placeholder="(default: billing/data/)">
      </div>

      <hr style="border:none;border-top:1px solid rgba(128,128,128,0.4);margin:24px 0;">
      <h3 style="margin-top:0;color:inherit;">PayPal Configuration</h3>
      <p><label><input type="checkbox" name="paypal_enabled" value="1"<?php echo billing_payment_method_enabled($stripeDb, (string)($table_prefix ?? ''), 'paypal') ? ' checked' : ''; ?>>
        <strong>Enabled</strong> &mdash; offer PayPal as a payment option at checkout</label></p>

      <?php
      $isSandboxMode = ($cfgVals['paypal_mode'] ?? 'sandbox') !== 'live';
      $modeLabel     = $isSandboxMode ? '🟡 Sandbox (test mode)' : '🟢 Live (real payments)';
      $modeBadgeClass = $isSandboxMode ? 'status-info' : 'status-success';
      ?>
      <div class="status-box <?php echo h($modeBadgeClass); ?>" style="margin-bottom:14px;font-size:0.95em;">
        Currently active PayPal mode: <strong><?php echo h($modeLabel); ?></strong>
      </div>

      <!-- PayPal Mode -->
      <div class="field-group">
        <label for="cfg_mode">PayPal Mode</label>
        <div class="field-help">
          <strong>Sandbox</strong> uses test credentials and the PayPal sandbox API — safe for development.
          <strong>Live</strong> processes real payments. Switch only after configuring live credentials.
        </div>
        <select id="cfg_mode" name="paypal_mode">
          <option value="sandbox" <?php echo $isSandboxMode ? 'selected' : ''; ?>>Sandbox (test mode)</option>
          <option value="live"    <?php echo !$isSandboxMode ? 'selected' : ''; ?>>Live (real payments)</option>
        </select>
      </div>

      <!-- Sandbox credentials -->
      <h4 style="color:inherit;margin:20px 0 8px;">Sandbox Credentials</h4>
      <div class="field-group">
        <label for="cfg_sb_id">Sandbox Client ID</label>
        <div class="field-help">Found in PayPal Developer Dashboard → sandbox app. Safe to expose in browser JS.</div>
        <input type="text" id="cfg_sb_id" name="paypal_sandbox_client_id"
               value="<?php echo h((string)$cfgVals['paypal_sandbox_client_id']); ?>"
               placeholder="AfvY_... or sandbox client ID">
      </div>
      <div class="field-group">
        <label for="cfg_sb_sec">Sandbox Client Secret</label>
        <div class="field-help"><strong>Server-side only</strong> — never sent to the browser. Leave blank to keep existing value.</div>
        <input type="password" id="cfg_sb_sec" name="paypal_sandbox_client_secret"
                 placeholder="<?php echo $cfgVals['paypal_sandbox_client_secret'] !== '' ? '(set — leave blank to keep)' : '(not set)'; ?>"
                 autocomplete="new-password">
      </div>
      <div class="field-group">
        <label for="cfg_sb_wh">Sandbox Webhook ID</label>
        <div class="field-help">
          Webhook ID from your PayPal sandbox app (for signature verification).
          Leave empty to skip verification in sandbox mode (OK for initial setup).
        </div>
        <input type="text" id="cfg_sb_wh" name="paypal_sandbox_webhook_id"
               value="<?php echo h((string)$cfgVals['paypal_sandbox_webhook_id']); ?>"
               placeholder="Sandbox Webhook ID">
      </div>

      <!-- Live credentials -->
      <h4 style="color:inherit;margin:20px 0 8px;">Live Credentials</h4>
      <div class="field-group">
        <label for="cfg_lv_id">Live Client ID</label>
        <div class="field-help">From your PayPal live app. Leave blank until ready for production.</div>
        <input type="text" id="cfg_lv_id" name="paypal_live_client_id"
               value="<?php echo h((string)$cfgVals['paypal_live_client_id']); ?>"
               placeholder="Live Client ID">
      </div>
      <div class="field-group">
        <label for="cfg_lv_sec">Live Client Secret</label>
        <div class="field-help"><strong>Server-side only.</strong> Leave blank to keep existing value.</div>
        <input type="password" id="cfg_lv_sec" name="paypal_live_client_secret"
                 placeholder="<?php echo $cfgVals['paypal_live_client_secret'] !== '' ? '(set — leave blank to keep)' : '(not set)'; ?>"
                 autocomplete="new-password">
      </div>
      <div class="field-group">
        <label for="cfg_lv_wh">Live Webhook ID</label>
        <div class="field-help">Webhook ID from your PayPal live app (for signature verification).</div>
        <input type="text" id="cfg_lv_wh" name="paypal_live_webhook_id"
               value="<?php echo h((string)$cfgVals['paypal_live_webhook_id']); ?>"
               placeholder="Live Webhook ID">
      </div>

      <!-- Webhook path + computed URL -->
      <h4 style="color:inherit;margin:20px 0 8px;">Webhook Endpoint</h4>
      <div class="field-help" style="margin-bottom:10px;">
        PayPal requires a <strong>full public HTTPS URL</strong> to deliver webhook events.
        Copy the computed URL below into your PayPal app's webhook configuration.
      </div>
      <div class="field-group">
        <label for="cfg_wh_path">Webhook Path</label>
        <div class="field-help">Path relative to the billing site root (must start with <code>/</code>). Default: <code>/paypal/webhook.php</code></div>
        <input type="text" id="cfg_wh_path" name="paypal_webhook_path"
               value="<?php echo h((string)$cfgVals['paypal_webhook_path']); ?>"
               placeholder="/paypal/webhook.php"
               oninput="updateWebhookUrl()">
      </div>
      <div class="field-group">
        <label>Computed Full Webhook URL <small style="font-weight:normal;opacity:0.8;">(read-only — paste this into PayPal)</small></label>
        <div class="field-help">
          This is the URL PayPal will POST webhook events to.
          It must be publicly accessible over HTTPS before enabling live mode.
        </div>
        <input type="text" id="computed_webhook_url"
               class="readonly-field"
               value="<?php echo h($computedWebhookUrl); ?>"
               readonly
               style="font-family:monospace;color:inherit;background:rgba(128,128,128,0.15);">
        <button type="button" id="copy_webhook_url_btn" class="btn-show" style="margin-top:4px;"
                onclick="var u=document.getElementById('computed_webhook_url');if(u){navigator.clipboard.writeText(u.value).then(function(){var b=document.getElementById('copy_webhook_url_btn');b.textContent='Copied!';setTimeout(function(){b.textContent='Copy';},2000);});}">Copy</button>
      </div>
      <script>
        function updateWebhookUrl() {
          var path = document.getElementById('cfg_wh_path');
          var out  = document.getElementById('computed_webhook_url');
          if (!path || !out) return;
          var b = <?php echo json_encode(rtrim((string)$cfgVals['SITE_BASE_URL'], '/')); ?>;
          var p = path.value.replace(/^([^\/])/, '/$1');
          out.value = b + p;
        }
        document.addEventListener('DOMContentLoaded', function() {
          updateWebhookUrl();
        });
      </script>

      <div class="save-row">
        <button type="submit">💾 Save Settings</button>
      </div>
    </form>
  </div>

  <!-- ===================================================================
       SECTION B: PayPal Diagnostics
  ==================================================================== -->
  <?php endif; ?>
  <?php
  // Gather diagnostics data
  $diag_mode         = $cfgVals['paypal_mode'] ?? 'sandbox';
  $diag_is_sandbox   = $diag_mode !== 'live';
  $diag_sb_id_set    = ($cfgVals['paypal_sandbox_client_id']     ?? '') !== '';
  $diag_sb_sec_set   = ($cfgVals['paypal_sandbox_client_secret'] ?? '') !== '';
  $diag_sb_wh_set    = ($cfgVals['paypal_sandbox_webhook_id']    ?? '') !== '';
  $diag_lv_id_set    = ($cfgVals['paypal_live_client_id']        ?? '') !== '';
  $diag_lv_sec_set   = ($cfgVals['paypal_live_client_secret']    ?? '') !== '';
  $diag_lv_wh_set    = ($cfgVals['paypal_live_webhook_id']       ?? '') !== '';
  $diag_wh_path      = '/' . ltrim((string)($cfgVals['paypal_webhook_path'] ?? '/paypal/webhook.php'), '/');
  $diag_wh_full_url  = $computedWebhookUrl;
  $diag_wh_file      = rtrim(__DIR__, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($diag_wh_path, '/');
  $diag_wh_exists    = file_exists($diag_wh_file);

  // Active mode credential check
  $diag_active_id_set  = $diag_is_sandbox ? $diag_sb_id_set  : $diag_lv_id_set;
  $diag_active_sec_set = $diag_is_sandbox ? $diag_sb_sec_set : $diag_lv_sec_set;
  $diag_active_wh_set  = $diag_is_sandbox ? $diag_sb_wh_set  : $diag_lv_wh_set;

  function diag_badge(bool $ok, string $yes = 'Yes', string $no = 'No'): string {
      $cls   = $ok ? 'background:#d4edda;color:#155724;border:1px solid #c3e6cb;' : 'background:#f8d7da;color:#8b1e2d;border:1px solid #b21f35;';
      $label = $ok ? $yes : $no;
      return '<span style="' . $cls . 'padding:2px 8px;border-radius:3px;font-size:0.85em;font-weight:600;display:inline-block;word-break:break-word;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
  }

  // Last webhook events + recent PayPal errors
  $diag_recent_events = [];
  $diag_recent_errors = [];
  $diag_errors_warning = '';
  try {
      $port_int = intval($db_port ?? 3306) ?: 3306;
      $diag_db  = @mysqli_connect($db_host ?? 'localhost', $db_user ?? '', $db_pass ?? '', $db_name ?? '', $port_int);
      if ($diag_db) {
          $pfx_diag = $table_prefix ?? '';
          mysqli_set_charset($diag_db, 'utf8mb4');

          $res = @mysqli_query($diag_db, "SELECT paypal_event_id, event_type, processing_status, created_at FROM `{$pfx_diag}billing_paypal_webhook_events` ORDER BY id DESC LIMIT 5");
          if ($res) {
              while ($row = mysqli_fetch_assoc($res)) {
                  $diag_recent_events[] = $row;
              }
          }

          // Recent PayPal errors — use BillingRepository for safe table creation
          require_once __DIR__ . '/classes/BillingRepository.php';
          $diag_repo = new BillingRepository($diag_db, $pfx_diag);
          if ($diag_repo->ensureBillingPaypalErrorsTable()) {
              $diag_recent_errors = $diag_repo->getRecentPaypalErrors(10);
          } else {
              $diag_errors_warning = 'Could not create billing_paypal_errors table. Check DB permissions.';
          }

          mysqli_close($diag_db);
      }
  } catch (Throwable $e) {
      $diag_errors_warning = 'Diagnostics DB query failed: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
  }
  ?>
  <style>
    .diag-grid { display:grid; grid-template-columns:1fr; gap:8px; font-size:1em; }
    @media (min-width:600px) { .diag-grid { grid-template-columns:280px 1fr; } }
    .diag-row { display:contents; }
    .diag-label { color:inherit; opacity:0.85; font-weight:600; padding:6px 0; border-bottom:1px solid rgba(128,128,128,0.3); word-break:break-word; }
    .diag-value { padding:6px 0; border-bottom:1px solid rgba(128,128,128,0.3); word-break:break-all; }
    .diag-sub { font-size:0.9em; color:inherit; opacity:0.75; margin-top:4px; }
    .diag-sep { grid-column:1/-1; border-top:2px solid rgba(128,128,128,0.4); margin:6px 0 2px; }
    .recent-errors-table { width:100%; border-collapse:collapse; font-size:0.95em; overflow-x:auto; display:block; }
    .recent-errors-table th { background:rgba(128,128,128,0.2); padding:6px 8px; text-align:left; border-bottom:2px solid rgba(128,128,128,0.4); white-space:nowrap; }
    .recent-errors-table td { padding:5px 8px; border-bottom:1px solid rgba(128,128,128,0.3); word-break:break-word; }
  </style>
  <div class="cfg-section">
    <?php if ($cfgView === 'config_schedule'): ?>
    <h2>Billing schedule</h2>
    <p>Used by the daily billing job. A server that is still unpaid on its due date is suspended and its auto-renew is turned off; automatic charges never happen on or after the due date.</p>
    <form method="post" style="margin-bottom:26px;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_schedule">
      <p><label>Create the renewal invoice <input type="number" name="invoice_days_before" min="1" max="60" value="<?php echo (int)$scheduleView['invoice_days']; ?>" style="width:70px;"> days before the due date</label></p>
      <p><label>Charge auto-renew payments from <input type="number" name="autopay_days_before" min="1" max="60" value="<?php echo (int)$scheduleView['autopay_days']; ?>" style="width:70px;"> days before the due date (then once a day until paid)</label></p>
      <p><label>Delete a suspended server <input type="number" name="delete_after_expired_days" min="0" max="365" value="<?php echo (int)$scheduleView['delete_days']; ?>" style="width:70px;"> days after the due date</label></p>
      <button type="submit">Save schedule</button>
    </form>

    <?php endif; ?>
    <?php if ($cfgView === 'config_protection'):
      $pfx = (string)($table_prefix ?? '');
      $ap = function (string $k) use ($stripeDb, $pfx): string { return $stripeDb ? billing_abuse_setting($stripeDb, $pfx, $k) : (billing_abuse_defaults()[$k] ?? ''); };
      $turnstileOn = $ap('billing_turnstile_site_key') !== '' && $ap('billing_turnstile_secret_key') !== '';
    ?>
    <h2>Order limits</h2>
    <p>Stops one person or bot from filling the machines with servers. Renewals of servers a customer already runs are never limited.</p>
    <form method="post" style="margin-bottom:26px;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_protection">
      <p><label>A new account (no paid game server yet) may own up to <input type="number" name="billing_limit_servers_new" min="1" max="100" value="<?php echo (int)$ap('billing_limit_servers_new'); ?>" style="width:70px;"> servers</label></p>
      <p><label>Once it has owned a game server for <input type="number" name="billing_limit_established_hours" min="0" max="8760" value="<?php echo (int)$ap('billing_limit_established_hours'); ?>" style="width:70px;"> hours, up to <input type="number" name="billing_limit_servers_established" min="1" max="500" value="<?php echo (int)$ap('billing_limit_servers_established'); ?>" style="width:70px;"> servers</label></p>
      <p><label>Once it has owned a game server for <input type="number" name="billing_vip_days" min="1" max="3650" value="<?php echo (int)$ap('billing_vip_days'); ?>" style="width:70px;"> days it becomes a VIP with no limit</label><br>
        <small>Counted from the first paid game server order. Admins and VIPs are never limited. An admin can also set or remove VIP in User admin.</small></p>
      <p><label>Unpaid new servers allowed in a cart at once <input type="number" name="billing_limit_unpaid" min="1" max="50" value="<?php echo (int)$ap('billing_limit_unpaid'); ?>" style="width:70px;"></label></p>
      <p><label><input type="checkbox" name="billing_email_verification" value="1" <?php echo $ap('billing_email_verification') === '1' ? 'checked' : ''; ?>> New accounts must confirm their email before ordering</label><br>
        <small>Turn this on only when outgoing mail works, or new customers will never get their link.</small></p>
      <h3>Cloudflare Turnstile (bot check)</h3>
      <p><small>Status: <?php echo $turnstileOn ? 'on (sign-up, sign-in and password reset)' : 'off'; ?>. Create a free widget at dash.cloudflare.com &gt; Turnstile for your storefront domain and paste its keys. The site does not need to be behind Cloudflare.</small></p>
      <p><label>Site key <input type="text" name="billing_turnstile_site_key" value="<?php echo h($ap('billing_turnstile_site_key')); ?>" style="width:340px;"></label></p>
      <p><label>Secret key <input type="password" name="billing_turnstile_secret_key" value="" placeholder="<?php echo $ap('billing_turnstile_secret_key') !== '' ? 'saved (leave empty to keep)' : ''; ?>" style="width:340px;" autocomplete="off"></label></p>
      <p><label><input type="checkbox" name="billing_turnstile_clear" value="1"> Remove both keys (turn Turnstile off)</label></p>
      <button type="submit">Save order protection</button>
    </form>
    <h2>Per-account limit</h2>
    <p>Give a trusted customer more servers (or fewer). Set 0 to go back to the normal limits.</p>
    <form method="post" style="margin-bottom:16px;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_user_limit">
      <label>Username <input type="text" name="limit_login" required style="width:200px;"></label>
      <label>Servers <input type="number" name="limit_servers" min="0" max="1000" value="0" style="width:80px;"></label>
      <button type="submit">Set limit</button>
    </form>
    <?php $limits = $stripeDb ? billing_abuse_user_limits($stripeDb, $pfx) : array(); if ($limits): ?>
    <table class="recent-errors-table"><tr><th>Account</th><th>Server limit</th></tr>
      <?php foreach ($limits as $row): ?><tr><td><?php echo h((string)$row['users_login']); ?></td><td><?php echo (int)$row['billing_server_limit']; ?></td></tr><?php endforeach; ?>
    </table>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($cfgView === 'config_refunds'): ?>
    <h2>Refund and performance policies</h2>
    <p>The storefront text about refunds and uptime is written from these settings, and each new order keeps a copy of them (what the customer agreed to). Changing a preset never changes an existing order.</p>
    <form method="post" style="margin-bottom:26px;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_policies">
      <p><label>Refund policy
        <select name="refund_preset">
          <?php foreach (policy_refund_presets() as $presetKey => $preset): ?>
            <option value="<?php echo h($presetKey); ?>"<?php echo $policyView['refund_preset'] === $presetKey ? ' selected' : ''; ?>><?php echo h($preset['label']); ?></option>
          <?php endforeach; ?>
        </select></label></p>
      <p><label>Prorated refund: full refund in the first <input type="number" name="refund_full_days" min="0" max="365" value="<?php echo (int)$policyView['refund_full_days']; ?>" style="width:70px;"> days, then the unused part of the term (30 is how cancellation worked before)</label></p>
      <p><label><input type="checkbox" name="refund_auto" value="1"<?php echo !empty($policyView['refund_auto']) ? ' checked' : ''; ?>>
        Pay refunds automatically when the preset gives an amount and the payment was made with PayPal. Everything else, and every refund while this is off, waits for an administrator under Cancellations.</label></p>
      <p><label>Performance policy
        <select name="performance_preset">
          <?php foreach (policy_performance_presets() as $presetKey => $presetLabel): ?>
            <option value="<?php echo h($presetKey); ?>"<?php echo $policyView['performance_preset'] === $presetKey ? ' selected' : ''; ?>><?php echo h($presetLabel); ?></option>
          <?php endforeach; ?>
        </select></label></p>
      <p><label>Target: the machine is available at least <input type="number" name="performance_target_pct" min="50" max="99.99" step="0.01" value="<?php echo h($policyView['performance_target_pct']); ?>" style="width:80px;"> % of a day. Below it, the measured downtime is added to the service time (never money). Needs the status history poller; a day without enough samples goes to an administrator.</label></p>
      <button type="submit">Save policies</button>
    </form>

    <?php endif; ?>
    <?php if ($cfgView === 'config'): ?>
    <h2>Stripe (card payments)</h2>
    <p>Create a Stripe account, add your business details there, then paste your two API keys here (Stripe dashboard &rarr; Developers &rarr; API keys). Saving the secret key connects this site to Stripe and sets up payment notifications automatically.</p>
    <table style="margin-bottom:14px;">
      <tr><td style="padding-right:16px;"><strong>Status</strong></td><td><?php echo !empty($stripeView['configured']) ? 'Ready (' . h($stripeView['mode']) . ' mode)' : 'Not set up'; ?><?php echo $stripeView['problem'] !== '' ? ' &mdash; ' . h($stripeView['problem']) : ''; ?></td></tr>
      <tr><td><strong>Payment notifications</strong></td><td><?php echo $stripeView['webhook_secret'] !== '' ? 'connected' : 'not connected yet (save the secret key, or press "Connect notifications again")'; ?></td></tr>
      <tr><td><strong>Notification address</strong></td><td><code><?php echo h($stripeWebhookUrl); ?></code></td></tr>
    </table>
    <form method="post" style="margin-bottom:12px;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="save_stripe">
      <p><label><input type="checkbox" name="stripe_enabled" value="1"<?php echo !empty($stripeView['enabled']) ? ' checked' : ''; ?>>
        <strong>Enabled</strong> &mdash; offer card payments (Stripe) as a payment option at checkout</label></p>
      <p><label>Publishable key<br><input type="text" name="stripe_publishable_key" size="70" value="<?php echo h($stripeView['publishable_key']); ?>" placeholder="pk_live_... or pk_test_..."></label></p>
      <p><label>Secret key<br><input type="password" name="stripe_secret_key" size="70" autocomplete="off" placeholder="<?php echo $stripeView['secret_key'] !== '' ? 'saved &mdash; leave blank to keep' : 'sk_live_... or sk_test_...'; ?>"></label></p>
      <p><label>Card payment page
        <select name="stripe_checkout_ui">
          <option value="hosted"<?php echo ($stripeView['checkout_ui'] ?? 'hosted') !== 'form' ? ' selected' : ''; ?>>Stripe's payment page (customer goes to Stripe and comes back)</option>
          <option value="form"<?php echo ($stripeView['checkout_ui'] ?? '') === 'form' ? ' selected' : ''; ?>>Card form on our cart page</option>
        </select></label></p>
      <p><label><input type="checkbox" name="stripe_automatic_tax" value="1"<?php echo !empty($stripeView['automatic_tax']) ? ' checked' : ''; ?>>
        Charge sales tax with Stripe Tax (set up your tax registrations in the Stripe dashboard first)</label></p>
      <p style="opacity:0.8;">Test keys (pk_test_ / sk_test_) take only test cards such as 4242 4242 4242 4242; switch to live keys when you are ready to take real payments.</p>
      <button type="submit">Save Stripe settings</button>
    </form>
    <form method="post" style="display:inline-block;margin:0 8px 26px 0;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="check_stripe">
      <button type="submit" class="btn-show">Check Stripe connection</button>
    </form>
    <form method="post" style="display:inline-block;margin:0 0 26px 0;">
      <input type="hidden" name="csrf" value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="register_stripe_webhook">
      <button type="submit" class="btn-show">Connect notifications again</button>
    </form>

    <?php endif; ?>
    <?php if ($cfgView === 'config_diagnostics'): ?>
    <h2>PayPal Diagnostics</h2>

    <!-- Self-check button -->
    <form method="post" style="margin-bottom:16px;">
      <input type="hidden" name="csrf"   value="<?php echo h($csrf); ?>">
      <input type="hidden" name="action" value="self_check">
      <button type="submit" class="btn-show" style="padding:9px 18px;font-size:0.95em;">🔍 Run Billing Self-Check</button>
    </form>
    <?php
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'self_check') {
        $token = $_POST['csrf'] ?? '';
        if (hash_equals($csrf, (string)$token)):
    ?>
    <div class="status-box status-info" style="font-size:0.9em;">
      <strong>Self-Check Results:</strong><br>
      &bull; Mode: <strong><?php echo h($diag_mode ?: '(unknown)'); ?></strong><br>
      &bull; Active Client ID: <?php echo $diag_active_id_set  ? '✅ configured' : '❌ missing'; ?><br>
      &bull; Active Client Secret: <?php echo $diag_active_sec_set ? '✅ configured' : '❌ missing'; ?><br>
      &bull; Active Webhook ID: <?php echo $diag_active_wh_set  ? '✅ configured' : '⚠️ missing (signature verification skipped)'; ?><br>
      &bull; Webhook file: <?php echo $diag_wh_exists ? '✅ exists' : '❌ not found'; ?> — <code style="word-break:break-all"><?php echo h($diag_wh_file); ?></code><br>
      &bull; Logs directory: <?php $logDir = __DIR__ . '/logs'; echo (is_dir($logDir) && is_writable($logDir)) ? '✅ writable' : '⚠️ ' . (is_dir($logDir) ? 'not writable' : 'missing'); ?><br>
      &bull; Data directory: <?php echo (is_dir($SITE_DATA_DIR ?? '') && is_writable($SITE_DATA_DIR ?? '')) ? '✅ writable' : '⚠️ check path'; ?><br>
    </div>
    <?php endif; } ?>

    <div class="diag-grid">
      <div class="diag-row">
        <div class="diag-label">Current mode</div>
        <div class="diag-value">
          <strong><?php echo h($diag_mode !== '' ? $diag_mode : '(not set)'); ?></strong>
          <?php if ($diag_mode === 'sandbox'): ?>
            <span style="background:#fff3cd;color:#856404;border:1px solid #ffc107;padding:1px 7px;border-radius:3px;font-size:0.8em;margin-left:6px;">test</span>
          <?php elseif ($diag_mode === 'live'): ?>
            <span style="background:#d4edda;color:#155724;border:1px solid #c3e6cb;padding:1px 7px;border-radius:3px;font-size:0.8em;margin-left:6px;">live</span>
          <?php endif; ?>
        </div>
      </div>

      <div class="diag-sep"></div>

      <div class="diag-row">
        <div class="diag-label">Active Client ID</div>
        <div class="diag-value"><?php echo diag_badge($diag_active_id_set); ?></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Active Client Secret</div>
        <div class="diag-value"><?php echo diag_badge($diag_active_sec_set); ?></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Active Webhook ID</div>
        <div class="diag-value"><?php echo diag_badge($diag_active_wh_set, 'Yes', 'No — signature verification skipped'); ?></div>
      </div>

      <div class="diag-sep"></div>

      <div class="diag-row">
        <div class="diag-label">Sandbox Client ID</div>
        <div class="diag-value"><?php echo diag_badge($diag_sb_id_set); ?></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Sandbox Client Secret</div>
        <div class="diag-value"><?php echo diag_badge($diag_sb_sec_set); ?></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Sandbox Webhook ID</div>
        <div class="diag-value"><?php echo diag_badge($diag_sb_wh_set); ?></div>
      </div>

      <div class="diag-sep"></div>

      <div class="diag-row">
        <div class="diag-label">Live Client ID</div>
        <div class="diag-value"><?php echo diag_badge($diag_lv_id_set); ?></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Live Client Secret</div>
        <div class="diag-value"><?php echo diag_badge($diag_lv_sec_set); ?></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Live Webhook ID</div>
        <div class="diag-value"><?php echo diag_badge($diag_lv_wh_set); ?></div>
      </div>

      <div class="diag-sep"></div>

      <div class="diag-row">
        <div class="diag-label">Webhook path</div>
        <div class="diag-value"><code><?php echo h($diag_wh_path); ?></code></div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Full public webhook URL</div>
        <div class="diag-value">
          <code><?php echo h($diag_wh_full_url !== '' ? $diag_wh_full_url : '(Site Base URL not configured)'); ?></code>
        </div>
      </div>
      <div class="diag-row">
        <div class="diag-label">Webhook file on disk</div>
        <div class="diag-value">
          <?php echo diag_badge($diag_wh_exists, 'Found', 'Not found'); ?>
          <div class="diag-sub"><code><?php echo h($diag_wh_file); ?></code></div>
        </div>
      </div>
    </div>

    <?php if (!empty($diag_recent_events)): ?>
    <h4 style="margin-top:22px;color:inherit;">Recent Webhook Events</h4>
    <div style="overflow-x:auto;">
    <table class="recent-errors-table">
      <thead><tr>
        <th>PayPal Event ID</th>
        <th>Type</th>
        <th>Status</th>
        <th>Received</th>
      </tr></thead>
      <tbody>
      <?php foreach ($diag_recent_events as $ev): ?>
        <tr>
          <td><code><?php echo h($ev['paypal_event_id'] ?: '—'); ?></code></td>
          <td><?php echo h($ev['event_type']); ?></td>
          <td><?php echo diag_badge($ev['processing_status'] === 'processed', $ev['processing_status'], $ev['processing_status']); ?></td>
          <td><?php echo h($ev['created_at']); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php else: ?>
    <p style="opacity:0.8;font-size:0.95em;margin-top:12px;">No webhook events recorded yet. Events will appear here after PayPal delivers the first webhook to <code><?php echo h($diag_wh_full_url ?: $diag_wh_path); ?></code>.</p>
    <?php endif; ?>

    <h4 style="margin-top:22px;color:inherit;">Recent PayPal Errors</h4>
    <?php if ($diag_errors_warning): ?>
    <div class="warn-box"><?php echo h($diag_errors_warning); ?></div>
    <?php elseif (empty($diag_recent_errors)): ?>
    <p style="opacity:0.8;font-size:0.95em;">No PayPal errors logged yet.</p>
    <?php else: ?>
    <div style="overflow-x:auto;">
    <table class="recent-errors-table">
      <thead><tr>
        <th>Time</th><th>Context</th><th>Error Code</th><th>Message</th>
        <th>Debug ID</th><th>Order ID</th><th>User</th>
      </tr></thead>
      <tbody>
      <?php foreach ($diag_recent_errors as $er): ?>
        <tr>
          <td style="white-space:nowrap"><?php echo h($er['created_at']); ?></td>
          <td><?php echo h($er['context']); ?></td>
          <td><code><?php echo h($er['error_code']); ?></code></td>
          <td><?php echo h($er['message']); ?></td>
          <td><code><?php echo h($er['paypal_debug_id'] ?? '—'); ?></code></td>
          <td><code><?php echo h($er['order_id'] ?? '—'); ?></code></td>
          <td><?php echo h($er['user_id'] ?? '—'); ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

</div>
<?php if (!billing_is_panel_context()): ?><?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/storefront_host.php'; billing_require_storefront_host(); ?>
<?php require_once __DIR__ . '/includes/brand.php'; ?>
<?php
/**
 * Shopping Cart - Rebuilt from scratch for reliability
 * Displays unpaid invoices and provides PayPal checkout
 * Standalone billing module - uses only standard PHP mysqli
 */

// Start session with website session name
if (session_status() === PHP_SESSION_NONE) {
    session_name("gameserverpanel_web");
    session_start();
}

// Load configuration
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/coupon_helper.php');
require_once(__DIR__ . '/includes/policies.php');

function billing_cart_money_to_cents(float $amount): int
{
    return (int) round($amount * 100);
}

function billing_cart_cents_to_money(int $cents): float
{
    return $cents / 100;
}

// Variables from config.inc.php (helps IDEs understand scope)
/** @var string $db_host Database host */
/** @var string $db_user Database user */
/** @var string $db_pass Database password */
/** @var string $db_name Database name */
/** @var string $table_prefix Table prefix for database tables */
/** @var string $SITE_BASE_URL Site base URL */
/** @var string $SITE_DATA_DIR Data directory path */

// Check if user is logged in
$user_id = 0;
if (isset($_SESSION['website_user_id']) && !empty($_SESSION['website_user_id'])) {
    $user_id = intval($_SESSION['website_user_id']);
} elseif (isset($_SESSION['user_id']) && !empty($_SESSION['user_id'])) {
    $user_id = intval($_SESSION['user_id']);
}

// Redirect to login if not authenticated
if ($user_id <= 0) {
    $return_to = urlencode($_SERVER['REQUEST_URI'] ?? billing_url('cart.php'));
    header('Location: ' . billing_url('login.php') . '?return_to=' . $return_to);
    exit;
}

// Connect to database (non-fatal)
// The port matters: a panel whose database is not on 3306 would otherwise show an empty cart with a database error.
$db = @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : null);
$db_error = '';

// Initialize variables
$invoices = [];
$total_amount = 0.00;
$total_amount_cents = 0;
$discount_amount = 0.00;
$discount_amount_cents = 0;
$coupon_discount_percent = 0;
$applied_coupon = null;
$error_message = '';
if (!empty($_SESSION['billing_cart_notice'])) {
    // Set by add_to_cart.php / checkout when an order limit refused the request.
    $error_message = (string)$_SESSION['billing_cart_notice'];
    unset($_SESSION['billing_cart_notice']);
}
$success_message = '';
$service_index = [];

if (!$db) {
    // record error for UI/debugging but do not die here
    $db_error = 'Database connection failed: ' . mysqli_connect_error();
    $cart_empty = true;
} else {
    // Fetch unpaid invoices for this user. Select only invoice fields to avoid referencing
    // columns that may not exist in all deployments (some schemas differ).
    $query = "SELECT i.*
              FROM {$table_prefix}billing_invoices i
              WHERE i.user_id = " . intval($user_id) . "
                AND (i.status = 'due' OR i.status = '')
                AND (i.payment_status IS NULL OR i.payment_status NOT IN ('paid','cancelled','refunded'))
              ORDER BY i.invoice_date ASC";

    $result = mysqli_query($db, $query);
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $invoices[] = $row;
            $lineAmount = (float)($row['total_due'] ?? $row['amount'] ?? 0);
            $total_amount_cents += billing_cart_money_to_cents($lineAmount);
        }
        mysqli_free_result($result);
    }

    $cart_empty = (count((array)$invoices) === 0);
    $total_amount = billing_cart_cents_to_money($total_amount_cents);
    $service_index = billing_coupon_build_service_index($db, $table_prefix, $invoices);
}

function billing_cart_coupon_error_message(string $reason): string
{
    $messages = [
        'coupon_not_found' => 'Invalid coupon code.',
        'empty_cart' => 'Your cart is empty.',
        'inactive' => 'This coupon is no longer active.',
        'expired' => 'This coupon has expired.',
        'usage_limit' => 'This coupon has reached its maximum usage limit.',
        'invalid_discount' => 'This coupon is misconfigured.',
        'game_filter' => 'This coupon is not valid for the items in your cart.',
        'already_used' => 'You have already used this coupon.',
    ];
    return $messages[$reason] ?? 'This coupon cannot be applied.';
}

// Handle coupon application
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_coupon'])) {
    $coupon_code = trim($_POST['coupon_code'] ?? '');

    if (empty($coupon_code)) {
        $error_message = 'Please enter a coupon code.';
    } else {
        // Validate coupon
        if (!$db) {
            $error_message = 'Coupon system unavailable: database connection failed.';
        } else {
            $safe_code = mysqli_real_escape_string($db, $coupon_code);
            $coupon_query = "SELECT * FROM {$table_prefix}billing_coupons
                            WHERE code = '$safe_code' AND is_active = 1";
            $coupon_result = mysqli_query($db, $coupon_query);

        if ($coupon_result && mysqli_num_rows($coupon_result) === 1) {
            $coupon = mysqli_fetch_assoc($coupon_result);
            $validation = billing_coupon_validate_for_invoices($coupon, $invoices, $service_index, $db, (string)$table_prefix, $user_id);
            if (empty($validation['valid'])) {
                $error_message = billing_cart_coupon_error_message((string)($validation['reason'] ?? 'invalid'));
                billing_coupon_clear_session();
            } else {
                $applied_coupon = $coupon;
                $coupon_discount_percent = floatval($coupon['discount_percent']);
                $_SESSION['cart_coupon_code'] = $coupon_code;
                $_SESSION['cart_coupon_id'] = $coupon['coupon_id'];
                $success_message = 'Coupon "' . htmlspecialchars($coupon['name']) . '" applied! You save ' . $coupon_discount_percent . '%';
            }
            mysqli_free_result($coupon_result);
        } else {
            $error_message = 'Invalid coupon code.';
            billing_coupon_clear_session();
        }
        }
    }
}

// Handle coupon removal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_coupon'])) {
    billing_coupon_clear_session();
    $applied_coupon = null;
    $coupon_discount_percent = 0;
}

// Re-validate coupon from session if present
if ($db && empty($applied_coupon) && isset($_SESSION['cart_coupon_code'])) {
    $coupon_code = $_SESSION['cart_coupon_code'];
    $safe_code = mysqli_real_escape_string($db, $coupon_code);
    $coupon_query = "SELECT * FROM {$table_prefix}billing_coupons
                    WHERE code = '$safe_code' AND is_active = 1";
    $coupon_result = mysqli_query($db, $coupon_query);

    if ($coupon_result && mysqli_num_rows($coupon_result) === 1) {
        $coupon = mysqli_fetch_assoc($coupon_result);
        $validation = billing_coupon_validate_for_invoices($coupon, $invoices, $service_index, $db, (string)$table_prefix, $user_id);
        if (!empty($validation['valid'])) {
            $applied_coupon = $coupon;
            $coupon_discount_percent = floatval($applied_coupon['discount_percent']);
        } else {
            billing_coupon_clear_session();
        }
        mysqli_free_result($coupon_result);
    } else {
        // Coupon no longer valid, clear from session
        billing_coupon_clear_session();
    }
}

// AJAX remove invoice action (hard delete) - returns JSON when remove_invoice_ajax is set
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_invoice_ajax']) && isset($_POST['invoice_id'])) {
    header('Content-Type: application/json');
    $remove_id = intval($_POST['invoice_id']);
    if ($remove_id <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid invoice id.']);
        exit;
    }

    if (!$db) {
        echo json_encode(['success' => false, 'error' => 'Database unavailable.']);
        exit;
    }

    // Verify ownership and that invoice is still unpaid/due
    $check_q = "SELECT invoice_id FROM {$table_prefix}billing_invoices WHERE invoice_id = " . intval($remove_id) . " AND user_id = " . intval($user_id) . " AND invoice_kind <> 'service' AND (status = 'due' OR status = '') AND (payment_status IS NULL OR payment_status NOT IN ('paid','cancelled','refunded')) LIMIT 1";
    $check_r = mysqli_query($db, $check_q);
    if (!($check_r && mysqli_num_rows($check_r) === 1)) {
        echo json_encode(['success' => false, 'error' => 'Invoice not found or cannot be removed.']);
        exit;
    }

    // Hard-delete the invoice row
    $del_q = "DELETE FROM {$table_prefix}billing_invoices WHERE invoice_id = " . intval($remove_id) . " AND user_id = " . intval($user_id) . " AND invoice_kind <> 'service' AND (status = 'due' OR status = '') AND (payment_status IS NULL OR payment_status NOT IN ('paid','cancelled','refunded')) LIMIT 1";
    $ok = mysqli_query($db, $del_q);
    if ($ok && mysqli_affected_rows($db) > 0) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Failed to delete invoice.']);
    }
    exit;
}

// Handle non-AJAX remove invoice action (hard delete + redirect)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remove_invoice']) && isset($_POST['invoice_id'])) {
    $remove_id = intval($_POST['invoice_id']);
    if ($remove_id <= 0) {
        $error_message = 'Invalid invoice id.';
    } else {
        if (!$db) {
            $error_message = 'Unable to remove item: database unavailable.';
        } else {
            // Verify ownership and that invoice is still unpaid/due
            $check_q = "SELECT invoice_id FROM {$table_prefix}billing_invoices WHERE invoice_id = " . intval($remove_id) . " AND user_id = " . intval($user_id) . " AND invoice_kind <> 'service' AND (status = 'due' OR status = '') AND (payment_status IS NULL OR payment_status NOT IN ('paid','cancelled','refunded')) LIMIT 1";
            $check_r = mysqli_query($db, $check_q);
            if ($check_r && mysqli_num_rows($check_r) === 1) {
                // Hard-delete to remove from cart
                $del_q = "DELETE FROM {$table_prefix}billing_invoices WHERE invoice_id = " . intval($remove_id) . " AND user_id = " . intval($user_id) . " AND invoice_kind <> 'service' AND (status = 'due' OR status = '') AND (payment_status IS NULL OR payment_status NOT IN ('paid','cancelled','refunded')) LIMIT 1";
                if (mysqli_query($db, $del_q)) {
                    // Reload to avoid form re-submission and refresh invoice list
                    header('Location: ' . billing_url('cart.php'));
                    exit;
                } else {
                    $error_message = 'Failed to remove item from cart.';
                }
            } else {
                $error_message = 'Invoice not found or cannot be removed.';
            }
        }
    }
}

// Calculate discount
if ($applied_coupon && $coupon_discount_percent > 0) {
    $discount_map = billing_coupon_discount_map($invoices, $applied_coupon, $service_index);
    $discount_amount_cents = min($total_amount_cents, array_sum($discount_map));
}

$discount_amount = billing_cart_cents_to_money($discount_amount_cents);
$final_amount_cents = max(0, $total_amount_cents - $discount_amount_cents);
$final_amount = billing_cart_cents_to_money($final_amount_cents);

// Stripe card checkout (from the billing settings or the Stripe env file)
require_once __DIR__ . '/includes/stripe_config.php';
require_once __DIR__ . '/includes/action_security.php';
$stripe_cfg = $db ? billing_stripe_config($db, (string)$table_prefix) : array('configured' => false);
$stripe_csrf = billing_action_csrf_token('billing_stripe_checkout_csrf');
$stripe_on = !empty($stripe_cfg['configured']) && !empty($stripe_cfg['enabled']);

// PayPal configuration (from config)
$client_id = function_exists('paypal_get_client_id') ? paypal_get_client_id() : ($paypal_client_id ?? '');
// PayPal switched off in Billing > Settings: no client id, so no PayPal script and no PayPal button.
if ($db && !billing_payment_method_enabled($db, (string)$table_prefix, 'paypal')) {
    $client_id = '';
}

$paypal_csrf = billing_action_csrf_token('billing_paypal_checkout_csrf');
$paypal_enabled = !$db || billing_payment_method_enabled($db, (string)$table_prefix, 'paypal');
$paypal_secret = function_exists('paypal_get_client_secret') ? paypal_get_client_secret() : '';
// The button needs both the client id and the secret; the id alone cannot make an order.
$paypal_on = !empty($client_id) && $paypal_secret !== '';

// Is the signed-in customer an administrator? (Used for hints about missing payment setup.)
$cart_is_admin = false;
$cart_user_id_check = intval($_SESSION['website_user_id'] ?? 0);
if ($cart_user_id_check > 0 && $db) {
    $ar = mysqli_query($db, "SELECT users_role FROM {$table_prefix}users WHERE user_id = " . $cart_user_id_check . " LIMIT 1");
    if ($ar && ($arow = mysqli_fetch_assoc($ar))) {
        $cart_is_admin = strtolower($arow['users_role'] ?? '') === 'admin';
    }
}
$paypal_invoice_ids = implode(',', array_map('intval', array_column((array)$invoices, 'invoice_id')));

// (Do not close the shared DB connection here; menu and other includes may use it.)
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Shopping Cart - <?php echo billing_brand_e('name'); ?></title>
    <link rel="stylesheet" href="css/header.css">
    <!-- Favicon -->
    <link rel="icon" href="<?php echo htmlspecialchars(billing_url('images/brand/favicon-32x32.png'), ENT_QUOTES, 'UTF-8'); ?>" type="image/png">
    <?php if (!$cart_empty && $stripe_on && ($stripe_cfg['checkout_ui'] ?? 'hosted') === 'form'): ?>
    <script src="https://js.stripe.com/dahlia/stripe.js"></script>
    <?php endif; ?>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
    <style>
        /* Cart-only rules. Page, table, button and alert styles come from css/header.css. */
        .cart-empty { text-align: center; padding: 60px 20px; }
        .cart-empty h2 { color: var(--muted); margin-bottom: 15px; }
        .cart-empty p { color: var(--muted); margin-bottom: 30px; }
        .cart-table { margin-bottom: 30px; table-layout: fixed; }
        .cart-table tbody tr:hover { background: var(--page); }
        .game-name { font-weight: 700; color: #b45f00; font-size: 1.05em; }
        .server-name { color: var(--muted); font-size: 0.9em; margin-top: 4px; }
        .description { color: var(--muted); font-size: 0.85em; margin-top: 4px; }
        .price { font-weight: 700; color: var(--success); font-size: 1.1em; }
        .status-badge { text-transform: none; background: #fff0cc; color: var(--warning); }
        .coupon-section { background: var(--page); padding: 20px; border: 1px solid var(--line); border-radius: var(--radius); margin-bottom: 20px; }
        .coupon-section h3 { margin-top: 0; }
        .coupon-form { display: flex; gap: 10px; align-items: flex-end; flex-wrap: wrap; }
        .coupon-form > div { flex: 1; }
        .coupon-form label { display: block; margin-bottom: 5px; font-weight: 700; }
        .coupon-form input { width: 100%; }
        .coupon-applied { display: flex; justify-content: space-between; align-items: center; background: #dcf5e8; padding: 15px; border-radius: var(--radius); border: 1px solid #a7dcc2; }
        .coupon-applied-text { color: #0d5a37; }
        .cart-total { text-align: right; padding: 20px 0; border-top: 2px solid var(--line); margin-bottom: 30px; }
        .cart-total-row { margin-bottom: 10px; }
        .cart-total-label { font-size: 1.2em; margin-right: 20px; border: 0; padding: 0; }
        .cart-total-amount { font-size: 1.5em; font-weight: 800; color: var(--success); }
        .subtotal-amount { font-size: 1.2em; color: var(--muted); }
        .discount-amount { font-size: 1.2em; font-weight: 700; color: var(--success); }
        .checkout-section { padding: 20px 0; }
        .checkout-section h3 { margin-bottom: 10px; }
        .checkout-section p { color: var(--muted); margin-bottom: 20px; }
        .status-message { text-align: center; padding: 20px; color: var(--muted); display: none; }
        .action-buttons { margin-top: 30px; display: flex; flex-wrap: wrap; gap: 10px; }
        .cart-table-wrap { width: 100%; max-width: 100%; overflow-x: auto; }
        @media (max-width: 768px) {
            .cart-table thead { display: none; }
            .cart-table, .cart-table tbody, .cart-table tr, .cart-table td { display: block; width: 100%; }
            .cart-table tr { border: 1px solid var(--line); border-radius: var(--radius); margin-bottom: 12px; padding: 6px 8px; background: var(--white); }
            .cart-table td { border: 0; padding: 6px 4px; text-align: left !important; }
            .cart-table td[data-label]::before { content: attr(data-label) ": "; font-weight: 700; }
            .coupon-form { flex-direction: column; align-items: stretch; }
            .coupon-form button { width: 100%; }
            .coupon-applied { flex-direction: column; align-items: flex-start; gap: 8px; }
            .cart-total { text-align: left; }
            .cart-total-row { display: flex; justify-content: space-between; gap: 10px; }
            .cart-total-label, .cart-total-amount, .subtotal-amount, .discount-amount { font-size: 1rem; margin-right: 0; }
            .btn { width: 100%; }
            .action-buttons { margin-top: 16px; }
        }
    </style>
</head>
<body>
    <?php include(__DIR__ . '/includes/top.php'); ?>
    <?php include(__DIR__ . '/includes/menu.php'); ?>

    <div class="cart-container">
        <?php if (!empty($db_error)): ?>
            <div class="alert alert-error">
                <strong>Database error:</strong> <?php echo htmlspecialchars($db_error); ?>
            </div>
        <?php endif; ?>
        <h1>Shopping Cart</h1>

        <?php if ($error_message): ?>
            <div class="alert alert-error"><?php echo htmlspecialchars($error_message); ?></div>
        <?php endif; ?>

        <?php if ($success_message): ?>
            <div class="alert alert-success"><?php echo htmlspecialchars($success_message); ?></div>
        <?php endif; ?>

        <?php if ($cart_empty): ?>
            <div class="cart-empty">
                <h2>Your cart is empty</h2>
                <p>Browse our game servers and add them to your cart to get started!</p>
                <a href="<?php echo htmlspecialchars(billing_url('serverlist.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn">Browse Servers</a>
            </div>
        <?php else: ?>
            <div class="cart-table-wrap">
            <table class="cart-table">
                <thead>
                    <tr>
                        <th>Game Server</th>
                        <th>Duration</th>
                        <th>Quantity</th>
                        <th>Status</th>
                        <th style="text-align: right;">Price</th>
                        <th style="text-align: right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ((array)$invoices as $inv): ?>
                    <tr>
                        <td data-label="Game Server">
                            <div class="game-name"><?php echo htmlspecialchars(($inv['invoice_kind'] ?? 'game') === 'service' ? 'Service' : ($inv['game_name'] ?? 'Game Server')); ?></div>
                            <div class="server-name"><?php echo htmlspecialchars($inv['home_name']); ?></div>
                            <?php if (!empty($inv['description'])): ?>
                            <div class="description"><?php echo htmlspecialchars($inv['description']); ?></div>
                            <?php endif; ?>
                        </td>
                                <td data-label="Duration"><?php echo htmlspecialchars((string)($inv['invoice_duration'] ?? 'month')); ?></td>
                                <td data-label="Quantity"><?php echo intval($inv['qty'] ?? 1); ?>x</td>
                                <td data-label="Status"><span class="status-badge"><?php echo htmlspecialchars(strtoupper((string)($inv['status'] ?? 'due'))); ?></span></td>
                                <td data-label="Price" style="text-align: right;">
                                    <span class="price">$<?php echo number_format(floatval($inv['total_due'] ?? $inv['amount'] ?? 0), 2); ?></span>
                                </td>
                                <td data-label="Action" style="text-align: right;">
                                    <?php if (($inv['invoice_kind'] ?? 'game') !== 'service'): ?>
                                    <button type="button" class="btn btn-secondary btn-small" title="Remove" onclick="removeInvoice(<?php echo intval($inv['invoice_id']); ?>)">
                                        Remove
                                    </button>
                                    <?php else: ?>
                                    <a href="<?php echo htmlspecialchars(billing_url('support.php')); ?>" class="btn btn-secondary btn-small">Ask us</a>
                                    <?php endif; ?>
                                </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <!-- Coupon Section -->
            <div class="coupon-section">
                <h3>Coupon Code</h3>

                <?php if (!$applied_coupon): ?>
                    <form method="POST" class="coupon-form">
                        <div>
                            <label>Enter Code:</label>
                            <input type="text" name="coupon_code" placeholder="Enter coupon code" required>
                        </div>
                        <button type="submit" name="apply_coupon" class="btn">Apply Coupon</button>
                    </form>
                <?php else: ?>
                    <div class="coupon-applied">
                        <div class="coupon-applied-text">
                            <strong>Coupon Applied:</strong>
                            <?php echo htmlspecialchars($applied_coupon['name']); ?>
                            (<?php echo htmlspecialchars($applied_coupon['discount_percent']); ?>% off)
                        </div>
                        <form method="POST" style="margin: 0;">
                            <button type="submit" name="remove_coupon" class="btn btn-secondary btn-small">Remove</button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Cart Total -->
            <div class="cart-total">
                <?php if ($discount_amount > 0): ?>
                    <div class="cart-total-row">
                        <span class="cart-total-label">Subtotal:</span>
                        <span class="subtotal-amount">$<?php echo number_format($total_amount, 2); ?></span>
                    </div>
                    <div class="cart-total-row">
                        <span class="cart-total-label">Discount (<?php echo $coupon_discount_percent; ?>%):</span>
                        <span class="discount-amount">-$<?php echo number_format($discount_amount, 2); ?></span>
                    </div>
                <?php endif; ?>
                <div class="cart-total-row">
                    <span class="cart-total-label">Total:</span>
                    <span class="cart-total-amount">$<?php echo number_format($final_amount, 2); ?></span>
                </div>
            </div>

            <!-- Checkout Section -->
            <?php if ($final_amount_cents === 0): ?>
            <!-- Zero-dollar checkout: coupon covers the full amount, no PayPal needed -->
            <div class="checkout-section">
                <h3>Complete Your Free Order</h3>
                <p>Your coupon covers the full amount. Click below to confirm and automatically provision your server(s).</p>
                <div id="status-message" class="status-message"></div>
                <form method="POST" action="<?php echo htmlspecialchars(billing_url('checkout_free.php'), ENT_QUOTES, 'UTF-8'); ?>" onsubmit="document.getElementById('free-submit-btn').disabled=true; document.getElementById('status-message').style.display='block'; document.getElementById('status-message').textContent='Processing...';">
                    <input type="hidden" name="coupon_id"   value="<?php echo intval($_SESSION['cart_coupon_id'] ?? 0); ?>">
                    <input type="hidden" name="coupon_code" value="<?php echo htmlspecialchars($_SESSION['cart_coupon_code'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    <button id="free-submit-btn" type="submit" class="btn" style="background:#28a745;">
                        Complete Free Order
                    </button>
                </form>
                <div class="action-buttons" style="margin-top:15px;">
                    <a href="<?php echo htmlspecialchars(billing_url('serverlist.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">Continue Shopping</a>
                    <a href="<?php echo htmlspecialchars(billing_url('my_account.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">My Account</a>
                </div>
            </div>
            <?php else: ?>
            <div class="checkout-section">
                <h3>Checkout</h3>
                <?php
                // The refund and performance terms each item was added under (the snapshot saved with the invoice).
                $cart_terms = [];
                foreach ((array)$invoices as $cart_invoice) {
                    $cart_snapshot = policy_snapshot_read($cart_invoice['policy_snapshot'] ?? null);
                    $cart_terms[policy_snapshot_json($cart_snapshot['refund']) . policy_snapshot_json($cart_snapshot['performance'])] = $cart_snapshot;
                }
                foreach ($cart_terms as $cart_snapshot): ?>
                <div class="muted" style="margin-bottom:14px;">
                    <?php foreach (policy_text_sections($cart_snapshot) as $cart_heading => $cart_lines): ?>
                    <p><strong><?php echo htmlspecialchars($cart_heading, ENT_QUOTES, 'UTF-8'); ?>:</strong> <?php echo htmlspecialchars(implode(' ', $cart_lines), ENT_QUOTES, 'UTF-8'); ?></p>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
                <?php if (($_GET['payment'] ?? '') === 'cancelled'): ?>
                <div class="alert alert-error">The payment was cancelled. Nothing was charged.</div>
                <?php endif; ?>
                <?php if ($stripe_on): ?>
                <div class="stripe-checkout">
                    <h4>Pay by card</h4>
                    <p>Secure payment on Stripe. You return here when it is done and your invoice is marked paid.</p>
                    <?php $stripe_invoice_ids = implode(',', array_map('intval', array_column((array)$invoices, 'invoice_id'))); ?>
                    <button type="button" class="btn stripe-pay-btn" data-invoices="<?php echo htmlspecialchars($stripe_invoice_ids, ENT_QUOTES, 'UTF-8'); ?>">Pay Now by card</button>
                    <div id="stripe-checkout-form" style="max-width:520px;margin-top:14px;"></div>
                    <div id="stripe-status" class="status-message"></div>
                </div>
                <?php endif; ?>
                <?php if ($paypal_enabled && !$paypal_on && $cart_is_admin): ?>
                <p class="status-message" style="display:block;"><small><em>Admin: PayPal is enabled but its client id or secret is missing, so customers do not see the PayPal button. Save them in Billing &gt; Setting.</em></small></p>
                <?php endif; ?>
                <?php if ($paypal_on): ?>
                <div class="paypal-checkout">
                    <h4>Pay with PayPal</h4>
                    <p>Secure payment on PayPal. You return here when it is done and your invoice is marked paid.</p>
                    <button type="button" class="btn paypal-pay-btn" data-invoices="<?php echo htmlspecialchars($paypal_invoice_ids, ENT_QUOTES, 'UTF-8'); ?>">Pay with PayPal</button>
                    <div id="paypal-status" class="status-message"></div>
                </div>
                <script>
                (function () {
                    var btn = document.querySelector('.paypal-pay-btn');
                    var status = document.getElementById('paypal-status');
                    btn.addEventListener('click', function () {
                        btn.disabled = true;
                        status.style.display = 'block';
                        status.textContent = 'Opening PayPal...';
                        var body = new FormData();
                        body.append('invoice_ids', btn.getAttribute('data-invoices'));
                        body.append('csrf', <?php echo json_encode($paypal_csrf); ?>);
                        fetch(<?php echo json_encode(billing_url('api/paypal_checkout.php')); ?>, { method: 'POST', body: body, credentials: 'same-origin' })
                            .then(function (r) { return r.json().catch(function () { return { error: 'Unexpected reply from the server.' }; }); })
                            .then(function (d) {
                                if (d.url) { window.location.href = d.url; return; }
                                status.textContent = d.error || 'PayPal could not be started.';
                                btn.disabled = false;
                            })
                            .catch(function () { status.textContent = 'Network problem. Please try again.'; btn.disabled = false; });
                    });
                })();
                </script>
                <?php elseif (!$stripe_on): ?>
                <div class="alert alert-error">
                    <strong>Checkout Unavailable:</strong> Online payment has not been configured for this site.
                    Please contact the site administrator or try again later.
                    <?php
                    // Admin hint: only show config link if the current user is an admin ($cart_is_admin is set above)
                    if ($cart_is_admin):
                    ?>
                    <br><small><em>Admin: configure PayPal credentials in <a href="<?php echo htmlspecialchars(billing_url('admin_config.php'), ENT_QUOTES, 'UTF-8'); ?>" style="color:inherit;text-decoration:underline;">Site Config</a>.</em></small>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                <?php if ($stripe_on): ?>
                <script>
                (function () {
                    var csrf = <?php echo json_encode($stripe_csrf); ?>;
                    var publishableKey = <?php echo json_encode((string)$stripe_cfg['publishable_key']); ?>;
                    var useForm = <?php echo json_encode(($stripe_cfg['checkout_ui'] ?? 'hosted') === 'form'); ?>;
                    var endpoint = <?php echo json_encode(billing_url('api/stripe_checkout.php')); ?>;
                    var status = document.getElementById('stripe-status');
                    var started = false;
                    var appearance = {
                        theme: 'stripe', labels: 'auto', inputs: 'spaced',
                        variables: { borderRadius: '4px', colorBackground: '#ffffff', colorDanger: '#df1b41', colorPrimary: '#0570de',
                                     colorSuccess: '#00c853', colorText: '#30313d', fontFamily: 'default', fontSizeBase: '16px', spacingUnit: '4px' }
                    };
                    function startSession(invoiceId, ui) {
                        var body = new FormData();
                        body.append('action', 'pay');
                        body.append('invoice_ids', invoiceId);
                        body.append('csrf', csrf);
                        body.append('ui', ui);
                        return fetch(endpoint, { method: 'POST', body: body, credentials: 'same-origin' })
                            .then(function (r) { return r.json().catch(function () { return { error: 'Unexpected reply from the server.' }; }); });
                    }
                    function hostedFallback(invoiceId, btn) {
                        status.textContent = 'Opening secure checkout...';
                        startSession(invoiceId, 'hosted').then(function (d) {
                            if (d.url) { window.location.href = d.url; return; }
                            status.textContent = d.error || 'Card payment could not be started.';
                            btn.disabled = false;
                        }).catch(function () { status.textContent = 'Network problem. Please try again.'; btn.disabled = false; });
                    }
                    function embeddedForm(invoiceId, btn) {
                        var stripe = Stripe(publishableKey);
                        status.textContent = 'Loading the secure payment form...';
                        var clientSecret = startSession(invoiceId, 'form').then(function (d) {
                            if (!d.client_secret) { throw new Error(d.error || 'Card payment could not be started.'); }
                            return d.client_secret;
                        });
                        var checkout = stripe.initCheckoutFormSdk({ clientSecret: clientSecret, appearance: appearance });
                        var form = checkout.createForm({ layout: 'expanded' });
                        form.mount('#stripe-checkout-form');
                        clientSecret.then(function () { status.textContent = ''; });
                        checkout.loadActions().then(function (result) {
                            if (result.type !== 'success') {
                                status.textContent = 'The payment form could not load. Opening Stripe checkout instead...';
                                hostedFallback(invoiceId, btn);
                                return;
                            }
                            form.on('confirm', function (event) {
                                status.textContent = 'Processing payment...';
                                result.actions.confirm({ formConfirmEvent: event }).then(function (outcome) {
                                    if (outcome && outcome.type === 'error') {
                                        status.textContent = (outcome.error && outcome.error.message) || 'The payment did not go through.';
                                    }
                                }).catch(function (error) {
                                    status.textContent = (error && error.message) || 'The payment did not go through.';
                                });
                            });
                        }).catch(function (error) {
                            status.textContent = (error && error.message) ? error.message : 'Card payment could not be started.';
                            btn.disabled = false;
                        });
                    }
                    document.querySelectorAll('.stripe-pay-btn').forEach(function (btn) {
                        btn.addEventListener('click', function () {
                            if (started) { return; }
                            started = true;
                            document.querySelectorAll('.stripe-pay-btn').forEach(function (b) { b.disabled = true; });
                            var invoiceId = btn.getAttribute('data-invoices');
                            var formSupported = useForm && typeof window.Stripe === 'function' && publishableKey !== ''
                                && typeof Stripe(publishableKey).initCheckoutFormSdk === 'function';
                            if (formSupported) {
                                try { embeddedForm(invoiceId, btn); return; } catch (e) { /* fall through to the hosted page */ }
                            }
                            hostedFallback(invoiceId, btn);
                        });
                    });
                })();
                </script>
                <?php endif; ?>
                <div class="action-buttons">
                    <a href="<?php echo htmlspecialchars(billing_url('serverlist.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">Continue Shopping</a>
                    <a href="<?php echo htmlspecialchars(billing_url('my_account.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-secondary">My Account</a>
                </div>
            </div>
            <?php endif; ?>

            <script>
                function setStatus(msg) {
                    const statusDiv = document.getElementById('status-message');
                    if (statusDiv) {
                        statusDiv.textContent = msg;
                        statusDiv.style.display = 'block';
                    }
                }
            </script>

                <script>
                    // Remove invoice via AJAX and perform a partial reload of the cart container
                    function removeInvoice(invoiceId) {
                        if (!confirm('Remove this item from your cart?')) return;
                        setStatus('Removing item...');

                        var body = 'remove_invoice_ajax=1&invoice_id=' + encodeURIComponent(invoiceId);

                        fetch(window.location.href, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                            body: body
                        })
                        .then(function(res) { return res.json(); })
                        .then(function(data) {
                            if (data && data.success) {
                                // Partial reload: fetch the current page and replace the cart container
                                fetch(window.location.href, { method: 'GET', credentials: 'same-origin' })
                                    .then(function(r) { return r.text(); })
                                    .then(function(html) {
                                        var parser = new DOMParser();
                                        var doc = parser.parseFromString(html, 'text/html');
                                        var newContainer = doc.querySelector('.cart-container');
                                        var oldContainer = document.querySelector('.cart-container');
                                        if (newContainer && oldContainer) {
                                            oldContainer.innerHTML = newContainer.innerHTML;
                                        } else {
                                            // Fallback to full reload
                                            window.location.reload();
                                        }
                                    });
                            } else {
                                alert(data && data.error ? data.error : 'Failed to remove item.');
                                setStatus('');
                            }
                        })
                        .catch(function(err) {
                            console.error('Remove error', err);
                            alert('Error removing item. See console for details.');
                            setStatus('');
                        });
                    }
                </script>
        <?php endif; ?>
    </div>
    <?php include(__DIR__ . '/includes/footer.php'); ?>
</body>
</html>

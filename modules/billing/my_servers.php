<?php
require_once __DIR__ . '/includes/brand.php';
// Require login for this page
require_once(__DIR__ . '/includes/login_required.php');

// Include billing bootstrap (loads config and DB helper)
require_once(__DIR__ . '/bootstrap.php');
require_once(__DIR__ . '/includes/action_security.php');
require_once(__DIR__ . '/classes/BillingRepository.php');
require_once(__DIR__ . '/includes/cancellation_flow.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Servers - <?php echo billing_brand_e('name'); ?></title>
<?php include(__DIR__ . '/includes/theme_head.php'); ?>
</head>
<body>
<?php

// Variables from config.inc.php (helps IDEs understand scope)
/** @var string $db_host Database host */
/** @var string $db_user Database user */
/** @var string $db_pass Database password */
/** @var string $db_name Database name */
/** @var string $table_prefix Table prefix for database tables */

// Create database connection
$db = mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : null);
if (!$db) {
    die("Connection failed: " . mysqli_connect_error());
}

// Include top bar and menu
include(__DIR__ . '/includes/top.php');
include(__DIR__ . '/includes/menu.php');

// Get user ID from session
$user_id = intval($_SESSION['website_user_id']);
$renew_csrf = billing_action_csrf_token('billing_renew_csrf');
$cancel_csrf = billing_action_csrf_token('billing_cancel_csrf');
// Auto-renew (card saved with Stripe; only Stripe's references are kept here)
require_once(__DIR__ . '/includes/stripe_billing.php');
$autorenew_csrf = billing_action_csrf_token('billing_stripe_checkout_csrf');
$stripe_cfg_ready = billing_stripe_config($db, (string)$table_prefix);
$stripe_ready = !empty($stripe_cfg_ready['configured']) && !empty($stripe_cfg_ready['enabled']);
$schedule = billing_schedule_settings($db, (string)$table_prefix);
$autopay_by_home = array();
try {
    $ar = mysqli_query($db, "SELECT * FROM {$table_prefix}billing_autopay WHERE user_id = " . (int)$user_id);
    while ($ar && ($arow = mysqli_fetch_assoc($ar))) {
        $autopay_by_home[(int)$arow['home_id']] = $arow;
    }
} catch (Throwable $e) {
    $autopay_by_home = array();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_cancellation') {
    if (!billing_action_validate_csrf($_POST['csrf'] ?? '', 'billing_cancel_csrf') || empty($_POST['confirm'])) {
        $_SESSION['billing_cancel_error'] = 'Please confirm the cancellation and try again.';
    } else {
        $homeId=(int)($_POST['home_id']??0); $orderId=(int)($_POST['order_id']??0); $mode=$_POST['mode']??'';
        if (in_array($mode,['immediate','end_of_term'],true) && $homeId>0 && $orderId>0) {
            // The server and the order must both be this customer's, and the order must be for this server.
            // A request can now refund automatically, so this check matters.
            $stmt=$db->prepare("SELECT o.order_id FROM {$table_prefix}billing_orders o JOIN {$table_prefix}server_homes h ON h.home_id=? AND h.user_id_main=? WHERE o.order_id=? AND o.user_id=? AND o.home_id=CAST(h.home_id AS CHAR) LIMIT 1");
            $stmt->bind_param('iiii',$homeId,$user_id,$orderId,$user_id); $stmt->execute(); $owned=$stmt->get_result()->fetch_assoc(); $stmt->close();
            $stmt=$db->prepare("SELECT request_id FROM {$table_prefix}billing_cancellation_requests WHERE home_id=? AND user_id=? AND status IN ('pending','approved') LIMIT 1");
            $stmt->bind_param('ii',$homeId,$user_id); $stmt->execute(); $exists=$stmt->get_result()->fetch_assoc(); $stmt->close();
            if (!$owned) $_SESSION['billing_cancel_error']='That server could not be found on your account.';
            elseif ($exists) $_SESSION['billing_cancel_error']='A cancellation request is already pending.';
            else {
                $stmt=$db->prepare("INSERT INTO {$table_prefix}billing_cancellation_requests (home_id,order_id,user_id,mode) VALUES (?,?,?,?)"); $stmt->bind_param('iiis',$homeId,$orderId,$user_id,$mode); $stmt->execute(); $requestId=(int)$stmt->insert_id; $stmt->close();
                // The refund policy the customer agreed to may pay a refund at once. Anything else waits for an administrator.
                $outcome = cancellation_try_automatic($db, $table_prefix, $requestId);
                if ($outcome === 'completed') $_SESSION['billing_cancel_message']='Your service was cancelled and the refund was sent back to your PayPal payment.';
                elseif ($outcome === 'failed') $_SESSION['billing_cancel_message']='Your cancellation request was received. The automatic refund did not go through, so an administrator will finish it.';
                else $_SESSION['billing_cancel_message']='Cancellation request submitted for admin approval.';
            }
        }
    }
    header('Location: my_servers.php'); exit;
}

// Fetch the user's servers: server_homes rows owned by the user (user_id_main), with the game name,
// the agent, and the newest billing order for that server (billing_orders.home_id).

$query = "SELECT 
            h.home_id,
            h.home_name,
            h.billing_status,
            h.server_expiration_date,
            rs.remote_server_name,
            gc.game_name,
            o.order_id,
            o.status,
            o.invoice_duration,
            o.end_date AS expiration_date,
            bs.service_name,
            bs.price_monthly,
            o.price,
            o.policy_snapshot,
            o.discount_amount,
            o.coupon_id,
            bc.code AS coupon_code,
            bc.discount_percent AS coupon_discount_percent
          FROM {$table_prefix}server_homes h
          LEFT JOIN {$table_prefix}remote_servers rs ON h.remote_server_id = rs.remote_server_id
          LEFT JOIN {$table_prefix}config_homes gc ON h.home_cfg_id = gc.home_cfg_id
          LEFT JOIN {$table_prefix}billing_orders o ON o.order_id = (
                SELECT MAX(o2.order_id) FROM {$table_prefix}billing_orders o2
                WHERE o2.home_id = CAST(h.home_id AS CHAR) AND o2.user_id = h.user_id_main
          )
          LEFT JOIN {$table_prefix}billing_services bs ON o.service_id = bs.service_id
          LEFT JOIN {$table_prefix}billing_coupons bc ON o.coupon_id = bc.coupon_id
          WHERE h.user_id_main = $user_id
          ORDER BY h.home_id DESC";

$result = mysqli_query($db, $query);
$pending_cancellations = [];
$pending_result = mysqli_query($db, "SELECT home_id, mode FROM {$table_prefix}billing_cancellation_requests WHERE user_id={$user_id} AND status='pending'");
if ($pending_result) while ($pending = mysqli_fetch_assoc($pending_result)) $pending_cancellations[(int)$pending['home_id']] = $pending['mode'];

?>

<div class="site-panel">
    <div class="site-panel-title">My Game Servers</div>
    <?php if ($result && mysqli_num_rows($result) > 0): ?>
        <table class="cart-table">
            <thead>
                <tr>
                    <th>Server Name</th>
                    <th>Game</th>
                    <th>Location</th>
                    <th>Status</th>
                    <th>Expiration Date</th>
                    <th>Monthly Price</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php while ($server = mysqli_fetch_assoc($result)): ?>
                    <?php
                    // Use billing_status from server_homes (set by migration + cron).
                    // Falls back to computing from expiration date for legacy rows.
                    $billing_status = $server['billing_status'] ?? null;
                    if (!$billing_status) {
                        $exp_ts = !empty($server['server_expiration_date']) ? strtotime($server['server_expiration_date']) : false;
                        if ($exp_ts && $exp_ts < time()) {
                            $billing_status = 'Expired';
                        } else {
                            $billing_status = 'Active';
                        }
                    }
                    $status_class_map = [
                        'Active'   => 'text-success',
                        'Invoiced' => 'text-warning',
                        'Expired'  => 'text-danger',
                    ];
                    $status_class = $status_class_map[$billing_status] ?? 'text-secondary';
                    $exp_date     = $server['server_expiration_date'] ?? $server['expiration_date'];
                    ?>
                    <tr>
                        <td><?php echo htmlspecialchars($server['home_name'] ?? 'Unknown'); ?></td>
                        <td><?php echo htmlspecialchars($server['game_name'] ?? $server['service_name'] ?? 'Unknown'); ?></td>
                        <td><?php echo htmlspecialchars($server['remote_server_name'] ?? 'Unknown'); ?></td>
                        <td class="<?php echo $status_class; ?>"><?php echo htmlspecialchars($billing_status); ?></td>
                        <td><?php echo $exp_date ? date('M d, Y', strtotime($exp_date)) : 'N/A'; ?></td>
                        <td>
                            <?php 
                            $price = $server['price'] ?? $server['price_monthly'];
                            $discount = floatval($server['discount_amount'] ?? 0);
                            
                            if ($price) {
                                if ($discount > 0 && $server['coupon_code']) {
                                    echo '<span style="text-decoration: line-through; color: #999;">$' . number_format($price + $discount, 2) . '</span><br>';
                                    echo '<strong>$' . number_format($price, 2) . '</strong>';
                                    echo '<br><small style="color: #28a745;">(' . htmlspecialchars($server['coupon_code']) . ' -' . number_format($server['coupon_discount_percent'], 0) . '%)</small>';
                                } else {
                                    echo '$' . number_format($price, 2);
                                }
                            } else {
                                echo 'N/A';
                            }
                            ?>
                        </td>
	                        <td>
	                            <?php if ($server['order_id']): ?>
	                                <form method="post" action="renew_server.php" onsubmit="return confirm('Create a renewal invoice for this server?');" style="margin:0;">
	                                    <input type="hidden" name="csrf" value="<?php echo htmlspecialchars($renew_csrf, ENT_QUOTES, 'UTF-8'); ?>">
	                                    <input type="hidden" name="order_id" value="<?php echo intval($server['order_id']); ?>">
	                                    <button type="submit" class="gsw-btn">Renew</button>
	                                </form>
	                            <?php else: ?>
                                <span class="muted">N/A</span>
                            <?php endif; ?>
                            <?php if (isset($pending_cancellations[(int)$server['home_id']])): ?>
                                <div class="muted">Cancellation pending (<?php echo htmlspecialchars($pending_cancellations[(int)$server['home_id']]); ?>)</div>
                            <?php elseif ($server['order_id'] && in_array($billing_status, ['Active','Invoiced'], true)): ?>
                                <form method="post" style="margin-top:10px;padding-top:8px;border-top:1px solid #ddd">
                                    <strong>Cancel service</strong><br>
                                    <?php foreach (policy_text_sections(policy_snapshot_read($server['policy_snapshot'] ?? null)) as $policyHeading => $policyLines): ?>
                                        <div class="muted"><strong>Your <?php echo htmlspecialchars(strtolower($policyHeading), ENT_QUOTES, 'UTF-8'); ?> terms:</strong> <?php echo htmlspecialchars(implode(' ', $policyLines), ENT_QUOTES, 'UTF-8'); ?></div>
                                    <?php endforeach; ?>
                                    <label><input type="radio" name="mode" value="immediate" required> Cancel now and request a refund</label><br>
                                    <label><input type="radio" name="mode" value="end_of_term"> Cancel at the end of the current term</label><br>
                                    <label><input type="checkbox" name="confirm" value="1" required> I confirm this cancellation request</label><br>
                                    <input type="hidden" name="action" value="request_cancellation"><input type="hidden" name="home_id" value="<?php echo (int)$server['home_id']; ?>"><input type="hidden" name="order_id" value="<?php echo (int)$server['order_id']; ?>"><input type="hidden" name="csrf" value="<?php echo htmlspecialchars($cancel_csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                    <button type="submit" class="gsw-btn">Submit cancellation</button>
                                </form>
                            <?php endif; ?>
                            <?php if ($server['order_id'] && in_array($billing_status, ['Active', 'Invoiced'], true)):
                                $ap = $autopay_by_home[(int)$server['home_id']] ?? null; ?>
                                <div style="margin-top:10px;padding-top:8px;border-top:1px solid #ddd">
                                <?php if ($ap && (int)$ap['enabled'] === 1): ?>
                                    <strong>Auto-renew: on</strong> <span class="muted">(card saved with Stripe)</span><br>
                                    <?php if ($exp_date): ?><span class="muted">Each renewal is charged from <?php echo htmlspecialchars(date('M d, Y', strtotime(billing_autopay_charge_date($exp_date, (int)$schedule['autopay_days'])))); ?>, <?php echo (int)$schedule['autopay_days']; ?> days before it is due.</span><br><?php endif; ?>
                                    <button type="button" class="gsw-btn autorenew-btn" data-action="autorenew_off" data-home="<?php echo (int)$server['home_id']; ?>">Turn off auto-renew</button>
                                <?php elseif ($stripe_ready): ?>
                                    <strong>Auto-renew: off</strong><br>
                                    <span class="muted">Save a card with Stripe and each renewal is charged automatically <?php echo (int)$schedule['autopay_days']; ?> days before it is due.</span><br>
                                    <button type="button" class="gsw-btn autorenew-btn" data-action="autorenew_on" data-home="<?php echo (int)$server['home_id']; ?>">Turn on auto-renew</button>
                                <?php endif; ?>
                                    <div class="autorenew-msg muted"></div>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endwhile; ?>
            </tbody>
        </table>
    <?php else: ?>
        <div class="panel no-data">
            <p style="font-size:1.2rem;margin-bottom:20px;">You don't have any game servers yet.</p>
            <a href="serverlist.php" class="gsw-btn">Browse Game Servers</a>
        </div>
    <?php endif; ?>
</div>

<?php if (($_GET['autorenew'] ?? '') === 'cancelled'): ?>
<script>alert('Auto-renew was not turned on. Nothing was charged.');</script>
<?php endif; ?>
<script>
(function () {
    var csrf = <?php echo json_encode($autorenew_csrf); ?>;
    var endpoint = <?php echo json_encode(function_exists('billing_url') ? billing_url('api/stripe_checkout.php') : 'api/stripe_checkout.php'); ?>;
    document.querySelectorAll('.autorenew-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var off = btn.getAttribute('data-action') === 'autorenew_off';
            if (off && !confirm('Turn off auto-renew? Your saved card is removed from Stripe and you pay each invoice with Pay Now.')) { return; }
            var msg = btn.parentNode.querySelector('.autorenew-msg');
            btn.disabled = true;
            msg.textContent = off ? 'Turning off...' : 'Opening Stripe...';
            var body = new FormData();
            body.append('action', btn.getAttribute('data-action'));
            body.append('home_id', btn.getAttribute('data-home'));
            body.append('csrf', csrf);
            fetch(endpoint, { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { return { error: 'Unexpected reply from the server.' }; }); })
                .then(function (d) {
                    if (d.url) { window.location.href = d.url; return; }
                    if (d.ok) { window.location.reload(); return; }
                    msg.textContent = d.error || 'Something went wrong.';
                    btn.disabled = false;
                })
                .catch(function () { msg.textContent = 'Network problem. Please try again.'; btn.disabled = false; });
        });
    });
})();
</script>
<?php
// Close database connection
    billing_maybe_close_db($db);
?>

</body>
<?php include(__DIR__ . '/includes/footer.php'); ?>
</html>

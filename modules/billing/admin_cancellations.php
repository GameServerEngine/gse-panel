<?php
// Billing > Cancellations: customer cancellation requests that need an administrator, and outages
// waiting for a compensation decision. The rules are in includes/cancellation_flow.php,
// includes/compensation.php and includes/policies.php.
if (session_status() === PHP_SESSION_NONE) { session_name('gameserverpanel_web'); session_start(); }
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/admin_auth.php';
require_once __DIR__ . '/includes/action_security.php';
require_once __DIR__ . '/includes/stripe_billing.php';
require_once __DIR__ . '/includes/cancellation_flow.php';
require_once __DIR__ . '/includes/compensation.php';

if (!function_exists('h')) {
    function h($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
}

$db = (isset($db_host, $db_user, $db_pass, $db_name)) ? @mysqli_connect($db_host, $db_user, $db_pass, $db_name, isset($db_port) ? (int)$db_port : null) : false;
if (!$db && billing_is_panel_context()) {
    echo '<div class="failure billing-admin-failure">Billing admin: database connection failed.</div>';
    return;
}
mysqli_set_charset($db, 'utf8mb4');
$p = $table_prefix ?? '';
$csrf = billing_action_csrf_token('billing_admin_cancellation_csrf');
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && billing_action_validate_csrf($_POST['csrf'] ?? '', 'billing_admin_cancellation_csrf')) {
    $admin = (int)($_SESSION['website_user_id'] ?? $_SESSION['user_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');
    if (in_array($decision, array('accept_outage', 'dismiss_outage'), true)) {
        $compId = (int)($_POST['comp_id'] ?? 0);
        list($ok, $msg) = $decision === 'accept_outage'
            ? compensation_accept_review($db, $p, $compId, compensation_credit_function($db, $p))
            : compensation_dismiss($db, $p, $compId);
    } else {
        $row = cancellation_row($db, $p, (int)($_POST['request_id'] ?? 0));
        $open = $row && in_array($row['status'], array('pending', 'failed'), true);
        if ($open && $decision === 'reject') {
            list($ok, $msg) = cancellation_reject($db, $p, $row, $admin, (string)($_POST['note'] ?? ''));
        } elseif ($open && $decision === 'approve' && $row['mode'] === 'end_of_term') {
            list($ok, $msg) = cancellation_approve_end_of_term($db, $p, $row, $admin);
        } elseif ($open && $decision === 'approve') {
            // The administrator may change the suggested amount. RefundProcessor still never refunds more than was paid.
            $amount = (float)str_replace(',', '.', (string)($_POST['refund_amount'] ?? '0'));
            list($gateway, $gatewayName) = cancellation_gateway($row);
            list($ok, $msg) = cancellation_approve_refund($db, $p, $row, $amount, $admin, $gateway, $gatewayName, 'admin');
        }
    }
}

$requests = array();
foreach (cancellation_open_ids($db, $p) as $requestId) {
    $row = cancellation_row($db, $p, $requestId);
    if ($row) {
        $row['assess'] = cancellation_assess($row, time());
        $requests[] = $row;
    }
}
$outages = compensation_review_rows($db, $p);
$customers = array();
$result = $db->query("SELECT user_id, users_email FROM {$p}users");
while ($result && ($user = $result->fetch_assoc())) {
    $customers[(int)$user['user_id']] = $user['users_email'];
}
mysqli_close($db);
?><?php if (!billing_is_panel_context()): ?><!doctype html><html><head><meta charset="utf-8"><title>Billing cancellations</title></head><body><?php endif; ?>
<h1>Pending cancellations</h1>
<p><?= h($msg) ?></p>
<table>
<tr><th>Customer</th><th>Service</th><th>Mode</th><th>Agreed policy</th><th>Refund</th><th>Requested</th><th>Action</th></tr>
<?php foreach ($requests as $r): $a = $r['assess']; ?>
<tr>
    <td><?= h($customers[(int)$r['user_id']] ?? '') ?></td>
    <td><?= h($r['home_name']) ?></td>
    <td><?= h($r['mode']) ?><?= $r['status'] === 'failed' ? ' (refund failed, can be tried again)' : '' ?></td>
    <td>
        <?= h(policy_refund_presets()[$a['snapshot']['refund']['preset']]['label']) ?><?= $a['snapshot']['legacy'] ? ' (order from before policies)' : '' ?><br>
        <small><?= h($a['quote']['text']) ?></small>
        <?php if ($r['note'] !== '' && $r['note'] !== null): ?><br><small><?= h($r['note']) ?></small><?php endif; ?>
        <?php if ($a['problem'] !== ''): ?><br><small>Not refundable automatically: <?= h($a['problem']) ?></small><?php endif; ?>
    </td>
    <td><?= number_format((float)$a['quote']['amount'], 2) ?> <?= h($r['currency'] ?? 'USD') ?> of <?= number_format((float)$a['paid'], 2) ?> paid</td>
    <td><?= h($r['requested_at']) ?></td>
    <td>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="request_id" value="<?= (int)$r['request_id'] ?>">
            <?php if ($r['mode'] !== 'end_of_term'): ?>
                <input name="refund_amount" size="7" value="<?= h(number_format((float)$a['quote']['amount'], 2, '.', '')) ?>" title="Amount to refund">
            <?php endif; ?>
            <button name="decision" value="approve">Approve</button>
            <button name="decision" value="reject">Reject</button>
            <input name="note" placeholder="rejection note">
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>

<h1>Outages waiting for a decision</h1>
<p>Days the machine was measured below the target, where the policy asks for a person to decide (manual review, or too few samples to trust). Accepting adds the measured downtime to the service time. It is never money.</p>
<table>
<tr><th>Service</th><th>Day</th><th>Measured</th><th>Time to add</th><th>Action</th></tr>
<?php foreach ($outages as $o): ?>
<tr>
    <td><?= h($o['home_name']) ?></td>
    <td><?= h(date('Y-m-d', (int)$o['window_start'])) ?></td>
    <td><?= h($o['uptime_pct']) ?>%<br><small><?= h($o['note']) ?></small></td>
    <td><?= (int)round($o['seconds'] / 60) ?> minutes</td>
    <td>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="comp_id" value="<?= (int)$o['comp_id'] ?>">
            <button name="decision" value="accept_outage">Add the time</button>
            <button name="decision" value="dismiss_outage">Dismiss</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</table>
<?php if (!billing_is_panel_context()): ?></body></html><?php endif; ?>

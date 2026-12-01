<?php
/**
 * Cancellation requests: what a request is worth under the policy the customer agreed to, and how it
 * is finished (with a refund through RefundProcessor, or at the end of the term).
 *
 * A customer asks from My Servers (my_servers.php). The request waits for an administrator
 * (admin_cancellations.php), except when the refund policy snapshot on the order is automatic, the
 * payment supports it and the rule gives an amount: then cancellation_try_automatic() finishes it at
 * once. Everything else stays in the admin queue with the reason written on the request.
 */
require_once __DIR__ . '/policies.php';
require_once __DIR__ . '/billing_autopay.php';
require_once __DIR__ . '/../classes/RefundProcessor.php';

/** One request with its order, the paid invoice and the stored policy. Null when there is none. */
function cancellation_row(mysqli $db, string $p, int $requestId): ?array
{
    $stmt = $db->prepare(
        "SELECT r.*, h.home_name, o.price, o.policy_snapshot, o.paid_ts, o.order_date,
                i.invoice_id, i.total_due, i.period_start, i.period_end, i.currency,
                i.payment_txid AS invoice_txid, i.payment_method AS invoice_method, i.payment_status AS invoice_status
         FROM {$p}billing_cancellation_requests r
         JOIN {$p}server_homes h ON h.home_id = r.home_id
         LEFT JOIN {$p}billing_orders o ON o.order_id = r.order_id
         LEFT JOIN {$p}billing_invoices i ON i.home_id = r.home_id AND i.payment_status = 'paid'
         WHERE r.request_id = ?
         ORDER BY i.invoice_id DESC LIMIT 1"
    );
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

/** The ids of the requests an administrator still has to look at (waiting, or a refund that failed and may be retried). */
function cancellation_open_ids(mysqli $db, string $p): array
{
    $ids = array();
    $result = $db->query("SELECT request_id FROM {$p}billing_cancellation_requests WHERE status IN ('pending', 'failed') ORDER BY requested_at");
    while ($result && ($row = $result->fetch_assoc())) {
        $ids[] = (int)$row['request_id'];
    }
    return $ids;
}

/**
 * What the agreed policy says about this request now:
 *   snapshot  the policy stored on the order (today's rule for an order made before snapshots)
 *   paid      what the customer paid for the current term
 *   quote     the amount and how it was decided (policy_refund_quote)
 *   problem   why the payment cannot be refunded automatically ('' when it can)
 *   automatic true when no administrator is needed
 */
function cancellation_assess(array $row, int $now): array
{
    $snapshot = policy_snapshot_read($row['policy_snapshot'] ?? null);
    $paid = (float)($row['total_due'] ?? 0) > 0 ? (float)$row['total_due'] : (float)($row['price'] ?? 0);
    $boughtAt = (string)($row['paid_ts'] ?? '') !== '' ? (string)$row['paid_ts'] : (string)($row['order_date'] ?? '');
    $quote = policy_refund_quote($snapshot, $paid, (string)($row['period_start'] ?? ''), (string)($row['period_end'] ?? ''), $boughtAt, $now);
    $problem = policy_payment_refund_problem(array(
        'method' => $row['invoice_method'] ?? '',
        'status' => $row['invoice_status'] ?? '',
        'txid' => $row['invoice_txid'] ?? '',
        'amount' => $paid,
        'currency' => $row['currency'] ?? '',
    ));
    $automatic = ($row['mode'] ?? '') === 'immediate'
        && policy_refund_is_automatic($snapshot)
        && $quote['how'] === 'rule'
        && $quote['amount'] > 0
        && $problem === '';
    return array('snapshot' => $snapshot, 'paid' => $paid, 'quote' => $quote, 'problem' => $problem, 'automatic' => $automatic);
}

/** The provider that made the payment. Anything the panel cannot refund by itself gets the manual gateway, which always says "do it by hand". */
function cancellation_gateway(array $row): array
{
    $method = strtolower((string)($row['invoice_method'] ?? ''));
    $name = in_array($method, array('paypal', 'stripe'), true) ? $method : 'manual';
    require_once __DIR__ . '/../classes/GatewayFactory.php';
    return array(GatewayFactory::make($name), $name);
}

/** Changes the request status in one UPDATE that checks the old status. Returns true for the one caller that won. */
function cancellation_claim(mysqli $db, string $p, int $requestId, int $admin, float $amount): bool
{
    $stmt = $db->prepare(
        "UPDATE {$p}billing_cancellation_requests
         SET status = 'approved', decided_at = ?, decided_by = ?, refund_amount = ?, refund_status = 'pending'
         WHERE request_id = ? AND status IN ('pending', 'failed')"
    );
    $now = date('Y-m-d H:i:s');
    $stmt->bind_param('sidi', $now, $admin, $amount, $requestId);
    $stmt->execute();
    $won = $stmt->affected_rows === 1;
    $stmt->close();
    return $won;
}

/** Writes how the request ended: its status, the refund status and the refund id from the provider. */
function cancellation_set_result(mysqli $db, string $p, int $requestId, string $status, string $refundStatus, string $txid, string $note): void
{
    $stmt = $db->prepare(
        "UPDATE {$p}billing_cancellation_requests SET status = ?, refund_status = ?, refund_txid = ?, note = ? WHERE request_id = ?"
    );
    $stmt->bind_param('ssssi', $status, $refundStatus, $txid, $note, $requestId);
    $stmt->execute();
    $stmt->close();
}

/** Ends the service now: the server is cancelled and billing stops. */
function cancellation_end_service(mysqli $db, string $p, int $homeId): void
{
    $stmt = $db->prepare("UPDATE {$p}server_homes SET billing_status = 'cancelled', billing_enabled = 0 WHERE home_id = ?");
    $stmt->bind_param('i', $homeId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Cancels now and refunds $amount (0 means cancel with no refund). Used by the administrator's Approve button
 * and by cancellation_try_automatic(). Returns array(ok, message).
 * Safe to repeat: only one caller wins the claim, and RefundProcessor refunds an invoice at most once.
 */
function cancellation_approve_refund(mysqli $db, string $p, array $row, float $amount, int $admin, RefundGatewayInterface $gateway, string $gatewayName, string $source): array
{
    $requestId = (int)$row['request_id'];
    $amount = round(max(0.0, $amount), 2);
    if (!cancellation_claim($db, $p, $requestId, $admin, $amount)) {
        return array(false, 'This request is already being handled.');
    }
    billing_autopay_disable($db, $p, (int)$row['home_id'], 'cancelled with refund');
    if ($amount <= 0) {
        cancellation_set_result($db, $p, $requestId, 'completed', 'none', '', 'Cancelled with no refund.');
        cancellation_end_service($db, $p, (int)$row['home_id']);
        return array(true, 'Cancelled. No refund was due.');
    }

    $assess = cancellation_assess($row, time());
    $processor = new RefundProcessor($db, $p, $gateway, $gatewayName);
    $outcome = $processor->refund(
        array('invoice_id' => (int)$row['invoice_id'], 'capture_id' => (string)$row['invoice_txid'], 'paid' => $assess['paid'], 'currency' => (string)$row['currency']),
        $amount,
        array('request_id' => $requestId, 'order_id' => (int)$row['order_id'], 'home_id' => (int)$row['home_id'], 'source' => $source)
    );

    if ($outcome['status'] === 'refunded' || $outcome['status'] === 'already_refunded') {
        cancellation_set_result($db, $p, $requestId, 'completed', 'refunded', $outcome['txid'], 'Refunded ' . number_format($outcome['amount'], 2) . ' ' . $row['currency'] . '.');
        cancellation_end_service($db, $p, (int)$row['home_id']);
        return array(true, 'Cancelled and refunded ' . number_format($outcome['amount'], 2) . ' ' . $row['currency'] . '.');
    }
    if ($outcome['status'] === 'in_progress') {
        cancellation_set_result($db, $p, $requestId, 'approved', 'pending', '', 'A refund for this payment is already in progress. Check it before trying again.');
        return array(false, 'A refund for this payment is already in progress. The service was not cancelled.');
    }
    cancellation_set_result($db, $p, $requestId, 'failed', 'failed', '', 'Refund failed: ' . $outcome['error']);
    return array(false, 'The refund failed (' . $outcome['error'] . '). The service was not cancelled. You can try again.');
}

/** Cancels at the end of the term. No money moves. */
function cancellation_approve_end_of_term(mysqli $db, string $p, array $row, int $admin): array
{
    $requestId = (int)$row['request_id'];
    $stmt = $db->prepare(
        "UPDATE {$p}billing_cancellation_requests SET status = 'completed', decided_at = ?, decided_by = ?
         WHERE request_id = ? AND status IN ('pending', 'failed')"
    );
    $now = date('Y-m-d H:i:s');
    $stmt->bind_param('sii', $now, $admin, $requestId);
    $stmt->execute();
    $won = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$won) {
        return array(false, 'This request is already being handled.');
    }
    billing_autopay_disable($db, $p, (int)$row['home_id'], 'cancelled at end of term');
    $stmt = $db->prepare("UPDATE {$p}server_homes SET cancel_at_expiry = 1 WHERE home_id = ?");
    $stmt->bind_param('i', $row['home_id']);
    $stmt->execute();
    $stmt->close();
    return array(true, 'End-of-term cancellation approved.');
}

/** Rejects a request with a note for the customer. */
function cancellation_reject(mysqli $db, string $p, array $row, int $admin, string $note): array
{
    $requestId = (int)$row['request_id'];
    $stmt = $db->prepare(
        "UPDATE {$p}billing_cancellation_requests SET status = 'rejected', decided_at = ?, decided_by = ?, note = ?
         WHERE request_id = ? AND status IN ('pending', 'failed')"
    );
    $now = date('Y-m-d H:i:s');
    $stmt->bind_param('sisi', $now, $admin, $note, $requestId);
    $stmt->execute();
    $stmt->close();
    return array(true, 'Request rejected.');
}

/**
 * Called right after a customer submits a request. If the agreed policy is automatic and the payment
 * supports it, the refund is paid and the service ends now. Otherwise the reason is written on the
 * request and it waits for an administrator. Returns 'completed', 'review' or 'failed'.
 */
function cancellation_try_automatic(mysqli $db, string $p, int $requestId, ?RefundGatewayInterface $gateway = null): string
{
    $row = cancellation_row($db, $p, $requestId);
    if ($row === null || $row['status'] !== 'pending' || $row['mode'] !== 'immediate') {
        return 'review';
    }
    $assess = cancellation_assess($row, time());
    if (!policy_refund_is_automatic($assess['snapshot'])) {
        return 'review';
    }
    if (!$assess['automatic']) {
        $reason = $assess['problem'] !== '' ? $assess['problem'] : 'The policy gives no refund amount to pay automatically.';
        cancellation_set_result($db, $p, $requestId, 'pending', 'manual_required', '', 'Needs an administrator: ' . $reason);
        return 'review';
    }
    $name = 'paypal';
    if ($gateway === null) {
        list($gateway, $name) = cancellation_gateway($row);
    }
    list($ok, $message) = cancellation_approve_refund($db, $p, $row, $assess['quote']['amount'], 0, $gateway, $name, 'auto');
    return $ok ? 'completed' : 'failed';
}

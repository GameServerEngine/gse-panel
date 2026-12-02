<?php
/*
 * Refund processing and cancellation requests on an SQLite stand-in. No network: the payment provider is a stub.
 * Run: php modules/billing/tests/RefundFlowTest.php
 */
require_once __DIR__ . '/policy_rerun.inc';
policy_test_rerun_without_mysqli(__FILE__);
require_once __DIR__ . '/policy_sqlite.inc';
require_once __DIR__ . '/../includes/cancellation_flow.php';

$p = 't_';
$now = time();
$day = 86400;

/** A fresh database with one paid server: home 1, order 10, invoice 100 paid 30.00 through PayPal 10 days ago. */
function rf_world(string $p, string $snapshotJson, string $method = 'paypal', string $txid = '5O190127TN364715T'): mysqli
{
    global $now, $day;
    $db = new mysqli();
    policy_test_schema($db, $p);
    $start = date('Y-m-d H:i:s', $now - 10 * $day);
    $end = date('Y-m-d H:i:s', $now + 20 * $day);
    $db->query("INSERT INTO {$p}server_homes (home_id, remote_server_id, user_id_main, home_name) VALUES (1, 5, 7, 'My server')");
    $snap = $snapshotJson === '' ? 'NULL' : "'" . $db->real_escape_string($snapshotJson) . "'";
    $db->query("INSERT INTO {$p}billing_orders (order_id, user_id, home_id, status, price, paid_ts, order_date, end_date, policy_snapshot)
                VALUES (10, 7, '1', 'Active', 30, '{$start}', '{$start}', '{$end}', {$snap})");
    $db->query("INSERT INTO {$p}billing_invoices (invoice_id, order_id, home_id, total_due, currency, payment_status, payment_method, payment_txid, period_start, period_end)
                VALUES (100, 10, 1, 30, 'USD', 'paid', '{$method}', '{$txid}', '{$start}', '{$end}')");
    return $db;
}

function rf_request(mysqli $db, string $p, string $mode = 'immediate'): int
{
    $db->query("INSERT INTO {$p}billing_cancellation_requests (home_id, order_id, user_id, mode) VALUES (1, 10, 7, '{$mode}')");
    return (int)$db->pdo->lastInsertId();
}

function rf_rows(mysqli $db, string $sql): array
{
    $rows = array();
    $result = $db->query($sql);
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    return $rows;
}

function rf_snapshot(string $preset, int $auto): string
{
    return policy_snapshot_json(policy_snapshot_build(array('refund_preset' => $preset, 'refund_auto' => $auto, 'refund_full_days' => 30), 0));
}

$payment = array('invoice_id' => 100, 'capture_id' => '5O190127TN364715T', 'paid' => 30.0, 'currency' => 'USD');
$context = array('request_id' => 1, 'order_id' => 10, 'home_id' => 1, 'source' => 'admin');

// ---- the processor: one refund per paid invoice
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$processor = new RefundProcessor($db, $p, $gateway, 'paypal');
$first = $processor->refund($payment, 30.0, $context);
policy_check($first['status'] === 'refunded' && $first['txid'] === 'REFUND1' && count($gateway->calls) === 1, 'the first call refunds through the gateway once');
$second = $processor->refund($payment, 30.0, $context);
policy_check($second['status'] === 'already_refunded' && count($gateway->calls) === 1, 'a second call (double click, cron rerun) does not reach the gateway');
$other = new RefundProcessor($db, $p, $gateway, 'paypal');
policy_check($other->refund($payment, 30.0, $context)['status'] === 'already_refunded' && count($gateway->calls) === 1, 'a different processor object sees the same record');
policy_check(count(rf_rows($db, "SELECT * FROM {$p}billing_refunds")) === 1, 'exactly one refund row exists for the payment');
$attempts = rf_rows($db, "SELECT * FROM {$p}billing_refund_attempts");
policy_check(count($attempts) === 1 && $attempts[0]['result'] === 'refunded' && $attempts[0]['response_txid'] === 'REFUND1', 'the attempt and its result are recorded');
policy_check($gateway->calls[0]['capture_id'] === '5O190127TN364715T' && $gateway->calls[0]['amount'] === 30.0 && $gateway->calls[0]['idempotency_key'] === 'refund-invoice-100', 'the gateway got the capture id, the amount and a fixed request id');

// never more than was paid
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$processor = new RefundProcessor($db, $p, $gateway, 'paypal');
$big = $processor->refund($payment, 500.0, $context);
policy_check($big['amount'] === 30.0 && $gateway->calls[0]['amount'] === 30.0, 'asking for more than was paid refunds only what was paid');
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$none = (new RefundProcessor($db, $p, $gateway, 'paypal'))->refund($payment, 0.0, $context);
policy_check($none['status'] === 'nothing_to_refund' && !$gateway->calls && !rf_rows($db, "SELECT * FROM {$p}billing_refunds"), 'zero is no call and no record');

// a failed call may be retried, with the same amount and the same request id
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$gateway->replies = array(array('success' => false, 'error' => 'paypal_refund_failed', 'http_code' => 500));
$processor = new RefundProcessor($db, $p, $gateway, 'paypal');
$failed = $processor->refund($payment, 30.0, $context);
policy_check($failed['status'] === 'failed' && $failed['error'] === 'paypal_refund_failed', 'a failure is reported and stored');
$retry = $processor->refund($payment, 10.0, $context);
policy_check($retry['status'] === 'refunded' && $retry['amount'] === 30.0 && count($gateway->calls) === 2 && $gateway->calls[1]['idempotency_key'] === $gateway->calls[0]['idempotency_key'], 'the retry uses the stored amount and the same provider request id');
$attempts = rf_rows($db, "SELECT result FROM {$p}billing_refund_attempts ORDER BY attempt_id");
policy_check(array_column($attempts, 'result') === array('failed', 'refunded'), 'both attempts are recorded');

// a gateway that throws is a failure, not a crash
$db = rf_world($p, '');
$thrower = new class implements RefundGatewayInterface {
    public function refund(array $params): array { throw new RuntimeException('network down'); }
};
$result = (new RefundProcessor($db, $p, $thrower, 'paypal'))->refund($payment, 30.0, $context);
policy_check($result['status'] === 'failed' && strpos($result['error'], 'network down') !== false, 'an exception from the gateway is recorded as a failed attempt');

// a row stuck in "pending" (another process, or a crash mid-call) is never sent again
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$db->query("INSERT INTO {$p}billing_refunds (invoice_id, gateway, capture_id, amount, currency, idempotency_key, status, attempts) VALUES (100, 'paypal', '5O190127TN364715T', 30, 'USD', 'refund-invoice-100', 'pending', 1)");
$stuck = (new RefundProcessor($db, $p, $gateway, 'paypal'))->refund($payment, 30.0, $context);
policy_check($stuck['status'] === 'in_progress' && !$gateway->calls, 'a pending refund is not sent a second time');

// the unique key itself refuses a second row
$refused = false;
try {
    $db->query("INSERT INTO {$p}billing_refunds (invoice_id, gateway, capture_id, amount, currency, idempotency_key) VALUES (100, 'paypal', 'X', 1, 'USD', 'k')");
} catch (Throwable $e) {
    $refused = true;
}
policy_check($refused, 'the database refuses a second refund row for the same payment');

// ---- automatic cancellation
$auto = rf_snapshot('prorated', 1);
$db = rf_world($p, $auto);
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
$outcome = cancellation_try_automatic($db, $p, $requestId, $gateway);
$request = rf_rows($db, "SELECT * FROM {$p}billing_cancellation_requests")[0];
$home = rf_rows($db, "SELECT * FROM {$p}server_homes")[0];
policy_check($outcome === 'completed' && $request['status'] === 'completed' && $request['refund_status'] === 'refunded' && (float)$request['refund_amount'] === 30.0, 'automatic policy refunds the first-30-days amount and completes the request');
policy_check($home['billing_status'] === 'cancelled' && (int)$home['billing_enabled'] === 0 && count($gateway->calls) === 1, 'the service is ended and the gateway was called once');
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'review' && count($gateway->calls) === 1, 'running the automatic step again changes nothing');

// switch off (today's default): nothing happens until an administrator approves
$db = rf_world($p, rf_snapshot('prorated', 0));
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'review' && !$gateway->calls, 'with the switch off the request waits for an administrator');
policy_check(rf_rows($db, "SELECT status FROM {$p}billing_cancellation_requests")[0]['status'] === 'pending', 'and stays pending');
// an order from before snapshots behaves the same
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'review' && !$gateway->calls, 'an order with no snapshot waits for an administrator');

// the payment does not support it: queue with the reason
$db = rf_world($p, $auto, 'manual', 'manual-admin-invoice-100');
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'review' && !$gateway->calls, 'a manually paid invoice is not refunded automatically');
$request = rf_rows($db, "SELECT * FROM {$p}billing_cancellation_requests")[0];
policy_check($request['status'] === 'pending' && $request['refund_status'] === 'manual_required' && strpos($request['note'], 'Needs an administrator') === 0, 'it is marked manual_required with the reason');

// end of term is never automatic
$db = rf_world($p, $auto);
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p, 'end_of_term');
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'review' && !$gateway->calls, 'an end-of-term request still needs an administrator');

// guarantee window passed: nothing to pay, so an administrator decides
$db = rf_world($p, rf_snapshot('guarantee_7', 1));
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'review' && !$gateway->calls, 'a 7-day guarantee after 10 days is not paid automatically');

// a failed automatic refund leaves the service running and the request open for an administrator
$db = rf_world($p, $auto);
$gateway = new StubRefundGateway();
$gateway->replies = array(array('success' => false, 'error' => 'paypal_refund_failed'));
$requestId = rf_request($db, $p);
policy_check(cancellation_try_automatic($db, $p, $requestId, $gateway) === 'failed', 'a failed automatic refund is reported');
$home = rf_rows($db, "SELECT * FROM {$p}server_homes")[0];
$request = rf_rows($db, "SELECT * FROM {$p}billing_cancellation_requests")[0];
policy_check($home['billing_status'] === 'Active' && $request['status'] === 'failed', 'the service was not cancelled and the request can be retried');
// the administrator retries: the refund is made once, with the same request id
$row = cancellation_row($db, $p, $requestId);
list($ok, $message) = cancellation_approve_refund($db, $p, $row, 30.0, 1, $gateway, 'paypal', 'admin');
policy_check($ok && count($gateway->calls) === 2 && $gateway->calls[0]['idempotency_key'] === $gateway->calls[1]['idempotency_key'], 'the administrator retry reuses the refund record');
list($ok2) = cancellation_approve_refund($db, $p, cancellation_row($db, $p, $requestId), 30.0, 1, $gateway, 'paypal', 'admin');
policy_check(!$ok2 && count($gateway->calls) === 2, 'approving again (double click) is refused and does not call the gateway');

// administrator approval caps the amount at what was paid
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
list($ok) = cancellation_approve_refund($db, $p, cancellation_row($db, $p, $requestId), 999.0, 1, $gateway, 'paypal', 'admin');
policy_check($ok && $gateway->calls[0]['amount'] === 30.0, 'the administrator cannot refund more than was paid');
// and a refund of 0 just cancels
$db = rf_world($p, '');
$gateway = new StubRefundGateway();
$requestId = rf_request($db, $p);
list($ok) = cancellation_approve_refund($db, $p, cancellation_row($db, $p, $requestId), 0.0, 1, $gateway, 'paypal', 'admin');
policy_check($ok && !$gateway->calls && rf_rows($db, "SELECT billing_status FROM {$p}server_homes")[0]['billing_status'] === 'cancelled', 'approving with no refund cancels without calling the gateway');

// ---- the snapshot is the customer's terms: changing the live policy later changes nothing
$db = rf_world($p, rf_snapshot('guarantee_30', 0));
$db->query("INSERT INTO {$p}billing_config (game_key, refund_policy, refund_auto) VALUES (NULL, 'none', 1)");
$row = cancellation_row($db, $p, rf_request($db, $p));
$assess = cancellation_assess($row, $now);
policy_check($assess['snapshot']['refund']['preset'] === 'guarantee_30' && $assess['quote']['amount'] === 30.0, 'the order keeps its 30-day guarantee after the live policy became "no refunds"');

exit(($policyFailures ?? 0) > 0 ? 1 : 0);

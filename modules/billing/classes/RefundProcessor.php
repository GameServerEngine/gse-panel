<?php
require_once __DIR__ . '/RefundGatewayInterface.php';
require_once __DIR__ . '/../includes/policies.php';

/**
 * Sends one refund to the payment provider, at most once per paid invoice.
 *
 * Every refund has one row in billing_refunds. The table has a UNIQUE key on invoice_id, so a second
 * refund for the same payment cannot even be created: a double click, a retry or a cron rerun finds
 * the first row and uses it. A row moves through these states:
 *
 *   queued    created, nothing sent yet
 *   pending   claimed by one process, the provider is being called (or the process died mid-call)
 *   refunded  the provider confirmed. Final.
 *   failed    the provider refused or could not be reached. May be tried again.
 *
 * Only one process can move a row from queued/failed to pending (a single UPDATE that checks the old
 * state), and only that process calls the provider. A row left in "pending" by a crash is never
 * retried automatically, because the provider may already have paid: an administrator checks it.
 * The same provider request id is used for every try of one row, so even a retry of a failed call
 * cannot refund twice at the provider.
 *
 * Every call is written to billing_refund_attempts, with the result.
 */
class RefundProcessor
{
    private $db;
    private $prefix;
    private $gateway;
    private $gatewayName;

    public function __construct(mysqli $db, string $prefix, RefundGatewayInterface $gateway, string $gatewayName)
    {
        $this->db = $db;
        $this->prefix = $prefix;
        $this->gateway = $gateway;
        $this->gatewayName = $gatewayName;
    }

    /**
     * Refund an invoice's payment.
     *   $payment  invoice_id, capture_id, paid (what was paid), currency
     *   $amount   what the policy or the administrator wants to refund
     *   $context  request_id, order_id, home_id, source ('auto' or 'admin')
     * Returns array(status, refund_id, amount, txid, error) with status:
     *   refunded, already_refunded, in_progress, failed, nothing_to_refund
     */
    public function refund(array $payment, float $amount, array $context): array
    {
        $invoiceId = (int)$payment['invoice_id'];
        $row = $this->findByInvoice($invoiceId);
        if ($row === null) {
            $cap = policy_refund_cap($amount, (float)$payment['paid'], 0.0);
            if ($cap <= 0) {
                return $this->result('nothing_to_refund', null);
            }
            $row = $this->createRow($payment, $cap, $context);
        }
        if ($row['status'] === 'refunded') {
            return $this->result('already_refunded', $row);
        }
        if ($row['status'] === 'pending') {
            return $this->result('in_progress', $row);
        }
        if (!$this->claim((int)$row['refund_id'])) {
            return $this->result('in_progress', $row);
        }
        return $this->callGateway($row, (string)$payment['capture_id']);
    }

    /** The refund row of one invoice, or null. */
    public function findByInvoice(int $invoiceId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM `{$this->prefix}billing_refunds` WHERE invoice_id = ? LIMIT 1");
        $stmt->bind_param('i', $invoiceId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        return $row ?: null;
    }

    /**
     * Writes the queued row. If another process wrote it first, the UNIQUE key refuses ours and we
     * use theirs. The amount is capped by what was paid, and it stays fixed for every later try.
     */
    private function createRow(array $payment, float $amount, array $context): array
    {
        $invoiceId = (int)$payment['invoice_id'];
        $now = time();
        $key = 'refund-invoice-' . $invoiceId;
        $stmt = $this->db->prepare(
            "INSERT INTO `{$this->prefix}billing_refunds`
             (invoice_id, request_id, order_id, home_id, gateway, capture_id, amount, currency, idempotency_key, status, source, attempts, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'queued', ?, 0, ?, ?)"
        );
        $requestId = (int)($context['request_id'] ?? 0);
        $orderId = (int)($context['order_id'] ?? 0);
        $homeId = (int)($context['home_id'] ?? 0);
        $captureId = (string)$payment['capture_id'];
        $currency = (string)$payment['currency'];
        $source = (string)($context['source'] ?? 'admin');
        $stmt->bind_param('iiiissdsssii', $invoiceId, $requestId, $orderId, $homeId, $this->gatewayName, $captureId, $amount, $currency, $key, $source, $now, $now);
        try {
            $stmt->execute();
        } catch (Throwable $e) {
            // The unique key refused a second row: someone else already created it. Use that one.
        }
        $stmt->close();
        $row = $this->findByInvoice($invoiceId);
        if ($row === null) {
            throw new RuntimeException('The refund record could not be created.');
        }
        return $row;
    }

    /** Moves a row to pending. Returns true for exactly one caller. */
    private function claim(int $refundId): bool
    {
        $now = time();
        $stmt = $this->db->prepare(
            "UPDATE `{$this->prefix}billing_refunds` SET status = 'pending', attempts = attempts + 1, updated_at = ?
             WHERE refund_id = ? AND status IN ('queued', 'failed')"
        );
        $stmt->bind_param('ii', $now, $refundId);
        $stmt->execute();
        $claimed = $stmt->affected_rows === 1;
        $stmt->close();
        return $claimed;
    }

    private function callGateway(array $row, string $captureId): array
    {
        $refundId = (int)$row['refund_id'];
        $attemptId = $this->startAttempt($refundId, (int)$row['attempts'] + 1, (float)$row['amount']);
        try {
            $reply = $this->gateway->refund(array(
                'capture_id' => $captureId,
                'amount' => (float)$row['amount'],
                'currency' => (string)$row['currency'],
                'idempotency_key' => (string)$row['idempotency_key'],
            ));
        } catch (Throwable $e) {
            $reply = array('success' => false, 'error' => 'gateway_exception: ' . $e->getMessage());
        }
        $worked = !empty($reply['success']);
        $txid = $worked ? (string)($reply['transaction_id'] ?? '') : '';
        $error = $worked ? '' : substr((string)($reply['error'] ?? 'refund_failed'), 0, 240);
        $this->finishAttempt($attemptId, $worked ? 'refunded' : 'failed', $error, $txid, (int)($reply['http_code'] ?? 0));
        $this->finishRow($refundId, $worked ? 'refunded' : 'failed', $txid, $error);
        return $this->result($worked ? 'refunded' : 'failed', $this->findById($refundId));
    }

    private function startAttempt(int $refundId, int $number, float $amount): int
    {
        $now = time();
        $stmt = $this->db->prepare(
            "INSERT INTO `{$this->prefix}billing_refund_attempts` (refund_id, attempt_no, amount, started_at, result)
             VALUES (?, ?, ?, ?, 'started')"
        );
        $stmt->bind_param('iidi', $refundId, $number, $amount, $now);
        $stmt->execute();
        $id = (int)$stmt->insert_id;
        $stmt->close();
        return $id;
    }

    private function finishAttempt(int $attemptId, string $result, string $error, string $txid, int $httpCode): void
    {
        $now = time();
        $stmt = $this->db->prepare(
            "UPDATE `{$this->prefix}billing_refund_attempts` SET finished_at = ?, result = ?, error = ?, response_txid = ?, http_code = ?
             WHERE attempt_id = ?"
        );
        $stmt->bind_param('isssii', $now, $result, $error, $txid, $httpCode, $attemptId);
        $stmt->execute();
        $stmt->close();
    }

    private function finishRow(int $refundId, string $status, string $txid, string $error): void
    {
        $now = time();
        $stmt = $this->db->prepare(
            "UPDATE `{$this->prefix}billing_refunds` SET status = ?, refund_txid = ?, error = ?, updated_at = ? WHERE refund_id = ?"
        );
        $stmt->bind_param('sssii', $status, $txid, $error, $now, $refundId);
        $stmt->execute();
        $stmt->close();
    }

    private function findById(int $refundId): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM `{$this->prefix}billing_refunds` WHERE refund_id = ? LIMIT 1");
        $stmt->bind_param('i', $refundId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        return $row ?: null;
    }

    private function result(string $status, ?array $row): array
    {
        return array(
            'status' => $status,
            'refund_id' => (int)($row['refund_id'] ?? 0),
            'amount' => (float)($row['amount'] ?? 0),
            'txid' => (string)($row['refund_txid'] ?? ''),
            'error' => (string)($row['error'] ?? ''),
        );
    }
}

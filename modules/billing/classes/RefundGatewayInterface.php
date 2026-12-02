<?php
/**
 * The one thing the refund code needs from a payment provider: send money back.
 * PaymentGatewayInterface extends this, so PayPal, Stripe and the manual gateway all fit.
 * Tests pass a stub that implements only this interface, so no test ever reaches the network.
 */
interface RefundGatewayInterface
{
    /**
     * Refund part or all of a captured payment.
     * @param array $params { capture_id, amount, currency, idempotency_key }
     * @return array { success: bool, status?: string, transaction_id?: string, error?: string, http_code?: int }
     */
    public function refund(array $params): array;
}

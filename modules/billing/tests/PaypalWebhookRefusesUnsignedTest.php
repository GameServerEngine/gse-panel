<?php
// The PayPal webhook must never process an event it cannot verify.
$src = file_get_contents(__DIR__ . '/../paypal/webhook.php');
$check = strpos($src, 'if (empty($webhook_id))');
$verify = strpos($src, '$verified = wh_verify_signature(');
$process = strpos($src, '$result = wh_process_event(');
if ($check === false || $verify === false || $process === false) {
    throw new RuntimeException('webhook.php no longer has the expected checks');
}
if (!($check < $verify && $verify < $process)) {
    throw new RuntimeException('events must be refused and verified before they are processed');
}
if (strpos($src, 'signature_skipped_no_webhook_id') !== false) {
    throw new RuntimeException('the webhook must not skip verification when no webhook ID is set');
}
if (!preg_match('/if \(empty\(\$webhook_id\)\) \{.*?http_response_code\(503\);.*?exit;/s', $src)) {
    throw new RuntimeException('a missing webhook ID must be refused with 503');
}
echo "PaypalWebhookRefusesUnsignedTest passed\n";

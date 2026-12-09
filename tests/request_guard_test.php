<?php
// Cross-site form refusal. Run: php tests/request_guard_test.php
require __DIR__ . '/../includes/request_guard.php';
$fail = 0; $n = 0;
function t($ok, $name) { global $fail, $n; $n++; if (!$ok) { $fail++; echo "FAIL: $name\n"; } }
$h = array('HTTP_HOST' => 'panel.example.com');
t(!gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'GET', 'HTTP_ORIGIN' => 'https://evil.test')), 'GET is never refused');
t(gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://evil.test')), 'POST from another site is refused');
t(gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST', 'HTTP_REFERER' => 'https://evil.test/x')), 'Referer from another site is refused');
t(gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://example.com.evil.test')), 'look-alike domain is refused');
t(!gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://panel.example.com')), 'same host passes');
t(!gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://order.example.com')), 'sibling subdomain passes');
t(!gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST')), 'no Origin and no Referer (webhooks, agents, API) passes');
t(!gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'null', 'HTTP_REFERER' => 'https://panel.example.com/a')), 'Origin null falls back to Referer');
t(gse_request_is_cross_site($h + array('REQUEST_METHOD' => 'DELETE', 'HTTP_ORIGIN' => 'https://evil.test')), 'DELETE from another site is refused');
t(!gse_request_is_cross_site(array('HTTP_HOST' => '10.255.0.2', 'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://10.255.0.2')), 'IP host matches itself');
t(gse_request_is_cross_site(array('HTTP_HOST' => '10.255.0.2', 'REQUEST_METHOD' => 'POST', 'HTTP_ORIGIN' => 'https://10.255.0.3')), 'other IP refused');
echo "request_guard_test: $n checks, $fail failures\n";
exit($fail ? 1 : 0);

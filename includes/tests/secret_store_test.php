<?php
// Run: php includes/tests/secret_store_test.php   (exit 0 = all passed)
require_once dirname(__DIR__) . '/secret_store.php';
require_once dirname(__DIR__) . '/diagnostics/log_analyzer.php';
$fail = 0;
function ss_check($name, $ok) { global $fail; echo ($ok ? 'PASS' : 'FAIL') . ": $name\n"; if (!$ok) { $fail++; } }

$m = "user\npass\ndb";
$enc = secret_store_encrypt('sk-test-123', $m);
ss_check('encrypted form has the prefix and hides the secret', secret_store_is_encrypted($enc) && strpos($enc, 'sk-test-123') === false);
ss_check('round trip', secret_store_decrypt($enc, $m) === 'sk-test-123');
ss_check('two encryptions differ (random iv)', secret_store_encrypt('sk-test-123', $m) !== $enc);
ss_check('wrong key reads as empty', secret_store_decrypt($enc, "user\nother\ndb") === '');
ss_check('tampered value reads as empty', secret_store_decrypt(substr($enc, 0, -3) . 'AAA', $m) === '');
ss_check('old plain value still works', secret_store_decrypt('plain-old-key', $m) === 'plain-old-key');
ss_check('encrypting twice does not double wrap', secret_store_encrypt($enc, $m) === $enc);
ss_check('empty stays empty', secret_store_encrypt('', $m) === '' && secret_store_decrypt('', $m) === '');
ss_check('garbage after prefix reads as empty', secret_store_decrypt('enc:v1:%%%', $m) === '');

$GLOBALS['db_user'] = 'u'; $GLOBALS['db_pass'] = 'p'; $GLOBALS['db_name'] = 'n';
$stored = secret_store_encrypt('sk-live-9');
$cfg = log_ai_config(array('log_ai_provider' => 'openai', 'log_ai_endpoint' => 'https://api.example.com/v1/chat/completions', 'log_ai_model' => 'm', 'log_ai_key' => $stored));
ss_check('log analyzer config decrypts the stored key', is_array($cfg) && $cfg['key'] === 'sk-live-9');
$cfg = log_ai_config(array('log_ai_provider' => 'openai', 'log_ai_endpoint' => 'https://api.example.com/v1/chat/completions', 'log_ai_model' => 'm', 'log_ai_key' => 'old-plain'));
ss_check('log analyzer config still accepts an old plain key', is_array($cfg) && $cfg['key'] === 'old-plain');
$GLOBALS['db_pass'] = 'changed';
ss_check('after a database password change the key reads as not set', log_ai_config(array('log_ai_provider' => 'openai', 'log_ai_endpoint' => 'https://api.example.com/v1/chat/completions', 'log_ai_model' => 'm', 'log_ai_key' => $stored)) === null);
echo $fail ? "$fail failed\n" : "All secret store tests passed.\n";
exit($fail ? 1 : 0);

<?php
// With the panel setting "Remote query" on, LGSL asks the game host's agent to run the query. When the agent gives no answer
// the query must count as "not answering" and the page must keep loading; it used to exit() with "REMOTE LGSL: BAD RESPONSE".
// Run: php includes/tests/lgsl_remote_query_failure_test.php   (no database, no network)
$tmp = sys_get_temp_dir() . '/lgsl_remote_test_' . getmypid();
mkdir($tmp . '/includes', 0777, true);
file_put_contents($tmp . '/includes/lib_remote.php', '<?php class RemoteLibrary { function __construct() {} function remote_query() { return NULL; } }');
chdir($tmp);
if (!function_exists('get_true_boolean')) { function get_true_boolean($v) { return (bool)$v; } }
require_once(__DIR__ . '/../../protocol/lgsl/lgsl_protocol.php');

$server = array('b' => array('type' => 'source', 'ip' => '127.0.0.1', 'c_port' => 27015, 'q_port' => 27015, 's_port' => 0));
$home = array('agent_ip' => '127.0.0.1', 'agent_port' => 1, 'encryption_key' => 'x', 'timeout' => 1);
$r = lgsl_query_feed($server, 'sp', 0, '', $home);
$ok = ($r === false);
echo ($ok ? 'PASS' : 'FAIL') . " an agent with no answer returns false instead of ending the page\n";
unlink($tmp . '/includes/lib_remote.php'); rmdir($tmp . '/includes'); rmdir($tmp);
echo $ok ? "All passed\n" : "1 FAILED\n";
exit($ok ? 0 : 1);

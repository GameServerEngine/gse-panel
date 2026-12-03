<?php
// The panel side of the native rsync install RPCs: argument order against the agent contract,
// every kind of reply, the capability check and the installation status reader. No network:
// a RemoteLibrary whose postRequest answers with a canned reply.
chdir(dirname(__DIR__));
require_once 'includes/lib_remote.php';
require_once 'includes/installation_state.php';
ini_set('error_log', '/dev/null');

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }

class CannedRemote extends RemoteLibrary
{
	public $sent = array();
	private $reply;
	function __construct($reply) { parent::__construct('127.0.0.1', 12679, 'test-key', 1); $this->reply = $reply; }
	protected function postRequest($request) { $this->sent[] = $request; return is_callable($this->reply) ? call_user_func($this->reply, $request) : $this->reply; }
}

// The decoded parameters of the last request, or the method name.
function sent_call($remote)
{
	$method = '';
	$params = xmlrpc_decode_request(end($remote->sent), $method);
	$enc = new Crypt_XXTEA();
	$enc->setKey('test-key');
	$plain = array_map(function ($p) use ($enc) { return base64_decode($enc->decrypt(base64_decode($p))); }, $params);
	return array($method, $plain);
}

function start($reply)
{
	$remote = new CannedRemote($reply);
	$outcome = $remote->start_rsync_install_v2(42, '/srv/gse/42', 'fixture_repo', 'rsync://files.vpn.isaserver.net/repository/games/fixture_repo/linux/',
		'/srv/gse/42/gamefiles/bin', '/srv/gse/42/gamefiles/bin/server', "pre line 1\npre line 2", 'post', 'server.cfg', "server.cfg\nsaves/", 'install');
	return array($outcome, $remote);
}
function b64_reply($fields) { return array_map('base64_encode', $fields); }

// 1. Argument order: the contract table of the agent (Linux repo, read only) when it is there, else the known order.
$expected = array('home_id', 'management_home', 'game_key', 'rsync_source', 'exec_folder_path', 'exec_path', 'precmd', 'postcmd', 'files_to_lock_unlock', 'protected_files', 'install_mode');
$agent_doc = '/home/dev/projects/gse-agent-linux-unified-install/docs/features/unified-game-installation.md';
if (is_readable($agent_doc) && preg_match_all('/^\| (\d+) \| `(\w+)` \|/m', file_get_contents($agent_doc), $m) && count($m[2]) >= 11) {
	check('argument order equals the agent contract table', array_slice($m[2], 0, 11) === $expected);
} else {
	echo "SKIP agent contract document not readable here, the built-in order is used\n";
}
list($outcome, $remote) = start(1);
list($method, $plain) = sent_call($remote);
check('method is start_rsync_install_v2', $method === 'start_rsync_install_v2');
check('11 arguments plus the encryption check', count($plain) === 12 && $plain[11] === 'Encryption checking OK');
check('arguments are in contract order, each encrypted', array_slice($plain, 0, 11) === array('42', '/srv/gse/42', 'fixture_repo',
	'rsync://files.vpn.isaserver.net/repository/games/fixture_repo/linux/', '/srv/gse/42/gamefiles/bin', '/srv/gse/42/gamefiles/bin/server',
	"pre line 1\npre line 2", 'post', 'server.cfg', "server.cfg\nsaves/", 'install'));

// 2. Replies: only an integer 1 is an acceptance.
$cases = array(
	array(1, 'accepted'), array(0, 'rejected'), array(-1, 'start_failed'), array('Bad Encryption Key', 'bad_key'),
	array(null, 'no_reply'), array(array('faultCode' => 1, 'faultString' => 'Undefined subroutine'), 'agent_fault'),
	array('1', 'unexpected_reply'), array(true, 'unexpected_reply'), array(2, 'unexpected_reply'), array(-5, 'unexpected_reply'),
	array(1.0, 'unexpected_reply'), array(array('1'), 'unexpected_reply'), array('', 'unexpected_reply'),
);
foreach ($cases as $case) {
	list($outcome) = start($case[0]);
	check('reply ' . json_encode($case[0]) . ' is ' . $case[1], $outcome === $case[1]);
}
$accepted_outcomes = 0;
foreach ($cases as $case) { list($outcome) = start($case[0]); $accepted_outcomes += $outcome === 'accepted' ? 1 : 0; }
check('exactly one reply counts as accepted', $accepted_outcomes === 1);

// 3. Capability, built on agent_version.
function capability($fields) { return (new CannedRemote(b64_reply($fields)))->rsync_install_capability(); }
check('both flags 1 is supported', capability(array('success' => '1', 'rsync_install_v2' => '1', 'install_contract' => '1'))['supported'] === true);
$old = capability(array('success' => '1', 'version' => '2.34.0'));
check('old agent without the flags is not supported, with a clear code', !$old['supported'] && $old['error_code'] === 'agent_lacks_rsync_install' && $old['message'] !== '');
check('install_contract 2 is not supported', !capability(array('success' => '1', 'rsync_install_v2' => '1', 'install_contract' => '2'))['supported']);
check('v2 flag 0 is not supported', !capability(array('success' => '1', 'rsync_install_v2' => '0', 'install_contract' => '1'))['supported']);
$fault = (new CannedRemote(array('faultCode' => 1, 'faultString' => 'no such method')))->rsync_install_capability();
check('fault on agent_version is not supported', !$fault['supported'] && $fault['error_code'] === 'agent_version_unavailable');
check('no answer on agent_version is not supported', !(new CannedRemote(null))->rsync_install_capability()['supported']);
check('a plain number on agent_version is not supported', !(new CannedRemote(1))->rsync_install_capability()['supported']);

// 4. installation_status and installation_cancel: arguments and decoding.
$status_reply = b64_reply(array('success' => '1', 'status' => 'ok', 'installation_id' => 'i-1', 'state' => 'downloading', 'phase' => 'rsync',
	'progress_percent' => '37', 'log_tail' => 'sending file list', 'installation_json' => '{"last_rejection":{"error_code":"installation_in_progress","error_message":"busy"}}'));
$remote = new CannedRemote($status_reply);
$reply = $remote->installation_status(42, 'i-1');
list($method, $plain) = sent_call($remote);
check('installation_status sends home_id, installation_id, then the check', $method === 'installation_status' && $plain === array('42', 'i-1', 'Encryption checking OK'));
$read = installation_status_read($reply);
check('status is decoded', $read['found'] && $read['state'] === 'downloading' && $read['record']['progress_percent'] === '37');
check('rejection reason is read from the record', installation_last_rejection($read) === 'installation_in_progress: busy');
$remote = new CannedRemote($status_reply);
$remote->installation_cancel(42);
list($method, $plain) = sent_call($remote);
check('installation_cancel sends an empty installation id when none is given', $method === 'installation_cancel' && $plain === array('42', '', 'Encryption checking OK'));
$not_found = installation_status_read((new CannedRemote(b64_reply(array('success' => '0', 'status' => 'not_found', 'message' => 'none'))))->installation_status(42));
check('not_found is no record and no error', !$not_found['found'] && $not_found['error'] === '');
foreach (array('fault' => array('faultCode' => 1, 'faultString' => 'x'), 'null' => null, 'number' => 1, 'string' => 'Bad Encryption Key') as $label => $bad) {
	$read = installation_status_read((new CannedRemote($bad))->installation_status(42));
	check("status reply $label is no record with an error", !$read['found'] && $read['error'] !== '');
}
$unknown_state = installation_status_read(b64_reply(array('success' => '1', 'status' => 'ok', 'state' => 'whatever')) + array('success' => true));
check('an unknown state is not a record', !$unknown_state['found']);
$bad_key = installation_status_read((new CannedRemote(b64_reply(array('success' => '0', 'status' => 'bad_encryption', 'message' => 'Bad Encryption Key'))))->installation_status(42));
check('bad key on status is no record', !$bad_key['found'] && $bad_key['error'] !== '');

// 5. State rules.
foreach (array('pending', 'preparing', 'pre_install', 'downloading', 'verifying', 'post_install', 'finalizing') as $state) {
	check("$state is active and not finished", installation_state_is_active($state) && !installation_state_is_completed($state) && !installation_state_is_failure($state));
}
foreach (array('failed', 'cancelled', 'interrupted') as $state) {
	check("$state is a failure, never complete", installation_state_is_failure($state) && !installation_state_is_completed($state) && !installation_state_is_active($state));
	check("update screen shows $state as $state", installation_screen_state(array('found' => true, 'state' => $state, 'record' => array(), 'error' => ''), false) === $state);
}
$none = array('found' => false, 'state' => '', 'record' => array(), 'error' => '');
check('update screen: completed record is completed', installation_screen_state(array('found' => true, 'state' => 'completed', 'record' => array(), 'error' => '') , false) === 'completed');
check('update screen: active record is running even without a screen', installation_screen_state(array('found' => true, 'state' => 'downloading', 'record' => array(), 'error' => ''), false) === 'running');
check('update screen: gone screen without a record is never completed', installation_screen_state($none, false) === 'ended_unverified');
check('update screen: running screen without a record is running', installation_screen_state($none, true) === 'running');
check('a missing, failed or running record is not complete', !installation_status_is_complete($none)
	&& !installation_status_is_complete(array('found' => true, 'state' => 'failed', 'record' => array(), 'error' => ''))
	&& installation_status_is_complete(array('found' => true, 'state' => 'completed', 'record' => array(), 'error' => '')));
exit($fail ? 1 : 0);

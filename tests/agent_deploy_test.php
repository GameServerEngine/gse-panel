<?php
/*
 * Tests for the automatic agent install (includes/ssh_deploy.php, includes/agent_deploy_job.php).
 * No real SSH server is used: the connection and the database are fakes. A few checks run the real
 * `ssh` program against a closed local port to prove the pinned-host-key options are accepted.
 * Run: php tests/agent_deploy_test.php
 */
putenv('GSE_DEPLOY_DIR=' . sys_get_temp_dir() . '/gse-deploy-test-' . getmypid());
require_once dirname(__DIR__) . '/includes/agent_deploy_job.php';
require_once dirname(__DIR__) . '/includes/port_allocator.php';

function t_assert($ok, $message)
{
	if (!$ok) {
		fwrite(STDERR, "FAIL: $message\n");
		exit(1);
	}
	echo "ok - $message\n";
}

/* A database that keeps just what the job code reads and writes. */
class DeployFakeDb
{
	public $job = array();
	public $servers = array();
	public $reservations = array();
	public $queries = array();

	public function realEscapeSingle($v) { return addslashes((string)$v); }

	public function query($sql)
	{
		$this->queries[] = $sql;
		if (strpos($sql, 'INSERT INTO `DB_PREFIXagent_deploy_job`') !== false) {
			$this->job = array('job_id' => 1, 'state' => 'queued', 'steps_done' => '', 'log' => '', 'claim_token' => '',
				'locked_until' => 0, 'attempts' => 0, 'deadline' => PHP_INT_MAX, 'step' => '', 'enable_sales' => 0,
				'ssh_host' => '10.255.0.7', 'ssh_port' => 22, 'mgmt_ip' => '10.255.0.7', 'public_ip' => '203.0.113.9',
				'panel_url' => 'https://panel.example.test', 'name' => 'node3', 'remote_server_id' => null);
			preg_match("/VALUES \('([^']*)','linux','([^']*)',(\d+),'([^']*)','([^']*)','([^']*)'/", $sql, $m);
			$this->job['enable_sales'] = preg_match("/'queued'/", $sql) && preg_match("/'[^']*',(\d),'queued'/", $sql, $e) ? (int)$e[1] : 0;
			$this->job['host_key'] = $m[6];
			$this->job['ssh_user'] = $m[4];
			return true;
		}
		if (preg_match("/UPDATE `DB_PREFIXagent_deploy_job`\s+SET state='running'.*claim_token='([a-f0-9]+)'.*WHERE job_id=(\d+) AND/s", $sql, $m)) {
			if ($this->job['state'] === 'queued' || ($this->job['state'] === 'running' && $this->job['locked_until'] < time())) {
				$this->job['state'] = 'running';
				$this->job['claim_token'] = $m[1];
				$this->job['locked_until'] = time() + DEPLOY_LOCK_SECONDS;
			}
			return true;
		}
		if (preg_match("/SET log=RIGHT\(CONCAT\(IFNULL\(log,''\),'(.*)'\),200000\)/s", $sql, $m)) {
			$this->job['log'] .= stripslashes($m[1]);
			return true;
		}
		if (preg_match("/UPDATE `DB_PREFIXagent_deploy_job` SET (.*), updated_at=\d+ WHERE/s", $sql, $m)) {
			preg_match_all("/`([a-z_]+)`='((?:[^'\\\\]|\\\\.)*)'/", $m[1], $pairs, PREG_SET_ORDER);
			foreach ($pairs as $p) {
				$this->job[$p[1]] = stripslashes($p[2]);
			}
			return true;
		}
		if (strpos($sql, 'UPDATE `DB_PREFIXremote_servers` SET install_enabled=') !== false) {
			preg_match('/install_enabled=(\d) WHERE remote_server_id=(\d+)/', $sql, $m);
			$this->servers[(int)$m[2]]['install_enabled'] = (int)$m[1];
			return true;
		}
		if (strpos($sql, 'static_port_reservations') !== false) {
			preg_match("/'([^']+)', 'single_port', (\d+), (\d+)/", $sql, $m);
			$this->reservations[$m[1]] = (int)$m[2];
			return true;
		}
		return true;
	}

	public function resultQuery($sql)
	{
		if (strpos($sql, 'LAST_INSERT_ID') !== false) {
			return array(array('id' => 1));
		}
		if (strpos($sql, 'FROM `DB_PREFIXagent_deploy_job`') !== false) {
			return array($this->job);
		}
		return false;
	}

	public function getRemoteServers() { return array_values($this->servers); }

	public function addRemoteServer($ip, $name, $user, $port, $ftp_ip, $ftp_port, $key, $timeout, $nat, $public)
	{
		$id = count($this->servers) + 1;
		$this->servers[$id] = array('remote_server_id' => $id, 'agent_ip' => $ip, 'agent_port' => $port,
			'encryption_key' => $key, 'install_enabled' => 1, 'display_public_ip' => $public);
		return $id;
	}
}

/* Records every fixed step it is asked to run. */
class DeployFakeConn
{
	public $steps = array();
	public $stdin = array();
	public $values = array();
	public $uploads = array();
	public $closed = false;
	public $fail_step = '';
	public $os = "ID=ubuntu\nVERSION_ID=\"24.04\"\n";

	public function step($name, array $values = array(), $timeout = 60, $stdin = '')
	{
		$this->steps[] = $name;
		$this->stdin[$name] = $stdin;
		$this->values[$name] = $values;
		if (in_array($name, (array)$this->fail_step, true)) {
			return array(1, 'sudo: a password is required');
		}
		if ($name === 'os_info') {
			return array(0, $this->os);
		}
		return array(0, $name === 'arch' ? "x86_64\n" : '');
	}

	public function upload($local, $name, $mode, $timeout)
	{
		$this->uploads[] = array($name, $mode, is_file($local) ? file_get_contents($local) : null);
		return array(0, '');
	}

	public function close() { $this->closed = true; }
}

/* A release ZIP like the real one: everything under one folder, the installer inside. */
function deploy_test_zip($installer_text)
{
	$file = tempnam(sys_get_temp_dir(), 'gsezip');
	$zip = new ZipArchive();
	$zip->open($file, ZipArchive::OVERWRITE);
	$zip->addFromString('gse-agent-linux-testing-9.9.9/agent_core.pl', "# agent\n");
	$zip->addFromString('gse-agent-linux-testing-9.9.9/gse-agent-linux-install.sh', $installer_text);
	$zip->close();
	$bytes = file_get_contents($file);
	unlink($file);
	return $bytes;
}

const DEPLOY_TEST_INSTALLER = "#!/bin/bash\n# --key-file --password-file --zip\necho installing\n";
const DEPLOY_TEST_AGENT_PASSWORD = 'AgentUserPw24charsXYZ12';

function deploy_test_context($db, $conn, array $overrides = array())
{
	$zip_bytes = deploy_test_zip(DEPLOY_TEST_INSTALLER);
	$workdir = deploy_cred_dir() . '/work-test';
	@mkdir($workdir, 0700, true);
	$ctx = array(
		'db' => $db, 'job' => $db->job, 'conn' => $conn, 'workdir' => $workdir,
		'secrets' => array('s3cretPass', DEPLOY_TEST_AGENT_PASSWORD), 'agent_password' => DEPLOY_TEST_AGENT_PASSWORD,
		'release' => function () { return array('tag' => 'testing-9.9.9', 'url' => 'https://example.test/a.zip', 'sha256_url' => 'https://example.test/a.zip.sha256'); },
		'fetch' => function ($url, $max, $dest) use ($zip_bytes) {
			file_put_contents($dest, substr($url, -7) === '.sha256' ? hash('sha256', $zip_bytes) . "\n" : $zip_bytes);
			return true;
		},
		'rpc' => function () { return 1; },
		'sleep' => function () {},
		'now' => 'time',
	);
	return array_merge($ctx, $overrides);
}

function deploy_test_new_job($db, array $over = array())
{
	$values = array_merge(array('name' => 'node3', 'ssh_host' => '10.255.0.7', 'ssh_port' => 22, 'ssh_user' => 'deploy',
		'auth_type' => 'password', 'mgmt_ip' => '10.255.0.7', 'public_ip' => '203.0.113.9',
		'panel_url' => 'https://panel.example.test', 'enable_sales' => 0), $over);
	$blob = base64_encode(str_repeat('k', 32));
	$id = deploy_job_create($db, $values, 'ssh-ed25519 ' . $blob, 1, array('password' => 's3cretPass'));
	return $id;
}

/* ---------- validation ---------- */
t_assert(ssh_deploy_valid_host('10.255.0.7') && ssh_deploy_valid_host('node3.example.test'), 'valid hosts accepted');
t_assert(!ssh_deploy_valid_host('-oProxyCommand=x') && !ssh_deploy_valid_host('a b') && !ssh_deploy_valid_host('a;b') && !ssh_deploy_valid_host(''), 'option-looking and shell-looking hosts refused');
t_assert(!ssh_deploy_valid_user('-oFoo') && !ssh_deploy_valid_user('a;b') && ssh_deploy_valid_user('deploy'), 'user names validated');
t_assert(ssh_deploy_valid_port(22) && !ssh_deploy_valid_port(0) && !ssh_deploy_valid_port(70000), 'ports validated');

/* ---------- agent key ---------- */
$keys = array();
for ($i = 0; $i < 200; $i++) {
	$k = ssh_deploy_generate_agent_key($keys);
	if (strlen($k) > 16 || !preg_match('/^[A-Za-z0-9]{16}$/', $k) || in_array($k, $keys, true)) {
		t_assert(false, 'agent key shape and uniqueness');
	}
	$keys[] = $k;
}
t_assert(true, '200 generated agent keys are 16 characters and unique');

/* ---------- fixed steps only, quoting ---------- */
$threw = false;
try { ssh_deploy_remote_steps('rm -rf /'); } catch (InvalidArgumentException $e) { $threw = true; }
t_assert($threw, 'unknown remote step is refused (no arbitrary commands)');
$threw = false;
try { ssh_deploy_remote_steps('run_installer', array('panel_url' => 'https://x.test/$(id)')); } catch (InvalidArgumentException $e) { $threw = true; }
t_assert($threw, 'panel url with shell characters is refused');
$cmd = ssh_deploy_remote_command(ssh_deploy_remote_steps('run_installer', array('panel_url' => 'https://panel.example.test')));
t_assert(strpos($cmd, "'sudo' '-n' 'bash'") === 0, 'installer command is fixed and quoted');
// The real installer's options (gse-agent-linux-install.sh): --panel --key-file --password-file --zip.
t_assert(strpos($cmd, "'--panel' 'https://panel.example.test' '--key-file' '/tmp/gse-agent-deploy/agent.key' '--password-file' '/tmp/gse-agent-deploy/agent.pass' '--zip' '/tmp/gse-agent-deploy/agent.zip'") !== false
	&& strpos($cmd, '--panel-url') === false && strpos($cmd, '--agent-key-file') === false, 'installer is called with the options the real installer has');
t_assert(strpos($cmd, '--key ') === false && strpos($cmd, '--key\'') === false, 'the agent key is never a command line argument');

/* The same contract, read from the real installer in the Linux agent repository when it is checked out. */
$real_installer = '/home/dev/projects/gse-agent-linux/gse-agent-linux-install.sh';
if (is_file($real_installer)) {
	$text = file_get_contents($real_installer);
	$all = true;
	foreach (array('--panel)', '--key-file)', '--password-file)', '--zip)') as $option) {
		$all = $all && strpos($text, $option) !== false;
	}
	t_assert($all, 'the real installer accepts every option the job passes');
}
t_assert(ssh_deploy_quote("a'b") === "'a'\\''b'", 'single quote is escaped');

/* ---------- ssh options: host key pinned, no first-use trust ---------- */
$opts = implode(' ', ssh_deploy_base_options('/tmp/kh', '', true));
t_assert(strpos($opts, 'StrictHostKeyChecking=yes') !== false && strpos($opts, 'UserKnownHostsFile=/tmp/kh') !== false, 'host key checking is strict against the pinned file');
t_assert(strpos($opts, 'PreferredAuthentications=password') !== false && strpos($opts, 'ForwardAgent=no') !== false, 'password auth only, no agent forwarding');
t_assert(strpos(implode(' ', ssh_deploy_base_options('/tmp/kh', '/tmp/id', false)), 'BatchMode=yes') !== false, 'key auth runs in batch mode');

/* ---------- host key helpers ---------- */
$blob = base64_encode('0123456789abcdef');
$scan = "# 10.0.0.1:22 SSH-2.0\n10.0.0.1 ssh-rsa AAAA\n10.0.0.1 ssh-ed25519 $blob\n";
t_assert(ssh_deploy_pick_host_key($scan) === "10.0.0.1 ssh-ed25519 $blob", 'ed25519 key preferred');
t_assert(ssh_deploy_fingerprint("h ssh-ed25519 $blob") === 'SHA256:' . rtrim(base64_encode(hash('sha256', '0123456789abcdef', true)), '='), 'fingerprint is SHA256 of the key blob');
t_assert(ssh_deploy_known_hosts_line('10.255.0.7', 2222, "x ssh-ed25519 $blob") === "[10.255.0.7]:2222 ssh-ed25519 $blob", 'known_hosts line carries the port');

/* ---------- redaction ---------- */
$text = "login with s3cretPass and key ABCDEF1234567890\n-----BEGIN OPENSSH PRIVATE KEY-----\nzzz\n-----END OPENSSH PRIVATE KEY-----";
$clean = ssh_deploy_redact($text, array('s3cretPass', 'ABCDEF1234567890'));
t_assert(strpos($clean, 's3cretPass') === false && strpos($clean, 'ABCDEF') === false && strpos($clean, 'zzz') === false, 'password, agent key and private key are redacted');

/* ---------- request validation ---------- */
$good = array('name' => 'n', 'ssh_host' => '10.255.0.7', 'ssh_user' => 'deploy', 'panel_url' => 'https://p.test/', 'public_ip' => '203.0.113.9');
list($v, $err) = deploy_validate_request($good);
t_assert($err === '' && $v['mgmt_ip'] === '10.255.0.7' && $v['panel_url'] === 'https://p.test', 'good request accepted, mgmt defaults to the SSH address');
list(, $err) = deploy_validate_request(array_merge($good, array('panel_url' => 'http://p.test')));
t_assert($err !== '', 'http panel url refused');
list(, $err) = deploy_validate_request(array_merge($good, array('public_ip' => 'nope')));
t_assert($err !== '', 'bad public ip refused');
list(, $err) = deploy_validate_request(array_merge($good, array('ssh_host' => '203.0.113.9', 'public_ip' => '203.0.113.9')));
t_assert($err === '', 'a public IP can be the SSH address, the agent address and the game IP');
list(, $err) = deploy_validate_request(array('name' => 'g', 'ssh_host' => 'host.example.test', 'ssh_user' => 'root', 'panel_url' => 'https://p.test'));
t_assert($err === '', 'name, address, user and panel address are enough (no public game IP needed)');

/* ---------- credential file ---------- */
deploy_write_credential(77, array('password' => 'x1234'));
t_assert((fileperms(deploy_cred_file(77)) & 0777) === 0600 && (fileperms(deploy_cred_dir()) & 0777) === 0700, 'credential file is 0600 in a 0700 directory');
deploy_delete_credential(77);
t_assert(!is_file(deploy_cred_file(77)), 'credential file removed');

/* ---------- full job, success ---------- */
$db = new DeployFakeDb();
$id = deploy_test_new_job($db, array('enable_sales' => 0));
t_assert(is_file(deploy_cred_file($id)), 'job creation stores the credential file');
$job = deploy_job_claim($db, $id, time());
t_assert($job !== null, 'a queued job can be claimed');
t_assert(deploy_job_claim($db, $id, time()) === null, 'a running job cannot be claimed twice');
$conn = new DeployFakeConn();
$ctx = deploy_test_context($db, $conn, array('job' => $job));
t_assert(deploy_run_job($ctx) === true, 'job runs every step');
t_assert($db->job['state'] === 'succeeded', 'job state is succeeded');
t_assert(count($db->servers) === 1 && strlen($db->servers[1]['encryption_key']) === 16, 'one server row with a 16-character key');
t_assert($db->servers[1]['install_enabled'] === 0, 'sales stay off when not requested');
t_assert($conn->steps === array('probe', 'sudo_check', 'os_info', 'arch', 'mkdir_work', 'run_installer', 'cleanup'), 'remote steps are the fixed list in order');
t_assert(array_column($conn->uploads, 0) === array('gse-agent-linux-install.sh', 'agent.zip', 'agent.key', 'agent.pass'), 'installer, verified ZIP, key file and password file uploaded');
t_assert($conn->uploads[0][2] === DEPLOY_TEST_INSTALLER, 'the installer is the one inside the verified ZIP');
t_assert($conn->uploads[2][2] === $db->servers[1]['encryption_key'] . "\n" && $conn->uploads[3][2] === DEPLOY_TEST_AGENT_PASSWORD . "\n", 'key and agent password go in files (not on the command line)');
t_assert($conn->uploads[2][1] === '0600' && $conn->uploads[3][1] === '0600' && $conn->uploads[0][1] === '0700', 'secret files are uploaded 0600, the installer 0700');
t_assert(glob(deploy_cred_dir() . '/work-test/*') === array(), 'local work folder is emptied when the job ends (ZIP, installer, key files)');
t_assert($conn->closed && !is_file(deploy_cred_file($id)), 'connection closed and credential deleted at the end');
t_assert($db->reservations['GSE agent'] === 12679 && $db->reservations['SSH'] === 22 && $db->reservations['FTP'] === 21, 'agent, SSH and FTP ports reserved so game blocks skip them');
t_assert(strpos($db->job['log'], 's3cretPass') === false && strpos($db->job['log'], $db->servers[1]['encryption_key']) === false, 'job log holds no password and no agent key');t_assert(strpos($db->job['log'], DEPLOY_TEST_AGENT_PASSWORD) === false, 'job log holds no agent user password');

/* ---------- the port allocator really skips the reserved agent port ---------- */
class DeployAllocDb
{
	public function resultQuery($q)
	{
		if (strpos($q, 'static_port_reservations') !== false) {
			return array(array('reservation_id' => 1));
		}
		return array();
	}
	public function realEscapeSingle($v) { return $v; }
}
t_assert(port_allocator_block_has_conflict(new DeployAllocDb(), 'p_', 1, 1, 12600, 12699), 'a block that holds a reserved port is a conflict (12679 is inside 2000-24000)');
t_assert(PORT_ALLOCATOR_RANGE_START === 2000 && PORT_ALLOCATOR_RANGE_END === 24000 && PORT_ALLOCATOR_BLOCK_SIZE === 100, 'allocator still uses blocks of 100 in 2000-24000');

/* ---------- retry is idempotent: same management address reuses the row and key ---------- */
$db2 = new DeployFakeDb();
$db2->servers[1] = array('remote_server_id' => 1, 'agent_ip' => '10.255.0.7', 'agent_port' => 12679, 'encryption_key' => 'Existing12345678', 'install_enabled' => 0);
$id = deploy_test_new_job($db2);
$job = deploy_job_claim($db2, $id, time());
$conn = new DeployFakeConn();
t_assert(deploy_run_job(deploy_test_context($db2, $conn, array('job' => $job))) && count($db2->servers) === 1, 'a retry reuses the existing server row');
t_assert($conn->uploads[2][2] === "Existing12345678\n", 'the retry uses the key already saved');

/* ---------- sales only when asked, and only after verification ---------- */
$db3 = new DeployFakeDb();
$id = deploy_test_new_job($db3, array('enable_sales' => 1));
$job = deploy_job_claim($db3, $id, time());
$ok = deploy_run_job(deploy_test_context($db3, new DeployFakeConn(), array('job' => $job, 'rpc' => function () { return 0; })));
t_assert($ok === false && $db3->servers[1]['install_enabled'] === 0 && $db3->job['state'] === 'failed', 'agent that never answers: job fails and sales stay off');
t_assert(strpos($db3->job['log'], 'did not answer') !== false, 'failure says the agent did not answer');
$db4 = new DeployFakeDb();
$id = deploy_test_new_job($db4, array('enable_sales' => 1));
$job = deploy_job_claim($db4, $id, time());
deploy_run_job(deploy_test_context($db4, new DeployFakeConn(), array('job' => $job)));
t_assert($db4->servers[1]['install_enabled'] === 1, 'sales turn on after verification when the admin asked for it');

/* ---------- failures stop early ---------- */
$db5 = new DeployFakeDb();
$id = deploy_test_new_job($db5);
$job = deploy_job_claim($db5, $id, time());
$conn = new DeployFakeConn();
$conn->fail_step = 'sudo_check';
t_assert(deploy_run_job(deploy_test_context($db5, $conn, array('job' => $job))) === false, 'sudo preflight failure fails the job');
t_assert(count($db5->servers) === 0 && $conn->uploads === array(), 'nothing is registered or uploaded after a sudo failure');
t_assert($conn->steps === array('probe', 'sudo_check', 'cleanup') && !is_file(deploy_cred_file($id)), 'credential removed and remote cleanup attempted after failure');

$db6 = new DeployFakeDb();
$id = deploy_test_new_job($db6);
$job = deploy_job_claim($db6, $id, time());
$conn = new DeployFakeConn();
$conn->os = "ID=fedora\n";
t_assert(deploy_run_job(deploy_test_context($db6, $conn, array('job' => $job))) === false && count($db6->servers) === 0, 'unsupported OS is refused before registering');

$db7 = new DeployFakeDb();
$id = deploy_test_new_job($db7);
$job = deploy_job_claim($db7, $id, time());
$conn = new DeployFakeConn();
$bad = deploy_test_context($db7, $conn, array('job' => $job, 'fetch' => function ($url, $max, $dest) {
	file_put_contents($dest, substr($url, -7) === '.sha256' ? str_repeat('0', 64) : 'tampered');
	return true;
}));
t_assert(deploy_run_job($bad) === false && $conn->uploads === array(), 'a wrong release checksum stops the job before any upload');
t_assert(strpos($db7->job['log'], 'checksum does not match') !== false && count($db7->servers) === 1, 'the checksum failure is logged');

/* An agent release whose installer cannot read secret files is refused (the panel never falls back to --key on the command line). */
$db7b = new DeployFakeDb();
$id = deploy_test_new_job($db7b);
$job = deploy_job_claim($db7b, $id, time());
$conn = new DeployFakeConn();
$old_zip = deploy_test_zip("#!/bin/bash\n# old installer: --panel --key --path --zip\n");
$old = deploy_test_context($db7b, $conn, array('job' => $job, 'fetch' => function ($url, $max, $dest) use ($old_zip) {
	file_put_contents($dest, substr($url, -7) === '.sha256' ? hash('sha256', $old_zip) : $old_zip);
	return true;
}));
t_assert(deploy_run_job($old) === false && $conn->uploads === array() && strpos($db7b->job['log'], 'too old') !== false, 'a release with an old installer is refused with a clear message');

/* The release has no installer, or is not a ZIP. */
$not_zip = 'this is not a zip';
$db7c = new DeployFakeDb();
$id = deploy_test_new_job($db7c);
$job = deploy_job_claim($db7c, $id, time());
$conn = new DeployFakeConn();
$junk = deploy_test_context($db7c, $conn, array('job' => $job, 'fetch' => function ($url, $max, $dest) use ($not_zip) {
	file_put_contents($dest, substr($url, -7) === '.sha256' ? hash('sha256', $not_zip) : $not_zip);
	return true;
}));
t_assert(deploy_run_job($junk) === false && $conn->uploads === array() && strpos($db7c->job['log'], 'not a valid ZIP') !== false, 'a release that is not a ZIP is refused even with a matching checksum');
t_assert(deploy_run_job(deploy_test_context($db7c, new DeployFakeConn(), array('job' => $db7c->job, 'release' => function () { return null; }))) === false, 'no release found fails the job');

$db8 = new DeployFakeDb();
$id = deploy_test_new_job($db8);
$job = deploy_job_claim($db8, $id, time());
$db8->job['deadline'] = time() - 1;
t_assert(deploy_run_job(deploy_test_context($db8, new DeployFakeConn(), array('job' => $job))) === false && strpos($db8->job['log'], 'time limit') !== false, 'job stops at its deadline');

/* ---------- which release asset the job downloads ---------- */
require_once dirname(__DIR__) . '/modules/update/release_source.php';
$rows = array(
	array('tag' => 'working-latest', 'prerelease' => true, 'assets' => array('gse-agent-linux-working-1.zip' => 'https://x/w.zip', 'gse-agent-linux-install.sh' => 'https://x/i.sh')),
	array('tag' => 'testing-2.0.0', 'prerelease' => true, 'assets' => array('gse-agent-linux-testing-2.0.0.zip' => 'https://x/t.zip', 'gse-agent-linux-testing-2.0.0.zip.sha256' => 'https://x/t.zip.sha256', 'gse-agent-linux-install.sh' => 'https://x/i.sh')),
);
$pick = release_pick_asset_with_checksum($rows, 'testing', '/^gse-agent-linux-.*\.zip$/i');
t_assert($pick && $pick['tag'] === 'testing-2.0.0' && $pick['url'] === 'https://x/t.zip' && $pick['sha256_url'] === 'https://x/t.zip.sha256', 'the ZIP of the newest testing release that has a .sha256 is picked');
t_assert(release_pick_asset_with_checksum($rows, 'testing', '/^gse-agent-linux-install\.sh$/') === null, 'the installer script alone is never picked: the release has no .sha256 for it');

$rows_unsorted = array(
	array('tag' => 'testing-1.9.0', 'prerelease' => true, 'assets' => array('gse-agent-linux-testing-1.9.0.zip' => 'https://x/9.zip', 'gse-agent-linux-testing-1.9.0.zip.sha256' => 'https://x/9.sha')),
	array('tag' => 'testing-1.10.0', 'prerelease' => true, 'assets' => array('gse-agent-linux-testing-1.10.0.zip' => 'https://x/10.zip', 'gse-agent-linux-testing-1.10.0.zip.sha256' => 'https://x/10.sha')),
	array('tag' => 'testing-1.8.6', 'prerelease' => true, 'assets' => array('gse-agent-linux-testing-1.8.6.zip' => 'https://x/8.zip', 'gse-agent-linux-testing-1.8.6.zip.sha256' => 'https://x/8.sha')),
);
$pick = release_pick_asset_with_checksum($rows_unsorted, 'stable', '/^gse-agent-linux-.*\.zip$/i');
t_assert($pick && $pick['tag'] === 'testing-1.10.0', 'the highest version wins even when GitHub lists 1.9.0 before 1.10.0 (stable falls back to testing)');

/* ---------- one simple request, and how the login gets root ---------- */
$kb = base64_encode("\0\0\0\x0bssh-ed25519\0\0\0 " . str_repeat('k', 32));
list($v, $err) = deploy_validate_request(array('name' => 'g4', 'ssh_host' => '15.204.131.197', 'ssh_user' => 'root', 'panel_url' => 'https://p.test', 'auth_type' => 'password'));
t_assert($err === '' && $v['mgmt_ip'] === '15.204.131.197', 'the agent address defaults to the SSH address');
$dbj = new DeployFakeDb();
$jid = deploy_job_create($dbj, $v, "ssh-ed25519 $kb", 1, array('password' => 'pw123456'));
t_assert(stripos(end($dbj->queries), 'jump') === false, 'the job row has no jump host columns');
deploy_delete_credential($jid);

$cmd_root = ssh_deploy_remote_command(ssh_deploy_remote_steps('run_installer', array('panel_url' => 'https://p.test', 'privilege' => 'root')));
t_assert(strpos($cmd_root, "'bash' '/tmp/gse-agent-deploy/gse-agent-linux-install.sh'") === 0, 'root runs the installer directly, without sudo');
$cmd_pw = ssh_deploy_remote_command(ssh_deploy_remote_steps('run_installer', array('panel_url' => 'https://p.test', 'privilege' => 'password')));
t_assert(strpos($cmd_pw, "'sudo' '-S' '-p' '' 'bash'") === 0, 'a sudo-password user runs the installer with sudo -S (password on stdin)');
t_assert(strpos($cmd_pw, "'--reinstall'") !== false, 'the installer is told to take over an existing agent or agent user');
t_assert(ssh_deploy_remote_steps('sudo_check_pw') === array('sudo', '-S', '-p', '', 'true'), 'the password sudo check reads the password from stdin');

// root: no sudo check at all, installer run directly
$dbr = new DeployFakeDb();
$id = deploy_test_new_job($dbr, array('ssh_user' => 'root'));
$job = deploy_job_claim($dbr, $id, time());
$conn = new DeployFakeConn();
t_assert(deploy_run_job(deploy_test_context($dbr, $conn, array('job' => $job))) === true, 'a root login installs');
t_assert(!in_array('sudo_check', $conn->steps, true) && !in_array('sudo_check_pw', $conn->steps, true), 'root needs no sudo check');
t_assert(($conn->values['run_installer']['privilege'] ?? '') === 'root' && $conn->stdin['run_installer'] === '', 'root runs the installer as root with nothing on stdin');

// a user whose sudo needs the login password: sudo -n fails, sudo -S with the password works
$dbw = new DeployFakeDb();
$id = deploy_test_new_job($dbw);
$job = deploy_job_claim($dbw, $id, time());
$conn = new DeployFakeConn();
$conn->fail_step = 'sudo_check';
t_assert(deploy_run_job(deploy_test_context($dbw, $conn, array('job' => $job, 'ssh_password' => 's3cretPass'))) === true, 'a user whose sudo needs the login password installs');
t_assert(in_array('sudo_check_pw', $conn->steps, true) && $conn->stdin['sudo_check_pw'] === "s3cretPass\n", 'the password goes to sudo on stdin for the check');
t_assert(($conn->values['run_installer']['privilege'] ?? '') === 'password' && $conn->stdin['run_installer'] === "s3cretPass\n", 'and for the installer, never on a command line');
t_assert(strpos($dbw->job['log'], 's3cretPass') === false, 'the login password is not in the job log');

// no sudo at all: both checks fail, the job stops before anything is uploaded
$dbn = new DeployFakeDb();
$id = deploy_test_new_job($dbn);
$job = deploy_job_claim($dbn, $id, time());
$conn = new DeployFakeConn();
$conn->fail_step = array('sudo_check', 'sudo_check_pw');
t_assert(deploy_run_job(deploy_test_context($dbn, $conn, array('job' => $job, 'ssh_password' => 's3cretPass'))) === false && $conn->uploads === array(), 'a user without sudo fails the job before any upload');

/* ---------- the agent user's password is made per job and only lives in the credential file ---------- */
$dbp = new DeployFakeDb();
$pid = deploy_test_new_job($dbp);
$cred = deploy_read_credential($pid);
t_assert(preg_match('/^[A-Za-z0-9]{24}$/', $cred['agent_password']) === 1, 'a 24-character agent user password is generated for the job');
t_assert(strpos(implode("\n", $dbp->queries), $cred['agent_password']) === false, 'the agent user password is not written to the database');
deploy_delete_credential($pid);

/* ---------- durability: expiry of jobs whose worker died, attempts cap, takeover rules ---------- */
$dbe = new DeployFakeDb();
$eid = deploy_test_new_job($dbe);
t_assert(is_file(deploy_cred_file($eid)), 'queued job has its credential');
class DeployExpireDb extends DeployFakeDb
{
	public function resultQuery($sql)
	{
		if (strpos($sql, "state IN ('queued','running') AND deadline<=") !== false) {
			return array(array('job_id' => 1));
		}
		return parent::resultQuery($sql);
	}
}
$dbx = new DeployExpireDb();
$xid = deploy_test_new_job($dbx);
@mkdir(deploy_workdir($xid), 0700, true);
file_put_contents(deploy_workdir($xid) . '/agent.zip', 'zip');
deploy_expire_jobs($dbx, time() + 1);
t_assert($dbx->job['state'] === 'failed' && !is_file(deploy_cred_file($xid)) && !is_dir(deploy_workdir($xid)), 'an expired job with no worker is failed and its credential and files are deleted');
t_assert(strpos($dbx->job['log'], 'time limit') !== false, 'expiry is written to the job log');
deploy_delete_credential($eid);

$dba = new DeployFakeDb();
$aid = deploy_test_new_job($dba);
$dba->job['state'] = 'running';
$dba->job['locked_until'] = time() + 500;
t_assert(deploy_job_claim($dba, $aid, time()) === null, 'a running job with a live lease is not taken over');
deploy_job_claim($dba, $aid, time(), true);
t_assert(strpos(end($dba->queries), "OR (state='running'))") !== false && strpos(end($dba->queries), 'locked_until<') === false, 'with the process lock held the claim does not wait for the lease');
t_assert(DEPLOY_LOCK_SECONDS > 900, 'the lease is longer than the slowest step (installer, 900 s)');
t_assert(strpos(end($dba->queries), 'attempts<' . DEPLOY_MAX_ATTEMPTS) !== false, 'the claim refuses jobs that used all their attempts');
deploy_delete_credential($aid);

/* ---------- real ssh binary: pinned-host-key options are accepted, refused port fails cleanly ---------- */
$dir = sys_get_temp_dir() . '/gse-deploy-ssh-' . getmypid();
$blob = base64_encode(str_repeat('z', 51));
$real = new SshDeployConnection('127.0.0.1', 1, array('user' => 'deploy', 'password' => 's3cretPass'), "ssh-ed25519 $blob", $dir);
t_assert((fileperms($dir . '/pw') & 0777) === 0600 && (fileperms($dir . '/askpass.sh') & 0777) === 0700, 'password and askpass files are private');
t_assert(strpos(file_get_contents($dir . '/known_hosts'), '[127.0.0.1]:1 ssh-ed25519') === 0, 'known_hosts holds only the pinned key');
list($code, $out) = $real->step('probe', array(), 30);
t_assert($code !== 0 && stripos($out, 'refused') !== false && stripos($out, 'usage:') === false, 'real ssh to a closed port fails with connection refused (options valid)');
t_assert(strpos($out, 's3cretPass') === false, 'password never appears in ssh output');
$real->close();
t_assert(!is_dir($dir), 'connection files removed on close');

echo "All agent deploy tests passed.\n";

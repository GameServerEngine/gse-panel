<?php
/*
 * Automatic agent install: the durable job and its steps.
 *
 * A web request only creates the job (and a 0600 credential file) and starts the worker
 * (scripts/agent_deploy_worker.php). The worker claims the job in the database, so a job
 * that was queued or whose worker died is picked up again (a stale lock expires), and runs
 * the fixed steps below in order. Steps already in steps_done are skipped, which is what
 * makes a retry safe. The whole job stops at its deadline.
 *
 * Linux only. Windows is not supported by this job.
 */
require_once __DIR__ . '/ssh_deploy.php';
require_once __DIR__ . '/game_ip.php';

const DEPLOY_JOB_LIFETIME = 1200;      // seconds; the whole job stops after this
const DEPLOY_LOCK_SECONDS = 300;       // a worker that stops renewing for this long is considered dead
const DEPLOY_AGENT_PORT = 12679;
const DEPLOY_FTP_PORT = 21;
const DEPLOY_STEP_TRIES = 2;

function deploy_steps()
{
	return array('ssh_probe', 'sudo_check', 'os_check', 'register', 'fetch_installer',
		'upload', 'run_installer', 'verify_agent', 'reserve_ports', 'finish');
}

/* Where credential files live: private to the panel user, never inside the web root. */
function deploy_cred_dir()
{
	$dir = getenv('GSE_DEPLOY_DIR');
	return ($dir !== false && $dir !== '') ? $dir : '/var/lib/gse-panel/deploy';
}

function deploy_cred_file($job_id)
{
	return deploy_cred_dir() . '/job-' . (int)$job_id . '.cred';
}

function deploy_write_credential($job_id, array $auth)
{
	$dir = deploy_cred_dir();
	if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
		throw new RuntimeException('Cannot create the deploy credential directory.');
	}
	$old = umask(0077);
	$ok = file_put_contents(deploy_cred_file($job_id), json_encode($auth));
	umask($old);
	if ($ok === false) {
		throw new RuntimeException('Cannot store the job credential.');
	}
	chmod(deploy_cred_file($job_id), 0600);
}

function deploy_read_credential($job_id)
{
	$data = is_file(deploy_cred_file($job_id)) ? json_decode((string)file_get_contents(deploy_cred_file($job_id)), true) : null;
	return is_array($data) ? $data : null;
}

/* Overwrite, then delete. Called whenever a job ends, in any state. */
function deploy_delete_credential($job_id)
{
	$file = deploy_cred_file($job_id);
	if (is_file($file)) {
		@file_put_contents($file, str_repeat("\0", 256));
		@unlink($file);
	}
}

/*
 * Check the form values and return array(clean_values, error). Nothing here touches the network.
 * $input keys: name, ssh_host, ssh_port, ssh_user, auth_type, mgmt_ip, public_ip, panel_url, host_key.
 */
function deploy_validate_request(array $input)
{
	$v = array();
	$v['name'] = trim((string)($input['name'] ?? ''));
	$v['ssh_host'] = trim((string)($input['ssh_host'] ?? ''));
	$v['ssh_port'] = (int)($input['ssh_port'] ?? 22);
	$v['ssh_user'] = trim((string)($input['ssh_user'] ?? ''));
	$v['auth_type'] = (($input['auth_type'] ?? '') === 'key') ? 'key' : 'password';
	$v['mgmt_ip'] = trim((string)($input['mgmt_ip'] ?? '')) !== '' ? trim($input['mgmt_ip']) : $v['ssh_host'];
	$v['public_ip'] = trim((string)($input['public_ip'] ?? ''));
	$v['panel_url'] = rtrim(trim((string)($input['panel_url'] ?? '')), '/');
	$v['enable_sales'] = !empty($input['enable_sales']) ? 1 : 0;

	if ($v['name'] === '' || strlen($v['name']) > 100) {
		return array($v, 'Enter a server name (up to 100 characters).');
	}
	if (!ssh_deploy_valid_host($v['ssh_host']) || !ssh_deploy_valid_port($v['ssh_port'])) {
		return array($v, 'The SSH address or port is not valid.');
	}
	if (!ssh_deploy_valid_user($v['ssh_user'])) {
		return array($v, 'The SSH user name is not valid.');
	}
	if (!ssh_deploy_valid_host($v['mgmt_ip'])) {
		return array($v, 'The management address is not valid.');
	}
	if ($v['public_ip'] !== '' && filter_var($v['public_ip'], FILTER_VALIDATE_IP) === false) {
		return array($v, 'The public game IP is not a valid IP address.');
	}
	if (!preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $v['panel_url'])) {
		return array($v, 'The panel address must be an https:// URL.');
	}
	return array($v, '');
}

/* The agent port must never be a game port and must not be reachable from outside: the panel uses the private address. */
function deploy_management_address_problem($mgmt_ip, $public_ip)
{
	if ($public_ip !== '' && $mgmt_ip === $public_ip) {
		return 'The management address is the same as the public game IP. The agent port (' . DEPLOY_AGENT_PORT
			. ') would be open to the internet. Use the private address for management.';
	}
	return '';
}

function deploy_job_create($db, array $v, $host_key_line, $user_id, array $auth)
{
	$now = time();
	$fp = ssh_deploy_fingerprint($host_key_line);
	if ($fp === '' || strlen($host_key_line) > 2048) {
		throw new InvalidArgumentException('The pinned host key is not valid.');
	}
	// Keep only "keytype base64" so a host name in the pasted line cannot change what is pinned.
	$parts = preg_split('/\s+/', trim($host_key_line));
	$key_only = $parts[count($parts) - 2] . ' ' . $parts[count($parts) - 1];
	$e = array($db, 'realEscapeSingle');
	$sql = sprintf("INSERT INTO `DB_PREFIXagent_deploy_job`
		(name, os, ssh_host, ssh_port, ssh_user, auth_type, host_key, host_key_fp, mgmt_ip, public_ip, panel_url,
		 enable_sales, state, deadline, log, created_by, created_at, updated_at)
		VALUES ('%s','linux','%s',%d,'%s','%s','%s','%s','%s','%s','%s',%d,'queued',%d,'',%d,%d,%d)",
		$e($v['name']), $e($v['ssh_host']), $v['ssh_port'], $e($v['ssh_user']), $v['auth_type'],
		$e($key_only), $e($fp), $e($v['mgmt_ip']), $e($v['public_ip']), $e($v['panel_url']),
		$v['enable_sales'], $now + DEPLOY_JOB_LIFETIME, (int)$user_id, $now, $now);
	$rows = $db->query($sql) ? $db->resultQuery('SELECT LAST_INSERT_ID() AS id') : false;
	$job_id = is_array($rows) ? (int)$rows[0]['id'] : 0;
	if ($job_id < 1) {
		throw new RuntimeException('Could not create the job.');
	}
	deploy_write_credential($job_id, $auth);
	return (int)$job_id;
}

function deploy_job_get($db, $job_id)
{
	$rows = $db->resultQuery(sprintf("SELECT * FROM `DB_PREFIXagent_deploy_job` WHERE job_id=%d", (int)$job_id));
	return (is_array($rows) && !empty($rows)) ? $rows[0] : null;
}

/*
 * Take the job for this worker. Only one worker can win: the UPDATE succeeds only for a queued
 * job, or a running job whose lock ran out. Returns the job row or null.
 */
function deploy_job_claim($db, $job_id, $now)
{
	$token = bin2hex(random_bytes(8));
	$db->query(sprintf("UPDATE `DB_PREFIXagent_deploy_job`
		SET state='running', attempts=attempts+1, locked_until=%d, claim_token='%s', updated_at=%d
		WHERE job_id=%d AND (state='queued' OR (state='running' AND locked_until<%d))",
		$now + DEPLOY_LOCK_SECONDS, $token, $now, (int)$job_id, $now));
	$job = deploy_job_get($db, $job_id);
	return ($job && $job['claim_token'] === $token) ? $job : null;
}

/* Append a redacted line to the job log (kept to 200 KB). */
function deploy_job_log($db, $job_id, $line, array $secrets)
{
	$line = ssh_deploy_redact($line, $secrets);
	$line = date('H:i:s') . ' ' . substr(trim($line), 0, 2000) . "\n";
	$db->query(sprintf("UPDATE `DB_PREFIXagent_deploy_job`
		SET log=RIGHT(CONCAT(IFNULL(log,''),'%s'),200000), updated_at=%d WHERE job_id=%d",
		$db->realEscapeSingle($line), time(), (int)$job_id));
}

function deploy_job_set($db, $job_id, array $columns)
{
	$parts = array();
	foreach ($columns as $name => $value) {
		if (!preg_match('/^[a-z_]+$/', $name)) {
			throw new InvalidArgumentException('bad column');
		}
		$parts[] = '`' . $name . "`='" . $db->realEscapeSingle((string)$value) . "'";
	}
	$db->query(sprintf("UPDATE `DB_PREFIXagent_deploy_job` SET %s, updated_at=%d WHERE job_id=%d",
		implode(',', $parts), time(), (int)$job_id));
}

function deploy_step_done($job, $step)
{
	return in_array($step, array_filter(explode(',', (string)$job['steps_done'])), true);
}

/*
 * Run the job. $ctx holds what steps need and what tests replace:
 *   db, job (row), conn (object with step(), upload()), secrets (strings to redact),
 *   fetch (callable url, max_bytes => body or null), rpc (callable ip, port, key => status int),
 *   sleep (callable seconds), now (callable).
 * Returns true when every step passed.
 */
function deploy_run_job(array $ctx)
{
	$db = $ctx['db'];
	$job_id = (int)$ctx['job']['job_id'];
	$ctx['state'] = array();
	$ok = true;
	foreach (deploy_steps() as $step) {
		$job = deploy_job_get($db, $job_id);
		if (deploy_step_done($job, $step)) {
			continue;
		}
		if (call_user_func($ctx['now']) > (int)$job['deadline']) {
			deploy_job_log($db, $job_id, 'Stopped: the job ran past its time limit.', $ctx['secrets']);
			$ok = false;
			break;
		}
		deploy_job_set($db, $job_id, array('step' => $step, 'locked_until' => call_user_func($ctx['now']) + DEPLOY_LOCK_SECONDS));
		$error = deploy_run_step_with_retry($ctx, $step);
		if ($error !== '') {
			deploy_job_log($db, $job_id, 'FAILED at ' . $step . ': ' . $error, $ctx['secrets']);
			$ok = false;
			break;
		}
		deploy_job_log($db, $job_id, 'ok: ' . $step, $ctx['secrets']);
		deploy_job_set($db, $job_id, array('steps_done' => trim($job['steps_done'] . ',' . $step, ',')));
	}
	deploy_job_finish($ctx, $ok);
	return $ok;
}

function deploy_run_step_with_retry(array &$ctx, $step)
{
	$error = '';
	for ($try = 1; $try <= DEPLOY_STEP_TRIES; $try++) {
		$error = call_user_func_array('deploy_step_' . $step, array(&$ctx));
		if ($error === '' || !deploy_error_is_transient($error)) {
			return $error;
		}
		deploy_job_log($ctx['db'], $ctx['job']['job_id'], 'step ' . $step . ' try ' . $try . ' failed (' . $error . '); retrying', $ctx['secrets']);
		call_user_func($ctx['sleep'], 3);
	}
	return $error;
}

/* Network trouble can pass on a second try. Wrong keys, passwords and sudo rights cannot. */
function deploy_error_is_transient($error)
{
	return (bool)preg_match('/timed out|time limit|connection (reset|refused|closed)|temporarily|could not download/i', $error);
}

/* Always: remove the work folder on the machine (it held the agent key file) and delete the credential. */
function deploy_job_finish(array $ctx, $ok)
{
	$job_id = (int)$ctx['job']['job_id'];
	if (!empty($ctx['conn'])) {
		$ctx['conn']->step('cleanup', array(), 30);
		$ctx['conn']->close();
	}
	deploy_delete_credential($job_id);
	deploy_job_set($ctx['db'], $job_id, array('state' => $ok ? 'succeeded' : 'failed', 'locked_until' => 0));
}

/* ---- steps: each returns '' on success or an error message ---- */

function deploy_remote_error($what, $code, $output, array $secrets)
{
	return $what . ' (exit ' . $code . '): ' . substr(ssh_deploy_redact(trim($output), $secrets), 0, 400);
}

function deploy_step_ssh_probe(array &$ctx)
{
	list($code, $out) = $ctx['conn']->step('probe', array(), 30);
	return $code === 0 ? '' : deploy_remote_error('SSH login failed', $code, $out, $ctx['secrets']);
}

function deploy_step_sudo_check(array &$ctx)
{
	list($code, $out) = $ctx['conn']->step('sudo_check', array(), 30);
	return $code === 0 ? '' : deploy_remote_error('This user cannot run sudo without a password. Add a sudoers rule for it or use root', $code, $out, $ctx['secrets']);
}

function deploy_step_os_check(array &$ctx)
{
	list($code, $out) = $ctx['conn']->step('os_info', array(), 30);
	if ($code !== 0 || !preg_match('/^ID=("?)(ubuntu|debian)\1$/m', $out)) {
		return 'Only Ubuntu and Debian are supported by the automatic install.';
	}
	list($code, $arch) = $ctx['conn']->step('arch', array(), 30);
	return ($code === 0 && trim($arch) === 'x86_64') ? '' : 'Only x86_64 machines are supported (found ' . substr(trim($arch), 0, 20) . ').';
}

/*
 * Idempotent: a server already saved with this management address and port is reused with its
 * key, so a retry never makes a second row. Sales stay off (install_enabled=0) until verified.
 */
function deploy_step_register(array &$ctx)
{
	$db = $ctx['db'];
	$job = $ctx['job'];
	$existing = deploy_find_server($db, $job['mgmt_ip']);
	if ($existing) {
		$id = (int)$existing['remote_server_id'];
		$key = (string)$existing['encryption_key'];
	} else {
		$key = ssh_deploy_generate_agent_key(deploy_keys_in_use($db));
		$use_nat = filter_var($job['mgmt_ip'], FILTER_VALIDATE_IP) && !game_ip_is_public($job['mgmt_ip']) ? 1 : 0;
		$id = (int)$db->addRemoteServer($job['mgmt_ip'], $job['name'], 'gameserver', DEPLOY_AGENT_PORT, '', DEPLOY_FTP_PORT,
			$key, 5, $use_nat, $job['public_ip']);
		if ($id < 1) {
			return 'Could not save the server.';
		}
		$db->query(sprintf("UPDATE `DB_PREFIXremote_servers` SET install_enabled=0 WHERE remote_server_id=%d", $id));
	}
	$ctx['secrets'][] = $key;
	$ctx['state']['agent_key'] = $key;
	$ctx['state']['remote_server_id'] = $id;
	deploy_job_set($db, $job['job_id'], array('remote_server_id' => $id));
	return '';
}

function deploy_find_server($db, $mgmt_ip)
{
	foreach ((array)$db->getRemoteServers() as $row) {
		if (is_array($row) && $row['agent_ip'] === $mgmt_ip && (int)$row['agent_port'] === DEPLOY_AGENT_PORT) {
			return $row;
		}
	}
	return null;
}

function deploy_keys_in_use($db)
{
	$keys = array();
	foreach ((array)$db->getRemoteServers() as $row) {
		if (is_array($row)) {
			$keys[] = (string)$row['encryption_key'];
		}
	}
	return $keys;
}

/* After a restart the key must be read again; steps_done may already contain register. */
function deploy_load_registration(array &$ctx)
{
	if (!empty($ctx['state']['agent_key'])) {
		return true;
	}
	$server = deploy_find_server($ctx['db'], $ctx['job']['mgmt_ip']);
	if (!$server) {
		return false;
	}
	$ctx['state']['agent_key'] = (string)$server['encryption_key'];
	$ctx['state']['remote_server_id'] = (int)$server['remote_server_id'];
	$ctx['secrets'][] = $ctx['state']['agent_key'];
	return true;
}

/*
 * Download the installer script and its .sha256 over https, and check them. The files stay in the
 * job's private local directory. Nothing is run on the panel.
 */
function deploy_step_fetch_installer(array &$ctx)
{
	$release = call_user_func($ctx['release'], 'linux');
	if (!$release) {
		return 'No agent release with gse-agent-linux-install.sh and a .sha256 file was found.';
	}
	foreach (array($release['url'], $release['sha256_url']) as $url) {
		if (strpos($url, 'https://') !== 0) {
			return 'The release asset is not an https URL.';
		}
	}
	$script = call_user_func($ctx['fetch'], $release['url'], 2000000);
	$sum = call_user_func($ctx['fetch'], $release['sha256_url'], 4096);
	if ($script === null || $sum === null) {
		return 'Could not download the installer.';
	}
	if (!preg_match('/\b([a-f0-9]{64})\b/i', $sum, $m) || !hash_equals(strtolower($m[1]), hash('sha256', $script))) {
		return 'The installer checksum does not match. Nothing was uploaded.';
	}
	$path = $ctx['workdir'] . '/gse-agent-linux-install.sh';
	file_put_contents($path, $script);
	chmod($path, 0600);
	$ctx['state']['installer'] = $path;
	$ctx['state']['release_tag'] = (string)$release['tag'];
	return '';
}

function deploy_step_upload(array &$ctx)
{
	if (!deploy_load_registration($ctx)) {
		return 'The server is not registered.';
	}
	if (empty($ctx['state']['installer']) || !is_file($ctx['state']['installer'])) {
		return 'The installer file is missing; run the job again.';
	}
	list($code, $out) = $ctx['conn']->step('mkdir_work', array(), 30);
	if ($code !== 0) {
		return deploy_remote_error('Could not make the work folder', $code, $out, $ctx['secrets']);
	}
	$key_file = $ctx['workdir'] . '/agent.key';
	file_put_contents($key_file, $ctx['state']['agent_key']);
	chmod($key_file, 0600);
	foreach (array(array($ctx['state']['installer'], 'gse-agent-linux-install.sh', '0700'), array($key_file, 'agent.key', '0600')) as $f) {
		list($code, $out) = $ctx['conn']->upload($f[0], $f[1], $f[2], 120);
		if ($code !== 0) {
			@unlink($key_file);
			return deploy_remote_error('SFTP upload failed', $code, $out, $ctx['secrets']);
		}
	}
	@unlink($key_file);
	return '';
}

function deploy_step_run_installer(array &$ctx)
{
	list($code, $out) = $ctx['conn']->step('run_installer', array('panel_url' => $ctx['job']['panel_url']), 600);
	deploy_job_log($ctx['db'], $ctx['job']['job_id'], 'installer output: ' . substr($out, -1500), $ctx['secrets']);
	return $code === 0 ? '' : deploy_remote_error('The installer failed', $code, '', $ctx['secrets']);
}

/* The installer reports back by itself; the job still checks the agent answers over RPC. */
function deploy_step_verify_agent(array &$ctx)
{
	if (!deploy_load_registration($ctx)) {
		return 'The server is not registered.';
	}
	for ($i = 0; $i < 12; $i++) {
		$status = call_user_func($ctx['rpc'], $ctx['job']['mgmt_ip'], DEPLOY_AGENT_PORT, $ctx['state']['agent_key']);
		if ($status === 1) {
			return '';
		}
		if ($status === -1) {
			return 'The agent answered but does not accept the agent key.';
		}
		call_user_func($ctx['sleep'], 5);
	}
	return 'The agent did not answer on ' . $ctx['job']['mgmt_ip'] . ':' . DEPLOY_AGENT_PORT . ' within 60 seconds.';
}

/*
 * Keep management ports out of the game blocks. The block allocator skips any block that holds an
 * active reservation, and the agent port 12679 lies inside the 2000-24000 game range.
 */
function deploy_step_reserve_ports(array &$ctx)
{
	if (!deploy_load_registration($ctx)) {
		return 'The server is not registered.';
	}
	$id = (int)$ctx['state']['remote_server_id'];
	foreach (array('GSE agent' => DEPLOY_AGENT_PORT, 'FTP' => DEPLOY_FTP_PORT, 'SSH' => (int)$ctx['job']['ssh_port']) as $name => $port) {
		$ctx['db']->query(sprintf("INSERT IGNORE INTO `DB_PREFIXstatic_port_reservations`
			(scope, remote_server_id, service_name, reservation_type, port_start, port_end, protocol, source, status, notes)
			VALUES ('remote_server', %d, '%s', 'single_port', %d, %d, 'tcp', 'policy', 'active', 'Added by the automatic agent install')",
			$id, $ctx['db']->realEscapeSingle($name), $port, $port));
	}
	return '';
}

/* Sales stay off unless the admin asked for them and the agent was verified (this step runs after verify_agent). */
function deploy_step_finish(array &$ctx)
{
	if (!deploy_load_registration($ctx)) {
		return 'The server is not registered.';
	}
	$enable = (int)$ctx['job']['enable_sales'] === 1 ? 1 : 0;
	$ctx['db']->query(sprintf("UPDATE `DB_PREFIXremote_servers` SET install_enabled=%d WHERE remote_server_id=%d",
		$enable, (int)$ctx['state']['remote_server_id']));
	deploy_job_log($ctx['db'], $ctx['job']['job_id'], 'Agent verified. Sales are ' . ($enable ? 'on' : 'off (turn them on in Billing when ready)') . '.', $ctx['secrets']);
	return '';
}

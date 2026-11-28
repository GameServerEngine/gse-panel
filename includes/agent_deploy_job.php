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

const DEPLOY_JOB_LIFETIME = 1800;      // seconds; the whole job stops after this
const DEPLOY_LOCK_SECONDS = 1000;      // longer than the slowest step (installer 900 s), so a live worker is never taken over
const DEPLOY_MAX_ATTEMPTS = 5;         // a job whose worker keeps dying is failed instead of retried for ever
const DEPLOY_AGENT_PORT = 12679;
const DEPLOY_FTP_PORT = 21;
const DEPLOY_STEP_TRIES = 2;
const DEPLOY_ZIP_MAX_BYTES = 500000000;
const DEPLOY_INSTALLER_NAME = 'gse-agent-linux-install.sh';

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
	$v['jump_host'] = trim((string)($input['jump_host'] ?? ''));
	$v['jump_port'] = (int)($input['jump_port'] ?? 22);
	$v['jump_user'] = trim((string)($input['jump_user'] ?? ''));
	$v['host_key'] = '';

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
	if ($v['jump_host'] !== '') {
		if (!ssh_deploy_valid_host($v['jump_host']) || !ssh_deploy_valid_port($v['jump_port']) || !ssh_deploy_valid_user($v['jump_user'])) {
			return array($v, 'The jump host address, port or user is not valid.');
		}
		// The panel cannot read a private machine's key through the jump host without logging in first,
		// so the admin pastes it from the machine (/etc/ssh/ssh_host_ed25519_key.pub).
		$v['host_key'] = ssh_deploy_clean_pasted_key($input['host_key'] ?? '');
		if ($v['host_key'] === '') {
			return array($v, 'With a jump host, paste the target machine\'s SSH host public key (ssh-ed25519 AAAA...).');
		}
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

/* Keep only "keytype base64" so a host name in a pasted or scanned line cannot change what is pinned. */
function deploy_key_only($key_line)
{
	$parts = preg_split('/\s+/', trim((string)$key_line));
	return count($parts) < 2 ? '' : $parts[count($parts) - 2] . ' ' . $parts[count($parts) - 1];
}

/* The password of the agent user that the installer creates. It ends up in the agent's Config.pm as the sudo password. */
function deploy_generate_agent_password()
{
	$alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	$password = '';
	for ($i = 0; $i < 24; $i++) {
		$password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
	}
	return $password;
}

/*
 * $host_key_line pins the target. $jump_key_line pins the jump host (only when $v['jump_host'] is set).
 * $auth is the SSH login; the agent user's password is made here and kept only in the credential file.
 */
function deploy_job_create($db, array $v, $host_key_line, $user_id, array $auth, $jump_key_line = '')
{
	$now = time();
	$key_only = deploy_key_only($host_key_line);
	$fp = ssh_deploy_fingerprint($key_only);
	if ($fp === '' || strlen($key_only) > 2048) {
		throw new InvalidArgumentException('The pinned host key is not valid.');
	}
	$jump_host = (string)($v['jump_host'] ?? '');
	$jump_key = deploy_key_only($jump_key_line);
	$jump_fp = ssh_deploy_fingerprint($jump_key);
	if ($jump_host !== '' && ($jump_fp === '' || strlen($jump_key) > 2048)) {
		throw new InvalidArgumentException('The pinned jump host key is not valid.');
	}
	$e = array($db, 'realEscapeSingle');
	$sql = sprintf("INSERT INTO `DB_PREFIXagent_deploy_job`
		(name, os, ssh_host, ssh_port, ssh_user, auth_type, host_key, host_key_fp, mgmt_ip, public_ip, panel_url,
		 enable_sales, state, deadline, log, created_by, created_at, updated_at,
		 jump_host, jump_port, jump_user, jump_host_key, jump_host_key_fp)
		VALUES ('%s','linux','%s',%d,'%s','%s','%s','%s','%s','%s','%s',%d,'queued',%d,'',%d,%d,%d,
		 '%s',%d,'%s','%s','%s')",
		$e($v['name']), $e($v['ssh_host']), $v['ssh_port'], $e($v['ssh_user']), $v['auth_type'],
		$e($key_only), $e($fp), $e($v['mgmt_ip']), $e($v['public_ip']), $e($v['panel_url']),
		$v['enable_sales'], $now + DEPLOY_JOB_LIFETIME, (int)$user_id, $now, $now,
		$e($jump_host), $jump_host !== '' ? (int)$v['jump_port'] : 22, $e($v['jump_user'] ?? ''), $e($jump_key), $e($jump_fp));
	$rows = $db->query($sql) ? $db->resultQuery('SELECT LAST_INSERT_ID() AS id') : false;
	$job_id = is_array($rows) ? (int)$rows[0]['id'] : 0;
	if ($job_id < 1) {
		throw new RuntimeException('Could not create the job.');
	}
	$auth['agent_password'] = deploy_generate_agent_password();
	deploy_write_credential($job_id, $auth);
	return (int)$job_id;
}

/* The jump host settings of a job row for SshDeployConnection (empty array = direct connection). */
function deploy_job_jump(array $job)
{
	if ((string)($job['jump_host'] ?? '') === '') {
		return array();
	}
	return array('host' => $job['jump_host'], 'port' => (int)$job['jump_port'], 'user' => $job['jump_user'], 'host_key' => $job['jump_host_key']);
}

/*
 * Jobs past their deadline whose worker is gone (killed, host rebooted) never reach deploy_job_finish.
 * Fail them and delete their credential and work files. Run from the worker's --resume.
 */
function deploy_expire_jobs($db, $now)
{
	$rows = $db->resultQuery(sprintf("SELECT job_id FROM `DB_PREFIXagent_deploy_job`
		WHERE state IN ('queued','running') AND deadline<=%d", (int)$now));
	foreach ((array)$rows as $row) {
		$id = (int)$row['job_id'];
		deploy_job_log($db, $id, 'Stopped: the job ran past its time limit and no worker was running it.', array());
		deploy_delete_credential($id);
		deploy_delete_workdir($id);
		deploy_job_set($db, $id, array('state' => 'failed', 'locked_until' => 0));
	}
}

function deploy_workdir($job_id)
{
	return deploy_cred_dir() . '/work-' . (int)$job_id;
}

/* The work folder holds the downloaded ZIP, the installer and the key files. Delete every file in it. */
function deploy_delete_workdir($job_id)
{
	deploy_delete_dir(deploy_workdir($job_id));
}

function deploy_delete_dir($dir)
{
	foreach ((array)glob($dir . '/*') as $file) {
		if (is_file($file)) {
			@file_put_contents($file, str_repeat("\0", 64));
			@unlink($file);
		}
	}
	@rmdir($dir);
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
function deploy_job_claim($db, $job_id, $now, $holds_process_lock = false)
{
	$token = bin2hex(random_bytes(8));
	// With the database lock of deploy_worker_lock() held, no other worker is alive for this job, so a
	// running job is taken over at once. Without it, only after the lease (locked_until) ran out.
	$running = $holds_process_lock ? "state='running'" : sprintf("state='running' AND locked_until<%d", $now);
	$db->query(sprintf("UPDATE `DB_PREFIXagent_deploy_job`
		SET state='running', attempts=attempts+1, locked_until=%d, claim_token='%s', updated_at=%d
		WHERE job_id=%d AND attempts<%d AND (state='queued' OR (%s))",
		$now + DEPLOY_LOCK_SECONDS, $token, $now, (int)$job_id, DEPLOY_MAX_ATTEMPTS, $running));
	$job = deploy_job_get($db, $job_id);
	return ($job && $job['claim_token'] === $token) ? $job : null;
}

/*
 * One worker per job, for as long as its database connection lives. MySQL frees the lock when the
 * process dies, so a killed worker is noticed at once and the cron --resume can take the job over.
 */
function deploy_worker_lock($db, $job_id)
{
	$rows = $db->resultQuery(sprintf("SELECT GET_LOCK('gse_deploy_job_%d', 0) AS got", (int)$job_id));
	return is_array($rows) && !empty($rows) && (int)$rows[0]['got'] === 1;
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
 *   db, job (row), conn (object with step(), upload()), secrets (strings to redact), workdir,
 *   agent_password (for the agent user the installer creates),
 *   release (callable os => array tag, url, sha256_url or null: the agent release ZIP),
 *   fetch (callable url, max_bytes, dest_file => true when saved), rpc (callable ip, port, key => status int),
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
	deploy_delete_dir($ctx['workdir']);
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
 * The verified artifact is the agent release ZIP: the release publishes a .sha256 file for the ZIP only
 * (not for the installer script). The panel downloads the ZIP and its .sha256 over https, checks the hash,
 * and takes gse-agent-linux-install.sh out of that same ZIP. The installer then runs with --zip, so the
 * machine installs exactly the bytes that were checked and needs no internet access to GitHub.
 * Files stay in the job's private local directory. Nothing is run on the panel.
 */
function deploy_step_fetch_installer(array &$ctx)
{
	$release = call_user_func($ctx['release'], 'linux');
	if (!$release) {
		return 'No agent release ZIP with a .sha256 file was found. Check Administration > Update (agent source and channel).';
	}
	foreach (array($release['url'], $release['sha256_url']) as $url) {
		if (strpos($url, 'https://') !== 0) {
			return 'The release asset is not an https URL.';
		}
	}
	$zip = deploy_local_zip($ctx);
	$sum_file = $ctx['workdir'] . '/agent.zip.sha256';
	if (!call_user_func($ctx['fetch'], $release['sha256_url'], 4096, $sum_file)
		|| !call_user_func($ctx['fetch'], $release['url'], DEPLOY_ZIP_MAX_BYTES, $zip)) {
		return 'Could not download the agent release.';
	}
	$sum = (string)file_get_contents($sum_file);
	if (!preg_match('/\b([a-f0-9]{64})\b/i', $sum, $m) || !hash_equals(strtolower($m[1]), hash_file('sha256', $zip))) {
		@unlink($zip);
		return 'The agent release checksum does not match. Nothing was uploaded.';
	}
	chmod($zip, 0600);
	$error = deploy_extract_installer($zip, deploy_local_installer($ctx));
	if ($error !== '') {
		return $error . ' (release ' . $release['tag'] . '; the agent channel is set in Administration > Update)';
	}
	deploy_job_log($ctx['db'], $ctx['job']['job_id'], 'Verified release ' . $release['tag'] . ' (sha256 ' . substr($m[1], 0, 12) . '...).', $ctx['secrets']);
	return '';
}

/* Local files of the job. Derived from the work folder, so a restarted worker finds them again. */
function deploy_local_zip(array $ctx)
{
	return $ctx['workdir'] . '/agent.zip';
}

function deploy_local_installer(array $ctx)
{
	return $ctx['workdir'] . '/' . DEPLOY_INSTALLER_NAME;
}

/* Copy gse-agent-linux-install.sh out of the (already verified) ZIP. It must know the secure file options. */
function deploy_extract_installer($zip_file, $dest)
{
	$zip = new ZipArchive();
	if ($zip->open($zip_file) !== true) {
		return 'The agent release is not a valid ZIP file.';
	}
	$script = false;
	for ($i = 0; $i < $zip->numFiles; $i++) {
		$name = $zip->getNameIndex($i);
		if (preg_match('#^([^/]+/)?' . preg_quote(DEPLOY_INSTALLER_NAME, '#') . '$#', $name)) {
			$script = $zip->getFromIndex($i);
			break;
		}
	}
	$zip->close();
	if ($script === false || strlen($script) > 2000000) {
		return 'The agent release ZIP does not contain ' . DEPLOY_INSTALLER_NAME . '.';
	}
	if (strpos($script, '--key-file') === false || strpos($script, '--password-file') === false) {
		return 'This agent release is too old for the automatic install: its installer cannot read the key and password from files. Publish a newer agent release.';
	}
	file_put_contents($dest, $script);
	chmod($dest, 0600);
	return '';
}

/* Uploads: the installer, the verified ZIP, and the two secret files (0600; removed with the work folder). */
function deploy_step_upload(array &$ctx)
{
	if (!deploy_load_registration($ctx)) {
		return 'The server is not registered.';
	}
	if (!is_file(deploy_local_installer($ctx)) || !is_file(deploy_local_zip($ctx))) {
		return 'The downloaded installer is missing; run the job again.';
	}
	list($code, $out) = $ctx['conn']->step('mkdir_work', array(), 30);
	if ($code !== 0) {
		return deploy_remote_error('Could not make the work folder', $code, $out, $ctx['secrets']);
	}
	$key_file = $ctx['workdir'] . '/agent.key';
	$pass_file = $ctx['workdir'] . '/agent.pass';
	file_put_contents($key_file, $ctx['state']['agent_key'] . "\n");
	file_put_contents($pass_file, $ctx['agent_password'] . "\n");
	chmod($key_file, 0600);
	chmod($pass_file, 0600);
	$uploads = array(
		array(deploy_local_installer($ctx), DEPLOY_INSTALLER_NAME, '0700', 120),
		array(deploy_local_zip($ctx), 'agent.zip', '0600', 900),
		array($key_file, 'agent.key', '0600', 60),
		array($pass_file, 'agent.pass', '0600', 60),
	);
	$error = '';
	foreach ($uploads as $f) {
		list($code, $out) = $ctx['conn']->upload($f[0], $f[1], $f[2], $f[3]);
		if ($code !== 0) {
			$error = deploy_remote_error('SFTP upload of ' . $f[1] . ' failed', $code, $out, $ctx['secrets']);
			break;
		}
	}
	@unlink($key_file);
	@unlink($pass_file);
	return $error;
}

function deploy_step_run_installer(array &$ctx)
{
	list($code, $out) = $ctx['conn']->step('run_installer', array('panel_url' => $ctx['job']['panel_url']), 900);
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

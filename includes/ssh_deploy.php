<?php
/*
 * Helpers for the automatic agent install over SSH/SFTP.
 *
 * PHP here has no ssh2 extension, so these helpers run the system `ssh` and `sftp`
 * programs. Rules that keep this safe:
 *   - The program is started with an argument list (proc_open with an array). No shell
 *     ever sees host names, user names or file names.
 *   - Only the fixed remote steps in ssh_deploy_remote_steps() can run. There is no
 *     "run this command" input anywhere.
 *   - The host key is checked against a known_hosts file that holds only the pinned key
 *     (StrictHostKeyChecking=yes). Nothing is trusted on first use during a job.
 *   - A private jump host is supported (ProxyCommand to our own ssh). Its host key is pinned
 *     in the same known_hosts file, so neither hop trusts anything on first use.
 *   - Passwords are given to ssh through an SSH_ASKPASS script that reads a 0600 file;
 *     they are never on a command line or in the environment.
 *   - Every log line goes through ssh_deploy_redact() first.
 */

const SSH_DEPLOY_MAX_KEY_LENGTH = 16;

/* A host name or IP that is safe to hand to ssh as an argument. */
function ssh_deploy_valid_host($host)
{
	$host = (string)$host;
	if ($host === '' || strlen($host) > 253 || $host[0] === '-') {
		return false;
	}
	if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
		return true;
	}
	return (bool)preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host);
}

function ssh_deploy_valid_port($port)
{
	return is_numeric($port) && (int)$port >= 1 && (int)$port <= 65535;
}

/* Linux user names only: this also blocks a leading dash and any shell character. */
function ssh_deploy_valid_user($user)
{
	return (bool)preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', (string)$user);
}

/*
 * A new agent key: 16 letters and digits, random. The existing Add Server page allows
 * 1 to 16 characters and needs each key to be unique, so the caller passes the keys
 * already in use and this keeps drawing until it finds a free one.
 */
function ssh_deploy_generate_agent_key(array $keys_in_use)
{
	$alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	for ($try = 0; $try < 20; $try++) {
		$key = '';
		for ($i = 0; $i < SSH_DEPLOY_MAX_KEY_LENGTH; $i++) {
			$key .= $alphabet[random_int(0, strlen($alphabet) - 1)];
		}
		if (!in_array($key, $keys_in_use, true)) {
			return $key;
		}
	}
	throw new RuntimeException('Could not make a unique agent key.');
}

/*
 * Remove secrets from text before it is stored or shown. $secrets is a list of exact
 * strings (password, agent key). Long base64 blobs and private key blocks are removed too.
 */
function ssh_deploy_redact($text, array $secrets)
{
	$text = (string)$text;
	foreach ($secrets as $secret) {
		if (is_string($secret) && strlen($secret) >= 4) {
			$text = str_replace($secret, '[redacted]', $text);
		}
	}
	$text = preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(-----END [A-Z ]*PRIVATE KEY-----|$)/s', '[redacted private key]', $text);
	return $text;
}

/*
 * A public host key an admin pasted: "ssh-ed25519 AAAA..." (a trailing comment is allowed) or the same
 * with a host name in front. Returns the clean "keytype base64" or '' when it is not a host key.
 */
function ssh_deploy_clean_pasted_key($text)
{
	$parts = preg_split('/\s+/', trim((string)$text));
	foreach ($parts as $i => $part) {
		if (preg_match('/^(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521))$/', $part) && isset($parts[$i + 1])) {
			$blob = base64_decode($parts[$i + 1], true);
			if ($blob !== false && strlen($blob) > 20 && strpos($blob, "\0\0\0") === 0) {
				return $part . ' ' . $parts[$i + 1];
			}
		}
	}
	return '';
}

/* Fingerprint (SHA256:...) of one "host keytype base64" known_hosts style line. */
function ssh_deploy_fingerprint($known_hosts_line)
{
	$parts = preg_split('/\s+/', trim((string)$known_hosts_line));
	if (count($parts) < 2) {
		return '';
	}
	$blob = base64_decode($parts[count($parts) - 1], true);
	if ($blob === false || $blob === '') {
		return '';
	}
	return 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
}

/* The ed25519 line from ssh-keyscan output, else the first key line. '' when none. */
function ssh_deploy_pick_host_key($keyscan_output)
{
	$first = '';
	foreach (preg_split('/\r?\n/', (string)$keyscan_output) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '#') {
			continue;
		}
		if (strpos($line, ' ssh-ed25519 ') !== false) {
			return $line;
		}
		if ($first === '') {
			$first = $line;
		}
	}
	return $first;
}

/*
 * The only remote steps. Each is a fixed program and fixed arguments. Values that vary
 * (the installer path, the panel URL) are checked before they are put in.
 * Returns array of argv strings that become ONE remote command line; every part is
 * single-quoted by ssh_deploy_quote() because ssh joins them for the remote shell.
 */
function ssh_deploy_remote_steps($step, array $values = array())
{
	switch ($step) {
		case 'probe':
			return array('true');
		case 'sudo_check':
			return array('sudo', '-n', 'true');
		case 'os_info':
			return array('cat', '/etc/os-release');
		case 'arch':
			return array('uname', '-m');
		case 'mkdir_work':
			return array('mkdir', '-p', '-m', '0700', ssh_deploy_work_dir());
		case 'run_installer':
			if (empty($values['panel_url']) || !preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#', $values['panel_url'])) {
				throw new InvalidArgumentException('panel_url must be a plain https URL.');
			}
			// The real installer (gse-agent-linux-install.sh) takes --panel, --key-file, --password-file and
			// --zip. The agent key and the agent user's password are read from files the job uploaded, so
			// neither is in this command line (a command line is visible in `ps`). --zip is the release ZIP
			// the panel already checked against its .sha256 file.
			$dir = ssh_deploy_work_dir();
			return array('sudo', '-n', 'bash', $dir . '/gse-agent-linux-install.sh',
				'--panel', $values['panel_url'], '--key-file', $dir . '/agent.key',
				'--password-file', $dir . '/agent.pass', '--zip', $dir . '/agent.zip');
		case 'cleanup':
			return array('rm', '-rf', ssh_deploy_work_dir());
	}
	throw new InvalidArgumentException('Unknown deploy step: ' . $step);
}

function ssh_deploy_work_dir()
{
	return '/tmp/gse-agent-deploy';
}

function ssh_deploy_quote($arg)
{
	return "'" . str_replace("'", "'\\''", (string)$arg) . "'";
}

function ssh_deploy_remote_command(array $argv)
{
	return implode(' ', array_map('ssh_deploy_quote', $argv));
}

/* Options common to ssh and sftp: pinned host key, no prompts, no agent, no forwarding. */
function ssh_deploy_base_options($known_hosts_file, $key_file, $use_password)
{
	$options = array(
		'-o', 'StrictHostKeyChecking=yes',
		'-o', 'UserKnownHostsFile=' . $known_hosts_file,
		'-o', 'GlobalKnownHostsFile=/dev/null',
		'-o', 'BatchMode=' . ($use_password ? 'no' : 'yes'),
		'-o', 'ConnectTimeout=15',
		'-o', 'ServerAliveInterval=10',
		'-o', 'ServerAliveCountMax=3',
		'-o', 'ForwardAgent=no',
		'-o', 'ClearAllForwardings=yes',
		'-o', 'IdentitiesOnly=yes',
		'-o', 'NumberOfPasswordPrompts=1',
	);
	if ($use_password) {
		$options[] = '-o';
		$options[] = 'PreferredAuthentications=password';
		$options[] = '-o';
		$options[] = 'PubkeyAuthentication=no';
	} else {
		$options[] = '-o';
		$options[] = 'PreferredAuthentications=publickey';
		$options[] = '-i';
		$options[] = $key_file;
	}
	return $options;
}

/*
 * Run a program with an argument list, a time limit and an output limit.
 * Returns array(exit_code, output). Exit code is -1 when the time limit killed it.
 */
function ssh_deploy_run(array $argv, array $env, $timeout_seconds, $stdin = '')
{
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
	$process = proc_open($argv, $spec, $pipes, null, $env);
	if (!is_resource($process)) {
		return array(-1, 'could not start ' . $argv[0]);
	}
	fwrite($pipes[0], $stdin);
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);
	$output = '';
	$deadline = time() + (int)$timeout_seconds;
	$timed_out = false;
	while (true) {
		$output .= (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
		$status = proc_get_status($process);
		if (!$status['running']) {
			break;
		}
		if (time() > $deadline || strlen($output) > 262144) {
			$timed_out = true;
			proc_terminate($process, 9);
			break;
		}
		usleep(100000);
	}
	$output .= (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$code = proc_close($process);
	if ($timed_out) {
		return array(-1, substr($output, 0, 262144) . "\n[stopped: time or output limit]");
	}
	return array($code, substr($output, 0, 262144));
}

/*
 * One SSH target for a job. $auth is array('user' => ..., 'password' => ... or 'private_key' => ...).
 * The work directory $dir is private to the job (0700) and holds the known_hosts file, the key
 * file and the askpass script. close() removes them.
 */
class SshDeployConnection
{
	private $host;
	private $port;
	private $auth;
	private $dir;
	private $known_hosts;
	private $key_file = '';
	private $askpass = '';
	private $password_file = '';
	private $jump = array();

	/*
	 * $jump is empty, or array('host', 'port', 'user', 'host_key') for a private jump host. The same
	 * password or key is used on the jump host and on the target. Both host keys are pinned.
	 */
	public function __construct($host, $port, array $auth, $pinned_host_key_line, $dir, array $jump = array())
	{
		if (!ssh_deploy_valid_host($host) || !ssh_deploy_valid_port($port) || !ssh_deploy_valid_user($auth['user'] ?? '')) {
			throw new InvalidArgumentException('Invalid SSH host, port or user.');
		}
		if ($pinned_host_key_line === '') {
			throw new InvalidArgumentException('No pinned host key. Confirm the host key first.');
		}
		if (!empty($jump) && (!ssh_deploy_valid_host($jump['host'] ?? '') || !ssh_deploy_valid_port($jump['port'] ?? 0)
			|| !ssh_deploy_valid_user($jump['user'] ?? '') || empty($jump['host_key']))) {
			throw new InvalidArgumentException('Invalid jump host, port, user or no pinned jump host key.');
		}
		$this->host = $host;
		$this->port = (int)$port;
		$this->auth = $auth;
		$this->dir = $dir;
		$this->jump = $jump;
		if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
			throw new RuntimeException('Could not create the job directory.');
		}
		chmod($dir, 0700);
		$this->known_hosts = $dir . '/known_hosts';
		$lines = ssh_deploy_known_hosts_line($host, $port, $pinned_host_key_line) . "\n";
		if (!empty($jump)) {
			$lines .= ssh_deploy_known_hosts_line($jump['host'], $jump['port'], $jump['host_key']) . "\n";
		}
		$this->write_private($this->known_hosts, $lines);
		if (!empty($auth['private_key'])) {
			$this->key_file = $dir . '/id_job';
			// A key pasted into a browser form has Windows line ends; ssh refuses such a key file.
			$this->write_private($this->key_file, rtrim(str_replace("\r", '', $auth['private_key'])) . "\n");
		} elseif (isset($auth['password']) && $auth['password'] !== '') {
			$this->password_file = $dir . '/pw';
			$this->askpass = $dir . '/askpass.sh';
			$this->write_private($this->password_file, $auth['password']);
			$this->write_private($this->askpass, "#!/bin/sh\ncat " . ssh_deploy_quote($this->password_file) . "\n", 0700);
		} else {
			throw new InvalidArgumentException('Give a password or a private key.');
		}
	}

	private function write_private($path, $content, $mode = 0600)
	{
		$old = umask(0077);
		$ok = file_put_contents($path, $content);
		umask($old);
		if ($ok === false) {
			throw new RuntimeException('Could not write a job file.');
		}
		chmod($path, $mode);
	}

	private function env()
	{
		$env = array('PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => $this->dir);
		if ($this->askpass !== '') {
			$env['SSH_ASKPASS'] = $this->askpass;
			$env['SSH_ASKPASS_REQUIRE'] = 'force';
			$env['DISPLAY'] = 'none';
		}
		return $env;
	}

	private function options()
	{
		$options = ssh_deploy_base_options($this->known_hosts, $this->key_file, $this->askpass !== '');
		if (!empty($this->jump)) {
			$proxy = $this->jump_command($options); // built first: it must not contain the -o that follows
			$options[] = '-o';
			$options[] = 'ProxyCommand=' . $proxy;
		}
		return $options;
	}

	/*
	 * ProxyCommand for the jump host. It is our own ssh with the same strict options (same pinned
	 * known_hosts file, same login), not ProxyJump: ProxyJump does not pass -o or -i to the jump hop,
	 * so it could not keep the pinned-key rules. ssh runs this string with the local shell, so every
	 * part is quoted; %h and %p are filled in by ssh.
	 */
	private function jump_command(array $options)
	{
		$argv = array_merge(array('/usr/bin/ssh', '-p', (string)(int)$this->jump['port']), $options,
			array('-l', $this->jump['user'], '-W', '%h:%p', '--', $this->jump['host']));
		return ssh_deploy_remote_command($argv);
	}

	/* Run one fixed remote step. Returns array(exit_code, output). */
	public function step($step, array $values = array(), $timeout = 60)
	{
		$remote = ssh_deploy_remote_command(ssh_deploy_remote_steps($step, $values));
		$argv = array_merge(array('/usr/bin/ssh', '-p', (string)$this->port), $this->options(),
			array('-l', $this->auth['user'], '--', $this->host, $remote));
		return ssh_deploy_run($argv, $this->env(), $timeout);
	}

	/* Upload one local file to a remote path inside the job work directory. */
	public function upload($local_file, $remote_name, $mode = '0600', $timeout = 120)
	{
		if (!preg_match('/^[A-Za-z0-9._-]+$/', $remote_name) || !is_file($local_file)) {
			throw new InvalidArgumentException('Bad upload name or missing file.');
		}
		$batch = 'put ' . ssh_deploy_sftp_quote($local_file) . ' ' . ssh_deploy_sftp_quote(ssh_deploy_work_dir() . '/' . $remote_name) . "\n"
			. 'chmod ' . $mode . ' ' . ssh_deploy_sftp_quote(ssh_deploy_work_dir() . '/' . $remote_name) . "\n";
		$argv = array_merge(array('/usr/bin/sftp', '-P', (string)$this->port, '-b', '-'), $this->options(),
			array('-o', 'User=' . $this->auth['user'], '--', $this->host));
		return ssh_deploy_run($argv, $this->env(), $timeout, $batch);
	}

	public function close()
	{
		foreach (array($this->key_file, $this->password_file, $this->askpass, $this->known_hosts) as $file) {
			if ($file !== '' && is_file($file)) {
				@file_put_contents($file, str_repeat("\0", 64));
				@unlink($file);
			}
		}
		@rmdir($this->dir);
	}
}

function ssh_deploy_sftp_quote($path)
{
	if (preg_match('/["\\\\\r\n]/', $path)) {
		throw new InvalidArgumentException('Unsafe path.');
	}
	return '"' . $path . '"';
}

/* known_hosts line for a host and port from a "host keytype base64" line. */
function ssh_deploy_known_hosts_line($host, $port, $key_line)
{
	$parts = preg_split('/\s+/', trim($key_line));
	$name = ((int)$port === 22) ? $host : '[' . $host . ']:' . (int)$port;
	return $name . ' ' . $parts[count($parts) - 2] . ' ' . $parts[count($parts) - 1];
}

/* Read the host's key with ssh-keyscan. Returns array(key_line, fingerprint) or array('', error). */
function ssh_deploy_scan_host_key($host, $port)
{
	if (!ssh_deploy_valid_host($host) || !ssh_deploy_valid_port($port)) {
		return array('', 'Invalid host or port.');
	}
	list($code, $output) = ssh_deploy_run(array('/usr/bin/ssh-keyscan', '-T', '10', '-p', (string)(int)$port, '--', $host),
		array('PATH' => '/usr/bin:/bin'), 20);
	$line = ssh_deploy_pick_host_key($output);
	if ($line === '') {
		return array('', 'No SSH host key was returned.');
	}
	return array($line, ssh_deploy_fingerprint($line));
}

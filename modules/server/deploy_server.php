<?php
/*
 * Add Server, automatic mode (Linux only): install the agent over SSH/SFTP.
 *
 * Step 1 (form): addresses and login type. The panel reads the machine's SSH host key.
 * Step 2 (confirm): the admin compares the fingerprint, which is pinned, and gives the
 *                   password or private key. This creates the job and starts the worker.
 * The job page (deploy_job.php) shows the progress. The manual form on the Remote Agents
 * page is unchanged.
 */
require_once('includes/diagnostics/csrf.php');
require_once('includes/agent_deploy_job.php');

function exec_module()
{
	global $db;

	if (empty($_SESSION['user_id']) || !$db->isAdmin($_SESSION['user_id'])) {
		print_failure('Only administrators can add a server.');
		return;
	}
	echo '<h2>Add server: automatic install over SSH (Linux)</h2>';
	echo '<p>The panel logs in once over SSH, checks sudo, uploads the verified agent installer over SFTP and runs it. '
		. 'The password or key is used for this job only and is deleted when it ends. '
		. 'Windows is not supported here. <a href="?m=server">Use the manual form</a> instead.</p>';

	if (isset($_POST['deploy_scan'])) {
		deploy_page_scan();
		return;
	}
	if (isset($_POST['deploy_start'])) {
		deploy_page_start($db);
		return;
	}
	deploy_page_form();
}

function deploy_page_input($name, $label, $value = '', $note = '')
{
	echo '<tr><td><label for="' . $name . '">' . htmlspecialchars($label) . '</label></td><td>'
		. '<input id="' . $name . '" name="' . $name . '" value="' . htmlspecialchars($value) . '" size="40"> '
		. htmlspecialchars($note) . '</td></tr>';
}

function deploy_page_form()
{
	$panel_url = 'https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST'] ?? '');
	echo '<form method="post" action="?m=server&amp;p=deploy"><table>';
	echo '<input type="hidden" name="csrf" value="' . htmlspecialchars(diag_csrf_token()) . '">';
	deploy_page_input('name', 'Server name');
	deploy_page_input('ssh_host', 'Private SSH address', '', 'Reached from this panel only. Never a public SSH address.');
	deploy_page_input('ssh_port', 'SSH port', '22');
	deploy_page_input('ssh_user', 'SSH user');
	deploy_page_input('mgmt_ip', 'Management address', '', 'Panel to agent. Empty = the SSH address. Keep it private.');
	deploy_page_input('public_ip', 'Public game IP', '', 'Players connect here. Not used for SSH or the agent.');
	deploy_page_input('panel_url', 'Panel address (https)', $panel_url, 'The installer enrolls against this.');
	echo '<tr><td>Login</td><td><select name="auth_type"><option value="password">Password</option>'
		. '<option value="key">Private key</option></select></td></tr>';
	echo '<tr><td>Sales</td><td><label><input type="checkbox" name="enable_sales" value="1"> Turn sales on after the agent is verified</label></td></tr>';
	echo '</table><button type="submit" name="deploy_scan" value="1">Read SSH host key</button></form>';
}

/* Step 1: validate, read the host key, keep everything in the session under a random token. */
function deploy_page_scan()
{
	if (!diag_csrf_valid(diag_csrf_from_request())) {
		print_failure('The form expired. Reload the page and try again.');
		return;
	}
	list($values, $error) = deploy_validate_request(array(
		'name' => $_POST['name'] ?? '', 'ssh_host' => $_POST['ssh_host'] ?? '', 'ssh_port' => $_POST['ssh_port'] ?? 22,
		'ssh_user' => $_POST['ssh_user'] ?? '', 'auth_type' => $_POST['auth_type'] ?? '', 'mgmt_ip' => $_POST['mgmt_ip'] ?? '',
		'public_ip' => $_POST['public_ip'] ?? '', 'panel_url' => $_POST['panel_url'] ?? '', 'enable_sales' => $_POST['enable_sales'] ?? 0,
	));
	if ($error === '') {
		$error = deploy_management_address_problem($values['mgmt_ip'], $values['public_ip']);
	}
	if ($error !== '') {
		print_failure(htmlspecialchars($error));
		return;
	}
	list($key_line, $fingerprint) = ssh_deploy_scan_host_key($values['ssh_host'], $values['ssh_port']);
	if ($key_line === '') {
		print_failure('Could not read the SSH host key: ' . htmlspecialchars($fingerprint));
		return;
	}
	$token = bin2hex(random_bytes(16));
	$_SESSION['deploy_pending'] = array('token' => $token, 'values' => $values, 'host_key' => $key_line, 'at' => time());

	echo '<h3>Confirm the SSH host key</h3><p>Compare this fingerprint with the one on the machine '
		. '(<code>ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub</code>). It is pinned for this job.</p>';
	echo '<p><code>' . htmlspecialchars($fingerprint) . '</code> for ' . htmlspecialchars($values['ssh_host']) . '</p>';
	echo '<form method="post" action="?m=server&amp;p=deploy" autocomplete="off">'
		. '<input type="hidden" name="csrf" value="' . htmlspecialchars(diag_csrf_token()) . '">'
		. '<input type="hidden" name="token" value="' . $token . '">';
	if ($values['auth_type'] === 'key') {
		echo '<p>Private key (PEM/OpenSSH, no passphrase):<br><textarea name="private_key" rows="8" cols="70" autocomplete="off"></textarea></p>';
	} else {
		echo '<p>Password for ' . htmlspecialchars($values['ssh_user']) . ': <input type="password" name="password" autocomplete="new-password"></p>';
	}
	echo '<button type="submit" name="deploy_start" value="1">The fingerprint matches: install the agent</button></form>';
}

/* Step 2: create the job and start the worker. */
function deploy_page_start($db)
{
	$pending = $_SESSION['deploy_pending'] ?? null;
	if (!diag_csrf_valid(diag_csrf_from_request()) || !is_array($pending)
		|| !hash_equals($pending['token'], (string)($_POST['token'] ?? '')) || time() - $pending['at'] > 600) {
		print_failure('The form expired. Start again.');
		return;
	}
	unset($_SESSION['deploy_pending']);
	$values = $pending['values'];
	$auth = ($values['auth_type'] === 'key')
		? array('private_key' => (string)($_POST['private_key'] ?? ''))
		: array('password' => (string)($_POST['password'] ?? ''));
	if (trim(implode('', $auth)) === '') {
		print_failure('Enter the password or private key.');
		return;
	}
	try {
		$job_id = deploy_job_create($db, $values, $pending['host_key'], $_SESSION['user_id'], $auth);
	} catch (Throwable $e) {
		print_failure('Could not start the install: ' . htmlspecialchars($e->getMessage()));
		return;
	}
	deploy_start_worker($job_id);
	$db->logger('Automatic agent install job ' . $job_id . ' started for ' . $values['ssh_host']);
	echo '<p>Job ' . $job_id . ' started. <a href="?m=server&amp;p=deploy_job&amp;job=' . $job_id . '">Follow its progress</a>.</p>';
}

/* Run the worker in the background with an argument list: no shell, no output kept. */
function deploy_start_worker($job_id)
{
	// A short shell puts the worker in the background and exits at once, so proc_close does not wait
	// for the worker. The program, script and job id are positional arguments ($0 $1 $2), never part
	// of the shell text. If the worker cannot start, cron --resume picks the job up.
	$null = array('file', '/dev/null', 'r');
	$out = array('file', '/dev/null', 'w');
	$cmd = array('/bin/sh', '-c', '"$0" "$1" "$2" >/dev/null 2>&1 &',
		'/usr/bin/php', dirname(__DIR__, 2) . '/scripts/agent_deploy_worker.php', (string)(int)$job_id);
	$process = proc_open($cmd, array($null, $out, $out), $pipes, dirname(__DIR__, 2));
	if (is_resource($process)) {
		proc_close($process);
	}
}

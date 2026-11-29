<?php
/*
 * Add Server, automatic mode (Linux only): install the agent over SSH/SFTP.
 *
 * One form, one submit: the machine's address, a login (root or a user with sudo) and a password or
 * a private key. The panel reads the machine's SSH host key, pins it for the job, creates the job and
 * starts the worker. The host key fingerprint is shown here and on the job page (deploy_job.php),
 * which also shows the progress. The manual form on the Remote Agents page is unchanged.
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
	echo '<p>Give the address and a login of a freshly installed Linux machine (Ubuntu or Debian, root or a user with sudo). '
		. 'The panel logs in once over SSH, installs the prerequisites and the agent, and adds the server. '
		. 'SSH settings, the firewall and the SSH user are not changed. The password or key is used for this job only and is deleted when it ends. '
		. 'Windows is not supported here. <a href="?m=server">Use the manual form</a> instead.</p>';

	if (isset($_POST['deploy_start'])) {
		deploy_page_start($db);
		return;
	}
	deploy_page_form();
	deploy_page_recent_jobs($db);
}

function deploy_page_input($name, $label, $value = '', $note = '')
{
	echo '<tr><td><label for="' . $name . '">' . htmlspecialchars($label) . '</label></td><td>'
		. '<input id="' . $name . '" name="' . $name . '" value="' . htmlspecialchars($value) . '" size="40"> '
		. htmlspecialchars($note) . '</td></tr>';
}

function deploy_page_form(array $old = array())
{
	$panel_url = $old['panel_url'] ?? ('https://' . preg_replace('/[^A-Za-z0-9.:-]/', '', $_SERVER['HTTP_HOST'] ?? ''));
	echo '<form method="post" action="?m=server&amp;p=deploy" autocomplete="off"><table>';
	echo '<input type="hidden" name="csrf" value="' . htmlspecialchars(diag_csrf_token()) . '">';
	deploy_page_input('name', 'Server name', $old['name'] ?? '');
	deploy_page_input('ssh_host', 'IP or host name', $old['ssh_host'] ?? '', 'Used for SSH and for the panel to reach the agent.');
	deploy_page_input('ssh_port', 'SSH port', $old['ssh_port'] ?? '22');
	deploy_page_input('ssh_user', 'SSH user', $old['ssh_user'] ?? '', 'root, or a user with sudo.');
	echo '<tr><td><label for="password">Password</label></td><td><input id="password" type="password" name="password" size="40" autocomplete="new-password"> '
		. 'The login password (also used for sudo when the user is not root).</td></tr>';
	echo '<tr><td><label for="private_key">or private key</label></td><td>'
		. '<textarea id="private_key" name="private_key" rows="4" cols="70" autocomplete="off"></textarea> '
		. 'Instead of a password: a PEM/OpenSSH key without a passphrase.</td></tr>';
	deploy_page_input('public_ip', 'Public game IP', $old['public_ip'] ?? '', 'Players connect here. Optional.');
	deploy_page_input('panel_url', 'Panel address (https)', $panel_url, 'The installer enrolls against this.');
	echo '<tr><td>Sales</td><td><label><input type="checkbox" name="enable_sales" value="1"' . (!empty($old['enable_sales']) ? ' checked' : '')
		. '> Turn sales on after the agent is verified</label></td></tr>';
	echo '</table><button type="submit" name="deploy_start" value="1">Install the agent</button></form>';
}

/* The last jobs, newest first, so an admin can find a running or failed install again. */
function deploy_page_recent_jobs($db)
{
	$rows = $db->resultQuery("SELECT job_id, name, ssh_host, state, step, created_at FROM `DB_PREFIXagent_deploy_job` ORDER BY job_id DESC LIMIT 10");
	if (!is_array($rows) || empty($rows)) {
		return;
	}
	echo '<h3>Recent installs</h3><table>';
	foreach ($rows as $row) {
		echo '<tr><td><a href="?m=server&amp;p=deploy_job&amp;job=' . (int)$row['job_id'] . '">Job ' . (int)$row['job_id'] . '</a></td><td>'
			. htmlspecialchars($row['name']) . '</td><td>' . htmlspecialchars($row['ssh_host']) . '</td><td>'
			. htmlspecialchars($row['state']) . ($row['state'] === 'running' ? ' (' . htmlspecialchars($row['step']) . ')' : '')
			. '</td><td>' . htmlspecialchars(date('Y-m-d H:i', (int)$row['created_at'])) . '</td></tr>';
	}
	echo '</table>';
}

/* Validate, read the host key, create the job and start the worker. */
function deploy_page_start($db)
{
	if (!diag_csrf_valid(diag_csrf_from_request())) {
		print_failure('The form expired. Reload the page and try again.');
		return;
	}
	$password = (string)($_POST['password'] ?? '');
	$private_key = (string)($_POST['private_key'] ?? '');
	$old = array('name' => $_POST['name'] ?? '', 'ssh_host' => $_POST['ssh_host'] ?? '', 'ssh_port' => $_POST['ssh_port'] ?? '22',
		'ssh_user' => $_POST['ssh_user'] ?? '', 'public_ip' => $_POST['public_ip'] ?? '', 'panel_url' => $_POST['panel_url'] ?? '',
		'enable_sales' => $_POST['enable_sales'] ?? 0);
	if (trim($private_key) === '' && $password === '') {
		print_failure('Enter the password, or paste a private key.');
		deploy_page_form($old);
		return;
	}
	$use_key = trim($private_key) !== '';
	list($values, $error) = deploy_validate_request(array_merge($old, array('auth_type' => $use_key ? 'key' : 'password', 'mgmt_ip' => '')));
	if ($error !== '') {
		print_failure(htmlspecialchars($error));
		deploy_page_form($old);
		return;
	}
	// The panel reads the host key now (first connection) and pins it for every later connection of the job.
	list($scanned_line, $scanned_fp) = ssh_deploy_scan_host_key($values['ssh_host'], $values['ssh_port']);
	if ($scanned_line === '') {
		print_failure('Could not read the SSH host key of ' . htmlspecialchars($values['ssh_host']) . ': ' . htmlspecialchars($scanned_fp)
			. '. Check the address and port, and that SSH is reachable from this panel.');
		deploy_page_form($old);
		return;
	}
	$auth = $use_key ? array('private_key' => $private_key) : array('password' => $password);
	try {
		$job_id = deploy_job_create($db, $values, $scanned_line, $_SESSION['user_id'], $auth);
	} catch (Throwable $e) {
		print_failure('Could not start the install: ' . htmlspecialchars($e->getMessage()));
		deploy_page_form($old);
		return;
	}
	deploy_job_log($db, $job_id, 'SSH host key of ' . $values['ssh_host'] . ': ' . $scanned_fp
		. ' (read by the panel on the first connection, pinned for this job)', array());
	deploy_start_worker($job_id);
	$db->logger('Automatic agent install job ' . $job_id . ' started for ' . $values['ssh_host']);
	echo '<p>Job ' . $job_id . ' started. SSH host key <code>' . htmlspecialchars($scanned_fp) . '</code>. '
		. '<a href="?m=server&amp;p=deploy_job&amp;job=' . $job_id . '">Follow its progress</a>.</p>';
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

<?php
/* Progress page for one automatic agent install job. The log is already redacted. */
require_once('includes/agent_deploy_job.php');

function exec_module()
{
	global $db;

	if (empty($_SESSION['user_id']) || !$db->isAdmin($_SESSION['user_id'])) {
		print_failure('Only administrators can see install jobs.');
		return;
	}
	$job = deploy_job_get($db, (int)($_GET['job'] ?? 0));
	if (!$job) {
		print_failure('No such job.');
		return;
	}
	if (in_array($job['state'], array('queued', 'running'), true)) {
		echo '<meta http-equiv="refresh" content="5">';
	}
	echo '<h2>Agent install job ' . (int)$job['job_id'] . ': ' . htmlspecialchars($job['state']) . '</h2>';
	echo '<p>' . htmlspecialchars($job['name']) . ' (' . htmlspecialchars($job['ssh_host']) . '), step: ' . htmlspecialchars($job['step'])
		. ', done: ' . htmlspecialchars($job['steps_done']) . '</p>';
	echo '<pre>' . htmlspecialchars((string)$job['log']) . '</pre>';
	if ($job['state'] === 'failed') {
		echo '<p><a href="?m=server&amp;p=deploy">Start again</a>. The server row is reused, so no duplicate is made.</p>';
	}
	if ($job['state'] === 'succeeded') {
		echo '<p><a href="?m=server">Back to Remote Agents</a>. Sales are '
			. ((int)$job['enable_sales'] === 1 ? 'on' : 'off; turn them on under Billing when ready') . '.</p>';
	}
}

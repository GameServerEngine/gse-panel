<?php
/*
 * The Local AI admin page polls this while a model installs or updates. Administrators only, POST with the page's token.
 * Answers with the job file: action, name, percent, status, finished, ok, error.
 */

require_once(__DIR__ . '/assistant_boot.php');

function assistant_models_job_main()
{
	global $db;
	$ctx = assistant_boot();
	if ($ctx === null) {
		return;
	}
	list($panel_root, $user_id) = $ctx;
	if (!$db->isAdmin($user_id)) {
		return assistant_json(403, array('text' => 'Administrators only.'));
	}
	require_once(__DIR__ . '/assistant_models.php');
	$job = assistant_models_job_read();
	if ($job === null) {
		return assistant_json(200, array('none' => true));
	}
	// A job that stopped reporting is shown as failed, so the page does not wait for ever.
	if (empty($job['finished']) && !assistant_models_job_running($job)) {
		$job['finished'] = true;
		$job['ok'] = false;
		$job['error'] = 'The install stopped without finishing. Try again.';
	}
	assistant_json(200, $job);
}

assistant_models_job_main();
?>

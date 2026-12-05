<?php
/*
 * The page polls this while a deeper check runs. Answers with the job's status, the progress line and, when
 * it is finished, the answer and buttons. Only the person who started the job can read it.
 * The first time a finished answer is read, it is added to the model's memory of this chat (the session).
 */

require_once(__DIR__ . '/assistant_boot.php');

function assistant_job_main()
{
	global $db;
	$ctx = assistant_boot();
	if ($ctx === null) {
		return;
	}
	list($panel_root, $user_id) = $ctx;
	require_once(__DIR__ . '/assistant_jobs.php');
	require_once(__DIR__ . '/assistant_history.php');

	assistant_ensure_tables($db);
	$job = assistant_job_get($db, isset($_POST['job']) ? (int)$_POST['job'] : 0);
	if ($job === null || (int)$job['user_id'] !== $user_id) {
		return assistant_json(404, array('text' => 'That check was not found.'));
	}
	$reply = assistant_job_public($db, $job);
	$seen = isset($_SESSION['assistant_jobs_seen']) && is_array($_SESSION['assistant_jobs_seen']) ? $_SESSION['assistant_jobs_seen'] : array();
	if ($reply['status'] === 'done' && empty($seen[$job['id']])) {
		assistant_memory_add((string)$job['scope_key'], (string)$job['question'], $reply['text']);
		$seen[$job['id']] = true;
		$_SESSION['assistant_jobs_seen'] = array_slice($seen, -20, null, true);
	}
	assistant_json(200, $reply);
}

assistant_job_main();
?>

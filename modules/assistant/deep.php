<?php
/*
 * Stage 2 of a question: starts the deeper check (the tool loop) as a background job and answers at once with
 * the job id. The page then polls job.php. Every check ask.php makes is made again here (login, page token,
 * scope, switches, limits), because this endpoint can be called without ask.php.
 *
 * deep_worker.php runs the job in a separate PHP process. If this PHP cannot start one, the job runs inside
 * this request instead, after the answer has been sent, so the page can still poll.
 */

require_once(__DIR__ . '/assistant_request.php');

// Sends the JSON now and keeps the request alive for the job (the fallback when no worker can be started).
function assistant_deep_reply_then_continue($data)
{
	ignore_user_abort(true);
	set_time_limit(0);
	$body = json_encode($data);
	header('Content-Type: application/json; charset=UTF-8');
	header('X-Content-Type-Options: nosniff');
	header('Connection: close');
	header('Content-Length: ' . strlen($body));
	echo $body;
	if (function_exists('fastcgi_finish_request')) {
		fastcgi_finish_request();
	} else {
		while (ob_get_level() > 0) {
			ob_end_flush();
		}
		flush();
	}
}

function assistant_deep_main()
{
	$req = assistant_request_start('deep');
	if ($req === null) {
		return;
	}
	require_once(__DIR__ . '/assistant_history.php');
	$db = $req['db'];
	// The deeper check runs on the upgrade model; an administrator's "Think harder" raises the effort for this one request.
	$think = assistant_think_allowed($req['is_admin'], $req['scope']['type'], !empty($_POST['think']));
	list($model, $effort) = assistant_model_for($req['cfg'], $think ? 'high' : 'upgrade');
	// The route the local triage chose in ask.php for this chat (kept in the session, used once). "Think harder" has none.
	$hint = !$think && isset($_SESSION['assistant_hint'][$req['scope']['key']]) ? $_SESSION['assistant_hint'][$req['scope']['key']] : null;
	unset($_SESSION['assistant_hint'][$req['scope']['key']]);
	// The evidence the local investigator gathered when it escalated in ask.php (used once, not for "Think harder").
	$package = !$think && isset($_SESSION['assistant_package'][$req['scope']['key']]) ? (string)$_SESSION['assistant_package'][$req['scope']['key']] : '';
	unset($_SESSION['assistant_package'][$req['scope']['key']]);
	$job_id = assistant_job_create($db, $req['user_id'], $req['scope'], $req['question'], assistant_memory_get($req['scope']['key']), $model, $effort, $hint, $package);
	if ($job_id === 0) {
		return assistant_json(500, array('text' => 'Could not start the deeper check. Please try again.'));
	}
	if (assistant_job_spawn($job_id)) {
		return assistant_json(200, array('job' => $job_id));
	}
	// The job must not wait on the session lock of the polling requests.
	session_write_close();
	assistant_deep_reply_then_continue(array('job' => $job_id));
	try {
		assistant_job_run($db, $req['panel_root'], $job_id);
	} catch (Throwable $e) {
		error_log('[assistant deep] job ' . $job_id . ': ' . $e->getMessage());
		assistant_job_fail($db, $job_id, 'Something went wrong while checking. Please try again.');
	}
}

assistant_deep_main();
?>

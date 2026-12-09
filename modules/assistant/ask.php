<?php
/*
 * Endpoint for the Assistant chat box: stage 1 of a question. Receives one question (POST) and the chat's
 * scope token and answers with JSON. Needs a logged-in panel session and the page's CSRF token.
 *
 * Chats that have tools (a server, the dashboard, the admin chat) get ONE small call with no tools on the default model: it answers
 * at once, or says what it will check and sets `deep` so the page goes on to deep.php (stage 2).
 * `auto_deep` tells the page to do that by itself (administrators); customers press "Investigate deeper".
 * The product chat has no tools, so it stays one call.
 */

require_once(__DIR__ . '/assistant_request.php');

function assistant_main()
{
	$req = assistant_request_start('quick');
	if ($req === null) {
		return;
	}
	require_once(__DIR__ . '/assistant_history.php');
	$db = $req['db'];
	$scope = $req['scope'];
	$cfg = $req['cfg'];
	$history = assistant_memory_get($scope['key']);

	// The Brain / Effort an administrator picked for this one request (already validated; anybody else gets Smart +
	// Average). The local engine still goes first; the choice is what it hands off to, and the deeper check repeats it.
	$tier = assistant_tier_for_choice($req['choice'], 'quick');
	// Local triage first: it may refuse or answer by itself, or give the cloud model a hint. Down or slow: ignored.
	require_once(__DIR__ . '/assistant_triage.php');
	list($local, $hint) = assistant_triage_for_request($req);
	if ($local !== null) {
		assistant_record($db, $req['user_id'], $req['question'], $local, $scope['key'], $scope['type'] === 'server' ? $scope['home_id'] : 0);
		assistant_memory_add($scope['key'], $req['question'], $local['text']);
		return assistant_json(200, array('text' => $local['text'], 'buttons' => array(), 'deep' => false, 'auto_deep' => false));
	}
	// The local investigator: answers from the panel's own evidence and rules, or the local model on documentation,
	// or escalates with an evidence package. Mode shadow only works the answer out and logs it; off is the old flow.
	$mode = assistant_local_mode($cfg);
	$shadow = false;
	$local_on = $mode !== 'off' && $cfg['assistant_local_enabled'] === '1' && ($hint !== null || $scope['type'] === 'product');
	if ($local_on && $mode === 'shadow') {
		$shadow = true; // never block the user: the local investigation runs after the cloud answer has been sent
	} elseif ($local_on) {
		require_once(__DIR__ . '/assistant_local.php');
		$found = assistant_local_for_request($req, $hint);
		$action = assistant_local_decide($mode, $found, $scope['type']);
		$route = $hint === null ? '' : $hint['route'];
		$home_id = $scope['type'] === 'server' ? $scope['home_id'] : 0;
		if ($action === 'answer') {
			$local = assistant_triage_local_result($found['text'], '', $route, $found['answered_by']);
			assistant_record($db, $req['user_id'], $req['question'], $local, $scope['key'], $home_id);
			assistant_memory_add($scope['key'], $req['question'], $local['text']);
			return assistant_json(200, array('text' => $local['text'], 'buttons' => array(), 'deep' => false, 'auto_deep' => false));
		} elseif ($action === 'escalate') {
			// Say so at once; the deeper check starts by itself and carries the evidence.
			$_SESSION['assistant_package'][$scope['key']] = assistant_local_package_text($found['package']);
			$_SESSION['assistant_hint'][$scope['key']] = $hint;
			$line = assistant_local_escalation_line($req['question']);
			$escalated = assistant_triage_local_result($line, '', $route, 'escalated');
			$escalated['escalation_reason'] = $found['reason'];
			assistant_record($db, $req['user_id'], $req['question'], $escalated, $scope['key'], $home_id);
			return assistant_json(200, array('text' => $line, 'buttons' => array(), 'deep' => true, 'auto_deep' => true));
		}
	}
	// Reference notes from our documentation (needs the local AI; without it this does nothing). A how-to
	// question that matches nothing loses its how-to hint.
	require_once(__DIR__ . '/assistant_retrieval.php');
	assistant_kb_db($db);
	list($notes, $kb_ready, $kb_hits) = assistant_kb_notes($req['question'], $cfg, $scope['type'] === 'admin');
	$hint = assistant_kb_check_hint($hint, $kb_hits, $kb_ready);
	$_SESSION['assistant_hint'][$scope['key']] = $hint; // deep.php reads it for the deeper check
	$hint_text = $hint === null ? '' : $hint['text'];
	if ($scope['type'] === 'product') {
		$opts = array('cfg' => $cfg, 'max_steps' => 0, 'max_tokens' => (int)$cfg['assistant_max_output_tokens'], 'max_question_tokens' => (int)$cfg['assistant_max_question_tokens'], 'hint' => $hint_text, 'notes' => $notes);
		$result = assistant_run_tiered($cfg, $tier, function ($model, $effort, $t) use ($req, $history, $opts) {
			return assistant_ask($t['key'], $model, $effort, $history, $req['question'], null, 'product', $t['api_post'], $opts);
		});
		$result['deep'] = false;
	} else {
		$result = assistant_run_tiered($cfg, $tier, function ($model, $effort, $t) use ($req, $history, $scope, $cfg, $hint_text, $notes) {
			return assistant_quick($t['key'], $model, $effort, $history, $req['question'], $scope['type'], $t['api_post'], array('cfg' => $cfg, 'hint' => $hint_text, 'notes' => $notes));
		});
	}

	$result['route'] = $hint === null ? '' : $hint['route'];
	assistant_record($db, $req['user_id'], $req['question'], $result, $scope['key'], $scope['type'] === 'server' ? $scope['home_id'] : 0);
	// When the deeper check follows, it adds the finished exchange to the model's memory itself (job.php).
	if (!$result['error'] && !$result['deep']) {
		assistant_memory_add($scope['key'], $req['question'], $result['text']);
	}
	assistant_json(200, array('text' => $result['text'], 'buttons' => $result['buttons'], 'deep' => $result['deep'], 'auto_deep' => $result['deep'] && $req['is_admin']));
	if ($shadow) {
		// The user already has the answer; work out the local one for the comparison log (bounded by the investigator's deadline).
		assistant_finish_response();
		require_once(__DIR__ . '/assistant_local.php');
		$found = assistant_local_for_request($req, $hint);
		if ($found !== null) {
			assistant_audit($db, $req['user_id'], '[shadow] ' . $req['question'], 'shadow:' . (isset($found['answered_by']) ? $found['answered_by'] : 'escalate:' . $found['reason']), isset($found['text']) ? $found['text'] : json_encode($found['package']));
		}
	}
}

assistant_main();
?>

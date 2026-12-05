<?php
/*
 * Endpoint for the Assistant chat box: stage 1 of a question. Receives one question (POST) and the chat's
 * scope token and answers with JSON. Needs a logged-in panel session and the page's CSRF token.
 *
 * Chats that have tools (a server, the dashboard, the admin chat) get ONE small call with no tools: it answers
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

	if ($scope['type'] === 'product') {
		list($model, $effort) = assistant_model_for_scope($cfg, 'product');
		$opts = array('cfg' => $cfg, 'max_steps' => 0, 'max_tokens' => (int)$cfg['assistant_max_output_tokens'], 'max_question_tokens' => (int)$cfg['assistant_max_question_tokens']);
		$result = assistant_ask($req['key'], $model, $effort, $history, $req['question'], null, 'product', 'assistant_api_post', $opts);
		$result['deep'] = false;
	} else {
		$result = assistant_quick($req['key'], $cfg['assistant_quick_model'], $cfg['assistant_quick_effort'], $history, $req['question'], $scope['type'], 'assistant_api_post', array('cfg' => $cfg));
	}

	assistant_record($db, $req['user_id'], $req['question'], $result, $scope['key'], $scope['type'] === 'server' ? $scope['home_id'] : 0);
	// When the deeper check follows, it adds the finished exchange to the model's memory itself (job.php).
	if (!$result['error'] && !$result['deep']) {
		assistant_memory_add($scope['key'], $req['question'], $result['text']);
	}
	assistant_json(200, array('text' => $result['text'], 'buttons' => $result['buttons'], 'deep' => $result['deep'], 'auto_deep' => $result['deep'] && $req['is_admin']));
}

assistant_main();
?>

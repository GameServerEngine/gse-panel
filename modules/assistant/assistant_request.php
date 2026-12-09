<?php
/*
 * The checks every question goes through before the model is called, shared by ask.php (stage 1, the quick
 * answer) and deep.php (stage 2, the deeper check): login, page token, scope, switches, key, question text
 * and every limit. A deeper check is not a new question, so its pace limits read the jobs table instead of the log.
 */

require_once(__DIR__ . '/assistant_boot.php');

// The first limit this request runs into: array(http status, text), or null when it may go ahead.
// $stage is 'quick' (ask.php) or 'deep' (deep.php).
function assistant_limit_error($db, $user_id, $cfg, $settings, $scope, $is_admin, $panel_root, $stage)
{
	// Cheapest check first. The budget stops everyone; the other caps are for customers.
	if ($stage === 'deep') {
		if (assistant_jobs_active($db, $user_id) >= 1) {
			return array(429, 'A deeper check is already running. Wait for it to finish.');
		}
		$recent = assistant_jobs_since($db, $user_id, (int)$cfg['assistant_seconds_between']);
		$hourly = assistant_jobs_since($db, $user_id, 3600);
	} else {
		$recent = assistant_requests_since($db, $user_id, (int)$cfg['assistant_seconds_between']);
		$hourly = assistant_requests_since($db, $user_id, 3600);
	}
	if ($recent >= 1) {
		return array(429, 'Please wait a few seconds before asking again.');
	}
	if ($hourly >= (int)$cfg['assistant_per_hour']) {
		return array(429, 'You have reached the limit of questions for this hour. Please try again later.');
	}
	list($month_in, $month_out, $month_requests) = assistant_month_totals($db);
	if (assistant_cost_usd($month_in, $month_out, $cfg) >= (float)$cfg['assistant_monthly_budget_usd']) {
		return array(429, 'The assistant has used its budget for this month. It will be back next month, or an administrator can raise the budget.');
	}
	if ($is_admin) {
		return null;
	}
	require_once($panel_root . '/includes/demo.php');
	if (demo_is_session($settings) && assistant_tokens_this_month($db, $user_id) >= (int)$cfg['assistant_demo_monthly_tokens']) {
		return array(429, 'The demo has used its AI allowance for this month. Install GameServer Engine to use AI Assist with your own key.');
	}
	if (assistant_tokens_this_month($db, $user_id) >= (int)$cfg['assistant_user_monthly_tokens']) {
		return array(429, 'You have used this month\'s assistant allowance.');
	}
	if ($scope['type'] === 'server' && assistant_server_tokens_this_month($db, $scope['home_id']) >= assistant_server_cap($cfg, $scope['home_id'])) {
		return array(429, 'This server has used its assistant allowance for the month.');
	}
	return null;
}

// Runs every check. Returns array(db, panel_root, user_id, scope, cfg, key, is_admin, question), or null
// after answering the error itself.
function assistant_request_start($stage)
{
	global $db;
	$ctx = assistant_boot();
	if ($ctx === null) {
		return null;
	}
	list($panel_root, $user_id) = $ctx;

	require_once(__DIR__ . '/assistant_lib.php');
	require_once(__DIR__ . '/assistant_tools.php');
	require_once(__DIR__ . '/assistant_usage.php');
	require_once(__DIR__ . '/assistant_jobs.php');
	require_once(__DIR__ . '/assistant_settings.php');

	$scope = assistant_scope_resolve($db, $user_id, isset($_POST['scope']) ? (string)$_POST['scope'] : '');
	if ($scope === null) {
		assistant_json(403, array('text' => 'Open the assistant from your server page in Game Monitor.'));
		return null;
	}
	if ($stage === 'deep' && $scope['type'] === 'product') {
		assistant_json(400, array('text' => 'This chat has nothing to look into.'));
		return null;
	}
	$settings = $db->getSettings();
	$cfg = assistant_config($settings);
	$is_admin = $db->isAdmin($user_id);
	$problem = null;
	if ($cfg['assistant_enabled'] !== '1') {
		$problem = array(503, 'The assistant is switched off.');
	} elseif (!$is_admin && $cfg['assistant_customer_enabled'] !== '1') {
		$problem = array(503, 'The assistant is only open to administrators right now.');
	}
	$key = assistant_resolve_key($cfg, $settings);
	$cfg['provider_keys'] = assistant_provider_keys($cfg, $settings);
	// At least one provider must be usable (the tier fallback picks it); the chosen tiers may use OpenAI only.
	if ($problem === null && $key === '' && !assistant_provider_ready($cfg, 'openai')) {
		$problem = array(503, 'The assistant is not set up on this panel yet.');
	}
	$question = trim(isset($_POST['question']) ? (string)$_POST['question'] : '');
	if ($problem === null && $question === '') {
		$problem = array(400, 'Type a question first.');
	}
	if ($problem === null) {
		assistant_ensure_tables($db);
		$problem = assistant_limit_error($db, $user_id, $cfg, $settings, $scope, $is_admin, $panel_root, $stage);
	}
	if ($problem !== null) {
		assistant_json($problem[0], array('text' => $problem[1]));
		return null;
	}
	return array('db' => $db, 'panel_root' => $panel_root, 'user_id' => $user_id, 'scope' => $scope, 'cfg' => $cfg, 'key' => $key,
		'is_admin' => $is_admin, 'choice' => assistant_choice_clean($is_admin, $scope['type'], isset($_POST['brain']) ? $_POST['brain'] : '', isset($_POST['effort']) ? $_POST['effort'] : ''), 'question' => mb_substr($question, 0, ASSISTANT_MAX_QUESTION_CHARS));
}
?>

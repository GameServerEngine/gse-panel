<?php
/*
 * Stage 2 of a question, the deeper check: the tool loop, run as a background job so the browser never
 * waits on one long request. deep.php makes the job row and starts deep_worker.php (a PHP command-line
 * process); the page polls job.php. The worker writes what it is doing into `progress` and the answer into `result`.
 */

require_once(__DIR__ . '/assistant_usage.php');

// A job that is still queued or running after this long is treated as dead.
if (!defined('ASSISTANT_JOB_STALE_SECONDS')) define('ASSISTANT_JOB_STALE_SECONDS', 1200);
// A job that nobody picked up after this long means the worker could not be started.
if (!defined('ASSISTANT_JOB_START_SECONDS')) define('ASSISTANT_JOB_START_SECONDS', 30);

function assistant_job_create($db, $user_id, $scope, $question, $history, $model = '', $effort = '', $hint = null, $package = '', $choice = null)
{
	$id = $db->resultInsertId('assistant_jobs', array(
		'user_id' => (int)$user_id,
		'scope_key' => $scope['key'],
		'home_id' => $scope['type'] === 'server' ? (int)$scope['home_id'] : 0,
		'status' => 'queued',
		'question' => $question,
		'history' => json_encode($history),
		'model' => $model,
		'effort' => $effort,
		'tier' => $choice === null ? '' : $choice['brain'],
		'effort_level' => $choice === null ? '' : $choice['effort'],
		'route' => $hint === null ? '' : $hint['route'],
		'route_home_id' => $hint === null ? 0 : (int)$hint['home_id'],
		'created' => date('Y-m-d H:i:s'),
	) + ($package !== '' ? array('package' => $package) : array()));
	if (!$id) {
		return 0;
	}
	// The limits and the age checks compare with the database clock (NOW()), so the row uses it too.
	assistant_job_set($db, (int)$id, array('created' => true));
	return (int)$id;
}

function assistant_job_get($db, $job_id)
{
	$rows = $db->resultQuery('SELECT *, TIMESTAMPDIFF(SECOND, created, NOW()) AS age FROM ' . assistant_table('jobs') . ' WHERE id = ' . (int)$job_id);
	return isset($rows[0]) ? $rows[0] : null;
}

// $fields: column => value. Whole numbers are written as numbers, true means the database's NOW(), everything else is text.
function assistant_job_set($db, $job_id, $fields)
{
	$set = array();
	foreach ($fields as $column => $value) {
		if ($value === true) {
			$sql_value = 'NOW()';
		} else {
			$sql_value = is_int($value) ? $value : "'" . $db->real_escape_string((string)$value) . "'";
		}
		$set[] = '`' . $column . '` = ' . $sql_value;
	}
	$db->query('UPDATE ' . assistant_table('jobs') . ' SET ' . implode(', ', $set) . ' WHERE id = ' . (int)$job_id);
}

// Deeper checks this user started in the last N seconds.
function assistant_jobs_since($db, $user_id, $seconds)
{
	$rows = $db->resultQuery('SELECT COUNT(*) AS n FROM ' . assistant_table('jobs')
		. ' WHERE user_id = ' . (int)$user_id . ' AND created > (NOW() - INTERVAL ' . (int)$seconds . ' SECOND)');
	return isset($rows[0]['n']) ? (int)$rows[0]['n'] : 0;
}

// Deeper checks of this user that are queued or running right now (a dead one does not count).
function assistant_jobs_active($db, $user_id)
{
	$rows = $db->resultQuery('SELECT COUNT(*) AS n FROM ' . assistant_table('jobs')
		. ' WHERE user_id = ' . (int)$user_id . " AND status IN ('queued', 'running') AND created > (NOW() - INTERVAL " . (int)ASSISTANT_JOB_STALE_SECONDS . ' SECOND)');
	return isset($rows[0]['n']) ? (int)$rows[0]['n'] : 0;
}

// What the person sees while a tool runs.
function assistant_job_progress_text($tool)
{
	$labels = array(
		'diagnose_server' => 'Checking the server, its machine and its log...',
		'game_facts' => 'Looking up our notes on the game...',
		'kb_search' => 'Searching our documentation...',
		'all_servers_status' => 'Checking all servers...',
		'list_servers' => 'Looking up the servers...',
		'server_status' => 'Checking the server status...',
		'server_log' => 'Reading the server log...',
		'database_info' => 'Looking at the server databases...',
		'ftp_info' => 'Checking the FTP account...',
		'list_files' => 'Looking through the server files...',
		'read_file' => 'Reading a file...',
		'db_query' => 'Asking the database...',
		'agents_health' => 'Checking the agent machines...',
		'mysql_health' => 'Checking the database servers...',
		'game_databases' => 'Checking the game databases...',
		'panel_health' => 'Checking the panel...',
		'panel_list' => 'Looking through the panel files...',
		'panel_read' => 'Reading a panel file...',
		'panel_search' => 'Searching the panel code...',
		'agent_list' => 'Looking through files on the agent...',
		'agent_read' => 'Reading a file on the agent...',
		'db_read' => 'Reading the database...',
	);
	return isset($labels[$tool]) ? $labels[$tool] : 'Working on it (' . $tool . ')...';
}

// The scope of a job, checked again from the stored user and scope key (the worker has no session).
// Returns null when the person may no longer use it.
function assistant_job_scope($db, $user_id, $job)
{
	require_once(__DIR__ . '/assistant_tools.php');
	$key = (string)$job['scope_key'];
	if ($key === 'admin') {
		return $db->isAdmin($user_id) ? array('type' => 'admin', 'key' => 'admin') : null;
	}
	if ($key === 'user') {
		return array('type' => 'user', 'key' => 'user');
	}
	if (!preg_match('/^s(\d+)$/', $key, $m)) {
		return null;
	}
	list($home, $why) = assistant_open_home($db, $user_id, (int)$m[1]);
	return $home === null ? null : array('type' => 'server', 'home_id' => (int)$m[1], 'key' => $key);
}

function assistant_job_fail($db, $job_id, $text)
{
	assistant_job_set($db, $job_id, array('status' => 'error', 'result' => $text, 'finished' => true));
}

// Runs one queued job to the end: the tool loop with the deeper-check limits, then records the usage.
// $api_post is the function that talks to the model (a fake one in tests).
function assistant_job_run($db, $panel_root, $job_id, $api_post = 'assistant_api_post')
{
	require_once(__DIR__ . '/assistant_lib.php');
	require_once(__DIR__ . '/assistant_tools.php');
	require_once(__DIR__ . '/assistant_settings.php');
	require_once(__DIR__ . '/assistant_local.php');

	$job = assistant_job_get($db, $job_id);
	if ($job === null || $job['status'] !== 'queued') {
		return; // taken by another worker, or gone
	}
	assistant_job_set($db, $job_id, array('status' => 'running', 'progress' => 'Starting...'));
	$user_id = (int)$job['user_id'];
	$settings = $db->getSettings();
	$cfg = assistant_config($settings);
	$scope = assistant_job_scope($db, $user_id, $job);
	$key = assistant_resolve_key($cfg, $settings);
	$cfg['provider_keys'] = assistant_provider_keys($cfg, $settings);
	if ($scope === null || $cfg['assistant_enabled'] !== '1' || (!$db->isAdmin($user_id) && $cfg['assistant_customer_enabled'] !== '1')) {
		return assistant_job_fail($db, $job_id, 'You can no longer use the assistant for this.');
	}
	if ($key === '' && !assistant_provider_ready($cfg, 'openai')) {
		return assistant_job_fail($db, $job_id, 'The assistant is not set up on this panel yet.');
	}
	$run_tool = function ($name, $input) use ($db, $user_id, $panel_root, $scope, $cfg) {
		return assistant_run_tool($db, $user_id, $panel_root, $name, $input, $scope, $cfg);
	};
	$opts = array(
		'cfg' => $cfg,
		'max_steps' => (int)$cfg['assistant_deep_max_steps'],
		'package' => isset($job['package']) ? (string)$job['package'] : '',
		'max_tokens' => (int)$cfg['assistant_max_output_tokens'],
		'max_question_tokens' => (int)$cfg['assistant_deep_max_question_tokens'],
		'progress' => function ($tool) use ($db, $job_id) {
			assistant_job_set($db, $job_id, array('progress' => assistant_job_progress_text($tool)));
		},
	);
	// The admin's Brain and Effort choice for this request, checked again here (anybody else gets the Smarter tier).
	$choice = assistant_choice_clean($db->isAdmin($user_id), $scope['type'], (string)$job['tier'], (string)$job['effort_level']);
	$history = json_decode((string)$job['history'], true);
	require_once(__DIR__ . '/assistant_triage.php');
	$opts['hint'] = assistant_route_hint((string)$job['route'], (int)$job['route_home_id']);
	require_once(__DIR__ . '/assistant_retrieval.php');
	assistant_kb_db($db);
	$opts['notes'] = assistant_kb_notes((string)$job['question'], $cfg, $scope['type'] === 'admin')[0];
	if ($opts['package'] !== '') {
		$opts['max_steps'] = min($opts['max_steps'], ASSISTANT_LOCAL_PACKAGE_STEPS); // the evidence is already gathered
	}
	$result = assistant_run_tiered($cfg, assistant_tier_for_choice($choice, 'deep'), function ($model, $effort, $t) use ($history, $job, $run_tool, $scope, $opts) {
		return assistant_ask($t['key'] === null ? '' : $t['key'], $model, $effort, is_array($history) ? $history : array(), (string)$job['question'], $run_tool, $scope['type'], $t['api_post'], $opts);
	}, array('api_post' => $api_post));

	$result['route'] = (string)$job['route'];
	assistant_record($db, $user_id, (string)$job['question'], $result, $scope['key'], $scope['type'] === 'server' ? $scope['home_id'] : 0, true);
	assistant_job_set($db, $job_id, array(
		'status' => $result['error'] ? 'error' : 'done',
		'progress' => '',
		'result' => $result['text'],
		'buttons' => json_encode($result['buttons']),
		'tools' => substr(implode(',', $result['tools']), 0, 255),
		'tokens' => (int)($result['input_tokens'] + $result['output_tokens']),
		'model' => (string)$result['model'],
		'effort' => (string)$result['effort'],
		'finished' => true,
	));
}

// What job.php tells the browser. A job nobody started, or one that stopped answering, is turned into an error here.
function assistant_job_public($db, $job)
{
	$age = (int)$job['age'];
	if ($job['status'] === 'queued' && $age > ASSISTANT_JOB_START_SECONDS) {
		assistant_job_fail($db, (int)$job['id'], 'The deeper check could not be started on this server. Please ask an administrator to check that PHP can run background jobs.');
		$job = assistant_job_get($db, (int)$job['id']);
	} elseif ($job['status'] === 'running' && $age > ASSISTANT_JOB_STALE_SECONDS) {
		assistant_job_fail($db, (int)$job['id'], 'The deeper check took too long and was stopped. Please ask again with a narrower question.');
		$job = assistant_job_get($db, (int)$job['id']);
	}
	$out = array('status' => $job['status'], 'progress' => (string)$job['progress']);
	if ($job['status'] === 'done' || $job['status'] === 'error') {
		$buttons = json_decode((string)$job['buttons'], true);
		$out['text'] = (string)$job['result'];
		$out['buttons'] = is_array($buttons) ? $buttons : array();
	}
	return $out;
}

// Starts deep_worker.php in the background. Returns false when this PHP cannot do that.
// The shell puts the worker in the background and ends at once, so proc_close returns straight away.
function assistant_job_spawn($job_id)
{
	$disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
	if (!function_exists('proc_open') || in_array('proc_open', $disabled, true) || DIRECTORY_SEPARATOR !== '/') {
		return false;
	}
	// Under a web server PHP_BINARY is php-fpm or apache, not the command-line php.
	$bin = basename(PHP_BINARY) === 'php' ? PHP_BINARY : (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php');
	$command = 'nohup ' . escapeshellarg($bin) . ' ' . escapeshellarg(__DIR__ . '/deep_worker.php') . ' ' . (int)$job_id . ' >/dev/null 2>&1 &';
	$null = array('file', '/dev/null', 'r');
	$process = @proc_open($command, array($null, array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($process)) {
		return false;
	}
	proc_close($process);
	return true;
}
?>

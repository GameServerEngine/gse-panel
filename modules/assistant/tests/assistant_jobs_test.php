<?php
// Checks the deeper-check job (assistant_jobs.php), the request limits (assistant_request.php) and the
// on-screen history (assistant_history.php) with a fake database and a fake model. No network, no API key.
// Run: php modules/assistant/tests/assistant_jobs_test.php   (stderr may carry an XML-RPC parser notice; it is harmless)
$table_prefix = 'gse_';
require_once(__DIR__ . '/../assistant_request.php');
require_once(__DIR__ . '/../assistant_jobs.php');
require_once(__DIR__ . '/../assistant_history.php');
require_once(__DIR__ . '/../assistant_settings.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

class JobsDb
{
	public $jobs = array();
	public $sql = array();          // every statement that was not a job update
	public $settings = array('assistant_enabled' => '1', 'assistant_api_key' => 'sk-ant-test');
	public $admins = array(1);
	public $owned = array(10);
	public $counts = array('log' => 0, 'jobs_since' => 0, 'jobs_active' => 0);
	public $age = 0;
	public $history_rows = array();
	function getSettings() { return $this->settings; }
	function isAdmin($user_id) { return in_array($user_id, $this->admins, true); }
	function real_escape_string($v) { return addslashes((string)$v); }
	function getIpPorts() { return array(array('home_id' => 10, 'home_name' => 'S10', 'ip' => '1.1.1.1', 'port' => 1)); }
	function getIpPortsForUser($user_id) { return $this->getIpPorts(); }
	function getUserGameHome($user_id, $home_id) { return in_array((int)$home_id, $this->owned, true) ? array('home_id' => $home_id) : false; }
	function getGameHome($home_id, $with_address = false) { return array('home_id' => $home_id, 'home_name' => 'S' . $home_id, 'ip' => '1.1.1.1', 'port' => 1, 'mods' => array(1 => array())); }
	function resultInsertId($table, $fields)
	{
		$id = count($this->jobs) + 1;
		$this->jobs[$id] = $fields + array('id' => $id, 'progress' => '', 'result' => '', 'buttons' => '', 'tools' => '', 'tokens' => 0, 'finished' => null);
		return $id;
	}
	function query($sql)
	{
		if (preg_match('/^UPDATE `gse_assistant_jobs` SET (.*) WHERE id = (\d+)$/s', $sql, $m)) {
			preg_match_all("/`(\w+)` = (NOW\(\)|\d+|'((?:[^'\\\\]|\\\\.)*)')/s", $m[1], $pairs, PREG_SET_ORDER);
			foreach ($pairs as $pair) {
				$this->jobs[(int)$m[2]][$pair[1]] = isset($pair[3]) && $pair[3] !== '' || $pair[2] === "''" ? stripslashes($pair[3]) : ($pair[2] === 'NOW()' ? 'now' : (int)$pair[2]);
			}
			return true;
		}
		$this->sql[] = $sql;
		return true;
	}
	function resultQuery($sql)
	{
		$this->sql[] = $sql;
		if (strpos($sql, 'SHOW COLUMNS') === 0) {
			return array(array('Field' => 'id'));
		}
		if (preg_match('/FROM `gse_assistant_jobs` WHERE id = (\d+)/', $sql, $m)) {
			return isset($this->jobs[(int)$m[1]]) ? array($this->jobs[(int)$m[1]] + array('age' => $this->age)) : array();
		}
		if (strpos($sql, 'COUNT(*)') !== false) {
			$key = strpos($sql, 'assistant_log') !== false ? 'log' : (strpos($sql, "status IN") !== false ? 'jobs_active' : 'jobs_since');
			return array(array('n' => $this->counts[$key]));
		}
		if (strpos($sql, 'FROM `gse_assistant_log`') !== false && strpos($sql, 'SELECT id, question') !== false) {
			return $this->history_rows;
		}
		return array();
	}
}

// Job 1 of a fresh fake database. User 1 is the administrator, user 7 an ordinary customer.
function new_job($db, $scope, $question = 'why is server 10 down?', $user_id = null)
{
	return assistant_job_create($db, $user_id !== null ? $user_id : ($scope['type'] === 'admin' ? 1 : 7), $scope, $question, array(array('role' => 'user', 'content' => 'earlier'), array('role' => 'assistant', 'content' => 'answer')));
}

// A model that asks for list_servers once, then answers. It also looks at the job's progress line while "working".
$api_calls = 0;
$progress_seen = '';
$job_db_ref = null;
$fake_api = function ($key, $body) use (&$api_calls, &$progress_seen, &$job_db_ref) {
	$api_calls++;
	if ($api_calls === 1) {
		return array(200, array('stop_reason' => 'tool_use', 'usage' => array('input_tokens' => 100, 'output_tokens' => 10),
			'content' => array(array('type' => 'tool_use', 'id' => 'a', 'name' => 'list_servers', 'input' => array()))));
	}
	$progress_seen = $job_db_ref->jobs[1]['progress'];
	return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 200, 'output_tokens' => 30),
		'content' => array(array('type' => 'text', 'text' => 'Server 10 is stopped. **Restart** it.'))));
};

// ---- job: create, run, result ---------------------------------------------------------------
$db = new JobsDb();
$job_db_ref = $db;
$id = new_job($db, array('type' => 'admin', 'key' => 'admin'));
check('a job is created queued, with the question and the model memory', $id === 1 && $db->jobs[1]['status'] === 'queued' && $db->jobs[1]['question'] === 'why is server 10 down?' && strpos($db->jobs[1]['history'], 'earlier') !== false);
assistant_job_run($db, '/tmp', $id, $fake_api);
check('the job finishes done with the answer', $db->jobs[1]['status'] === 'done' && $db->jobs[1]['result'] === 'Server 10 is stopped. **Restart** it.');
check('the progress line named the step while it ran, and is empty at the end', $progress_seen === 'Looking up the servers...' && $db->jobs[1]['progress'] === '');
check('the job keeps tools, tokens and a finish time', $db->jobs[1]['tools'] === 'list_servers' && $db->jobs[1]['tokens'] === 340 && $db->jobs[1]['finished'] === 'now');
$logged = '';
foreach ($db->sql as $sql) {
	if (strpos($sql, 'INSERT INTO `gse_assistant_log`') === 0) {
		$logged = $sql;
	}
}
check('the final answer is logged as "(deeper)" with the chat key', strpos($logged, "'(deeper) [admin] why is server 10 down?'") !== false && strpos($logged, 'Server 10 is stopped') !== false);
check('usage is recorded for the user', count(array_filter($db->sql, function ($s) { return strpos($s, 'INSERT INTO `gse_assistant_usage`') === 0; })) === 1);
$calls_before = $api_calls;
assistant_job_run($db, '/tmp', $id, $fake_api);
check('a finished job is not run again', $api_calls === $calls_before);

// The deeper check uses its own step limit
$api_calls = 0;
$db = new JobsDb();
$db->settings['assistant_deep_max_steps'] = '2';
$job_db_ref = $db;
$endless = function ($key, $body) use (&$api_calls) {
	$api_calls++;
	if (isset($body['tool_choice'])) {
		return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 5, 'output_tokens' => 5), 'content' => array(array('type' => 'text', 'text' => 'Partial findings.'))));
	}
	return array(200, array('stop_reason' => 'tool_use', 'usage' => array('input_tokens' => 5, 'output_tokens' => 5),
		'content' => array(array('type' => 'tool_use', 'id' => 'x' . $api_calls, 'name' => 'list_servers', 'input' => array()))));
};
assistant_job_run($db, '/tmp', new_job($db, array('type' => 'admin', 'key' => 'admin')), $endless);
check('assistant_deep_max_steps limits each run, the capped Haiku run is retried once on Smarter (2 x (2 steps + summary + 1)), partial findings kept', $db->jobs[1]['status'] === 'done' && strpos($db->jobs[1]['result'], 'Partial findings.') !== false && $api_calls === 8);

// A person who lost access, or a chat that is no longer allowed, gets an error and no model call
$api_calls = 0;
$db = new JobsDb();
$id = new_job($db, array('type' => 'server', 'home_id' => 99, 'key' => 's99'));
assistant_job_run($db, '/tmp', $id, $fake_api);
check('a job for a server the user does not have fails without calling the model', $db->jobs[1]['status'] === 'error' && $api_calls === 0);
$db = new JobsDb();
$id = new_job($db, array('type' => 'admin', 'key' => 'admin'), 'q', 7); // user 7 is not an administrator
assistant_job_run($db, '/tmp', $id, $fake_api);
check('a job in the admin chat of a non-administrator fails', $db->jobs[1]['status'] === 'error' && $api_calls === 0);
$db = new JobsDb();
$db->settings['assistant_enabled'] = '0';
$id = new_job($db, array('type' => 'user', 'key' => 'user'));
assistant_job_run($db, '/tmp', $id, $fake_api);
check('a job fails when the assistant was switched off meanwhile', $db->jobs[1]['status'] === 'error' && $api_calls === 0);
$db = new JobsDb();
$db->settings['assistant_customer_enabled'] = '0';
$id = new_job($db, array('type' => 'user', 'key' => 'user'));
assistant_job_run($db, '/tmp', $id, $fake_api);
check('a job fails when customers were switched off meanwhile', $db->jobs[1]['status'] === 'error');
$db = new JobsDb();
$id = new_job($db, array('type' => 'user', 'key' => 'user'));
$job_db_ref = $db;
$api_calls = 0;
assistant_job_run($db, '/tmp', $id, $fake_api);
check('a customer can run a deeper check in the dashboard (user) scope', $db->jobs[1]['status'] === 'done');

// ---- what job.php shows ---------------------------------------------------------------------
$db = new JobsDb();
$id = new_job($db, array('type' => 'user', 'key' => 'user'));
$db->age = 5;
$public = assistant_job_public($db, assistant_job_get($db, $id));
check('a queued job shows its status and no result', $public['status'] === 'queued' && !isset($public['text']));
$db->age = ASSISTANT_JOB_START_SECONDS + 1;
$public = assistant_job_public($db, assistant_job_get($db, $id));
check('a job nobody started becomes an error with a reason', $public['status'] === 'error' && strpos($public['text'], 'could not be started') !== false);
$db = new JobsDb();
$id = new_job($db, array('type' => 'user', 'key' => 'user'));
assistant_job_set($db, $id, array('status' => 'running', 'progress' => 'Reading the server log...'));
$db->age = 100;
$public = assistant_job_public($db, assistant_job_get($db, $id));
check('a running job shows the progress line', $public['status'] === 'running' && $public['progress'] === 'Reading the server log...');
$db->age = ASSISTANT_JOB_STALE_SECONDS + 1;
check('a job that ran too long is stopped', assistant_job_public($db, assistant_job_get($db, $id))['status'] === 'error');
$db = new JobsDb();
$id = new_job($db, array('type' => 'user', 'key' => 'user'));
assistant_job_set($db, $id, array('status' => 'done', 'result' => 'Answer', 'buttons' => json_encode(array(array('label' => 'Restart', 'url' => 'home.php?m=gamemanager&p=restart')))));
$public = assistant_job_public($db, assistant_job_get($db, $id));
check('a finished job returns the text and the buttons', $public['text'] === 'Answer' && $public['buttons'][0]['label'] === 'Restart');
check('progress labels exist for the tools', assistant_job_progress_text('server_log') === 'Reading the server log...' && assistant_job_progress_text('diagnose_server') !== '' && strpos(assistant_job_progress_text('unknown_tool'), 'unknown_tool') !== false);

// ---- limits (the same for both stages, jobs counted for stage 2) ------------------------------
$cfg = assistant_config(array());
$scope = array('type' => 'admin', 'key' => 'admin');
$db = new JobsDb();
check('nothing is limited at the start (quick)', assistant_limit_error($db, 1, $cfg, $db->settings, $scope, true, '/tmp', 'quick') === null);
check('nothing is limited at the start (deep)', assistant_limit_error($db, 1, $cfg, $db->settings, $scope, true, '/tmp', 'deep') === null);
$db->counts['log'] = 1;
$error = assistant_limit_error($db, 1, $cfg, $db->settings, $scope, true, '/tmp', 'quick');
check('quick: seconds_between uses the question log', $error !== null && $error[0] === 429);
check('deep: the question log does not stop the deeper check that follows its quick answer', assistant_limit_error($db, 1, $cfg, $db->settings, $scope, true, '/tmp', 'deep') === null);
$db = new JobsDb();
$db->counts['jobs_active'] = 1;
$error = assistant_limit_error($db, 1, $cfg, $db->settings, $scope, true, '/tmp', 'deep');
check('deep: only one deeper check at a time', $error !== null && $error[0] === 429 && strpos($error[1], 'already running') !== false);
$db = new JobsDb();
$db->counts['jobs_since'] = 1;
check('deep: seconds_between counts jobs', assistant_limit_error($db, 1, $cfg, $db->settings, $scope, true, '/tmp', 'deep')[0] === 429);
$cfg_hour = assistant_config(array('assistant_per_hour' => '1'));
check('deep: per_hour counts jobs', assistant_limit_error($db, 1, $cfg_hour, $db->settings, $scope, true, '/tmp', 'deep')[0] === 429);
$cfg_zero = assistant_config(array('assistant_monthly_budget_usd' => '0'));
$db = new JobsDb();
check('the monthly budget stops both stages', assistant_limit_error($db, 1, $cfg_zero, $db->settings, $scope, true, '/tmp', 'quick')[0] === 429 && assistant_limit_error($db, 1, $cfg_zero, $db->settings, $scope, true, '/tmp', 'deep')[0] === 429);
$sql_text = implode("\n", array_filter($db->sql, function ($s) { return strpos($s, 'assistant_log') !== false; }));
$db->sql = array();
assistant_requests_since($db, 7, 3);
check('questions are counted without the "(deeper)" log rows', strpos($db->sql[0], "NOT LIKE '(deeper) %'") !== false);
$root = realpath(__DIR__ . '/../../..');
$customer_scope = array('type' => 'server', 'home_id' => 10, 'key' => 's10');
$db = new JobsDb();
check('customers: the server token cap still applies to the deeper check', assistant_limit_error($db, 7, $cfg, $db->settings, $customer_scope, false, $root, 'deep') === null);

// ---- the model's memory and the person's history stay apart ---------------------------------------
$_SESSION = array();
assistant_memory_add('s10', 'q1', 'a1');
assistant_memory_add('s10', 'q2', 'a2');
assistant_memory_add('admin', 'x', 'y');
check('model memory is kept per chat in the session', count(assistant_memory_get('s10')) === 4 && count(assistant_memory_get('admin')) === 2 && assistant_memory_get('s99') === array());
for ($i = 0; $i < 10; $i++) {
	assistant_memory_add('s10', 'q', 'a');
}
check('model memory keeps only the last 8 messages', count(assistant_memory_get('s10')) === ASSISTANT_MAX_HISTORY);
check('the history log row prefixes are removed for display', assistant_history_split('[s52] why?') === array(false, 'why?') && assistant_history_split('(deeper) [admin] why?') === array(true, 'why?'));

$db = new JobsDb();
$db->history_rows = array(
	array('id' => '30', 'question' => '(deeper) [s52] why?', 'answer' => 'Deep answer'),
	array('id' => '29', 'question' => '[s52] why?', 'answer' => 'Quick answer'),
	array('id' => '28', 'question' => '[s52] older', 'answer' => 'Older answer'),
);
$page = assistant_history_fetch($db, 7, 's52', 0, 2);
$sql = end($db->sql);
check('history asks only for this user and this chat', strpos($sql, 'user_id = 7') !== false && strpos($sql, "LIKE '[s52] %'") !== false && strpos($sql, "LIKE '(deeper) [s52] %'") !== false);
check('history excludes scheduled-task and audit rows', strpos($sql, "NOT LIKE '%] [scheduled task %'") !== false && strpos($sql, "created > '2000-01-01") !== false);
check('history is oldest first, strips the prefix, flags deeper rows and says there is more', $page['more'] === true && count($page['items']) === 2 && $page['items'][0]['id'] === 29 && $page['items'][1]['id'] === 30 && $page['items'][1]['deeper'] === true && $page['items'][1]['question'] === 'why?');
assistant_history_fetch($db, 7, 's52', 29);
check('"Show older" pages by id', strpos(end($db->sql), 'AND id < 29') !== false && strpos(end($db->sql), 'ORDER BY id DESC') !== false);
$db->sql = array();
$page = assistant_history_fetch($db, 7, "s52' OR 1=1 --");
check('a chat key with odd characters returns nothing and runs no query', $page['items'] === array() && $db->sql === array());
check('the page size is 40', ASSISTANT_HISTORY_PAGE === 40 && strpos((function ($db) { assistant_history_fetch($db, 7, 'admin'); return end($db->sql); })($db), 'LIMIT 41') !== false);

// ---- the log table gets an id when an old install lacks one ---------------------------------------
$db = new JobsDb();
assistant_add_log_id($db);
check('an existing id column is left alone', count(array_filter($db->sql, function ($s) { return strpos($s, 'ALTER TABLE') === 0; })) === 0);
class NoIdDb extends JobsDb { public $alters = array(); function resultQuery($sql) { return strpos($sql, 'SHOW COLUMNS') === 0 ? array() : parent::resultQuery($sql); } function query($sql) { $this->alters[] = $sql; return true; } }
$db = new NoIdDb();
assistant_add_log_id($db);
check('a log table without id gets an auto-increment id with a unique key', count($db->alters) === 1 && strpos($db->alters[0], 'ADD COLUMN `id` bigint NOT NULL AUTO_INCREMENT') !== false && strpos($db->alters[0], 'UNIQUE KEY') !== false);

// ---- model tiers: the deeper check runs on the upgrade model; only an admin can think harder ------------
$models_seen = array();
$tier_api = function ($key, $body) use (&$models_seen) {
	$models_seen[] = array($body['model'], $body['output_config']['effort']);
	return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 10, 'output_tokens' => 5), 'content' => array(array('type' => 'text', 'text' => 'ok'))));
};
$db = new JobsDb();
$id = assistant_job_create($db, 1, array('type' => 'admin', 'key' => 'admin'), 'q', array(), 'claude-sonnet-5-5', 'medium');
assistant_job_run($db, '/tmp', $id, $tier_api);
check('deeper check without an admin choice: Smart (Haiku) at Average, recorded on the job and the log', $models_seen === array(array('claude-haiku-5-5', 'medium')) && $db->jobs[$id]['model'] === 'claude-haiku-5-5' && $db->jobs[$id]['effort'] === 'medium' && strpos(implode("\n", $db->sql), "'claude-haiku-5-5', 'medium', '', 'cloud', 'smart', 'average', 'anthropic', '')") !== false);
$models_seen = array();
$db = new JobsDb();
$id = assistant_job_create($db, 1, array('type' => 'admin', 'key' => 'admin'), 'q', array(), 'claude-sonnet-5-5', 'high', null, '', array('brain' => 'smarter', 'effort' => 'dietrying'));
assistant_job_run($db, '/tmp', $id, $tier_api);
check('admin think harder: upgrade model, high effort', $models_seen === array(array('claude-sonnet-5-5', 'high')) && $db->jobs[$id]['effort'] === 'high');
$models_seen = array();
$db = new JobsDb();
$id = assistant_job_create($db, 7, array('type' => 'user', 'key' => 'user'), 'q', array(), 'claude-sonnet-5-5', 'high', null, '', array('brain' => 'smarter', 'effort' => 'dietrying'));
assistant_job_run($db, '/tmp', $id, $tier_api);
check('a customer job that claims high effort still runs at the default tier and effort', $models_seen === array(array('claude-haiku-5-5', 'medium')) && $db->jobs[$id]['effort'] === 'medium');
$models_seen = array();
$db = new JobsDb();
$id = assistant_job_create($db, 1, array('type' => 'admin', 'key' => 'admin'), 'q', array());
assistant_job_run($db, '/tmp', $id, $tier_api);
check('the next request has no memory of "think harder": a job without it runs on Haiku at medium', $models_seen === array(array('claude-haiku-5-5', 'medium')));

// the route from the local triage travels with the job: stored by deep.php, a hint line in the worker's prompt, route in the log
$prompts = array();
$hint_api = function ($key, $body) use (&$prompts) {
	$prompts[] = $body['system'];
	return array(200, array('stop_reason' => 'end_turn', 'usage' => array('input_tokens' => 10, 'output_tokens' => 5), 'content' => array(array('type' => 'text', 'text' => 'ok'))));
};
$db = new JobsDb();
$id = assistant_job_create($db, 1, array('type' => 'admin', 'key' => 'admin'), 'q', array(), 'claude-sonnet-5-5', 'medium', array('route' => 'diagnose', 'home_id' => 10));
assistant_job_run($db, '/tmp', $id, $hint_api);
check('job with a triage route: stored, hint in the prompt, route in the log row', $db->jobs[$id]['route'] === 'diagnose' && (int)$db->jobs[$id]['route_home_id'] === 10 && strpos($prompts[0], 'Routing hint:') !== false && strpos($prompts[0], 'diagnose_server') !== false && strpos(implode("\n", $db->sql), "'diagnose', 'cloud', 'smart', 'average', 'anthropic', '')") !== false);

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);

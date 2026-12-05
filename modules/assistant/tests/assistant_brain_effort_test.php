<?php
// Brain / Effort controls: radio values, tier mapping and migration, provider selection and fallback, the OpenAI-compatible
// provider with a fake http, the chat UI output.
// Run: php modules/assistant/tests/assistant_brain_effort_test.php   (no database, no network, no API key)
require_once(__DIR__ . '/../assistant_lib.php');
require_once(__DIR__ . '/../assistant_settings.php');
require_once(__DIR__ . '/../assistant_tools.php');

$failures = 0;
function check($name, $ok)
{
	global $failures;
	echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
	if (!$ok) {
		$failures++;
	}
}

$default = array('brain' => 'smart', 'effort' => 'average');

// ---- radio values -------------------------------------------------------------------------------------------------
check('every allowed pair is accepted for an admin in the admin chat', (function () {
	foreach (array_keys(assistant_brains()) as $b) {
		foreach (array_keys(assistant_effort_levels()) as $e) {
			if (assistant_choice_clean(true, 'admin', $b, $e) !== array('brain' => $b, 'effort' => $e)) {
				return false;
			}
		}
	}
	return true;
})());
check('values outside the allowed set fall back to the default, each on its own',
	assistant_choice_clean(true, 'admin', 'genius', 'dietrying') === array('brain' => 'smart', 'effort' => 'dietrying')
	&& assistant_choice_clean(true, 'admin', 'smartest', "average'; DROP") === array('brain' => 'smartest', 'effort' => 'average')
	&& assistant_choice_clean(true, 'admin', array('smartest'), null) === $default && assistant_choice_clean(true, 'admin', '', '') === $default);
check('a customer, or an admin outside the admin chat, is always Smart + Average',
	assistant_choice_clean(false, 'admin', 'smartest', 'dietrying') === $default && assistant_choice_clean(false, 'server', 'smarter', 'minimal') === $default
	&& assistant_choice_clean(true, 'server', 'smartest', 'dietrying') === $default && assistant_choice_clean(true, 'product', 'smartest', 'dietrying') === $default);
// Per request: nothing is stored, so the next request without values is the default again (the page also resets the radios).
$first = assistant_tier_for_choice(assistant_choice_clean(true, 'admin', 'smartest', 'dietrying'), 'quick');
$second = assistant_tier_for_choice(assistant_choice_clean(true, 'admin', '', ''), 'quick');
check('reset per request: a chosen request runs on its choice, the next one on the default tier', $first === array('brain' => 'smartest', 'effort' => 'dietrying') && $second === 'default');
check('deeper check: default choice is the default tier (Smart, Average; run_tiered upgrades one step), a chosen one is used as picked',
	assistant_tier_for_choice($default, 'deep') === 'default' && assistant_tier_for_choice(array('brain' => 'smarter', 'effort' => 'minimal'), 'deep') === array('brain' => 'smarter', 'effort' => 'minimal'));

// ---- the chat UI --------------------------------------------------------------------------------------------------
require_once(__DIR__ . '/../assistant_ui.php');
$_SESSION = array();
ob_start();
assistant_render_chat('admin', 'Ask AI', 'intro', 'Type', 'AI');
$admin_html = ob_get_clean();
ob_start();
assistant_render_chat('user', 'Ask AI', 'intro', 'Type', 'AI');
$user_html = ob_get_clean();
check('admin chat: Brain group Smart, Smarter, Smartest and Effort group Medium, High (Minimal not offered)', (bool)preg_match('/>Brain<.*value="smart" checked.*value="smarter".*value="smartest".*>Effort<.*value="average" checked.*value="dietrying"/s', $admin_html)
	&& substr_count($admin_html, 'type="radio"') === 5 && strpos($admin_html, 'value="minimal"') === false && strpos($admin_html, '>Medium<') === false
	&& strpos($admin_html, ' Medium</label>') !== false && strpos($admin_html, ' High</label>') !== false && strpos($admin_html, 'Die Trying') === false);
check('the groups are div radiogroups with a span title, not fieldset/legend (themes restyle legend)', substr_count($admin_html, 'role="radiogroup"') === 2 && strpos($admin_html, '<legend') === false && strpos($admin_html, '<fieldset') === false
	&& substr_count($admin_html, 'class="assistant-choice-title"') === 2);
check('warning icon with the tooltip next to Smartest and next to High only', substr_count($admin_html, 'title="Costs much more - use rarely"') === 2 && substr_count($admin_html, '<svg') === 2
	&& (bool)preg_match('/Smartest<\/label><span class="assistant-warn"/', $admin_html) && (bool)preg_match('/ High<\/label><span class="assistant-warn"/', $admin_html));
check('customers never see the controls; the old Think harder box is gone', strpos($user_html, 'class="assistant-choice"') === false && strpos($user_html, 'type="radio"') === false
	&& strpos($admin_html, 'Think harder') === false && strpos($admin_html, 'id="assistant-think"') === false);
check('the page sends the choice and resets the radios to Smart + Medium on send', strpos($admin_html, 'resetChoice()') !== false && strpos($admin_html, "{ brain: 'smart', effort: 'average' }") !== false && strpos($admin_html, 'withChoice({ question: question }, choice)') !== false);
check('the styling is side by side, wraps inside a group, inherits the chat colours and has a yellow warning', strpos($admin_html, '.assistant-choice-group') !== false && strpos($admin_html, 'flex-wrap: nowrap') !== false && strpos($admin_html, 'flex-wrap: wrap') !== false && strpos($admin_html, 'color: inherit') !== false && strpos($admin_html, '#f2b01e') !== false);

// ---- mapping and migration ----------------------------------------------------------------------------------------
$cfg = assistant_config(array());
check('defaults: Smart Haiku, Smarter Sonnet, Smartest Opus, effort low / medium / high, all Anthropic',
	$cfg['assistant_tier_smart_model'] === 'claude-haiku-5-5' && $cfg['assistant_tier_smarter_model'] === 'claude-sonnet-5-5' && $cfg['assistant_tier_smartest_model'] === 'claude-opus-5-5'
	&& $cfg['assistant_effort_minimal'] === 'low' && $cfg['assistant_effort_average'] === 'medium' && $cfg['assistant_effort_dietrying'] === 'high'
	&& $cfg['assistant_tier_smart_provider'] === 'anthropic' && $cfg['assistant_tier_smartest_provider'] === 'anthropic');
$old = assistant_config(array('assistant_model' => 'claude-sonnet-5-5', 'assistant_upgrade_model' => 'claude-opus-5-5', 'assistant_effort' => 'low', 'assistant_high_effort' => 'medium'));
check('old settings still feed the new mapping until the new ones are saved', assistant_model_for($old, 'default') === array('claude-sonnet-5-5', 'low') && assistant_model_for($old, 'upgrade') === array('claude-opus-5-5', 'low') && assistant_model_for($old, 'high') === array('claude-opus-5-5', 'medium'));
$new = assistant_config(array('assistant_model' => 'claude-sonnet-5-5', 'assistant_tier_smart_model' => 'gpt-5-mini', 'assistant_tier_smart_provider' => 'openai', 'assistant_effort_minimal' => 'medium'));
check('saved new settings win; a bad model name or provider falls back', assistant_model_for($new, 'default')[0] === 'gpt-5-mini' && $new['assistant_tier_smart_provider'] === 'openai'
	&& assistant_model_for($new, array('brain' => 'smart', 'effort' => 'minimal'))[1] === 'medium'
	&& assistant_config(array('assistant_tier_smart_model' => 'x; rm -rf', 'assistant_tier_smart_provider' => 'gemini'))['assistant_tier_smart_model'] === 'claude-haiku-5-5'
	&& assistant_config(array('assistant_tier_smart_provider' => 'gemini'))['assistant_tier_smart_provider'] === 'anthropic');
check('the legacy settings are hidden from the form but not saved over', (function () {
	$hidden = 0;
	foreach (assistant_setting_defs() as $k => $d) {
		$hidden += !empty($d['legacy']) ? 1 : 0;
	}
	return $hidden === 5;
})());

define('DB_PREFIX', 'gse_');
$source = file_get_contents(__DIR__ . '/../module.php');
check('module db_version is 8 and has migration 8', strpos($source, '$db_version = 8;') !== false && strpos($source, '$install_queries[8]') !== false);
require_once(__DIR__ . '/../module.php');
class BrainDb
{
	public $columns = array();
	public $settings;
	public $alters = 0;
	function __construct($settings) { $this->settings = $settings; }
	function realEscapeSingle($v) { return addslashes($v); }
	function resultQuery($sql)
	{
		if (preg_match("/TABLE_NAME = '(\w+)' AND COLUMN_NAME = '(\w+)'/", $sql, $m)) {
			return isset($this->columns[$m[1] . '.' . $m[2]]) ? array(array('1' => 1)) : array();
		}
		$rows = array();
		foreach (array('assistant_model', 'assistant_effort', 'assistant_upgrade_model', 'assistant_high_effort') as $k) {
			if (isset($this->settings[$k])) {
				$rows[] = array('setting' => $k, 'value' => $this->settings[$k]);
			}
		}
		return $rows;
	}
	function query($sql)
	{
		if (preg_match('/^ALTER TABLE `(\w+)` ADD COLUMN `(\w+)`/', $sql, $m)) {
			$this->columns[$m[1] . '.' . $m[2]] = true;
			$this->alters++;
		} elseif (preg_match("/^INSERT INTO `gse_settings` .* VALUES \('(\w+)', '([^']*)'\) ON DUPLICATE KEY UPDATE `value` = `value`$/", $sql, $m)) {
			if (!isset($this->settings[$m[1]])) {
				$this->settings[$m[1]] = $m[2];
			}
		}
		return true;
	}
}
$mdb = new BrainDb(array('assistant_model' => 'claude-sonnet-5-5', 'assistant_upgrade_model' => 'claude-opus-5-5', 'assistant_effort' => 'low', 'assistant_high_effort' => 'medium', 'assistant_tier_smartest_model' => 'gpt-5'));
$ok1 = $install_queries[8][0]($mdb);
$after = array($mdb->settings, $mdb->columns);
$ok2 = $install_queries[8][0]($mdb);
check('migration 8: Smart/Smarter from the old models, Average/Die Trying from the old efforts, Minimal low',
	$ok1 && $mdb->settings['assistant_tier_smart_model'] === 'claude-sonnet-5-5' && $mdb->settings['assistant_tier_smarter_model'] === 'claude-opus-5-5' && $mdb->settings['assistant_effort_average'] === 'low'
	&& $mdb->settings['assistant_effort_dietrying'] === 'medium' && $mdb->settings['assistant_effort_minimal'] === 'low' && $mdb->settings['assistant_tier_smart_provider'] === 'anthropic');
check('migration 8: a value already saved is kept; the old keys stay', $mdb->settings['assistant_tier_smartest_model'] === 'gpt-5' && $mdb->settings['assistant_model'] === 'claude-sonnet-5-5');
check('migration 8: columns on the log and the jobs; safe to run again', isset($mdb->columns['gse_assistant_log.tier'], $mdb->columns['gse_assistant_log.effort_level'], $mdb->columns['gse_assistant_log.provider'], $mdb->columns['gse_assistant_log.provider_note'], $mdb->columns['gse_assistant_jobs.tier'], $mdb->columns['gse_assistant_jobs.effort_level'])
	&& $ok2 && $mdb->alters === 6 && array($mdb->settings, $mdb->columns) === $after);
$fresh = new BrainDb(array());
$install_queries[8][0]($fresh);
check('migration 8 on an install with no old settings uses the shipped defaults', $fresh->settings['assistant_tier_smart_model'] === 'claude-haiku-5-5' && $fresh->settings['assistant_tier_smarter_model'] === 'claude-sonnet-5-5' && $fresh->settings['assistant_effort_average'] === 'medium' && $fresh->settings['assistant_effort_dietrying'] === 'high');

// ---- provider selection and fallback ------------------------------------------------------------------------------
$mixed = function ($keys, $extra = array()) {
	return assistant_config($extra + array('assistant_tier_smart_provider' => 'openai', 'assistant_tier_smart_model' => 'gpt-5-mini', 'assistant_tier_smarter_provider' => 'anthropic', 'assistant_tier_smartest_provider' => 'openai', 'assistant_tier_smartest_model' => 'gpt-5')) + array('provider_keys' => $keys);
};
$t = assistant_tier_target($mixed(array('anthropic' => 'sk-ant-x', 'openai' => 'sk-oa')), 'smart', 'average');
check('each tier picks its own provider and model; the key is that provider\'s', $t['provider'] === 'openai' && $t['model'] === 'gpt-5-mini' && $t['key'] === 'sk-oa' && $t['note'] === '' && $t['brain'] === 'smart');
$t = assistant_tier_target($mixed(array('anthropic' => 'sk-ant-x', 'openai' => 'sk-oa')), 'smarter', 'minimal');
check('Anthropic tier uses the anthropic key and the Minimal effort value', $t['provider'] === 'anthropic' && $t['model'] === 'claude-sonnet-5-5' && $t['key'] === 'sk-ant-x' && $t['effort'] === 'low');
$t = assistant_tier_target($mixed(array('anthropic' => 'sk-ant-x', 'openai' => '')), 'smart', 'average');
check('no OpenAI key: Smart falls back to the next configured tier (Smarter) and says so', $t['brain'] === 'smarter' && $t['provider'] === 'anthropic' && $t['key'] === 'sk-ant-x' && strpos($t['note'], 'smart: openai has no key or endpoint') === 0 && strpos($t['note'], 'used smarter') !== false);
$t = assistant_tier_target($mixed(array('anthropic' => '', 'openai' => 'sk-oa')), 'smarter', 'average');
check('no Anthropic key: Smarter falls to Smartest (OpenAI)', $t['brain'] === 'smartest' && $t['provider'] === 'openai' && $t['model'] === 'gpt-5');
$t = assistant_tier_target($mixed(array('anthropic' => 'sk-ant-x', 'openai' => '')), 'smartest', 'dietrying');
check('the top tier falls back downwards', $t['brain'] === 'smarter' && $t['provider'] === 'anthropic');
$t = assistant_tier_target($mixed(array('anthropic' => '', 'openai' => '')), 'smart', 'average');
check('nothing configured: stays on the chosen tier and the note says so', $t['brain'] === 'smart' && strpos($t['note'], 'no tier is configured') !== false);
$t = assistant_tier_target($mixed(array('anthropic' => 'k', 'openai' => 'sk-oa'), array('assistant_openai_base_url' => 'ftp://nope')), 'smart', 'average');
check('an OpenAI base URL that is not http(s) counts as not configured', $t['brain'] === 'smarter');

// ---- the OpenAI-compatible provider -------------------------------------------------------------------------------
$tool_def = array(array('name' => 'list_servers', 'description' => 'List servers', 'input_schema' => array('type' => 'object', 'properties' => new stdClass())));
$body = array('model' => 'gpt-5-mini', 'max_tokens' => 500, 'system' => 'Be brief.', 'tools' => $tool_def, 'output_config' => array('effort' => 'low'), 'messages' => array(
	array('role' => 'user', 'content' => 'Which servers?'),
	array('role' => 'assistant', 'content' => array(array('type' => 'text', 'text' => 'Checking.'), array('type' => 'tool_use', 'id' => 'call_1', 'name' => 'list_servers', 'input' => new stdClass()))),
	array('role' => 'user', 'content' => array(array('type' => 'tool_result', 'tool_use_id' => 'call_1', 'content' => '{"n":2}'), array('type' => 'text', 'text' => 'Stop using tools now.'))),
));
$req = assistant_openai_request($body, 'https://api.openai.com/v1');
check('request: system first, user, assistant with tool_calls, tool result, then the extra user text',
	array_column($req['messages'], 'role') === array('system', 'user', 'assistant', 'tool', 'user') && $req['messages'][2]['content'] === 'Checking.' && $req['messages'][2]['tool_calls'][0]['id'] === 'call_1'
	&& $req['messages'][2]['tool_calls'][0]['function']['arguments'] === '{}' && $req['messages'][3]['tool_call_id'] === 'call_1' && $req['messages'][3]['content'] === '{"n":2}');
check('request: tools as functions, max_completion_tokens on api.openai.com, reasoning_effort on a reasoning model',
	$req['tools'][0] === array('type' => 'function', 'function' => array('name' => 'list_servers', 'description' => 'List servers', 'parameters' => $tool_def[0]['input_schema'])) && $req['max_completion_tokens'] === 500 && !isset($req['max_tokens']) && $req['reasoning_effort'] === 'low');
$req2 = assistant_openai_request(array('tool_choice' => array('type' => 'none'), 'model' => 'llama3', 'output_config' => array('effort' => 'high')) + $body, 'http://10.0.0.5:8000/v1');
check('request: other endpoints get max_tokens, no reasoning_effort for a model that lacks it, tool_choice none is kept', $req2['max_tokens'] === 500 && !isset($req2['max_completion_tokens']) && !isset($req2['reasoning_effort']) && $req2['tool_choice'] === 'none');
list($code, $data) = assistant_openai_response(200, array('choices' => array(array('finish_reason' => 'tool_calls', 'message' => array('content' => null, 'tool_calls' => array(array('id' => 'c9', 'type' => 'function', 'function' => array('name' => 'list_servers', 'arguments' => '{"a":1}')))))), 'usage' => array('prompt_tokens' => 12, 'completion_tokens' => 3)));
check('response: tool call becomes a tool_use block, stop_reason tool_use, usage mapped', $code === 200 && $data['stop_reason'] === 'tool_use' && $data['content'] === array(array('type' => 'tool_use', 'id' => 'c9', 'name' => 'list_servers', 'input' => array('a' => 1))) && $data['usage'] === array('input_tokens' => 12, 'output_tokens' => 3));
list($code, $data) = assistant_openai_response(200, array('choices' => array(array('finish_reason' => 'length', 'message' => array('content' => '')))));
check('response: empty text cut by the length limit is max_tokens', $data['stop_reason'] === 'max_tokens' && $data['content'] === array());
check('response: an HTTP error or a malformed body is a failure', assistant_openai_response(401, array('error' => 'bad'))[1] === null && assistant_openai_response(200, array('nope' => 1))[1] === null);

// A whole request through assistant_run_tiered on an OpenAI tier with a fake http: one tool round, then the answer.
$http_calls = array();
$http = function ($url, $key, $body) use (&$http_calls) {
	$http_calls[] = array($url, $key, $body);
	if (count($http_calls) === 1) {
		return array(200, array('choices' => array(array('finish_reason' => 'tool_calls', 'message' => array('content' => null, 'tool_calls' => array(array('id' => 'c1', 'type' => 'function', 'function' => array('name' => 'list_servers', 'arguments' => '{}')))))), 'usage' => array('prompt_tokens' => 100, 'completion_tokens' => 10)));
	}
	return array(200, array('choices' => array(array('finish_reason' => 'stop', 'message' => array('content' => 'You have 2 servers.'))), 'usage' => array('prompt_tokens' => 150, 'completion_tokens' => 20)));
};
$ocfg = $mixed(array('anthropic' => 'sk-ant-x', 'openai' => 'sk-oa'), array('assistant_openai_base_url' => 'https://example.test/v1/'));
$r = assistant_run_tiered($ocfg, 'default', function ($model, $effort, $t) use ($ocfg) {
	return assistant_ask($t['key'], $model, $effort, array(), 'which servers?', function ($n, $i) { return array('data' => array('n' => 2)); }, 'server', $t['api_post'], array('cfg' => $ocfg, 'max_steps' => 3));
}, array('openai_http' => $http));
check('openai tier: url, bearer key, two calls, tool result sent back, answer and tokens', count($http_calls) === 2 && $http_calls[0][0] === 'https://example.test/v1/chat/completions' && $http_calls[0][1] === 'sk-oa'
	&& $r['text'] === 'You have 2 servers.' && $r['input_tokens'] === 250 && $r['output_tokens'] === 30 && $r['tools'] === array('list_servers')
	&& end($http_calls[1][2]['messages'])['role'] === 'tool' && $http_calls[1][2]['model'] === 'gpt-5-mini' && !isset($http_calls[1][2]['reasoning_effort']) === false);
check('the result carries tier, effort level, provider, model for the usage log', $r['tier'] === 'smart' && $r['effort_level'] === 'average' && $r['provider'] === 'openai' && $r['model'] === 'gpt-5-mini' && $r['effort'] === 'medium' && $r['provider_note'] === '');

// Fallback is recorded in the result (and so in the log row).
$fb = assistant_run_tiered($mixed(array('anthropic' => 'sk-ant-x', 'openai' => '')), array('brain' => 'smartest', 'effort' => 'dietrying'), function ($model, $effort, $t) {
	return array('text' => 'ok', 'input_tokens' => 1, 'output_tokens' => 1, 'tools' => array(), 'error' => false, 'buttons' => array(), 'no_answer' => false, 'used_key' => $t['key']);
});
check('fallback result: runs on the next tier, with its key, and the note is in the result', $fb['tier'] === 'smarter' && $fb['provider'] === 'anthropic' && $fb['used_key'] === 'sk-ant-x' && strpos($fb['provider_note'], 'smartest: openai has no key or endpoint') === 0);

// The usage log row carries tier + effort + provider + model.
class LogDb
{
	public $sql = array();
	function query($sql) { $this->sql[] = $sql; return true; }
	function real_escape_string($v) { return addslashes($v); }
}
require_once(__DIR__ . '/../assistant_usage.php');
$GLOBALS['table_prefix'] = 'gse_';
$ldb = new LogDb();
assistant_record($ldb, 1, 'q', $fb + array('route' => '', 'text' => 'ok'), 'admin', 0);
$sql = end($ldb->sql);
check('log row: tier, effort level, provider, model, effort value and the fallback note', strpos($sql, 'model, effort, route, answered_by, tier, effort_level, provider, provider_note)') !== false && strpos($sql, "'smarter', 'dietrying', 'anthropic', 'smartest: openai has no key or endpoint") !== false && strpos($sql, "'claude-sonnet-5-5', 'high'") !== false);

// A key file with both keys is read by name.
$file = tempnam(sys_get_temp_dir(), 'gse');
file_put_contents($file, "ANTHROPIC_API_KEY=sk-ant-1\nOPENAI_API_KEY=sk-oa-2\n");
check('assistant_read_key reads the named key from the file', assistant_read_key($file) === 'sk-ant-1' && assistant_read_key($file, 'OPENAI_API_KEY') === 'sk-oa-2' && assistant_read_key($file, 'NOPE') === '');
unlink($file);

echo $failures === 0 ? "All passed\n" : $failures . " failed\n";
exit($failures === 0 ? 0 : 1);

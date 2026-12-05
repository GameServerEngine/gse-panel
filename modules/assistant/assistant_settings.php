<?php
/*
 * Every setting the assistant has, in one place. The Admin Assistant page shows and saves
 * them. Values live in the panel's settings table under the keys below.
 */

require_once(__DIR__ . '/assistant_openai.php');

function assistant_models()
{
	return array(
		'claude-haiku-5-5' => 'Claude Haiku 5.5 (fast, cheapest)',
		'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (stronger, costs more)',
		'claude-opus-5-5' => 'Claude Opus 5.5 (strongest, costs most)',
	);
}

function assistant_providers()
{
	return array('anthropic' => 'Anthropic (Claude)', 'openai' => 'OpenAI-compatible (ChatGPT or any compatible endpoint)');
}

function assistant_efforts()
{
	return array('low' => 'low', 'medium' => 'medium', 'high' => 'high');
}

// key => array(type, default, label, help, and min / max / options where they apply)
function assistant_setting_defs()
{
	return array(
		'assistant_enabled' => array('bool', '0', 'AI Assist switched on', 'Master switch. Off hides the buttons and stops every request.'),
		'assistant_name' => array('name', '', 'AI name', 'What your customers call it. Empty gives "Ask AI". Enter a name such as Dave and the button, the chat and the admin page say "Ask Dave".'),
		'assistant_customer_enabled' => array('bool', '1', 'Customers may use it', 'Off leaves the assistant to administrators only.'),
		'assistant_model' => array('select', 'claude-haiku-5-5', 'Default model', 'Legacy: replaced by the Brain mapping below. Still read by installs that have not saved the new settings.', 'options' => assistant_models(), 'legacy' => true),
		'assistant_effort' => array('select', 'medium', 'Default thinking effort', 'Legacy: replaced by the Effort mapping below.', 'options' => assistant_efforts(), 'legacy' => true),
		'assistant_upgrade_model' => array('select', 'claude-sonnet-5-5', 'Upgrade model', 'Legacy: replaced by the Brain mapping below.', 'options' => assistant_models(), 'legacy' => true),
		'assistant_upgrade_effort' => array('select', 'medium', 'Upgrade thinking effort', 'Legacy: no longer used (the upgrade uses the Medium effort).', 'options' => assistant_efforts(), 'legacy' => true),
		'assistant_high_effort' => array('select', 'high', 'Think harder effort (admins)', 'Legacy: replaced by the High effort below.', 'options' => assistant_efforts(), 'legacy' => true),
		'assistant_tier_smart_provider' => array('select', 'anthropic', 'Smart: provider', 'The Brain every first request runs on (customers and admins). Anthropic uses the API key; OpenAI-compatible uses the endpoint and key file at the end of this list.', 'options' => assistant_providers()),
		'assistant_tier_smart_model' => array('model', 'claude-haiku-5-5', 'Smart: model', 'Model name for the provider, for example claude-haiku-5-5 or gpt-5-mini. Change the prices below too when you change the model.'),
		'assistant_tier_smarter_provider' => array('select', 'anthropic', 'Smarter: provider', 'The one-request upgrade: used when Smart ends without an answer, for the deeper check, and when an administrator picks Smarter.', 'options' => assistant_providers()),
		'assistant_tier_smarter_model' => array('model', 'claude-sonnet-5-5', 'Smarter: model', 'Model name for the provider.'),
		'assistant_tier_smartest_provider' => array('select', 'anthropic', 'Smartest: provider', 'An administrator can pick it for one request. Costs much more.', 'options' => assistant_providers()),
		'assistant_tier_smartest_model' => array('model', 'claude-opus-5-5', 'Smartest: model', 'Model name for the provider.'),
		'assistant_effort_minimal' => array('select', 'low', 'Minimal effort', 'Not offered in the chat any more (it offers Medium and High). Kept so a saved value is not lost; used only if a request names Minimal.', 'options' => assistant_efforts()),
		'assistant_effort_average' => array('select', 'medium', 'Medium effort', 'The effort of every request unless an administrator picks High (OpenAI-compatible: reasoning_effort, sent only to models that take it).', 'options' => assistant_efforts()),
		'assistant_effort_dietrying' => array('select', 'high', 'High effort', 'The highest effort. Costs much more.', 'options' => assistant_efforts()),
		'assistant_openai_base_url' => array('text', 'https://api.openai.com/v1', 'OpenAI-compatible base URL', 'Chat Completions root, for example https://api.openai.com/v1 or a compatible server. Used by every tier whose provider is OpenAI-compatible.'),
		'assistant_openai_key_file' => array('path', '/etc/gse-panel/openai.env', 'OpenAI key file on the panel server', 'One line: OPENAI_API_KEY=... Without a key or base URL, a tier that uses it falls back to the next configured tier.'),
		'assistant_local_enabled' => array('bool', '1', 'Local triage switched on', 'A small local model reads each question first. It refuses off-topic questions, answers simple status questions from the panel, and tells the cloud model where to start. Off sends every question straight to the cloud model.'),
		'assistant_local_url' => array('text', 'http://10.255.0.103:11434', 'Local model address (Ollama)', 'Base address of the Ollama server, for example http://10.255.0.103:11434. Reached from the panel server only.'),
		'assistant_local_fast_model' => array('text', 'dave:1.5b', 'Local fast model', 'Asked first. Small and quick.'),
		'assistant_local_model' => array('text', 'dave:3b', 'Local bigger model', 'Asked when the fast model gives an unusable answer, names a server that is not the asker\'s, or says "escalate".'),
		'assistant_local_timeout' => array('int', '8', 'Local triage timeout (seconds)', 'Total time for both local models. Past it, or when the local server is down, the question goes to the cloud model as before.', 'min' => 1, 'max' => 60),
		'assistant_embed_model' => array('text', 'nomic-embed-text', 'Search (embedding) model', 'Local model that turns text into vectors for the knowledge search. Needs the local model server above. Install it with tools/install_local_ai.sh.'),
		'assistant_kb_min_score' => array('float', '0.55', 'Knowledge search minimum score', 'A knowledge chunk must score at least this (0 to 1) to be used as a reference note. A how-to question with nothing above it goes to the cloud model without the how-to hint.', 'min' => 0, 'max' => 1),
		'assistant_local_deadline' => array('int', '4', 'Local investigator deadline (seconds)', 'One shared time limit for everything the local investigator reads (status, agent diagnostics, log). Anything not read in time is recorded as unavailable and the question goes to the cloud model with what was gathered.', 'min' => 1, 'max' => 30),
		'assistant_local_answer_timeout' => array('int', '8', 'Local knowledge answer time budget (seconds)', 'How long the local model may take to write a knowledge answer. Past it, or when its answer is unusable, the panel shows the top documentation notes themselves instead of asking the cloud model.', 'min' => 1, 'max' => 60),
		'assistant_local_mode' => array('select', 'on', 'Local investigator', 'on: the panel answers from its own evidence and rules or the local model first, and only escalates what it cannot answer (with an evidence package for the cloud model). shadow: it works out the local answer and logs it, but every question is still answered by the cloud model (to compare). off: the old flow.', 'options' => array('on' => 'on', 'shadow' => 'shadow (compare only)', 'off' => 'off')),
		'assistant_kb_answer_score' => array('float', '0.70', 'Knowledge answer minimum score', 'The local model writes a knowledge answer by itself only when the best documentation match scores at least this (0 to 1). Below it the question is escalated with the matches attached.', 'min' => 0, 'max' => 1),
		'assistant_max_output_tokens' => array('int', '16000', 'Longest answer (tokens)', 'Thinking and the answer share this limit, so keep it high (16000). A low limit can use up the room before any answer is written, and that request is still billed. Only the tokens actually written are charged.', 'min' => 200, 'max' => 32000),
		'assistant_deep_max_steps' => array('int', '12', 'Most tool steps for a deeper check', 'The deeper check runs in the background with the models above. It may look things up this many times before it must answer.', 'min' => 1, 'max' => 30),
		'assistant_deep_max_question_tokens' => array('int', '120000', 'Most tokens for one deeper check', 'Input plus output over all its steps. Used only by the deeper check; the quick answer and scheduled tasks use the limits above.', 'min' => 5000, 'max' => 1000000),
		'assistant_max_tool_steps' => array('int', '8', 'Most tool steps per question', 'How many times it may look something up before it must answer.', 'min' => 1, 'max' => 15),
		'assistant_max_question_tokens' => array('int', '60000', 'Most tokens for one question', 'Stops one question from looping through many big files. Input plus output over all its steps.', 'min' => 5000, 'max' => 1000000),
		'assistant_seconds_between' => array('int', '3', 'Seconds between questions, per user', 'Stops a script from hammering the assistant. A person typing a follow-up is slower than this.', 'min' => 1, 'max' => 600),
		'assistant_per_hour' => array('int', '60', 'Questions per hour, per user', 'Stops a script that asks slowly but all day.', 'min' => 1, 'max' => 1000),
		'assistant_monthly_budget_usd' => array('float', '5', 'Monthly budget, all use (USD)', 'Hard stop for everyone, administrators too, when the estimated cost reaches it. 0 stops all use.', 'min' => 0, 'max' => 100000),
		'assistant_price_in' => array('float', '0.10', 'Price per million input tokens (USD)', 'Used only to estimate cost. Copy it from the Anthropic price list.', 'min' => 0, 'max' => 1000),
		'assistant_price_out' => array('float', '0.50', 'Price per million output tokens (USD)', 'Used only to estimate cost.', 'min' => 0, 'max' => 1000),
		'assistant_server_monthly_tokens' => array('int', '2000000', 'Default cap per server per month (tokens)', 'Stops one server from using more than its share. Input plus output tokens.', 'min' => 1000, 'max' => 100000000),
		'assistant_server_caps' => array('text', '', 'Cap overrides for single servers', 'One per entry, like 12=400000, 15=50000 (server id = tokens per month). 0 blocks a server.'),
		'assistant_user_monthly_tokens' => array('int', '100000000', 'Cap per customer per month (tokens)', 'Across all of that customer\'s servers. The limit is per server (above), so this is left at its maximum, which means no per-customer limit. Administrators are not limited by this.', 'min' => 1000, 'max' => 100000000),
		'assistant_demo_monthly_tokens' => array('int', '300000', 'Cap for the demo account per month (tokens)', 'The public demo account (Settings, Demo account) is shared by every visitor. This keeps it from using up the monthly budget your customers need.', 'min' => 1000, 'max' => 100000000),
		'assistant_allow_files' => array('bool', '1', 'Read files and search logs', 'Lets it list and read files in the customer\'s game folder (secrets are hidden) and search them.'),
		'assistant_apply_directly' => array('bool', '1', 'Write file edits at once', 'On: when a person asks for a change, it is written to the file straight away and Undo stays available. Off: the person must review and press Apply first.'),
		'assistant_allow_edits' => array('bool', '1', 'Propose file edits and new scripts', 'It only proposes. The customer sees the change, presses Apply, and a backup is kept.'),
		'assistant_allow_db' => array('bool', '1', 'Read the server\'s database', 'Read-only queries on the databases assigned to the server.'),
		'assistant_allow_resets' => array('bool', '1', 'Offer new database / FTP passwords', 'Buttons only. The panel makes the password and shows it once.'),
		'assistant_admin_paths' => array('text', '', 'Extra folders the admin assistant may read', 'Absolute folders on the panel server, separated by commas, for example /var/log/apache2. Only list log folders. The panel folder is always readable; the panel config and key files never are.'),
		'assistant_agent_paths' => array('text', '', 'Folders it may read on agents', 'Absolute folders on the agent machines, separated by commas, for example /home/gameserver/GSP. Empty turns agent file access off.'),
		'assistant_key_file' => array('path', '/etc/gse-panel/assistant.env', 'API key file on the panel server', 'Used first if it holds a key. Otherwise the key saved on this page is used.'),
	);
}

// What people call the assistant: the name the admin chose, or "AI". Takes the raw settings or the cleaned config.
function assistant_display_name($settings)
{
	$name = isset($settings['assistant_name']) ? trim((string)$settings['assistant_name']) : '';
	return $name === '' ? 'AI' : $name;
}

function assistant_ask_label($settings)
{
	return 'Ask ' . assistant_display_name($settings);
}

// Reads the settings table values into a clean array. Missing or bad values fall back to the default.
function assistant_config($settings)
{
	$cfg = array();
	foreach (assistant_setting_defs() as $key => $def) {
		$raw = isset($settings[$key]) ? (string)$settings[$key] : null;
		if ($raw === null && $key === 'assistant_user_monthly_tokens' && isset($settings['assistant_monthly_tokens'])) {
			$raw = (string)$settings['assistant_monthly_tokens']; // the name used before 2.16.0
		}
		$cfg[$key] = assistant_clean_value($def, $raw === null ? $def[1] : $raw);
	}
	// Brain / Effort mapping: a value the admin never saved comes from the old setting it replaces.
	$from_legacy = array('assistant_tier_smart_model' => 'assistant_model', 'assistant_tier_smarter_model' => 'assistant_upgrade_model',
		'assistant_effort_average' => 'assistant_effort', 'assistant_effort_dietrying' => 'assistant_high_effort');
	foreach ($from_legacy as $key => $old) {
		if (!isset($settings[$key])) {
			$cfg[$key] = $cfg[$old];
		}
	}
	$cfg['server_caps'] = assistant_parse_server_caps($cfg['assistant_server_caps']);
	$cfg['admin_paths'] = assistant_parse_paths($cfg['assistant_admin_paths']);
	$cfg['agent_paths'] = assistant_parse_paths($cfg['assistant_agent_paths']);
	return $cfg;
}

function assistant_clean_value($def, $value)
{
	$type = $def[0];
	$value = trim((string)$value);
	if ($type === 'bool') {
		return $value === '1' ? '1' : '0';
	}
	if ($type === 'int' || $type === 'float') {
		$number = is_numeric($value) ? $value + 0 : $def[1] + 0;
		$number = max($def['min'], min($def['max'], $number));
		return (string)($type === 'int' ? (int)$number : round($number, 4));
	}
	if ($type === 'select') {
		return isset($def['options'][$value]) ? $value : $def[1];
	}
	if ($type === 'model') {
		return preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]{0,79}$#', $value) ? $value : $def[1];
	}
	if ($type === 'name') {
		return trim(substr(preg_replace("/[^A-Za-z0-9 .'-]/", '', strip_tags($value)), 0, 24));
	}
	if ($type === 'path') {
		return preg_match('#^/[A-Za-z0-9_./-]+$#', $value) && strpos($value, '..') === false ? $value : $def[1];
	}
	// text: the lists of numbers or paths are cleaned where they are used
	return substr(preg_replace('/[^\x20-\x7E]/', '', $value), 0, 1000);
}

// "12=400000, 15=50000" -> array(12 => 400000, 15 => 50000)
function assistant_parse_server_caps($text)
{
	$caps = array();
	foreach (preg_split('/[\s,;]+/', (string)$text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
		if (preg_match('/^(\d+)=(\d+)$/', $part, $m)) {
			$caps[(int)$m[1]] = (int)$m[2];
		}
	}
	return $caps;
}

// "/var/log/apache2, /opt/x" -> list of clean absolute folders
function assistant_parse_paths($text)
{
	$paths = array();
	foreach (preg_split('/[,\n]+/', (string)$text, -1, PREG_SPLIT_NO_EMPTY) as $part) {
		$part = rtrim(trim($part), '/');
		if (preg_match('#^/[A-Za-z0-9_./-]+$#', $part) && strpos($part, '..') === false) {
			$paths[] = $part;
		}
	}
	return array_values(array_unique($paths));
}

// Saves what the admin form sent. Returns the cleaned values that were stored.
function assistant_save_settings($db, $post)
{
	$store = array();
	foreach (assistant_setting_defs() as $key => $def) {
		if ($def[0] === 'bool') {
			$store[$key] = isset($post[$key]) && $post[$key] === '1' ? '1' : '0';
		} elseif (isset($post[$key])) {
			$store[$key] = assistant_clean_value($def, $post[$key]);
		}
	}
	$db->setSettings($store);
	return $store;
}

// The API key can come from the key file (preferred) or from the box on the admin page.
function assistant_resolve_key($cfg, $settings)
{
	$key = assistant_read_key($cfg['assistant_key_file']);
	if ($key === '' && !empty($settings['assistant_api_key'])) {
		$key = trim((string)$settings['assistant_api_key']);
	}
	return $key;
}

function assistant_key_valid($key)
{
	return (bool)preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,300}$/', $key);
}

function assistant_key_hint($key)
{
	return $key === '' ? '' : 'ends in ' . substr($key, -4);
}

function assistant_server_cap($cfg, $home_id)
{
	return isset($cfg['server_caps'][(int)$home_id]) ? $cfg['server_caps'][(int)$home_id] : (int)$cfg['assistant_server_monthly_tokens'];
}

function assistant_cost_usd($input_tokens, $output_tokens, $cfg)
{
	return ($input_tokens * (float)$cfg['assistant_price_in'] + $output_tokens * (float)$cfg['assistant_price_out']) / 1000000;
}

// ---- Brain / Effort: what a request runs on ------------------------------------------------------------
// Brain: smart | smarter | smartest, each mapped to a provider and a model. Effort: minimal | average | dietrying,
// each mapped to an effort value. Nothing is stored between requests.

function assistant_brains()
{
	return array('smart' => 'Smart', 'smarter' => 'Smarter', 'smartest' => 'Smartest');
}

function assistant_effort_levels()
{
	return array('minimal' => 'Minimal', 'average' => 'Medium', 'dietrying' => 'High');
}

// The efforts the admin chat offers. Minimal stays a valid value (see above) but is not shown.
function assistant_effort_choices()
{
	return array('average' => 'Medium', 'dietrying' => 'High');
}

function assistant_choice_default()
{
	return array('brain' => 'smart', 'effort' => 'average');
}

// What the page posted for one request, made safe. Only an administrator in the admin chat may choose; for anybody
// else, and for any value outside the allowed set, the default (Smart + Medium) is used.
function assistant_choice_clean($is_admin, $scope_type, $brain, $effort)
{
	$choice = assistant_choice_default();
	if (!$is_admin || $scope_type !== 'admin') {
		return $choice;
	}
	if (is_string($brain) && isset(assistant_brains()[$brain])) {
		$choice['brain'] = $brain;
	}
	if (is_string($effort) && isset(assistant_effort_levels()[$effort])) {
		$choice['effort'] = $effort;
	}
	return $choice;
}

// The tier to run a choice on. Stage 'quick' (ask.php): the default tier unless the admin chose.
// Stage 'deep' (the deeper check) too: every first cloud request runs on Smart (Haiku) at Average; assistant_run_tiered
// moves up to Smarter by itself when that run ends without an answer. Only an admin's pick changes the tier.
function assistant_tier_for_choice($choice, $stage)
{
	if ($choice === assistant_choice_default()) {
		return 'default';
	}
	return array('brain' => $choice['brain'], 'effort' => $choice['effort']);
}

// 'default', 'upgrade', 'high' or array('brain' =>, 'effort' =>) -> array(brain, effort level)
function assistant_tier_spec($tier)
{
	if (is_array($tier)) {
		$choice = assistant_choice_clean(true, 'admin', isset($tier['brain']) ? $tier['brain'] : '', isset($tier['effort']) ? $tier['effort'] : '');
		return array($choice['brain'], $choice['effort']);
	}
	if ($tier === 'high') {
		return array('smarter', 'dietrying');
	}
	return $tier === 'upgrade' ? array('smarter', 'average') : array('smart', 'average');
}

// The model and thinking effort for one request: array(model, effort value).
function assistant_model_for($cfg, $tier)
{
	list($brain, $level) = assistant_tier_spec($tier);
	return array($cfg['assistant_tier_' . $brain . '_model'], $cfg['assistant_effort_' . $level]);
}

// Can this provider be used right now? $cfg['provider_keys'] (set per request) holds the keys; without it
// (tests, scripts) only Anthropic counts as ready, with the key the caller passes itself.
function assistant_provider_ready($cfg, $provider)
{
	if (!isset($cfg['provider_keys'])) {
		return $provider === 'anthropic';
	}
	$have = isset($cfg['provider_keys'][$provider]) && $cfg['provider_keys'][$provider] !== '';
	return $provider === 'openai' ? $have && preg_match('#^https?://#', (string)$cfg['assistant_openai_base_url']) === 1 : $have;
}

// The provider, model and effort one request really uses. A tier whose provider has no key or endpoint is skipped for
// the next configured tier (higher ones first, then the lower ones); the target says so in 'note' (it goes to the usage log).
function assistant_tier_target($cfg, $brain, $level, $env = array())
{
	$order = array_keys(assistant_brains());
	$at = array_search($brain, $order, true);
	$try = array_merge(array_slice($order, $at), array_reverse(array_slice($order, 0, $at)));
	$note = '';
	$used = $brain;
	$found = false;
	foreach ($try as $candidate) {
		if (assistant_provider_ready($cfg, $cfg['assistant_tier_' . $candidate . '_provider'])) {
			$used = $candidate;
			$found = true;
			break;
		}
		$note .= ($note === '' ? '' : '; ') . $candidate . ': ' . $cfg['assistant_tier_' . $candidate . '_provider'] . ' has no key or endpoint';
	}
	if ($note !== '') {
		$note .= $found ? '; used ' . $used : '; no tier is configured';
	}
	$provider = $cfg['assistant_tier_' . $used . '_provider'];
	if ($provider === 'openai') {
		$post = assistant_openai_post_for($cfg, isset($env['openai_http']) ? $env['openai_http'] : 'assistant_openai_http');
	} else {
		$post = isset($env['api_post']) ? $env['api_post'] : 'assistant_api_post';
	}
	return array('brain' => $used, 'effort_level' => $level, 'provider' => $provider, 'model' => $cfg['assistant_tier_' . $used . '_model'],
		'effort' => $cfg['assistant_effort_' . $level], 'api_post' => $post, 'note' => substr($note, 0, 160),
		'key' => isset($cfg['provider_keys'][$provider]) ? $cfg['provider_keys'][$provider] : null);
}

// The keys of both providers: array('anthropic' => key, 'openai' => key).
function assistant_provider_keys($cfg, $settings)
{
	return array('anthropic' => assistant_resolve_key($cfg, $settings),
		'openai' => assistant_read_key($cfg['assistant_openai_key_file'], 'OPENAI_API_KEY'));
}

function assistant_tag_result($result, $target)
{
	$result['model'] = $target['model'];
	$result['effort'] = $target['effort'];
	$result['tier'] = $target['brain'];
	$result['effort_level'] = $target['effort_level'];
	$result['provider'] = $target['provider'];
	$result['provider_note'] = $target['note'];
	return $result;
}

// Runs one request through $run(model, effort, target), which returns an assistant_ask()/assistant_quick() result.
// The target holds the provider's key (null when $cfg has no provider_keys) and the function that talks to it.
// A default-tier run that ends without an answer (step or token cap, empty answer) is run once more on the Smarter
// tier; the tokens of both runs are counted. $env may replace 'api_post' and 'openai_http' (tests).
function assistant_run_tiered($cfg, $tier, $run, $env = array())
{
	list($brain, $level) = assistant_tier_spec($tier);
	$target = assistant_tier_target($cfg, $brain, $level, $env);
	$result = assistant_tag_result($run($target['model'], $target['effort'], $target), $target);
	if ($tier !== 'default' || empty($result['no_answer'])) {
		return $result;
	}
	$target2 = assistant_tier_target($cfg, 'smarter', 'average', $env);
	$second = assistant_tag_result($run($target2['model'], $target2['effort'], $target2), $target2);
	$second['input_tokens'] += $result['input_tokens'];
	$second['output_tokens'] += $result['output_tokens'];
	$second['tools'] = array_values(array_unique(array_merge($result['tools'], $second['tools'])));
	return $second;
}
?>

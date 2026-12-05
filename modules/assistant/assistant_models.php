<?php
/*
 * Local AI model management for the AI Assist admin page: the catalog, name checks, what Ollama has installed,
 * role assignment, remove, test, and the progress of a background install or update.
 * Nothing here runs a shell. Every call to Ollama goes through an $http function so tests can fake it.
 * $http($url, $body_or_null, $seconds) returns array(http_code, decoded_json_or_null), like assistant_kb_http.
 */

require_once(__DIR__ . '/assistant_triage.php');

// The three roles and the setting each one is saved in.
function assistant_models_role_settings()
{
	return array('router' => 'assistant_local_fast_model', 'answer' => 'assistant_local_model', 'embed' => 'assistant_embed_model');
}

// ---- catalog and names -----------------------------------------------------------------------------

// A strict Ollama tag: lower-case letters, digits, . _ - , an optional one-level namespace and an optional :tag.
// No spaces, quotes, $, ;, |, &, backticks or "..". The name is only ever sent as JSON, but it is also shown and logged.
function assistant_models_tag_ok($name)
{
	return is_string($name) && strlen($name) <= 80 && strpos($name, '..') === false
		&& preg_match('#^[a-z0-9][a-z0-9._-]*(/[a-z0-9][a-z0-9._-]*)?(:[A-Za-z0-9][A-Za-z0-9._-]*)?$#', $name) === 1;
}

// The shape of one catalog entry. Returns a list of problems (empty when fine).
function assistant_models_entry_problems($entry)
{
	if (!is_array($entry) || !isset($entry['name']) || !assistant_models_tag_ok($entry['name'])) {
		return array('bad name');
	}
	$problems = array();
	if (!isset($entry['role']) || !in_array($entry['role'], array('router', 'answer', 'embed'), true)) {
		$problems[] = 'bad role';
	}
	foreach (array('size_mb', 'ram_mb') as $key) {
		if (!isset($entry[$key]) || !is_int($entry[$key]) || $entry[$key] < 1) {
			$problems[] = 'bad ' . $key;
		}
	}
	if (!isset($entry['license']) || !is_string($entry['license']) || $entry['license'] === '') {
		$problems[] = 'no license';
	}
	if (!isset($entry['commercial_use']) || !($entry['commercial_use'] === true || $entry['commercial_use'] === false || $entry['commercial_use'] === 'check')) {
		$problems[] = 'commercial_use must be true, false or "check"';
	}
	if (!isset($entry['notes']) || !is_string($entry['notes']) || !isset($entry['recommended']) || !is_bool($entry['recommended'])) {
		$problems[] = 'notes or recommended missing';
	}
	return $problems;
}

// Reads and checks the catalog. Returns array(entries keyed by name, problems). A bad entry is left out.
function assistant_models_catalog($path = null)
{
	$path = $path === null ? __DIR__ . '/ollama/catalog.json' : $path;
	$data = is_readable($path) ? json_decode((string)file_get_contents($path), true) : null;
	if (!is_array($data) || !isset($data['models']) || !is_array($data['models'])) {
		return array(array(), array('catalog.json is missing or not valid JSON'));
	}
	$entries = array();
	$problems = array();
	foreach ($data['models'] as $entry) {
		$bad = assistant_models_entry_problems($entry);
		$label = is_array($entry) && isset($entry['name']) && is_string($entry['name']) ? $entry['name'] : '?';
		if ($bad) {
			$problems[] = $label . ': ' . implode(', ', $bad);
		} elseif (isset($entries[$entry['name']])) {
			$problems[] = $label . ': listed twice';
		} else {
			$entries[$entry['name']] = $entry;
		}
	}
	return array($entries, $problems);
}

// May this name be installed? A catalog name always; any other name only when the admin chose "custom".
function assistant_models_name_ok($name, $catalog, $custom)
{
	return assistant_models_tag_ok($name) && (isset($catalog[$name]) || $custom);
}

// Only a model whose licence allows commercial use without conditions needs no tick. Custom names are unknown, so they need one.
function assistant_models_needs_ack($name, $catalog)
{
	return !isset($catalog[$name]) || $catalog[$name]['commercial_use'] !== true;
}

// ---- packaged Modelfiles (dave:*) ------------------------------------------------------------------

// Reads our simple Modelfiles (FROM, PARAMETER name value, SYSTEM one line) into the body of POST /api/create.
function assistant_models_modelfile($text)
{
	$create = array('stream' => false, 'from' => '');
	$parameters = array();
	foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
		if (preg_match('/^FROM\s+(\S+)\s*$/', $line, $m)) {
			$create['from'] = $m[1];
		} elseif (preg_match('/^PARAMETER\s+(\S+)\s+(\S+)\s*$/', $line, $m)) {
			$parameters[$m[1]] = is_numeric($m[2]) ? $m[2] + 0 : $m[2];
		} elseif (preg_match('/^SYSTEM\s+(.+)$/', $line, $m)) {
			$create['system'] = trim($m[1]);
		}
	}
	if ($parameters) {
		$create['parameters'] = $parameters;
	}
	return $create;
}

// array('dave:1.5b' => /api/create body without the model name) from ollama/Modelfile.dave-*.
function assistant_models_dave($dir = null)
{
	$dir = $dir === null ? __DIR__ . '/ollama' : $dir;
	$out = array();
	foreach ((array)glob($dir . '/Modelfile.dave-*') as $file) {
		$create = assistant_models_modelfile((string)file_get_contents($file));
		if ($create['from'] !== '' && preg_match('/Modelfile\.dave-([a-z0-9.]+)$/', $file, $m)) {
			$out['dave:' . $m[1]] = $create;
		}
	}
	return $out;
}

function assistant_models_untagged($names)
{
	return array_map(function ($name) { return preg_replace('/:latest$/', '', $name); }, $names);
}

// (Re)creates every packaged dave:* model whose base model is installed. Returns a list of "name: result" lines.
function assistant_models_create_dave($base, $installed, $http, $dir = null)
{
	$lines = array();
	$have = assistant_models_untagged($installed);
	foreach (assistant_models_dave($dir) as $name => $create) {
		if (!in_array($create['from'], $have, true)) {
			continue;
		}
		$create['model'] = $name;
		list($code, $data) = $http($base . '/api/create', $create, 300);
		$lines[] = $name . ': ' . ($code === 200 && !isset($data['error']) ? 'created' : 'failed (' . (isset($data['error']) ? $data['error'] : 'HTTP ' . $code) . ')');
	}
	return $lines;
}

// ---- what Ollama has ---------------------------------------------------------------------------------

// array(reachable, version, installed list, loaded list). installed: name, size_mb, modified, digest (12 chars).
function assistant_models_state($base, $http)
{
	$state = array('reachable' => false, 'version' => '', 'installed' => array(), 'loaded' => array());
	if ($base === '') {
		return $state;
	}
	list($code, $data) = $http($base . '/api/version', null, 3);
	if ($code !== 200 || !is_array($data)) {
		return $state;
	}
	$state['reachable'] = true;
	$state['version'] = isset($data['version']) ? (string)$data['version'] : '';
	list($code, $data) = $http($base . '/api/tags', null, 5);
	foreach ($code === 200 && isset($data['models']) ? $data['models'] : array() as $m) {
		$state['installed'][] = array('name' => (string)$m['name'], 'size_mb' => (int)round((isset($m['size']) ? $m['size'] : 0) / 1048576),
			'modified' => isset($m['modified_at']) ? substr((string)$m['modified_at'], 0, 16) : '', 'digest' => substr(isset($m['digest']) ? (string)$m['digest'] : '', 0, 12));
	}
	list($code, $data) = $http($base . '/api/ps', null, 5);
	foreach ($code === 200 && isset($data['models']) ? $data['models'] : array() as $m) {
		$state['loaded'][] = (string)$m['name'];
	}
	return $state;
}

function assistant_models_installed_names($state)
{
	return array_map(function ($m) { return $m['name']; }, $state['installed']);
}

// Host memory and disk, only when the panel and Ollama are on the same machine. Returns null otherwise.
function assistant_models_host($base)
{
	$host = parse_url($base, PHP_URL_HOST);
	if (!in_array($host, array('127.0.0.1', 'localhost', '[::1]'), true)) {
		return null;
	}
	$ram = null;
	$meminfo = is_readable('/proc/meminfo') ? (string)file_get_contents('/proc/meminfo') : '';
	if (preg_match('/MemAvailable:\s+(\d+) kB/', $meminfo, $m)) {
		$ram = (int)round($m[1] / 1024);
	}
	$disk = @disk_free_space(is_dir('/usr/share/ollama') ? '/usr/share/ollama' : '/');
	return array('ram_free_mb' => $ram, 'disk_free_mb' => $disk === false ? null : (int)round($disk / 1048576));
}

// ---- roles -----------------------------------------------------------------------------------------------

function assistant_models_roles($cfg)
{
	$roles = array();
	foreach (assistant_models_role_settings() as $role => $setting) {
		$roles[$role] = (string)$cfg[$setting];
	}
	return $roles;
}

// Returns '' when $name may be removed, else the reason. A model in a role is kept, and so is
// the base model of a packaged dave:* model that is in a role.
function assistant_models_remove_refusal($name, $cfg, $dave)
{
	if (!assistant_models_tag_ok($name)) {
		return 'That is not a valid model name.';
	}
	$in_use = array_values(array_filter(assistant_models_roles($cfg)));
	foreach ($in_use as $role_model) {
		if (isset($dave[$role_model])) {
			$in_use[] = $dave[$role_model]['from'];
		}
	}
	$in_use = assistant_models_untagged($in_use);
	if (in_array(assistant_models_untagged(array($name))[0], $in_use, true)) {
		return $name . ' is in use by a role (or is the base of one). Pick another model for that role first.';
	}
	return '';
}

// Checks the role form and returns array(settings to save, error). Each model must be installed; the answer role may be empty.
function assistant_models_roles_from_post($post, $installed)
{
	$settings = array();
	foreach (assistant_models_role_settings() as $role => $setting) {
		$value = isset($post['role_' . $role]) ? trim((string)$post['role_' . $role]) : '';
		if ($value === '' && $role === 'answer') {
			$settings[$setting] = '';
		} elseif (!in_array($value, $installed, true)) {
			return array(array(), 'The ' . $role . ' model must be one of the installed models.');
		} else {
			$settings[$setting] = $value;
		}
	}
	return array($settings, '');
}

// ---- remove and test ---------------------------------------------------------------------------------------

// Returns array(ok, message).
function assistant_models_delete($base, $name, $http)
{
	list($code) = $http($base . '/api/delete', array('model' => $name), 30);
	return $code === 200 ? array(true, $name . ' removed.') : array(false, 'Ollama did not remove ' . $name . ' (HTTP ' . $code . ').');
}

// One short chat or embed call. Returns array(ok, message) with the time it took.
function assistant_models_test($base, $name, $role, $http)
{
	$start = microtime(true);
	if ($role === 'embed') {
		list($code, $data) = $http($base . '/api/embed', array('model' => $name, 'input' => array('hello'), 'keep_alive' => -1), 60);
		$ok = $code === 200 && isset($data['embeddings'][0]) && is_array($data['embeddings'][0]);
		$what = $ok ? 'gave a vector of ' . count($data['embeddings'][0]) . ' numbers' : '';
	} else {
		$body = array('model' => $name, 'stream' => false, 'think' => false, 'options' => array('num_predict' => 12, 'temperature' => 0),
			'messages' => array(array('role' => 'user', 'content' => 'Say OK.')));
		list($code, $data) = $http($base . '/api/chat', $body, 90);
		$ok = $code === 200 && isset($data['message']['content']);
		$what = $ok ? 'answered "' . substr(trim((string)$data['message']['content']), 0, 40) . '"' : '';
	}
	$ms = (int)round((microtime(true) - $start) * 1000);
	return $ok ? array(true, $name . ' ' . $what . ' in ' . $ms . ' ms (includes loading the model if it was not in memory).')
		: array(false, $name . ' did not answer (HTTP ' . $code . ').');
}

// The real HTTP function. Same as the triage call, except /api/delete must be an HTTP DELETE.
function assistant_models_http($url, $body, $seconds)
{
	if (substr($url, -11) !== '/api/delete') {
		return assistant_triage_http($url, $body, $seconds, 3);
	}
	$ch = curl_init($url);
	curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_POSTFIELDS => json_encode($body),
		CURLOPT_HTTPHEADER => array('Content-Type: application/json'), CURLOPT_TIMEOUT => (int)$seconds, CURLOPT_CONNECTTIMEOUT => 3));
	curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	return array($code, null);
}

// ---- pull progress ------------------------------------------------------------------------------------------------

// One line of the /api/pull stream folded into the progress so far: status, percent, error ('' if none), done.
function assistant_models_parse_pull_line($line, $previous = null)
{
	$progress = $previous === null ? array('status' => 'starting', 'percent' => 0, 'error' => '', 'done' => false) : $previous;
	$data = json_decode(trim((string)$line), true);
	if (!is_array($data)) {
		return $progress;
	}
	if (isset($data['error'])) {
		$progress['error'] = substr((string)$data['error'], 0, 300);
		return $progress;
	}
	if (isset($data['status'])) {
		$progress['status'] = substr((string)$data['status'], 0, 80);
		$progress['done'] = $data['status'] === 'success';
	}
	if (!empty($data['total']) && isset($data['completed'])) {
		$progress['percent'] = (int)min(100, floor($data['completed'] / $data['total'] * 100));
	}
	if ($progress['done']) {
		$progress['percent'] = 100;
	}
	return $progress;
}

// ---- background job state (one file; one job at a time) --------------------------------------------------------------

function assistant_models_job_file()
{
	$dir = dirname(__DIR__, 2) . '/uploads/tmp';
	if (!is_dir($dir) || !is_writable($dir)) {
		$dir = sys_get_temp_dir();
	}
	return $dir . '/gse_assistant_model_job_' . md5(dirname(__DIR__, 2)) . '.json';
}

function assistant_models_job_read($file = null)
{
	$file = $file === null ? assistant_models_job_file() : $file;
	$data = is_readable($file) ? json_decode((string)file_get_contents($file), true) : null;
	return is_array($data) ? $data : null;
}

function assistant_models_job_write($job, $file = null)
{
	$file = $file === null ? assistant_models_job_file() : $file;
	$job['updated'] = time();
	@file_put_contents($file, json_encode($job), LOCK_EX);
}

// A job that is not finished and was touched in the last 10 minutes.
function assistant_models_job_running($job)
{
	return is_array($job) && empty($job['finished']) && isset($job['updated']) && $job['updated'] > time() - 600;
}

// Starts model_worker.php in the background. Returns false when PHP cannot start a process.
function assistant_models_spawn($action, $name)
{
	$disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
	if (!function_exists('proc_open') || in_array('proc_open', $disabled, true) || DIRECTORY_SEPARATOR !== '/') {
		return false;
	}
	// Under a web server PHP_BINARY is php-fpm or apache, not the command-line php.
	$bin = basename(PHP_BINARY) === 'php' ? PHP_BINARY : (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php');
	$command = 'nohup ' . escapeshellarg($bin) . ' ' . escapeshellarg(__DIR__ . '/model_worker.php') . ' ' . escapeshellarg($action) . ' '
		. escapeshellarg($name) . ' ' . escapeshellarg(assistant_models_job_file()) . ' >/dev/null 2>&1 &';
	$null = array('file', '/dev/null', 'r');
	$process = @proc_open($command, array($null, array('file', '/dev/null', 'w'), array('file', '/dev/null', 'w')), $pipes);
	if (!is_resource($process)) {
		return false;
	}
	proc_close($process);
	return true;
}

// The real streaming call. A pull can take many minutes, so there is no total time limit; it stops if no data arrives for 120 s.
// $on_line gets every line received.
function assistant_models_stream_http($url, $body, $on_line)
{
	$buffer = '';
	$ch = curl_init($url);
	curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
		CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_LOW_SPEED_LIMIT => 1, CURLOPT_LOW_SPEED_TIME => 120,
		CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buffer, $on_line) {
			$buffer .= $chunk;
			while (($pos = strpos($buffer, "\n")) !== false) {
				$on_line(substr($buffer, 0, $pos));
				$buffer = substr($buffer, $pos + 1);
			}
			return strlen($chunk);
		}));
	curl_exec($ch);
	curl_close($ch);
	if (trim($buffer) !== '') {
		$on_line($buffer);
	}
}

// Pulls a model and records progress in the job file. Returns the final progress array.
function assistant_models_run_pull($base, $name, $job_file, $stream, $action = 'install')
{
	$progress = null;
	$stream($base . '/api/pull', array('model' => $name, 'stream' => true), function ($line) use (&$progress, $name, $job_file, $action) {
		$progress = assistant_models_parse_pull_line($line, $progress);
		assistant_models_job_write(array('action' => $action, 'name' => $name, 'finished' => false) + $progress, $job_file);
	});
	return $progress === null ? array('status' => 'no answer', 'percent' => 0, 'error' => 'Ollama did not answer.', 'done' => false) : $progress;
}

// What the worker does. "install" pulls. "update" pulls the latest, then recreates the packaged dave:* models.
function assistant_models_work($action, $name, $base, $http, $stream, $job_file)
{
	$progress = assistant_models_run_pull($base, $name, $job_file, $stream, $action);
	$ok = $progress['done'] && $progress['error'] === '';
	$notes = array();
	if ($ok && $action === 'update') {
		$notes = assistant_models_create_dave($base, assistant_models_installed_names(assistant_models_state($base, $http)), $http);
	}
	assistant_models_job_write(array('action' => $action, 'name' => $name, 'finished' => true, 'ok' => $ok, 'percent' => $ok ? 100 : $progress['percent'],
		'status' => $ok ? 'done' : 'failed', 'error' => $progress['error'], 'notes' => $notes), $job_file);
}
?>

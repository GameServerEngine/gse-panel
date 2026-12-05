<?php
/*
 * Background worker for a model install or update. Started by the Local AI admin page:
 *   php model_worker.php <install|update> <model name> <job file>
 * It has no session. The name is checked again here against the catalog or the strict tag rule, and it is
 * only ever sent to Ollama as JSON. Progress goes to the job file, which the admin page polls.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
$action = isset($argv[1]) ? $argv[1] : '';
$name = isset($argv[2]) ? $argv[2] : '';
$job_file = isset($argv[3]) ? $argv[3] : '';
if (!in_array($action, array('install', 'update'), true) || $job_file === '') {
	fwrite(STDERR, "Usage: php model_worker.php <install|update> <model name> <job file>\n");
	exit(1);
}
set_time_limit(0);
require_once(__DIR__ . '/assistant_boot.php');
require_once(__DIR__ . '/assistant_settings.php');
require_once(__DIR__ . '/assistant_models.php');
if (!assistant_models_tag_ok($name)) {
	assistant_models_job_write(array('action' => $action, 'name' => '', 'finished' => true, 'ok' => false, 'percent' => 0, 'status' => 'failed', 'error' => 'Not a valid model name.'), $job_file);
	exit(1);
}
assistant_boot_cli();
global $db;
try {
	$base = assistant_triage_base_url(assistant_config($db->getSettings()));
	if ($base === '') {
		throw new Exception('The local model address in the settings is not valid.');
	}
	assistant_models_work($action, $name, $base, 'assistant_models_http', 'assistant_models_stream_http', $job_file);
} catch (Throwable $e) {
	error_log('[assistant model_worker] ' . $action . ' ' . $name . ': ' . $e->getMessage());
	assistant_models_job_write(array('action' => $action, 'name' => $name, 'finished' => true, 'ok' => false, 'percent' => 0, 'status' => 'failed', 'error' => 'Something went wrong. Check the panel error log.'), $job_file);
}
?>

<?php
/*
 * Background worker for a deeper check. Started by deep.php:  php deep_worker.php <job id>
 * It has no session. The job row says who asked and for which chat; assistant_job_run checks that again.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
$job_id = isset($argv[1]) ? (int)$argv[1] : 0;
if ($job_id < 1) {
	fwrite(STDERR, "Usage: php deep_worker.php <job id>\n");
	exit(1);
}
set_time_limit(0);
require_once(__DIR__ . '/assistant_boot.php');
require_once(__DIR__ . '/assistant_jobs.php');
$panel_root = assistant_boot_cli();
global $db;
try {
	assistant_job_run($db, $panel_root, $job_id);
} catch (Throwable $e) {
	error_log('[assistant deep_worker] job ' . $job_id . ': ' . $e->getMessage());
	assistant_job_fail($db, $job_id, 'Something went wrong while checking. Please try again.');
}
?>

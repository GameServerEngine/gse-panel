<?php
/*
 * Worker for the automatic agent install.
 *
 *   php scripts/agent_deploy_worker.php <job_id>   run one job
 *   php scripts/agent_deploy_worker.php --resume   run every queued job and every job whose worker died
 *
 * The panel starts this after the Add Server form is saved. --resume is for cron, so a job is not
 * lost if the process that started it was killed.
 */
if (PHP_SAPI !== 'cli') {
	exit(1);
}
chdir(dirname(__DIR__));
require_once 'includes/functions.php';
require_once 'includes/helpers.php';
require_once 'includes/config.inc.php';
require_once 'includes/lib_remote.php';
require_once 'modules/update/release_source.php';
require_once 'includes/agent_deploy_job.php';

set_time_limit(DEPLOY_JOB_LIFETIME + 120);
$db = createDatabaseConnection($db_type, $db_host, $db_user, $db_pass, $db_name, $table_prefix, isset($db_port) ? $db_port : NULL);
if (!$db instanceof Database) {
	fwrite(STDERR, "No database connection.\n");
	exit(2);
}
$settings = $db->getSettings();

$arg = $argv[1] ?? '';
if ($arg === '--resume') {
	$rows = $db->resultQuery(sprintf("SELECT job_id FROM `DB_PREFIXagent_deploy_job`
		WHERE (state='queued' OR (state='running' AND locked_until<%d)) AND deadline>%d", time(), time()));
	foreach ((array)$rows as $row) {
		deploy_worker_run($db, (int)$row['job_id']);
	}
	exit(0);
}
if (!ctype_digit($arg)) {
	fwrite(STDERR, "Usage: agent_deploy_worker.php <job_id>|--resume\n");
	exit(2);
}
exit(deploy_worker_run($db, (int)$arg) ? 0 : 1);

function deploy_worker_run($db, $job_id)
{
	$job = deploy_job_claim($db, $job_id, time());
	if (!$job) {
		return false;
	}
	$auth = deploy_read_credential($job_id);
	$secrets = array();
	if (!$auth) {
		deploy_job_log($db, $job_id, 'FAILED: the credential file is gone. Start the install again.', array());
		deploy_job_set($db, $job_id, array('state' => 'failed', 'locked_until' => 0));
		return false;
	}
	$secrets = array_filter(array($auth['password'] ?? '', $auth['private_key'] ?? ''));
	$workdir = deploy_cred_dir() . '/work-' . $job_id;
	$auth['user'] = $job['ssh_user'];
	try {
		$conn = new SshDeployConnection($job['ssh_host'], $job['ssh_port'], $auth, $job['host_key'], $workdir);
	} catch (Throwable $e) {
		deploy_job_log($db, $job_id, 'FAILED: ' . $e->getMessage(), $secrets);
		deploy_delete_credential($job_id);
		deploy_job_set($db, $job_id, array('state' => 'failed', 'locked_until' => 0));
		return false;
	}
	return deploy_run_job(array(
		'db' => $db, 'job' => $job, 'conn' => $conn, 'secrets' => $secrets, 'workdir' => $workdir,
		'fetch' => 'deploy_worker_fetch', 'release' => 'deploy_worker_release',
		'rpc' => 'deploy_worker_rpc', 'sleep' => 'sleep', 'now' => 'time',
	));
}

/* GET an https URL with size and time limits. Returns the body or null. */
function deploy_worker_fetch($url, $max_bytes)
{
	$curl = curl_init($url);
	curl_setopt_array($curl, array(
		CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
		CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_NOPROGRESS => false,
		CURLOPT_PROGRESSFUNCTION => function ($r, $total, $got) use ($max_bytes) {
			return $got > $max_bytes ? 1 : 0;
		},
	));
	$body = curl_exec($curl);
	$ok = ($body !== false && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200 && strlen($body) <= $max_bytes);
	curl_close($curl);
	return $ok ? $body : null;
}

/* The installer script (not the ZIP) from the release the panel's update settings pick. */
function deploy_worker_release($os)
{
	$cfg = release_source_settings('agent_linux');
	$rows = release_fetch_releases_live($cfg['repo_url'], read_release_token($cfg), release_provider_from_url($cfg['repo_url']));
	return is_array($rows) ? release_pick_asset_with_checksum($rows, $cfg['channel'], '/^gse-agent-linux-install\.sh$/') : null;
}

function deploy_worker_rpc($ip, $port, $key)
{
	$remote = new RemoteLibrary($ip, $port, $key, 5);
	return $remote->status_chk();
}

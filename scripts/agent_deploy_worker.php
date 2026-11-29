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
	deploy_expire_jobs($db, time());
	// Every unfinished job: deploy_worker_run() skips the ones another live worker holds the lock for.
	$rows = $db->resultQuery(sprintf("SELECT job_id FROM `DB_PREFIXagent_deploy_job`
		WHERE state IN ('queued','running') AND deadline>%d", time()));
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
	if (!deploy_worker_lock($db, $job_id)) {
		return false; // another live worker is running this job
	}
	$job = deploy_job_claim($db, $job_id, time(), true);
	if (!$job) {
		return false;
	}
	$auth = deploy_read_credential($job_id);
	if (!$auth || empty($auth['agent_password'])) {
		deploy_job_log($db, $job_id, 'FAILED: the credential file is gone. Start the install again.', array());
		deploy_job_set($db, $job_id, array('state' => 'failed', 'locked_until' => 0));
		deploy_delete_workdir($job_id);
		return false;
	}
	$secrets = array_values(array_filter(array($auth['password'] ?? '', $auth['private_key'] ?? '', $auth['agent_password'])));
	$workdir = deploy_workdir($job_id);
	$auth['user'] = $job['ssh_user'];
	try {
		$conn = new SshDeployConnection($job['ssh_host'], $job['ssh_port'], $auth, $job['host_key'], $workdir);
	} catch (Throwable $e) {
		deploy_job_log($db, $job_id, 'FAILED: ' . $e->getMessage(), $secrets);
		deploy_delete_credential($job_id);
		deploy_delete_workdir($job_id);
		deploy_job_set($db, $job_id, array('state' => 'failed', 'locked_until' => 0));
		return false;
	}
	return deploy_run_job(array(
		'db' => $db, 'job' => $job, 'conn' => $conn, 'secrets' => $secrets, 'workdir' => $workdir,
		'agent_password' => $auth['agent_password'], 'ssh_password' => (string)($auth['password'] ?? ''),
		'fetch' => 'deploy_worker_fetch', 'release' => 'deploy_worker_release',
		'rpc' => 'deploy_worker_rpc', 'sleep' => 'sleep', 'now' => 'time',
	));
}

/* GET an https URL into $dest with size and time limits. Returns true when the file was saved. */
function deploy_worker_fetch($url, $max_bytes, $dest)
{
	$file = fopen($dest, 'w');
	if (!$file) {
		return false;
	}
	$curl = curl_init($url);
	curl_setopt_array($curl, array(
		CURLOPT_FILE => $file, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
		CURLOPT_TIMEOUT => 600, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_SSL_VERIFYPEER => true,
		CURLOPT_NOPROGRESS => false,
		CURLOPT_PROGRESSFUNCTION => function ($r, $total, $got) use ($max_bytes) {
			return $got > $max_bytes ? 1 : 0;
		},
	));
	$done = curl_exec($curl);
	$ok = ($done !== false && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200);
	curl_close($curl);
	fclose($file);
	if (!$ok) {
		@unlink($dest);
	}
	return $ok;
}

/* The agent release ZIP (it has a .sha256 file) from the release the panel's update settings pick. */
function deploy_worker_release($os)
{
	$cfg = release_source_settings('agent_linux');
	$rows = release_fetch_releases_live($cfg['repo_url'], read_release_token($cfg), release_provider_from_url($cfg['repo_url']));
	return is_array($rows) ? release_pick_asset_with_checksum($rows, $cfg['channel'], '/^gse-agent-linux-.*\.zip$/i') : null;
}

function deploy_worker_rpc($ip, $port, $key)
{
	$remote = new RemoteLibrary($ip, $port, $key, 5);
	return $remote->status_chk();
}

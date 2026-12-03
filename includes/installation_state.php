<?php
/*
 * Installation states as the agents report them (installation_status RPC), and the rules that
 * every screen and billing use to read them. One place, so a failed, cancelled or interrupted
 * installation is never shown or counted as a finished one.
 *
 * Active:  pending, preparing, pre_install, downloading, verifying, post_install, finalizing
 * Success: completed
 * Failure: failed, cancelled, interrupted
 * Anything else (or no state) is unknown, which is not success either.
 */

function installation_active_states()
{
	return array('pending', 'preparing', 'pre_install', 'downloading', 'verifying', 'post_install', 'finalizing');
}

function installation_failure_states()
{
	return array('failed', 'cancelled', 'interrupted');
}

function installation_state_is_active($state)
{
	return in_array((string)$state, installation_active_states(), true);
}

function installation_state_is_completed($state)
{
	return (string)$state === 'completed';
}

function installation_state_is_failure($state)
{
	return in_array((string)$state, installation_failure_states(), true);
}

/**
 * Reads the installation_status RPC reply (RemoteLibrary::installation_status) into one array:
 *   found   true when the agent has an installation record for the home
 *   state   the reported state, or '' when there is none
 *   record  the agent's fields (installation_id, phase, progress_percent, error_code, ...)
 *   error   why no record is available ('' when found, or when the agent simply has no job)
 * A reply that is not a well formed "ok" with a known state is never a record.
 */
function installation_status_read($reply)
{
	$none = array('found' => false, 'state' => '', 'record' => array(), 'error' => '');
	if (!is_array($reply)) {
		$none['error'] = 'The agent returned an unreadable installation status.';
		return $none;
	}
	$status = isset($reply['status']) ? (string)$reply['status'] : '';
	if ($status === 'not_found') {
		return $none;
	}
	$state = isset($reply['state']) ? (string)$reply['state'] : '';
	$known = installation_state_is_active($state) || installation_state_is_completed($state) || installation_state_is_failure($state);
	if (empty($reply['success']) || $status !== 'ok' || !$known) {
		$none['error'] = isset($reply['message']) && $reply['message'] !== '' ? (string)$reply['message'] : 'The installation status is not available.';
		return $none;
	}
	return array('found' => true, 'state' => $state, 'record' => $reply, 'error' => '');
}

/**
 * The latest installation of a home, read from the agent. See installation_status_read().
 */
function installation_status_for_home($remote, $home_id, $installation_id = '')
{
	return installation_status_read($remote->installation_status($home_id, $installation_id));
}

/**
 * Whether the installation can be called finished: only a completed record counts.
 * A missing record, a running one, or a failed, cancelled or interrupted one does not.
 */
function installation_status_is_complete(array $status)
{
	return !empty($status['found']) && installation_state_is_completed($status['state']);
}

/**
 * Result fields for the install controller from an installation status.
 */
function installation_result_fields(array $status)
{
	$record = $status['record'];
	return array(
		'installation_id' => isset($record['installation_id']) ? (string)$record['installation_id'] : '',
		'installation_state' => $status['state'],
	);
}

/**
 * The agent's reason for its last refused start request ("code: message"), or ''.
 * It is part of the installation record (last_rejection), so it exists only when the home
 * has a record.
 */
function installation_last_rejection(array $status)
{
	$json = isset($status['record']['installation_json']) ? json_decode((string)$status['record']['installation_json'], true) : null;
	$rejection = is_array($json) && isset($json['last_rejection']) && is_array($json['last_rejection']) ? $json['last_rejection'] : array();
	$code = isset($rejection['error_code']) ? (string)$rejection['error_code'] : '';
	$text = isset($rejection['error_message']) ? (string)$rejection['error_message'] : '';
	return trim($code . ($text !== '' ? ': ' . $text : ''), ': ');
}

/**
 * What the update screen shows: running, completed, failed, cancelled, interrupted or
 * ended_unverified. $status is installation_status_for_home(); $screen_active is true while the
 * old update screen session of the home runs (SteamCMD and script installs).
 * A finished screen session proves nothing about success, so without an agent record it is
 * ended_unverified, never completed.
 */
function installation_screen_state(array $status, $screen_active)
{
	if ($status['found']) {
		if (installation_state_is_active($status['state'])) {
			return 'running';
		}
		return $status['state'];
	}
	return $screen_active ? 'running' : 'ended_unverified';
}

/**
 * The installer shown to the user for the update screen: rsync when the agent has a record,
 * otherwise whatever the game XML says.
 */
function installation_method_label($installer)
{
	$labels = array('rsync' => 'Repository download (rsync)', 'steamcmd' => 'SteamCMD', 'steam' => 'SteamCMD', 'legacy' => 'Install scripts', 'manual' => 'Manual');
	return isset($labels[$installer]) ? $labels[$installer] : 'Unknown';
}

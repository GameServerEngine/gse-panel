<?php
/**
 * Game versions that Steam publishes as branches of an app, for the "Game version" list on the update screen.
 *
 * The list comes from api.steamcmd.net (public Steam app info) because the Windows agent cannot read it.
 * It is cached for an hour. When it cannot be read the list is empty and updates work as before.
 */

define('STEAM_BRANCH_CACHE_SECONDS', 3600);

// A branch name goes into the SteamCMD script, so only plain names are accepted.
function steam_branch_name_valid($name)
{
	return is_string($name) && preg_match('/^[A-Za-z0-9._-]{1,64}\z/', $name) === 1;
}

// Branches that need no password, as name => array(description, updated).
function steam_branches_parse($json, $app_id)
{
	$data = json_decode((string)$json, true);
	$list = $data['data'][$app_id]['depots']['branches'] ?? array();
	$branches = array();
	foreach (is_array($list) ? $list : array() as $name => $info) {
		$name = (string)$name;
		if (!steam_branch_name_valid($name) || !empty($info['pwdrequired'])) {
			continue;
		}
		$branches[$name] = array(
			'description' => trim((string)($info['description'] ?? '')),
			'updated' => (int)($info['timeupdated'] ?? 0),
		);
	}
	return $branches;
}

function steam_branches_download($app_id)
{
	$context = stream_context_create(array('http' => array('timeout' => 6, 'user_agent' => 'GSE-Panel')));
	$body = @file_get_contents('https://api.steamcmd.net/v1/info/' . $app_id, false, $context);
	return $body === false ? '' : $body;
}

function steam_branches_fetch($app_id, $download = 'steam_branches_download', $cache_dir = '')
{
	$app_id = trim((string)$app_id);
	if (!ctype_digit($app_id)) {
		return array();
	}
	$cache = ($cache_dir !== '' ? $cache_dir : sys_get_temp_dir()) . '/gse_steam_branches_' . $app_id . '.json';
	$cached = is_file($cache) ? json_decode((string)file_get_contents($cache), true) : null;
	if (is_array($cached) && time() - filemtime($cache) < STEAM_BRANCH_CACHE_SECONDS) {
		return $cached;
	}
	$branches = steam_branches_parse(call_user_func($download, $app_id), $app_id);
	if (!$branches) {
		return is_array($cached) ? $cached : array();
	}
	@file_put_contents($cache, json_encode($branches), LOCK_EX);
	return $branches;
}

// Choices for the list, newest first after the latest release. Empty when there is nothing to choose.
function steam_branch_options(array $branches, $latest_label)
{
	uasort($branches, function ($a, $b) {
		return $b['updated'] <=> $a['updated'];
	});
	$options = array('public' => $latest_label);
	foreach ($branches as $name => $info) {
		if ($name !== 'public') {
			$options[$name] = $info['description'] !== '' ? $info['description'] . ' (' . $name . ')' : (string)$name;
		}
	}
	return count($options) > 1 ? $options : array();
}

// What the update screen asked for: a typed version wins over the list. '' when neither is usable.
function steam_branch_requested(array $options, $listed, $typed)
{
	$typed = trim((string)$typed);
	if ($typed !== '') {
		return steam_branch_name_valid($typed) ? $typed : '';
	}
	return isset($options[(string)$listed]) ? (string)$listed : '';
}

// The version saved for this server, otherwise the one the game definition asks for.
function steam_branch_selected(array $mod_row, $xml_branch)
{
	$saved = (string)($mod_row['steam_branch'] ?? '');
	return steam_branch_name_valid($saved) ? $saved : trim((string)$xml_branch);
}
?>

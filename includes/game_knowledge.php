<?php
/*
 * Game knowledge: one facts.json per game (ports, parameters, config files, logs, scripting, players,
 * admin, known problems), built in the game-configs repository and read by AI Assist (the game_facts tool).
 *
 * Two copies exist:
 *  - the bundled snapshot in knowledge/games/ (part of every panel release, never written at run time);
 *  - the live copy in uploads/game_knowledge/ (written by gk_sync). uploads/ is protected from panel
 *    updates, so the live copy survives them and needs no entry in runtime_state_paths().
 * Reads try the live copy first and fall back to the bundled snapshot.
 *
 * The folders can be changed for tests with the constants GK_BUNDLED_DIR and GK_LIVE_DIR.
 */

define('GK_SCHEMA', 2);
define('GK_LEGACY_SCHEMA', 1);
define('GK_DEFAULT_SOURCE', 'https://raw.githubusercontent.com/GameServerEngine/game-configs/main/');
define('GK_MAX_FILE_BYTES', 2000000);

function gk_sections()
{
	return array('ports', 'parameters', 'config_files', 'logs', 'scripting', 'players', 'admin', 'known_problems', 'resources', 'sources');
}

function gk_bundled_dir()
{
	return defined('GK_BUNDLED_DIR') ? rtrim(GK_BUNDLED_DIR, '/') : dirname(__DIR__) . '/knowledge/games';
}

function gk_live_dir()
{
	return defined('GK_LIVE_DIR') ? rtrim(GK_LIVE_DIR, '/') : dirname(__DIR__) . '/uploads/game_knowledge';
}

// A game key becomes a folder name, so only plain characters are allowed.
function gk_valid_key($game_key)
{
	// Letters, digits, _ - and . (real keys such as wolfrtcw_1.4), never a leading dot or ".." (no path tricks).
	return is_string($game_key) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,80}$/', $game_key) === 1 && strpos($game_key, '..') === false;
}

// Reads one JSON file. Returns the array, or null when the file is missing, is not JSON or has another schema.
function gk_read_json($path)
{
	if (!is_file($path)) {
		return null;
	}
	$data = json_decode((string)file_get_contents($path), true);
	if (!is_array($data)) {
		return null;
	}
	return $data;
}

function gk_read_facts_file($path)
{
	$data = gk_read_json($path);
	if ($data === null || !isset($data['schema']) || !in_array((int)$data['schema'], array(GK_LEGACY_SCHEMA, GK_SCHEMA), true)) {
		return null;
	}
	if ((int)$data['schema'] === GK_LEGACY_SCHEMA) {
		$data['_legacy_unverified'] = true;
	}
	return $data;
}

function gk_is_schema2(array $facts) { return isset($facts['schema']) && (int)$facts['schema'] === GK_SCHEMA; }

function gk_source_records(array $facts)
{
	$records = isset($facts['source_records']) && is_array($facts['source_records']) ? $facts['source_records'] : array();
	foreach ($records as $id => $record) {
		if (is_string($record)) $records[$id] = array('url' => $record);
	}
	return $records;
}

function gk_fact_sources(array $fact, array $facts)
{
	$ids = isset($fact['src']) && is_array($fact['src']) ? $fact['src'] : (isset($fact['sources']) && is_array($fact['sources']) ? $fact['sources'] : array());
	$out = array(); $records = gk_source_records($facts);
	foreach ($ids as $id) {
		if (!isset($records[$id]) || !is_array($records[$id])) continue;
		$source = $records[$id];
		if (!empty($source['url']) && preg_match('#^https?://#i', $source['url'])) {
			$out[] = array('id' => (string)$id, 'url' => (string)$source['url'], 'version' => (string)($source['version'] ?? ''), 'checked' => (string)($source['checked'] ?? ''));
		}
	}
	return $out;
}

function gk_fact_level(array $fact)
{
	return strtolower((string)($fact['lvl'] ?? $fact['verified'] ?? 'unverified'));
}

function gk_public_eligibility(array $facts)
{
	if (!gk_is_schema2($facts) || !empty($facts['_legacy_unverified'])) return array('public' => false, 'reasons' => array('schema 2 evidence is required'));
	$reasons = array();
	foreach (array('install', 'executable', 'launch_example', 'main_config', 'key_settings') as $field) if (empty($facts[$field])) $reasons[] = $field . ' is missing';
	$ports = isset($facts['ports']) && is_array($facts['ports']) ? $facts['ports'] : array();
	if (!$ports || empty($facts['ports_complete'])) $reasons[] = 'port evidence is incomplete';
	foreach ($ports as $port) {
		if (!is_array($port) || !in_array(gk_fact_level($port), array('one_source', 'two_sources', 'tested'), true) || !gk_fact_sources($port, $facts)) $reasons[] = 'port evidence is incomplete';
	}
	foreach (array('install', 'executable', 'launch_example', 'main_config', 'key_settings') as $field) {
		$item = isset($facts[$field]) && is_array($facts[$field]) ? $facts[$field] : array();
		if (!in_array(gk_fact_level($item), array('one_source', 'two_sources', 'tested'), true) || !gk_fact_sources($item, $facts)) $reasons[] = $field . ' is not sufficiently sourced';
	}
	$issueFix = !empty($facts['known_issue_fix_confirmed']);
	foreach ((array)($facts['known_problems'] ?? $facts['issues'] ?? array()) as $issue) if (is_array($issue) && !empty($issue['fix_confirmed'])) $issueFix = true;
	if (!$issueFix) $reasons[] = 'a known issue with confirmed fix is required';
	return array('public' => !$reasons, 'reasons' => $reasons);
}

// The facts of one game: live copy first, then the bundled snapshot. Null when we have nothing.
// A panel game key can end in the operating system (dayz_win64); when that has no facts the base game is tried.
function gk_get($game_key)
{
	$game_key = (string)$game_key;
	$keys = array($game_key, preg_replace('/_(win|linux)(32|64)?$/', '', $game_key));
	foreach ($keys as $key) {
		if (!gk_valid_key($key)) {
			continue;
		}
		foreach (array(gk_live_dir(), gk_bundled_dir()) as $dir) {
			$facts = gk_read_facts_file($dir . '/' . $key . '/facts.json');
			if ($facts !== null) {
				return $facts;
			}
		}
	}
	return null;
}

// One section of a game's facts, or null when the game or the section is not there.
function gk_section($game_key, $section)
{
	if (!in_array($section, gk_sections(), true)) {
		return null;
	}
	$facts = gk_get($game_key);
	if ($facts === null || !isset($facts[$section])) {
		return null;
	}
	return $facts[$section];
}

// The list of games we have facts for: the live index when there is one, else the bundled one.
function gk_index()
{
	foreach (array(gk_live_dir(), gk_bundled_dir()) as $dir) {
		$index = gk_read_json($dir . '/index.json');
		if ($index !== null) {
			return array_values($index);
		}
	}
	return array();
}

// ---- update from the game-configs repository -------------------------------------------------

function gk_status_path()
{
	return gk_live_dir() . '/sync_status.json';
}

// What the last sync did: array(time, ok, message, changed, games). Empty array when it never ran.
function gk_last_sync()
{
	$status = gk_read_json(gk_status_path());
	return $status === null ? array() : $status;
}

function gk_source_url($source)
{
	$source = trim((string)$source);
	if (!preg_match('#^https?://#i', $source)) {
		$source = GK_DEFAULT_SOURCE;
	}
	return rtrim($source, '/') . '/';
}

// The normal way to download: returns the body, or false.
function gk_fetch_url($url)
{
	$context = stream_context_create(array('http' => array('timeout' => 15, 'header' => "User-Agent: gse-panel\r\n")));
	return @file_get_contents($url, false, $context, 0, GK_MAX_FILE_BYTES);
}

// Writes a file so a reader never sees half of it: write a temporary file, then rename it.
function gk_write_atomic($path, $body)
{
	$dir = dirname($path);
	if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
		return false;
	}
	$tmp = $path . '.tmp' . getmypid();
	if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $path)) {
		@unlink($tmp);
		return false;
	}
	return true;
}

// The sha256 of the copy we would read now (live, else bundled). Empty string when there is none.
function gk_local_sha($key)
{
	foreach (array(gk_live_dir(), gk_bundled_dir()) as $dir) {
		$path = $dir . '/' . $key . '/facts.json';
		if (is_file($path)) {
			return hash_file('sha256', $path);
		}
	}
	return '';
}

// Downloads and checks one facts file. Returns '' when it was saved, else the reason it was not.
function gk_fetch_one($base, array $entry, $fetcher)
{
	$key = $entry['game_key'];
	$body = $fetcher($base . $key . '/facts.json');
	if (!is_string($body) || $body === '') {
		return 'download failed';
	}
	if (hash('sha256', $body) !== strtolower((string)$entry['sha256'])) {
		return 'sha256 does not match the index';
	}
	$data = json_decode($body, true);
	if (!is_array($data)) {
		return 'not valid JSON';
	}
	if (!isset($data['schema']) || !in_array((int)$data['schema'], array(GK_LEGACY_SCHEMA, GK_SCHEMA), true)) {
		return 'wrong schema version';
	}
	if (!isset($data['game_key']) || $data['game_key'] !== $key) {
		return 'game_key does not match the index';
	}
	return gk_write_atomic(gk_live_dir() . '/' . $key . '/facts.json', $body) ? '' : 'could not write the file';
}

// Brings the live copy up to date. $fetcher is function($url): string|false (a fake one in tests).
// Only files whose sha256 changed are downloaded. The bundled snapshot is never touched.
// Returns array(ok, message, changed, unchanged, errors). The result is also saved for the admin page.
function gk_sync($source = '', $fetcher = null)
{
	$fetcher = $fetcher === null ? 'gk_fetch_url' : $fetcher;
	$base = gk_source_url($source);
	$result = array('ok' => false, 'message' => '', 'changed' => array(), 'unchanged' => 0, 'errors' => array());

	$index_body = $fetcher($base . 'index.json');
	$index = is_string($index_body) ? json_decode($index_body, true) : null;
	if (!is_array($index)) {
		$result['message'] = 'Could not read index.json from ' . $base;
		return gk_finish_sync($result);
	}
	foreach ($index as $entry) {
		if (!is_array($entry) || !isset($entry['game_key'], $entry['sha256']) || !gk_valid_key($entry['game_key'])) {
			$result['errors'][] = 'index entry skipped (no usable game_key or sha256)';
		} elseif (!isset($entry['schema']) || !in_array((int)$entry['schema'], array(GK_LEGACY_SCHEMA, GK_SCHEMA), true)) {
			$result['errors'][] = $entry['game_key'] . ': wrong schema version';
		} elseif (gk_local_sha($entry['game_key']) === strtolower((string)$entry['sha256'])) {
			$result['unchanged']++;
		} else {
			$problem = gk_fetch_one($base, $entry, $fetcher);
			if ($problem === '') {
				$result['changed'][] = $entry['game_key'];
			} else {
				$result['errors'][] = $entry['game_key'] . ': ' . $problem;
			}
		}
	}
	gk_write_atomic(gk_live_dir() . '/index.json', (string)$index_body);
	$result['ok'] = count($result['errors']) === 0;
	$result['message'] = count($result['changed']) . ' updated, ' . $result['unchanged'] . ' unchanged, ' . count($result['errors']) . ' problems';
	return gk_finish_sync($result);
}

// Logs the result and saves it for the admin page.
function gk_finish_sync(array $result)
{
	$line = 'Game knowledge sync: ' . $result['message'];
	if ($result['changed']) {
		$line .= '. Updated: ' . implode(', ', $result['changed']);
	}
	if ($result['errors']) {
		$line .= '. Problems: ' . implode('; ', $result['errors']);
	}
	error_log($line);
	$status = array('time' => gmdate('Y-m-d H:i:s') . ' UTC', 'ok' => $result['ok'], 'message' => $result['message'],
		'changed' => $result['changed'], 'errors' => $result['errors'], 'games' => count(gk_index()));
	gk_write_atomic(gk_status_path(), json_encode($status));
	return $result;
}
?>

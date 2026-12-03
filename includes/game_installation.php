<?php
/*
 * Game installation definition: the one place that turns a game XML (already loaded for one
 * operating system by read_server_config) into a checked, plain description of how to install
 * that game. Used by every install and update entry point so the rules exist only once.
 *
 * Only the ACTIVE installer is checked. A steamcmd definition ignores rsync_source and
 * rsync_protect, an rsync definition ignores installer_name, installer_login and the beta fields,
 * even when the root of the XML still carries them (platform blocks override the root, the root
 * can still hold the other method's tags).
 *
 * The XML parser parses, the controller orchestrates, the agents execute. This file only decides
 * and validates. The agents check the rsync source again themselves.
 */

require_once __DIR__ . '/game_path_helpers.php';
if (!function_exists('xml_get_mod')) {
	require_once dirname(__DIR__) . '/modules/config_games/server_config_parser.php';
}

// The only place a game may be installed from with rsync.
define('GAME_RSYNC_HOST', 'files.vpn.isaserver.net');
define('GAME_RSYNC_BASE', 'rsync://' . GAME_RSYNC_HOST . '/repository/games/');

/**
 * Checks an rsync source URL for the selected operating system.
 * The only accepted shape is
 *   rsync://files.vpn.isaserver.net/repository/games/<repository-key>/<linux|windows>/
 * The repository key may differ from the XML game key, so the XML value is the authority.
 * Returns '' when valid, otherwise a message that says what is wrong.
 */
function validate_rsync_source($source, $os)
{
	$source = (string)$source;
	if ($source === '') {
		return 'rsync_source is missing.';
	}
	if (!preg_match('/\A[\x21-\x7e]+\z/', $source)) {
		return 'rsync_source must not contain spaces or control characters.';
	}
	if (strpos($source, '%') !== false) {
		return 'rsync_source must not contain encoded characters.';
	}
	if (strpos($source, 'rsync://') !== 0) {
		return 'rsync_source must start with rsync://.';
	}
	if (strpos($source, GAME_RSYNC_BASE) !== 0) {
		return 'rsync_source must be on ' . GAME_RSYNC_HOST . ' in the repository module under games/ (no user, port, other host or other folder).';
	}
	$path = substr($source, strlen(GAME_RSYNC_BASE));
	if (!preg_match('#\A([A-Za-z0-9][A-Za-z0-9_-]*)/(linux|windows)/\z#', $path, $m)) {
		return 'rsync_source must end with <repository-key>/<linux|windows>/ including the trailing slash.';
	}
	if ($m[2] !== $os) {
		return 'rsync_source points at the ' . $m[2] . ' files but the server runs ' . $os . '.';
	}
	return '';
}

/**
 * The repository key of a valid rsync source (the <key> in .../games/<key>/<os>/), or '' when the
 * source does not have that shape. The agent requires the game_key it is sent to equal this key.
 */
function rsync_source_key($source)
{
	$prefix = preg_quote(GAME_RSYNC_BASE, '#');
	if (preg_match('#\A' . $prefix . '([A-Za-z0-9][A-Za-z0-9_-]*)/(linux|windows)/\z#', (string)$source, $m)) {
		return $m[1];
	}
	return '';
}

/**
 * True when the value is a Steam application ID: digits only, no leading zero, more than zero.
 */
function is_steam_app_id($value)
{
	return preg_match('/\A[1-9][0-9]{0,9}\z/', (string)$value) === 1;
}

/**
 * Checks the Steam part of a definition for one mod. $mod_xml is the <mod> element.
 * The game key or mod key never stands in for a missing application ID.
 * Returns '' when valid.
 */
function validate_steam_installation($mod_xml)
{
	if (!$mod_xml) {
		return 'The mod was not found in the game XML.';
	}
	$app_id = isset($mod_xml->installer_name) ? trim((string)$mod_xml->installer_name) : '';
	if ($app_id === '') {
		return 'installer_name (the Steam application ID) is missing.';
	}
	if (!is_steam_app_id($app_id)) {
		return 'installer_name must be a positive Steam application ID number, found "' . $app_id . '".';
	}
	return '';
}

/**
 * Splits rsync_protect text into its relative paths, one per line, blank lines dropped.
 */
function rsync_protect_paths($text)
{
	$paths = array();
	foreach (preg_split('/\r\n|\r|\n/', (string)$text) as $line) {
		$line = trim($line);
		if ($line !== '') {
			$paths[] = $line;
		}
	}
	return $paths;
}

/**
 * Checks one rsync_protect line: a safe relative path, a trailing / protects a folder.
 * Letters, digits and . _ - + = , @ ( ) space and / only, so nothing is read as a pattern.
 * Returns '' when valid.
 */
function validate_rsync_protect_path($path)
{
	if (strlen($path) > 255) {
		return 'is too long';
	}
	if (!preg_match('#\A[A-Za-z0-9._+=,@() /-]+\z#', $path)) {
		return 'contains a character that is not allowed';
	}
	if ($path[0] === '/' || preg_match('/\A[A-Za-z]:/', $path)) {
		return 'must be relative, not absolute';
	}
	if ($path[0] === '-') {
		return 'must not start with a dash';
	}
	foreach (explode('/', rtrim($path, '/')) as $segment) {
		if ($segment === '' || trim($segment, '.') === '') {
			return 'must not be empty or contain . or .. segments';
		}
	}
	return '';
}

/**
 * Checks the whole rsync_protect text. An empty text is valid (nothing protected).
 * Returns '' when valid.
 */
function validate_rsync_protect($text)
{
	$paths = rsync_protect_paths($text);
	if (count($paths) > 200) {
		return 'rsync_protect has more than 200 paths.';
	}
	foreach ($paths as $path) {
		$problem = validate_rsync_protect_path($path);
		if ($problem !== '') {
			return 'rsync_protect path "' . $path . '" ' . $problem . '.';
		}
	}
	return '';
}

/**
 * The install and post-install scripts for a home. A script saved for this home wins, then the
 * default saved for the mod, then the one in the game XML. $mod_row is the home's mod row from
 * the database (may be empty).
 */
function resolve_installation_hooks($server_xml, array $mod_row = array())
{
	$hooks = array();
	foreach (array('pre_install' => 'precmd', 'post_install' => 'postcmd') as $xml_tag => $column) {
		$value = isset($mod_row[$column]) ? (string)$mod_row[$column] : '';
		if ($value === '') {
			$value = isset($mod_row['def_' . $column]) ? (string)$mod_row['def_' . $column] : '';
		}
		if ($value === '' && isset($server_xml->$xml_tag)) {
			$value = (string)$server_xml->$xml_tag;
		}
		$hooks[$xml_tag] = $value;
	}
	return $hooks;
}

/**
 * Turns the installer tag into steamcmd, rsync, manual or legacy.
 * Returns '' for a value that is none of them. "steam" is the older spelling of steamcmd.
 * No installer tag with a script is the legacy script install; with no script it is manual.
 */
function normalize_game_installer($installer, $has_scripts)
{
	$installer = strtolower(trim((string)$installer));
	if ($installer === 'steam' || $installer === 'steamcmd') {
		return 'steamcmd';
	}
	if ($installer === 'rsync') {
		return 'rsync';
	}
	if ($installer === '') {
		return $has_scripts ? 'legacy' : 'manual';
	}
	return '';
}

/**
 * The definition fields that do not depend on the installer.
 */
function game_installation_base($server_xml, $os, $architecture, $mod_key, array $hooks)
{
	return array(
		'game_key' => (string)$server_xml->game_key,
		'os' => $os,
		'architecture' => ($architecture === '32' || $architecture === 'x86') ? 'x86' : 'x64',
		'installer' => '',
		'mod_key' => (string)$mod_key,
		'app_id' => '',
		'installer_login' => '',
		'beta' => '',
		'beta_password' => '',
		'steam_bitness' => '',
		'rsync_source' => '',
		'rsync_protect' => array(),
		'executable' => (string)$server_xml->server_exec_name,
		'executable_location' => (string)$server_xml->exe_location,
		'pre_install' => $hooks['pre_install'],
		'post_install' => $hooks['post_install'],
		'lock_files' => trim((string)$server_xml->lock_files),
	);
}

function game_installation_failure($error)
{
	return array('ok' => false, 'error' => $error, 'definition' => null);
}

/**
 * Fills in the Steam fields from the mod, or returns the reason it cannot be installed.
 */
function game_installation_add_steam(array $definition, $server_xml)
{
	$mod_xml = xml_get_mod($server_xml, $definition['mod_key']);
	$problem = validate_steam_installation($mod_xml);
	if ($problem !== '') {
		return $problem;
	}
	$definition['app_id'] = trim((string)$mod_xml->installer_name);
	$definition['installer_login'] = isset($mod_xml->installer_login) ? trim((string)$mod_xml->installer_login) : '';
	$definition['beta'] = isset($mod_xml->betaname) ? trim((string)$mod_xml->betaname) : '';
	$definition['beta_password'] = isset($mod_xml->betapwd) ? (string)$mod_xml->betapwd : '';
	$definition['steam_bitness'] = isset($mod_xml->steam_bitness) ? trim((string)$mod_xml->steam_bitness) : '';
	return $definition;
}

/**
 * Fills in the rsync fields, or returns the reason it cannot be installed.
 */
function game_installation_add_rsync(array $definition, $server_xml)
{
	$source = isset($server_xml->rsync_source) ? trim((string)$server_xml->rsync_source) : '';
	$protect = isset($server_xml->rsync_protect) ? (string)$server_xml->rsync_protect : '';
	$problem = validate_rsync_source($source, $definition['os']);
	if ($problem === '') {
		$problem = validate_rsync_protect($protect);
	}
	if ($problem !== '') {
		return $problem;
	}
	$definition['rsync_source'] = $source;
	$definition['rsync_protect'] = rsync_protect_paths($protect);
	return $definition;
}

/**
 * Resolves and checks how one game, for one mod, is installed on one operating system.
 *
 * $server_xml  the game XML loaded by read_server_config() WITH this operating system
 * $os          'linux' or 'windows', as reported by the destination agent (never guessed)
 * $mod_key     the mod key of the home
 * $architecture '32', '64', 'x86' or 'x64' of the agent
 * $mod_row     the home's mod row from the database, for saved install scripts
 *
 * Returns array('ok' => bool, 'error' => string, 'definition' => array|null).
 * The definition holds only the active installer's fields; see game_installation_log_view()
 * before logging it.
 */
function resolve_game_installation_definition($server_xml, $os, $mod_key, $architecture = '', array $mod_row = array())
{
	$os = strtolower(trim((string)$os));
	if ($os !== 'linux' && $os !== 'windows') {
		return game_installation_failure('The operating system of the destination agent is unknown.');
	}
	if (!$server_xml) {
		return game_installation_failure('The game XML could not be read for ' . $os . '.');
	}
	$key_error = '';
	if (!validate_game_key((string)$server_xml->game_key, $key_error)) {
		return game_installation_failure($key_error);
	}
	$hooks = resolve_installation_hooks($server_xml, $mod_row);
	$has_scripts = ($hooks['pre_install'] !== '' || $hooks['post_install'] !== '');
	$installer = normalize_game_installer(isset($server_xml->installer) ? (string)$server_xml->installer : '', $has_scripts);
	if ($installer === '') {
		return game_installation_failure('Unknown installer "' . (string)$server_xml->installer . '".');
	}
	$definition = game_installation_base($server_xml, $os, $architecture, $mod_key, $hooks);
	$definition['installer'] = $installer;
	if ($installer === 'steamcmd') {
		$definition = game_installation_add_steam($definition, $server_xml);
	} elseif ($installer === 'rsync') {
		$definition = game_installation_add_rsync($definition, $server_xml);
	}
	if (is_string($definition)) {
		return game_installation_failure($definition);
	}
	return array('ok' => true, 'error' => '', 'definition' => $definition);
}

/**
 * The definition with the secrets removed, safe to log or to show in an API answer.
 * Steam account name and password never enter the definition; the beta password and the
 * game login do, so they are blanked here.
 */
function game_installation_log_view(array $definition)
{
	foreach (array('beta_password', 'installer_login') as $secret) {
		if (!empty($definition[$secret])) {
			$definition[$secret] = '[set]';
		}
	}
	return $definition;
}

<?php
/*
 *
 * GSP - GameServer Panel
 * Copyright (C) 2008 - 2018 The GSP Development Team
 *
 *
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 59 Temple Place - Suite 330, Boston, MA  02111-1307, USA.
 *
 */

define("SERVER_CONFIG_LOCATION","modules/config_games/server_configs/");
define("XML_SCHEMA", __DIR__ . "/schema_server_config.xml");

require_once(dirname(__DIR__, 2) . "/includes/game_path_helpers.php");

if (!function_exists('render_config_error')) {
	function render_config_error($title, $details = "")
	{
		$log_message = "[GSP] $title" . (empty($details) ? "" : " Details: $details");
		error_log($log_message);

		if (PHP_SAPI === 'cli') {
			fwrite(STDERR, $log_message . PHP_EOL);
			exit(1);
		}

		if (!headers_sent()) {
			header('Content-Type: text/html; charset=utf-8', true, 500);
		}

		echo "<div style=\"font-family:Arial,Helvetica,sans-serif;max-width:720px;margin:4rem auto;padding:2rem;border:1px solid #c0392b;border-radius:6px;background:#fff7f7;color:#333;\">";
		echo "<h1 style=\"margin-top:0;color:#c0392b;\">GSP</h1>";
		echo "<h2 style=\"color:#c0392b;\">$title</h2>";
		if (!empty($details)) {
			echo "<p>" . nl2br(htmlspecialchars($details, ENT_QUOTES, 'UTF-8')) . "</p>";
		}
		echo "<p>Please install the missing PHP requirements or restore the referenced configuration file, then reload this page.</p>";
		echo "</div>";
		exit;
	}
}

/**
 * Collect a non-fatal XML parse/validation error for a game config file.
 * Errors are stored in a static array and can be retrieved via
 * get_xml_errors().  Does NOT stop page execution.
 */
if (!function_exists('collect_xml_error')) {
	function collect_xml_error(string $file, string $title, string $details = ''): void
	{
		$log_message = "[GSP] $title" . (empty($details) ? '' : ' Details: ' . $details);
		error_log($log_message);

		$GLOBALS['_xml_errors'][] = array(
			'file'    => $file,
			'title'   => $title,
			'details' => $details,
		);
	}
}

if (!function_exists('get_xml_errors')) {
	function get_xml_errors(): array
	{
		return isset($GLOBALS['_xml_errors']) ? $GLOBALS['_xml_errors'] : array();
	}
}

if (!function_exists('render_missing_xml_extensions')) {
	function render_missing_xml_extensions($missing_extensions)
	{
		$pretty = implode(', ', $missing_extensions);
		$details = "Missing PHP extension(s): {$pretty}\n"
				 . "Install the php-xml package and restart Apache/PHP-FPM.\n"
				 . "Debian/Ubuntu: sudo apt install php-xml\n"
				 . "RHEL/CentOS: sudo dnf install php-xml";
		render_config_error("Required PHP XML extensions are not available.", $details);
	}
}

if (!function_exists('format_libxml_errors')) {
	function format_libxml_errors()
	{
		$errors = libxml_get_errors();
		if (empty($errors)) {
			return "No additional libxml details are available.";
		}
		$messages = array();
		foreach ((array)$errors as $error) {
			$messages[] = trim($error->message) . " (Line {$error->line}, Column {$error->column})";
		}
		libxml_clear_errors();
		return implode("\n", $messages);
	}
}

if (!function_exists('ensure_xml_support')) {
	function ensure_xml_support()
	{
		static $checked = false;
		if ($checked) {
			return;
		}

		$missing = array();
		if (!extension_loaded('libxml')) {
			$missing[] = 'libxml';
		}
		if (!class_exists('DOMDocument')) {
			$missing[] = 'dom';
		}
		if (!function_exists('simplexml_load_file')) {
			$missing[] = 'simplexml';
		}

		if (!empty($missing)) {
			render_missing_xml_extensions($missing);
		}

		$checked = true;
	}
}

/// \return FALSE in case of failure in parsing.
/// \return array containing the elements on success.
/* OS blocks: a game file may hold <os><windows> and/or <os><linux> blocks. The chosen OS's
 * values are copied to the top level so callers that read top-level tags keep working. */
function config_os_names(DOMDocument $dom)
{
	$names = array();
	foreach ($dom->documentElement->childNodes as $c) {
		if ($c->nodeType === XML_ELEMENT_NODE && $c->nodeName === 'os') {
			foreach ($c->childNodes as $p) {
				if ($p->nodeType === XML_ELEMENT_NODE) {
					$names[] = $p->nodeName;
				}
			}
		}
	}
	return $names;
}

function resolve_config_os(DOMDocument $dom, $os)
{
	$names = config_os_names($dom);
	if ($os !== null) {
		$os = strtolower(trim((string)$os));
		if (strpos($os, 'win') === 0) $os = 'windows';
		elseif (strpos($os, 'lin') === 0) $os = 'linux';
		return in_array($os, $names, true) ? $os : null;
	}
	if (count($names) === 1) {
		return $names[0];
	}
	return in_array('linux', $names, true) ? 'linux' : null;
}

/* Copies the chosen OS block over the root: every child replaces the root tag of the same name, and
 * exe becomes server_exec_name. This is how a platform's own installer, rsync_source, rsync_protect,
 * mods and scripts replace the root ones; tags the platform does not set keep the root value. */
function apply_os_block(DOMDocument $dom, $os)
{
	if ($os === null) {
		return;
	}
	$root = $dom->documentElement;
	$osEl = null;
	foreach ($root->childNodes as $c) {
		if ($c->nodeType === XML_ELEMENT_NODE && $c->nodeName === 'os') {
			$osEl = $c;
		}
	}
	if ($osEl === null) {
		return;
	}
	$plat = null;
	foreach ($osEl->childNodes as $p) {
		if ($p->nodeType === XML_ELEMENT_NODE && $p->nodeName === $os) {
			$plat = $p;
		}
	}
	if ($plat === null) {
		return;
	}
	foreach (iterator_to_array($plat->childNodes) as $child) {
		if ($child->nodeType !== XML_ELEMENT_NODE) {
			continue;
		}
		$target = ($child->nodeName === 'exe') ? 'server_exec_name' : $child->nodeName;
		foreach (iterator_to_array($root->childNodes) as $existing) {
			if ($existing->nodeType === XML_ELEMENT_NODE && $existing->nodeName === $target) {
				$root->removeChild($existing);
			}
		}
		if ($child->nodeName === 'exe') {
			$el = $dom->createElement('server_exec_name');
			$el->appendChild($dom->createTextNode(trim($child->textContent)));
			$root->appendChild($el);
		} else {
			$root->appendChild($dom->importNode($child, true));
		}
	}
}

/**
 * Problems with the shared + OS override layout that the schema cannot express (empty when fine):
 * a tag is either shared (top level) or set in OS sections, never both; and after the merge every
 * OS the game supports must have its mods. A tag set in only one OS section is allowed: the other
 * OS simply does not use it (a Linux-only post_install, for example).
 */
function config_os_layout_problems(DOMDocument $dom): array
{
	$root = $dom->documentElement;
	$shared = array();
	$os = null;
	foreach ($root->childNodes as $c) {
		if ($c->nodeType !== XML_ELEMENT_NODE) {
			continue;
		}
		if ($c->nodeName === 'os') {
			$os = $c;
		} else {
			$shared[$c->nodeName] = true;
		}
	}
	$problems = array();
	foreach ($os ? $os->childNodes : array() as $platform) {
		if ($platform->nodeType !== XML_ELEMENT_NODE) {
			continue;
		}
		$name = ucfirst($platform->nodeName);
		$has = array();
		foreach ($platform->childNodes as $c) {
			if ($c->nodeType === XML_ELEMENT_NODE) {
				$has[$c->nodeName] = true;
			}
		}
		foreach (array_keys($has) as $tag) {
			if ($tag !== 'exe' && isset($shared[$tag])) {
				$problems[] = "<$tag> is set for all OS and again for $name. Keep one: the shared value, or a value in each OS section (Override per OS / Use one shared value).";
			}
		}
		if (!isset($shared['mods']) && !isset($has['mods'])) {
			$problems[] = "$name has no <mods>. Set the mods once for all OS, or in each OS section.";
		}
	}
	return $problems;
}

/**
 * A game XML as one OS sees it (its OS section merged over the shared settings; the <os> element
 * stays), without the schema check. For readers that only look things up, such as the billing
 * reference and the gamedig status script. $os null means the game's default OS. False when the
 * file cannot be read.
 */
function game_xml_merged_view(string $path, $os = null)
{
	$dom = new DOMDocument();
	$previous = libxml_use_internal_errors(true);
	$loaded = is_readable($path) && $dom->load($path, LIBXML_NONET) && $dom->doctype === null;
	libxml_use_internal_errors($previous);
	if (!$loaded) {
		return false;
	}
	apply_os_block($dom, resolve_config_os($dom, $os));
	return simplexml_import_dom($dom);
}

/* OS of the agent a game is installed on. Returns 'unknown' when it cannot be determined, so the
 * read fails visibly instead of loading the wrong block. */
function os_for_install_row($row)
{
	global $db;
	if (is_array($row) && !empty($row['server_os'])) {
		return $row['server_os'];
	}
	$homeId = is_array($row) && isset($row['home_id']) ? (int)$row['home_id'] : 0;
	if ($homeId > 0 && isset($db) && $db) {
		$rows = $db->resultQuery("SELECT rs.server_os FROM DB_PREFIXserver_homes sh INNER JOIN DB_PREFIXremote_servers rs ON rs.remote_server_id = sh.remote_server_id WHERE sh.home_id = {$homeId} LIMIT 1");
		if (!empty($rows[0]['server_os'])) {
			return $rows[0]['server_os'];
		}
	}
	return 'unknown';
}
function read_server_config( $filename, $os = null )
{
	ensure_xml_support();

    $archived = null;
    if (!is_readable($filename)) {
        require_once __DIR__ . '/configuration_sync.php';
        $archived = configuration_archived_xml(basename($filename));
        if ($archived === null) {
            collect_xml_error($filename, 'Game configuration file is missing or unreadable.', 'Restore the XML or review Game Configurations.');
            return false;
        }
    }

	$previous_error_state = libxml_use_internal_errors(true);
	$dom = new DOMDocument();
	if (($archived === null ? $dom->load($filename, LIBXML_NONET) : $dom->loadXML($archived, LIBXML_NONET)) === FALSE || $dom->doctype !== null)
	{
		collect_xml_error(
			$filename,
			"Unable to load XML configuration.",
			"File: {$filename}\n".format_libxml_errors()
		);
		libxml_use_internal_errors($previous_error_state);
		return FALSE;
	}

	if ( $dom->schemaValidate(XML_SCHEMA) !== TRUE )
	{
		collect_xml_error(
			$filename,
			"XML configuration failed schema validation.",
			"File: {$filename}\nSchema: ".XML_SCHEMA."\n".format_libxml_errors()
		);
		libxml_use_internal_errors($previous_error_state);
		return FALSE;
	}

	$resolvedOs = resolve_config_os($dom, $os);
	if ($os !== null && (!preg_match('/^(win|lin)/i', trim((string)$os)) || ($resolvedOs === null && config_os_names($dom)))) {
		collect_xml_error($filename, 'Configuration does not support the requested operating system.', (string)$os);
		libxml_use_internal_errors($previous_error_state);
		return false;
	}
	apply_os_block($dom, $resolvedOs);
	$xml = simplexml_import_dom($dom);
	if($xml === false){
		collect_xml_error(
			$filename,
			"Failed to parse XML configuration.",
			"File: {$filename}\n".format_libxml_errors()
		);
		libxml_use_internal_errors($previous_error_state);
		return FALSE;
	}

	$xml->addChild('home_cfg_file',basename($filename));
	libxml_use_internal_errors($previous_error_state);
	return $xml;
}

/** All mod identities needed by any supported OS. Default-platform names take precedence for shared keys. */
function config_import_mods(DOMDocument $dom): array
{
    $platforms = config_os_names($dom);
    $default = resolve_config_os($dom, null);
    $platforms = array_values(array_unique(array_merge(array($default), $platforms)));
    $mods = array();
    foreach ($platforms as $platform) {
        $variant = clone $dom;
        apply_os_block($variant, $platform);
        $xml = simplexml_import_dom($variant);
        $seen = array();
        foreach ($xml->mods->mod as $mod) {
            $key = (string)$mod['key']; // An empty legacy key is valid and must keep its existing identity.
            if (isset($seen[$key])) throw new RuntimeException('Duplicate mod key in ' . ($platform ?? 'generic') . ': ' . $key);
            $seen[$key] = true;
            if (!isset($mods[$key])) $mods[$key] = $mod;
        }
    }
    return $mods;
}

/** Database import view only. Runtime reads continue to receive just their selected OS's settings. */
function read_server_config_for_import(string $filename)
{
    $config = read_server_config($filename);
    if ($config === false) return false;
    $dom = new DOMDocument();
    if (!$dom->load($filename, LIBXML_NONET) || $dom->doctype !== null) return false;
    $mods = config_import_mods($dom);
    $root = dom_import_simplexml($config);
    $document = $root->ownerDocument;
    foreach (iterator_to_array($root->childNodes) as $child) {
        if ($child->nodeType === XML_ELEMENT_NODE && $child->nodeName === 'mods') $root->removeChild($child);
    }
    $list = $document->createElement('mods');
    foreach ($mods as $mod) $list->appendChild($document->importNode(dom_import_simplexml($mod), true));
    $root->appendChild($list);
    return simplexml_import_dom($root);
}

/** Filter imported mod rows using the actual runtime XML selected for an agent. */
function config_mod_rows_for_runtime(array $rows, $config): array
{
    if ($config === false) return array();
    $keys = array();
    foreach ($config->mods->mod as $mod) $keys[(string)$mod['key']] = true;
    return array_values(array_filter($rows, function ($row) use ($keys) { return isset($keys[(string)$row['mod_key']]); }));
}

function xml_get_mod( $server_xml, $mod_key )
{
    foreach ( $server_xml->mods->mod as $xml_mod_tmp )
    {
        if ($xml_mod_tmp['key'] == $mod_key)
        {
            return $xml_mod_tmp;
        }
    }
    return FALSE;
}

?>

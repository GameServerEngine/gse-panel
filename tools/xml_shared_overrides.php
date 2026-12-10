<?php
/*
 * Rewrites game XMLs to the "shared settings + OS overrides" layout (docs/features/mods-and-launch-profiles.md, part 3):
 *   - a tag whose value is the same for every OS the game supports goes in the shared part (once);
 *   - a tag that differs goes in each OS section that uses it, and not in the shared part;
 *   - exe stays in each OS section; a game with one OS keeps everything but exe shared.
 * Each file is merged per OS before and after (the same merge the panel uses) and must come out the
 * same; a file that would change, or that fails the schema afterwards, is not written.
 * Usage: php tools/xml_shared_overrides.php [--write] [file ...]   (default: every server_configs file)
 */
chdir(dirname(__DIR__));
require_once 'modules/config_games/server_config_parser.php';
require_once 'modules/config_games/schema_model.php';

$write = in_array('--write', $argv, true);
$files = array_values(array_filter(array_slice($argv, 1), function ($a) { return $a !== '--write'; }));
if (!$files) {
	$files = array_merge(glob('modules/config_games/server_configs/*.xml'), glob('modules/config_games/server_configs/*.xml.inactive'));
}

/** The merged settings for one OS (or the shared part when $os is ''), as name => normalized XML. */
function xso_view(DOMDocument $dom, $os)
{
	$copy = clone $dom;
	if ($os !== '') {
		apply_os_block($copy, $os);
	}
	$out = array();
	foreach ($copy->documentElement->childNodes as $c) {
		if ($c->nodeType === XML_ELEMENT_NODE && $c->nodeName !== 'os') {
			$out[$c->nodeName] = xso_norm($copy->saveXML($c));
		}
	}
	ksort($out);
	return $out;
}
function xso_norm($xml)
{
	$xml = preg_replace('/<!--.*?-->/s', '', $xml);
	return trim(preg_replace('/>\s+</', '><', $xml));
}
function xso_child(DOMElement $parent, $name)
{
	foreach ($parent->childNodes as $c) {
		if ($c->nodeType === XML_ELEMENT_NODE && $c->nodeName === $name) {
			return $c;
		}
	}
	return null;
}

$stats = array('files' => 0, 'changed' => 0, 'written' => 0, 'refused' => 0, 'one_os_only' => array());
foreach ($files as $file) {
	$stats['files']++;
	$dom = new DOMDocument();
	$dom->preserveWhiteSpace = false;
	if (!@$dom->load($file, LIBXML_NONET)) {
		echo "SKIP $file: not well-formed\n";
		$stats['refused']++;
		continue;
	}
	$root = $dom->documentElement;
	$osEl = xso_child($root, 'os');
	$platforms = array();
	foreach ($osEl ? $osEl->childNodes : array() as $p) {
		if ($p->nodeType === XML_ELEMENT_NODE) {
			$platforms[$p->nodeName] = $p;
		}
	}
	// How every OS sees the file now (a file without an OS section is read as it is).
	$before = array();
	foreach (array_keys($platforms) as $os) {
		$before[$os] = xso_view($dom, $os);
	}
	// Old files name the executable once at the top (server_exec_name) and may have no OS section:
	// the executable belongs in each OS section, and a file without one becomes a Linux game.
	$legacyExe = xso_child($root, 'server_exec_name');
	if ($legacyExe) {
		if (!$platforms) {
			$before['linux'] = xso_view($dom, '');
			$osEl = $osEl ?: $root->appendChild($dom->createElement('os'));
			$platforms['linux'] = $osEl->appendChild($dom->createElement('linux'));
		}
		foreach ($platforms as $p) {
			if (!xso_child($p, 'exe')) {
				$p->insertBefore($dom->createElement('exe', htmlspecialchars(trim($legacyExe->textContent))), $p->firstChild);
			}
		}
		$root->removeChild($legacyExe);
	}

	// every setting name used anywhere (shared or in an OS section), except the fixed ones
	$names = array();
	foreach ($root->childNodes as $c) {
		if ($c->nodeType === XML_ELEMENT_NODE && !in_array($c->nodeName, array('game_key', 'game_name', 'os'), true)) {
			$names[$c->nodeName] = true;
		}
	}
	foreach ($platforms as $p) {
		foreach ($p->childNodes as $c) {
			if ($c->nodeType === XML_ELEMENT_NODE && $c->nodeName !== 'exe') {
				$names[$c->nodeName] = true;
			}
		}
	}
	foreach (array_keys($names) as $name) {
		$shared = xso_child($root, $name);
		$effective = array();   // os => element that applies for that OS (its own, else the shared one)
		foreach ($platforms as $os => $p) {
			$own = xso_child($p, $name);
			$effective[$os] = $own ?: $shared;
		}
		$present = array_filter($effective);
		$values = array_unique(array_map(function ($e) use ($dom) { return xso_norm($dom->saveXML($e)); }, $present));
		$same_everywhere = count($present) === count($platforms) && count($values) === 1;
		if ($same_everywhere || !$platforms) {
			// shared: one copy at the top, none in the OS sections
			// the value that applies (an OS section's own value wins over the old shared one)
			$keep = $present ? reset($present) : $shared;
			$keep = $keep ? $keep->cloneNode(true) : null;
			if ($shared) { $root->removeChild($shared); }
			foreach ($platforms as $p) {
				if ($own = xso_child($p, $name)) { $p->removeChild($own); }
			}
			if ($keep) { $root->insertBefore($keep, $osEl); }
		} else {
			// differs: in each OS section that uses it, never shared
			foreach ($platforms as $os => $p) {
				if ($effective[$os] && !xso_child($p, $name)) {
					$p->appendChild($effective[$os]->cloneNode(true));
				}
			}
			if ($shared) { $root->removeChild($shared); }
			if (count($present) < count($platforms)) {
				$stats['one_os_only'][$name][] = basename($file) . ' (' . implode(',', array_keys($present)) . ')';
			}
		}
	}
	config_games_normalize_order($dom);

	$problems = array();
	foreach (array_keys($platforms) as $os) {
		$after = xso_view($dom, $os);
		if ($after !== $before[$os]) {
			$diff = array_keys(array_diff_assoc($after, $before[$os]) + array_diff_assoc($before[$os], $after));
			$problems[] = "$os differs: " . implode(', ', $diff);
		}
	}
	$dom->formatOutput = true;
	$text = $dom->saveXML();
	$check = new DOMDocument();
	$check->loadXML($text, LIBXML_NONET);
	libxml_use_internal_errors(true);
	if (!$check->schemaValidate(XML_SCHEMA)) {
		$problems[] = 'schema: ' . trim(libxml_get_errors() ? libxml_get_errors()[0]->message : '?');
	}
	libxml_clear_errors();
	if ($problems) {
		echo 'REFUSED ' . basename($file) . ': ' . implode('; ', $problems) . "\n";
		$stats['refused']++;
		continue;
	}
	if ($text !== file_get_contents($file)) {
		$stats['changed']++;
		if ($write) {
			file_put_contents($file, $text);
			$stats['written']++;
		}
	}
}
foreach ($stats['one_os_only'] as $name => $list) {
	echo "only one OS sets <$name>: " . count($list) . ' file(s), e.g. ' . implode(' ', array_slice($list, 0, 4)) . "\n";
}
unset($stats['one_os_only']);
echo json_encode($stats) . "\n";

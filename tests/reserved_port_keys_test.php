<?php
// Tests that <reserve_ports> ids work as replace_texts keys (reserved_port_values) and that the
// 7 Days to Die XML keeps every port it opens inside the server's 100-port block.
require_once __DIR__ . '/../includes/game_query_port.php';
require_once __DIR__ . '/../modules/config_games/server_config_parser.php';
$failures = 0;
function rpk_check($ok, $name) { global $failures; echo ($ok ? 'ok' : 'FAIL') . " - $name\n"; if (!$ok) $failures++; }

$xml = simplexml_load_string('<s><reserve_ports><port type="add" id="TELNETPORT">16</port><port type="subtract" id="LOW">3</port><port type="add" id="">9</port></reserve_ports></s>');
$v = reserved_port_values($xml, '2100');
rpk_check($v === array('TELNETPORT' => 2116, 'LOW' => 2097), 'reserved ports are game port plus or minus the offset, a string game port works, an empty id is skipped');
rpk_check(reserved_port_values(simplexml_load_string('<s/>'), 2000) === array(), 'a game without <reserve_ports> gives no extra keys');

$x = simplexml_load_file(__DIR__ . '/../modules/config_games/server_configs/7daystodie.xml');
$fixture = <<<'CFG'
<?xml version="1.0"?>
<ServerSettings>
	<property name="ServerPort"	value="26900"/>
	<property name="WebDashboardPort"	value="8080"/>
	<property name="TelnetPort"	value="8081"/>
	<!-- <property name="UserDataFolder"	value="absolute_path"/> -->
</ServerSettings>
CFG;
foreach (array('windows', 'linux') as $os) {
	// The ports and text rules may be shared or set per OS: read the file as this OS sees it.
	$section = game_xml_merged_view(__DIR__ . '/../modules/config_games/server_configs/7daystodie.xml', $os);
	$ports = reserved_port_values($section, 2000);
	$offsets = array();
	foreach ($ports as $id => $p) { $offsets[$id] = $p - 2000; }
	rpk_check(isset($ports['TELNETPORT'], $ports['WEB_ADMIN_PORT']), "7DTD $os reserves a telnet and a web dashboard port");
	rpk_check(count(array_filter($offsets, function ($o) { return $o >= 1 && $o <= 99; })) === count($offsets), "7DTD $os reserved ports lie inside the 100-port block");
	$fields = array();
	if (isset($section->custom_fields)) { foreach ($section->custom_fields->field as $f) { $fields[] = (string)$f['key']; } }
	rpk_check(!in_array('Telnet Port', $fields, true) && !in_array('Control Panel Port', $fields, true), "7DTD $os has no port field that could override the reserved ports");

	$content = $fixture;
	foreach ($section->replace_texts->text as $t) {
		$key = (string)$t['key'];
		if (!isset($ports[$key])) { continue; }
		$default = (string)$t->default; $var = (string)$t->var;
		$content = preg_replace('/(' . $default . '.*name="' . $var . '".*value=)(".*")/m', '${1}"' . $ports[$key] . '"', $content, 1);
	}
	$again = $content;
	foreach ($section->replace_texts->text as $t) {
		$key = (string)$t['key'];
		if (!isset($ports[$key])) { continue; }
		$again = preg_replace('/(' . (string)$t->default . '.*name="' . (string)$t->var . '".*value=)(".*")/m', '${1}"' . $ports[$key] . '"', $again, 1);
	}
	rpk_check(strpos($content, 'name="TelnetPort"	value="2016"') !== false, "7DTD $os writes TelnetPort = game port + 16");
	rpk_check(strpos($content, 'name="WebDashboardPort"	value="2010"') !== false, "7DTD $os writes WebDashboardPort = game port + 10");
	rpk_check(strpos($content, 'name="ServerPort"	value="26900"') !== false, "7DTD $os rules leave ServerPort to the port key");
	rpk_check($content === $again, "7DTD $os port rules give the same file when run again");
	$dom = new DOMDocument();
	rpk_check($dom->loadXML($content) !== false, "7DTD $os config is still valid XML after the port rules");
}
echo $failures ? "\n$failures FAILED\n" : "\nall reserved port key tests passed\n";
exit($failures ? 1 : 0);

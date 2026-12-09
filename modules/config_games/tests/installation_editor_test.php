<?php
// The XML editor and tag documentation know the installation tags: order, validation, nothing lost.
// No database; the section check uses a stand-in that only names a file.
chdir(dirname(__DIR__, 3));
require_once 'modules/config_games/config_servers.php';

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }
function temp_xml($body)
{
	$file = tempnam(sys_get_temp_dir(), 'gsed_') . '.xml';
	file_put_contents($file, $body);
	return $file;
}
$fixtures = dirname(__DIR__, 3) . '/tests/fixtures/installation/';
$base = 'rsync://files.vpn.isaserver.net/repository/games/';

// The editor's order list follows the schema sequence.
$xsdDoc = new DOMDocument();
$xsdDoc->load(XML_SCHEMA);
$xsd = new DOMXPath($xsdDoc);
$xsd->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');
$sequence = array();
foreach ($xsd->query("//xs:complexType[@name='server_config_type']/xs:sequence/xs:element") as $el) {
	$sequence[] = $el->getAttribute('name');
}
$editor = array_keys(config_games_schema_order());
check('editor order list lists only schema elements', array_diff($editor, $sequence) === array());
check('editor order list keeps the schema order', array_values(array_intersect($sequence, $editor)) === $editor);
check('editor knows both rsync tags as optional', config_games_schema_order()['rsync_source'] === false && config_games_schema_order()['rsync_protect'] === false);
check('rsync tags sit right after installer', array_slice($editor, array_search('installer', $editor), 3) === array('installer', 'rsync_source', 'rsync_protect'));
check('the os block is a known optional section', config_games_schema_order()['os'] === false);
check('both rsync tags are in the schema at root and platform level', count($xsd->query("//xs:complexType[@name='server_config_type' or @name='os_platform_type']/*/xs:element[@name='rsync_source' or @name='rsync_protect']")) === 4);

// Tag documentation.
$docs = config_games_tag_descriptions();
foreach (array('installer', 'installer_name', 'installer_login', 'rsync_source', 'rsync_protect', 'pre_install', 'post_install', 'lock_files') as $tag) {
	check("tag documented: $tag", !empty($docs[$tag]['desc']));
}
check('installer documents rsync', isset($docs['installer']['options']['rsync']) && isset($docs['installer']['options']['steamcmd']));

// Validation of whole files.
check('fixture with root and platform rsync tags validates', config_games_validate_xml_file($fixtures . 'dual_rsync.xml') === array());
check('fixture with a platform installer override validates', config_games_validate_xml_file($fixtures . 'dual_mixed.xml') === array());
check('steam fixture with an unused garbage rsync_source validates', config_games_validate_xml_file($fixtures . 'linux_only_steam.xml') === array());
$text = file_get_contents($fixtures . 'dual_rsync.xml');
$bad = array(
	'wrong host' => str_replace('files.vpn.isaserver.net/repository/games/fixture_repo/linux/', 'evil.example/repository/games/fixture_repo/linux/', $text),
	'linux source in the windows block' => str_replace('fixture_repo/windows/', 'fixture_repo/linux/', $text),
	'missing source in the linux block' => preg_replace('#<rsync_source>[^<]*/linux/</rsync_source>#', '', $text),
	'bad protect path' => str_replace("server.cfg\n", "../server.cfg\n", $text),
);
foreach ($bad as $why => $body) {
	$file = temp_xml($body);
	check("editor refuses: $why", config_games_validate_xml_file($file) !== array());
	unlink($file);
}

// Adding a section places it in schema order and loses nothing.
$text = str_replace("  <installer>rsync</installer>\n", "  <installer>rsync</installer>\n  <future_unknown_tag>keep me</future_unknown_tag>\n", $text);
$dom = new DOMDocument();
$dom->preserveWhiteSpace = true;
$dom->loadXML(str_replace('<rsync_protect>', '<rsync_protect_old>', str_replace('</rsync_protect>', '</rsync_protect_old>', $text)));
$root = $dom->documentElement;
$new = $dom->createElement('rsync_protect', 'server.cfg');
config_games_insert_in_schema_order($root, $new);
$names = array();
foreach ($root->childNodes as $child) {
	if ($child instanceof DOMElement) { $names[] = $child->tagName; }
}
$pos = array_flip($names);
check('new rsync_protect goes after installer and before game_name', $pos['rsync_protect'] > $pos['installer'] && $pos['rsync_protect'] < $pos['game_name']);
check('unknown tags are kept', in_array('future_unknown_tag', $names, true) && $root->getElementsByTagName('future_unknown_tag')->item(0)->textContent === 'keep me');
check('os block with both platforms is kept', $root->getElementsByTagName('linux')->length === 1 && $root->getElementsByTagName('windows')->length === 1);
$source = $dom->createElement('rsync_source', $base . 'x/linux/');
config_games_insert_in_schema_order($root, $source);
$names = array();
foreach ($root->childNodes as $child) {
	if ($child instanceof DOMElement) { $names[] = $child->tagName; }
}
$pos = array_flip($names);
check('rsync_source lands after installer and before rsync_protect', $pos['rsync_source'] > $pos['installer'] && $pos['rsync_source'] < $pos['rsync_protect']);

// Section update through the editor entry point.
class StandInDb { public $file; function getGameCfg($id) { return array('home_cfg_file' => $this->file); } }
$db = new StandInDb();
$db->file = '../../../tests/fixtures/installation/dual_mixed.xml'; // SERVER_CONFIG_LOCATION is relative to the panel root
list($ok, $errors) = config_games_validate_section_update($db, 1, 'rsync_source', '<rsync_source>' . $base . 'fixture_mixed/linux/</rsync_source>');
check('section update with a valid source is accepted', $ok && $errors === array());
list($ok, $errors) = config_games_validate_section_update($db, 1, 'rsync_source', '<rsync_source>' . $base . 'fixture_mixed/windows/</rsync_source>');
check('section update with the wrong platform folder is refused', !$ok && $errors !== array());
list($ok, $errors) = config_games_validate_section_update($db, 1, 'rsync_protect', '<rsync_protect>/etc</rsync_protect>');
check('section update with an absolute protect path is refused', !$ok);

// Sections set inside the <os> platform blocks are in the file: the editor does not offer them as missing.
$_SESSION = array("user_id" => 1, "configuration_csrf" => "t");
$osFile = temp_xml('<game_config><game_key>t</game_key><game_name>T</game_name><server_exec_name>x</server_exec_name><os><windows><exe>a.exe</exe><configuration_files><file description="d">a.cfg</file></configuration_files></windows><linux><exe>a</exe><lock_files>a</lock_files></linux></os></game_config>');
$osSections = config_games_get_top_level_sections($osFile);
$osCard = array_values(array_filter($osSections, function ($s) { return $s['name'] === 'os'; }))[0];
check('the os section lists what each platform sets', $osCard['platforms'] === array('windows' => array('exe', 'configuration_files'), 'linux' => array('exe', 'lock_files')));
ob_start();
config_games_render_top_level_editor(1, $osFile);
$html = ob_get_clean();
check('configuration_files is never offered at root level (per-OS only)', strpos($html, "value='configuration_files'") === false && !array_key_exists('configuration_files', config_games_schema_order()));
check('a section no platform sets is still offered', strpos($html, "<option value='post_install'>") !== false);
exit($fail ? 1 : 0);

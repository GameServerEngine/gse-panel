<?php
// Schema-driven editor: tag order, templates and validation messages.
//  1. Whatever order tags are added or filled in, the saved XML is in the schema's order at every level
//     (checked with DOMDocument::schemaValidate on the result).
//  2. Templates come from the schema: skeletons, the JSON model and a hint for every tag.
//  3. Schema errors come back in plain language and point at the setting and tag they belong to.
// No database: nothing here needs more than the files in modules/config_games.
chdir(dirname(__DIR__, 3));
if (!function_exists('get_lang')) { function get_lang($key) { return $key; } }
if (!function_exists('get_lang_f')) { function get_lang_f($key, $arg) { return $key . ' ' . $arg; } }
if (!function_exists('print_failure')) { function print_failure($msg) { echo "<p class='failure'>$msg</p>"; } }
require_once 'modules/config_games/config_servers.php';

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }

function schema_valid(DOMDocument $dom) { libxml_use_internal_errors(true); $ok = $dom->schemaValidate(XML_SCHEMA); libxml_clear_errors(); return $ok; }
function load_xml_string($s) { $d = new DOMDocument(); $d->preserveWhiteSpace = true; $d->loadXML($s); return $d; }
function load_xml($file) { $d = new DOMDocument(); $d->preserveWhiteSpace = true; $d->load($file); return $d; }
function names(DOMElement $parent) { $n = array(); foreach ($parent->childNodes as $c) { if ($c instanceof DOMElement) { $n[] = $c->tagName; } } return $n; }
/** Child tag names must be a stable-ordered subsequence of the declared order. */
function in_declared_order(array $names, array $declared)
{
    $last = -1;
    foreach ($names as $name) {
        $rank = array_search($name, $declared, true);
        if ($rank === false) { continue; }
        if ($rank < $last) { return false; }
        $last = $rank;
    }
    return true;
}
/** Every tag of the document, at every level, is in the order its type declares. */
function whole_tree_ordered(DOMElement $element, string $typeName)
{
    $type = config_games_schema_type($typeName);
    if ($type === null || $type['k'] !== 'complex') { return true; }
    if (in_array($type['o'], array('sequence', 'all'), true) && !in_declared_order(names($element), array_column($type['c'], 'n'))) { return false; }
    foreach ($element->childNodes as $child) {
        if ($child instanceof DOMElement && ($entry = config_games_schema_child($typeName, $child->tagName)) && !whole_tree_ordered($child, $entry['t'])) { return false; }
    }
    return true;
}
function shuffle_children(DOMElement $parent)
{
    $kids = array();
    foreach ($parent->childNodes as $c) { if ($c instanceof DOMElement) { $kids[] = $c; } }
    foreach ($kids as $k) { $parent->removeChild($k); }
    shuffle($kids);
    foreach ($kids as $k) { $parent->appendChild($k); }
}
function shuffle_sequences(DOMElement $element, string $typeName)
{
    $type = config_games_schema_type($typeName);
    if ($type === null || $type['k'] !== 'complex') { return; }
    if (in_array($type['o'], array('sequence', 'all'), true)) { shuffle_children($element); }
    foreach ($element->childNodes as $child) {
        if ($child instanceof DOMElement && ($entry = config_games_schema_child($typeName, $child->tagName))) { shuffle_sequences($child, $entry['t']); }
    }
}

$tmp = sys_get_temp_dir() . '/cg_schema_test_' . getmypid();
mkdir($tmp);
$configs = glob('modules/config_games/server_configs/*.xml');

// ---- the model is the schema ----
check('schema order of the root is read from the schema', array_keys(config_games_schema_order())[0] === 'game_key' && array_keys(config_games_schema_order())[7] === 'game_name');
check('game_key, game_name are required; os is optional; mods and server_exec_name stay required in the editor',
    config_games_schema_order()['game_key'] && config_games_schema_order()['game_name'] && !config_games_schema_order()['os'] && config_games_schema_order()['mods'] && config_games_schema_order()['server_exec_name']);
check('platform tags come from the schema and start with exe', config_games_platform_tags()[0] === 'exe' && in_array('configuration_files', config_games_platform_tags(), true));
check('sequence, all and choice are recognised', config_games_schema_type('mod_type')['o'] === 'sequence' && config_games_schema_type('os_platform_type')['o'] === 'all' && config_games_schema_type('replace_texts_type')['o'] === 'choice');
check('limits are read: minimum 1, unbounded, enumeration, attribute', config_games_schema_child('mods_type', 'mod')['max'] === null && config_games_schema_child('mods_type', 'mod')['min'] === 1
    && config_games_schema_type('control_protocol_type')['enum'] === array('rcon', 'rcon2', 'lcon', 'armabe') && config_games_schema_type('query_port_type')['a'][0]['n'] === 'type');
check('positiveInteger is known as a type', config_games_schema_type('positiveInteger')['k'] === 'simple');

// ---- 1. order ----
mt_srand(20261209);
$checked = $moved = 0;
foreach ($configs as $file) {
    $dom = load_xml($file);
    shuffle_sequences($dom->documentElement, config_games_schema_root_type());
    $unordered = !whole_tree_ordered($dom->documentElement, config_games_schema_root_type());
    $raw = config_games_prepare_raw_xml($dom->saveXML());
    $result = new DOMDocument();
    $result->preserveWhiteSpace = true;
    $result->loadXML($raw);
    $checked++;
    if ($unordered) { $moved++; }
    if (!schema_valid($result) || !whole_tree_ordered($result->documentElement, config_games_schema_root_type())) {
        $fail++;
        echo 'FAIL shuffled ' . basename($file) . " is not ordered and valid after saving\n";
    }
}
check("$checked shipped games shuffled at every level (root, os blocks, mods, nested tags) come out ordered and schema-valid", $checked > 50 && $moved > 25);

$base = '<game_config><game_key>t</game_key><game_name>T</game_name><server_exec_name>t.sh</server_exec_name><os><linux><exe>t.sh</exe></linux></os><mods><mod key="default"><name>Default</name></mod></mods></game_config>';
$path = $tmp . '/order.xml.inactive';
file_put_contents($path, $base);
// Settings added in the opposite of schema order, game level and per OS, all in one save.
$text = array(
    'lock_files' => 'server.exe', 'map_list' => 'maps.txt', 'maps_location' => 'maps', 'cli_template' => '-p %port%', 'installer' => 'steamcmd',
    'protocol' => 'lgsl', 'os/linux/post_install' => 'echo done', 'os/linux/map_list' => 'm.txt', 'os/linux/cli_template' => '-x', 'os/linux/console_log' => 'log.txt',
);
$xml = array(
    'cli_params' => '<cli_params><cli_param id="PORT" cli_string="-port"/></cli_params>',
    'query_port' => '<query_port type="add">1</query_port>',
    'os/linux/reserve_ports' => '<reserve_ports><port type="add" id="rcon">1</port></reserve_ports>',
    'workshop_support' => '<workshop_support><install_strategy>config_only</install_strategy><enabled>1</enabled></workshop_support>',
);
list($ok, $errors) = config_games_save_settings(null, $path, $text, $xml, '', 'windows', true);
$saved = load_xml($path);
check('settings added in reverse order save as valid XML', $ok && schema_valid($saved));
check('root children follow the schema order', whole_tree_ordered($saved->documentElement, config_games_schema_root_type())
    && names($saved->documentElement) === array('game_key', 'protocol', 'installer', 'game_name', 'workshop_support', 'server_exec_name', 'os', 'query_port', 'cli_template', 'cli_params', 'maps_location', 'map_list', 'mods', 'lock_files'));
$os = $saved->getElementsByTagName('os')->item(0);
check('windows block goes before linux', names($os) === array('windows', 'linux'));
check('per-OS tags follow the schema order', names($os->getElementsByTagName('linux')->item(0)) === array('exe', 'cli_template', 'reserve_ports', 'map_list', 'console_log', 'post_install'));
check('nested tags are in schema order (workshop_support: enabled before install_strategy)', names($saved->getElementsByTagName('workshop_support')->item(0)) === array('enabled', 'install_strategy'));
$again = load_xml($path);
check('ordering a second time moves nothing', !config_games_normalize_order($again));

// Nested sequence typed in the wrong order inside a repeated row, and an element of a choice type left as the user arranged it.
$mixed = '<game_config><game_key>t</game_key><game_name>T</game_name><server_exec_name>t.sh</server_exec_name><os><linux><exe>t.sh</exe></linux></os><mods>'
    . '<mod key="a"><steam_bitness>64</steam_bitness><installer_name>740</installer_name><name>A</name></mod><mod key="b"><name>B</name></mod></mods>'
    . '<replace_texts><text key="two"><var>b</var><default>y</default></text><alltext key="g"><text key="x"><var>c</var></text></alltext><text key="one"><default>z</default><var>a</var></text></replace_texts></game_config>';
file_put_contents($path, $mixed);
list($ok, $errors) = config_games_save_raw_xml(null, $path, $mixed);
$saved = load_xml($path);
$mods = $saved->getElementsByTagName('mod');
check('raw XML with wrong order inside mod rows is saved ordered and valid', $ok && schema_valid($saved) && names($mods->item(0)) === array('name', 'installer_name', 'steam_bitness') && names($mods->item(1)) === array('name'));
check('mod rows keep their own order', $mods->item(0)->getAttribute('key') === 'a' && $mods->item(1)->getAttribute('key') === 'b');
$texts = $saved->getElementsByTagName('replace_texts')->item(0);
check('choice types keep the order the user gave', names($texts) === array('text', 'alltext', 'text') && $texts->getElementsByTagName('text')->item(0)->getAttribute('key') === 'two');
$before = file_get_contents($path);
list($ok) = config_games_save_raw_xml(null, $path, '<game_config><game_name>T</game_name></game_config>');
check('raw XML that fails the schema is never written', !$ok && file_get_contents($path) === $before);
$ordered = file_get_contents($configs[0]);
file_put_contents($path, $ordered);
list($ok) = config_games_save_raw_xml(null, $path, $ordered);
$a = load_xml($configs[0]); config_games_normalize_order($a);
check('a shipped game saved as raw XML keeps its content (tags in schema order)', $ok && load_xml($path)->C14N() === $a->C14N());

// ---- 2. templates from the schema ----
check('game_name has no skeleton (plain text)', config_games_tag_skeleton('game_name') === null);
$mods = config_games_tag_skeleton('mods');
check('mods skeleton has one mod with its required name', strpos($mods, '<mod>') !== false && strpos($mods, '<name/>') !== false && strpos($mods, 'installer_name') === false);
check('cli_params skeleton has one cli_param', strpos(config_games_tag_skeleton('os/linux/cli_params'), '<cli_param/>') !== false);
check('query_port is a container (attribute) with nothing required', trim(config_games_tag_skeleton('query_port')) === '<query_port/>');
check('replace_texts skeleton is empty (all choices optional)', trim(config_games_tag_skeleton('replace_texts')) === '<replace_texts/>');
$containers = 0;
foreach (array_merge(array_keys(config_games_schema_order()), config_games_os_only_tags()) as $tag) {
    $typeName = config_games_schema_setting_type($tag === 'configuration_files' || in_array($tag, config_games_os_only_tags(), true) ? 'os/linux/' . $tag : $tag);
    if ($typeName === null || !config_games_schema_is_container($typeName)) { continue; }
    $containers++;
    $skeleton = config_games_tag_skeleton(in_array($tag, config_games_os_only_tags(), true) ? 'os/linux/' . $tag : $tag);
    $doc = new DOMDocument();
    $doc->loadXML($base);
    $piece = load_xml_string($skeleton);
    $new = $doc->importNode($piece->documentElement, true);
    $holder = in_array($tag, config_games_os_only_tags(), true) ? $doc->getElementsByTagName('linux')->item(0) : $doc->documentElement;
    $old = config_games_child_element($holder, $tag);
    if ($old) { $holder->replaceChild($new, $old); } else { $holder->appendChild($new); }
    config_games_normalize_order($doc);
    if (!schema_valid($doc)) { $fail++; echo "FAIL skeleton of <$tag> is not valid inside a game\n"; }
}
check("every container tag ($containers) gets a schema-valid skeleton", $containers >= 12);

$model = json_decode(config_games_schema_json(), true);
check('the page JSON has the types, the root and platform types and the hints', isset($model['types']['mod_type'], $model['hints']['map_list']) && $model['root'] === 'server_config_type' && $model['platform'] === 'os_platform_type');
check('the page JSON cannot close its script tag', strpos(config_games_schema_json(), '</') === false);
$missing = array();
foreach (config_games_schema_types() as $typeName => $type) {
    if ($type['k'] !== 'complex') { continue; }
    foreach ($type['c'] as $child) {
        $hints = config_games_hints();
        if (!isset($hints[$child['n']]) && !array_filter(array_keys($hints), function ($k) use ($child) { return substr($k, -strlen('>' . $child['n'])) === '>' . $child['n']; })) { $missing[$child['n']] = true; }
    }
    foreach ($type['a'] as $attribute) {
        $hints = config_games_hints();
        $has = false;
        foreach (array_keys($hints) as $key) { if (substr($key, -strlen('@' . $attribute['n'])) === '@' . $attribute['n']) { $has = true; } }
        if (!$has) { $missing['@' . $attribute['n']] = true; }
    }
}
check('every tag and attribute the schema defines has a hint' . ($missing ? ' (missing: ' . implode(', ', array_keys($missing)) . ')' : ''), !$missing);
$noExample = array();
foreach (array('map_list', 'maps_location', 'cli_param', 'port', 'mod', 'file', 'text', 'field', 'command', 'index', 'param', 'group', 'option', 'var', 'filepath', 'install_strategy') as $tag) {
    $hint = config_games_hints()[$tag] ?? array();
    if (empty($hint['help']) || (empty($hint['example']) && empty($hint['options']))) { $noExample[] = $tag; }
}
check('main tags have a hint and an example or choices' . ($noExample ? ' (missing: ' . implode(', ', $noExample) . ')' : ''), !$noExample);
check('control_protocol choices match the schema', array_keys(config_games_tag_descriptions()['control_protocol']['options']) === config_games_schema_type('control_protocol_type')['enum']);

// ---- 3. validation in plain language ----
$bad = '<game_config><game_key>t</game_key><game_name>T</game_name><server_exec_name>t.sh</server_exec_name><os><linux><exe>t.sh</exe><cli_params><cli_param id="PORT"/><cli_param id="NOPE"/></cli_params></linux></os>'
    . '<max_user_amount>abc</max_user_amount><control_protocol>telnet</control_protocol><mods><mod key="a"><name>A</name><colour>red</colour></mod></mods><made_up>x</made_up></game_config>';
file_put_contents($path, $bad);
$dom = load_xml($path);
$problems = config_games_schema_problems($dom); // typed on one line: each tag is still told apart
$messages = array_column($problems, 'message');
check('every problem is plain language (no raw libxml text)', $problems && !preg_grep('/Element \'|\{|facet|atomic type|xs:/', $messages));
check('a bad number says what is wanted', (bool)preg_grep("/<max_user_amount> must be a whole number greater than 0 \\(it is 'abc'\\)/", $messages));
check('a bad choice lists the allowed values', (bool)preg_grep('/<control_protocol> must be one of: rcon, rcon2, lcon, armabe/', $messages));
check('an unknown tag is named', (bool)preg_grep('/<made_up>/', $messages) && (bool)preg_grep('/<colour>/', $messages));
$byNode = array();
foreach ($problems as $p) { $byNode[$p['path'] . '|' . $p['node']] = $p['message']; }
check('a problem inside a row points at the setting and the row', isset($byNode['os/linux/cli_params|cli_param[2]']) && strpos($byNode['os/linux/cli_params|cli_param[2]'], 'NOPE') !== false && !isset($byNode['os/linux/cli_params|cli_param[1]']));
check('a problem in a game level number points at its setting', isset($byNode['max_user_amount|']));
check('line numbers of a file are kept for the raw editor', (bool)array_filter(config_games_validate_xml_file($path), function ($m) { return preg_match('/\(line \d+\)$/', $m); }));
file_put_contents($path, '<game_config><game_key>t</game_key><game_name></game_name></game_config>');
$empty = array_column(config_games_schema_problems(load_xml($path), false), 'message');
check('an empty required value says it cannot be empty', (bool)preg_grep('/<game_name> cannot be empty/', $empty));
check('a missing tag is named', (bool)preg_grep('/missing the required tag <game_name>/', array_column(config_games_schema_problems(load_xml_string('<game_config><game_key>t</game_key></game_config>'), false), 'message')));
file_put_contents($path, '<game_config><game_key>t</game_key><game_name>x</game_name><oops></game_config>');
$parse = config_games_validate_xml_file($path);
check('a broken XML file says which tag is not closed', $parse && strpos($parse[0], '<oops>') !== false && strpos($parse[0], 'Opening and ending') === false);

// The live check: posted settings, nothing written, errors mapped to settings.
file_put_contents($path, $base);
$target = array('path' => $path);
$answer = config_games_ajax_validate($target, array('setting_text' => array('game_name' => 'New', 'max_user_amount' => '0'), 'setting_xml' => array('os/linux/cli_params' => '<cli_params><cli_param id="A"/><cli_param bogus="1"/></cli_params>')));
check('live check reports errors for the settings they belong to', !$answer['ok'] && count($answer['errors']) >= 2
    && in_array('max_user_amount', array_column($answer['errors'], 'path'), true) && in_array('cli_param[2]', array_column($answer['errors'], 'node'), true));
check('live check leaves the file alone', file_get_contents($path) === $base);
$answer = config_games_ajax_validate($target, array('setting_text' => array('game_name' => 'New'), 'setting_xml' => array('os/linux/cli_params' => '<cli_params><cli_param id="A"/>')));
check('live check reports XML that is not well-formed against its setting', !$answer['ok'] && $answer['errors'][0]['path'] === 'os/linux/cli_params');
$answer = config_games_ajax_validate($target, array('setting_text' => array('game_name' => 'New')));
check('live check is ok for a valid change', $answer['ok'] && $answer['errors'] === array());
$answer = config_games_ajax_validate($target, array('raw_xml_content' => '<game_config><game_key>t</game_key></game_config>'));
check('live check of raw XML explains the problem', !$answer['ok'] && (bool)preg_grep('/<game_name>/', array_column($answer['errors'], 'message')));
$answer = config_games_ajax_validate($target, array('setting_text' => array('os/linux/rsync_source' => 'http://evil.example/x/linux/', 'os/linux/installer' => 'rsync')));
check('install rules point at the rsync setting', !$answer['ok'] && in_array('os/linux/rsync_source', array_column($answer['errors'], 'path'), true));

// The endpoint refuses without a token and for non-admins.
$_SESSION = array('configuration_csrf' => 'tok', 'user_id' => 5);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array('validate_ajax' => '1', 'configuration_csrf' => 'wrong');
$db = new class { function isAdmin($id) { return $id === 1; } function getGameCfg($id) { return false; } };
ob_start(); exec_module(); $out = json_decode(ob_get_clean(), true);
check('endpoint refuses a wrong CSRF token', $out['ok'] === false && !empty($out['denied']));
$_POST = array('validate_ajax' => '1', 'configuration_csrf' => 'tok', 'config_file' => 'a.xml');
ob_start(); exec_module(); $out = json_decode(ob_get_clean(), true);
check('endpoint refuses a user who is not an administrator', $out['ok'] === false && strpos($out['denied'], 'administrators') !== false);

// ---- the shipped games ----
$invalid = 0;
foreach ($configs as $file) { if (config_games_schema_problems(load_xml($file), false)) { $invalid++; echo 'FAIL schema problems in ' . basename($file) . "\n"; } }
check('every XML in server_configs passes the schema', $invalid === 0);

foreach (glob($tmp . '/*') as $f) { unlink($f); }
rmdir($tmp);
exit($fail ? 1 : 0);

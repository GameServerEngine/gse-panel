<?php
// The game picker, request handling for live and .inactive files, and the guided editor's save path.
// No database: small stand-ins answer the few calls the page makes.
chdir(dirname(__DIR__, 3));
if (!function_exists('get_lang')) { function get_lang($key) { return $key; } }
if (!function_exists('get_lang_f')) { function get_lang_f($key, $arg) { return $key . ' ' . $arg; } }
if (!function_exists('print_failure')) { function print_failure($msg) { echo "<p class='failure'>$msg</p>"; } }
require_once 'modules/config_games/config_servers.php';
$_SESSION = array('configuration_csrf' => 't');

$fail = 0;
function check($name, $ok) { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; if (!$ok) { $fail++; } }

$dir = sys_get_temp_dir() . '/cg_editor_test_' . getmypid() . '/';
mkdir($dir);
$sample = file_get_contents('modules/config_games/server_configs/valheim.xml.inactive');
file_put_contents($dir . 'a.xml', str_replace('valheim', 'a_game', $sample));
file_put_contents($dir . 'b.xml.inactive', $sample);
file_put_contents($dir . 'orphan.xml.inactive', "<game_config><game_key>o</game_key><game_name>Orphan &amp; Co</game_name></game_config>");

class StandInDb
{
    function getGameCfg($id) { $rows = array(7 => 'a.xml', 8 => 'b.xml'); return isset($rows[$id]) ? array('home_cfg_file' => $rows[$id]) : false; }
    function getGameCfgs($conv, $inactive)
    {
        return array(
            array('home_cfg_id' => 7, 'game_name' => 'Alpha', 'home_cfg_file' => 'a.xml'),
            array('home_cfg_id' => 9, 'game_name' => 'Alpha (Win)', 'home_cfg_file' => 'a.xml'),
            array('home_cfg_id' => 8, 'game_name' => 'Beta', 'home_cfg_file' => 'b.xml'),
            array('home_cfg_id' => 10, 'game_name' => 'Gone', 'home_cfg_file' => 'gone.xml'),
        );
    }
}
$db = new StandInDb();

// Request handling: home_cfg_id keeps working, .inactive is found, bad names are refused.
$live = config_games_resolve_target($db, 7, '', $dir);
check('home_cfg_id opens a live game', $live && !$live['inactive'] && $live['path'] === $dir . 'a.xml' && $live['url'] === '?m=config_games&home_cfg_id=7');
$wip = config_games_resolve_target($db, 8, '', $dir);
check('home_cfg_id opens an .inactive game', $wip && $wip['inactive'] && $wip['path'] === $dir . 'b.xml.inactive');
$byName = config_games_resolve_target($db, 0, 'orphan.xml', $dir);
check('config_file opens a game that has no database row', $byName && $byName['inactive'] && strpos($byName['url'], 'config_file=orphan.xml') !== false);
check('config_file accepts the .inactive spelling', config_games_resolve_target($db, 0, 'orphan.xml.inactive', $dir)['file'] === 'orphan.xml');
check('unknown id, missing file and bad names give null', config_games_resolve_target($db, 99, '', $dir) === null && config_games_resolve_target($db, 10, '', $dir) === null
    && config_games_resolve_target($db, 0, '../a.xml', $dir) === null && config_games_resolve_target($db, 0, 'a.txt', $dir) === null && config_games_resolve_target($db, 0, '', $dir) === null);

// Picker list: one entry per file, inactive marked, stale rows dropped, names from the XML for orphans.
$entries = config_games_picker_entries($db, $dir);
$byFile = array();
foreach ($entries as $e) { $byFile[$e['f']] = $e; }
check('picker has one entry per file', count($entries) === 3 && isset($byFile['a.xml'], $byFile['b.xml'], $byFile['orphan.xml']));
check('picker links keep home_cfg_id URLs', $byFile['a.xml']['u'] === '?m=config_games&home_cfg_id=7' && $byFile['b.xml']['u'] === '?m=config_games&home_cfg_id=8');
check('picker marks in-progress games', $byFile['a.xml']['i'] === 0 && $byFile['b.xml']['i'] === 1 && $byFile['orphan.xml']['i'] === 1);
check('picker reads an orphan name from its file', $byFile['orphan.xml']['n'] === 'Orphan & Co' && strpos($byFile['orphan.xml']['u'], 'config_file=') !== false);
ob_start();
config_games_render_picker($entries, $live, 'Alpha');
$html = ob_get_clean();
check('picker renders one input and one JSON block', substr_count($html, "role='combobox'") === 1 && substr_count($html, 'cg-picker-data') >= 1);
check('picker JSON cannot close the script tag', strpos(substr($html, strpos($html, "id='cg-picker-data'")), '</') > 0 && strpos(json_encode($entries, JSON_HEX_TAG), '</') === false);

// The editor page for live and .inactive files.
foreach (array($live, $wip) as $t) {
    ob_start();
    config_games_render_editor_page($t);
    $page = ob_get_clean();
    $label = $t['inactive'] ? 'inactive' : 'live';
    check("editor renders for a $label game", strpos($page, 'cg-head') !== false && strpos($page, 'name=\'save_settings\'') !== false);
    check("$label game offers the matching state action", $t['inactive'] ? (strpos($page, "name='make_live'") !== false && strpos($page, "name='make_inactive'") === false)
        : (strpos($page, "name='make_inactive'") !== false && strpos($page, "name='make_live'") === false));
    check("$label game has the section tabs and Advanced raw editor", strpos($page, 'data-tab=\'linux\'') !== false && strpos($page, 'name=\'raw_xml_content\'') !== false && strpos($page, 'Add setting') !== false);
}

// Round trip: post exactly what the editor shows, for every shipped XML. The file must not change.
function posted_fields($page)
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?><body>' . $page . '</body>');
    $text = $xml = array();
    foreach ((new DOMXPath($doc))->query('//form[@id="cg-form"]//*[(self::input or self::select or self::textarea) and not(@disabled)]') as $field) {
        if (!preg_match('/^setting_(text|xml)\[(.*)\]$/', $field->getAttribute('name'), $m)) { continue; }
        if ($field->nodeName === 'select') {
            $value = '';
            foreach ($field->getElementsByTagName('option') as $option) { if ($option->hasAttribute('selected')) { $value = $option->getAttribute('value'); } }
        } elseif ($field->nodeName === 'textarea') {
            $value = preg_replace('/\A\n/', '', $field->textContent); // a browser drops the first line break
        } else {
            $value = $field->getAttribute('value');
        }
        if ($m[1] === 'text') { $text[$m[2]] = $value; } else { $xml[$m[2]] = $value; }
    }
    return array($text, $xml);
}
// libxml writes a raw > in text as &gt; when it saves, so files are compared as canonical XML.
// A save puts every tag in the schema's order, so the original is compared after the same ordering.
function canonical($file) { $d = new DOMDocument(); $d->preserveWhiteSpace = true; $d->load($file); config_games_normalize_order($d); return $d->C14N(); }
$total = $same = $skipped = 0;
$changed = array();
$files = array_merge(glob('modules/config_games/server_configs/*.xml'), glob('modules/config_games/server_configs/*.xml.inactive'));
foreach ($files as $file) {
    $copy = $dir . 'rt.xml.inactive';
    copy($file, $copy);
    if (config_games_validate_xml_file($copy)) { $skipped++; continue; }
    $total++;
    ob_start();
    config_games_render_editor_page(array('file' => 'rt.xml', 'path' => $copy, 'inactive' => true, 'home_cfg_id' => 0, 'url' => '?m=config_games&config_file=rt.xml'));
    list($text, $xml) = posted_fields(ob_get_clean());
    list($ok, $errors) = config_games_save_settings(null, $copy, $text, $xml, '', '', true);
    if ($ok && canonical($copy) === canonical($file)) { $same++; } else { $changed[] = basename($file) . ($ok ? '' : ' ' . implode('; ', $errors)); }
}
check("saving an untouched form keeps $total valid game XMLs unchanged (same XML, tags in schema order) ($skipped invalid skipped)", $same === $total);
if ($changed) { echo '  changed: ' . implode(' | ', array_slice($changed, 0, 8)) . "\n"; }

// Real edits on an .inactive copy: they are written, validated and the file stays .inactive.
$edit = $dir . 'edit.xml.inactive';
file_put_contents($edit, file_get_contents($fixtures = 'tests/fixtures/installation/dual_rsync.xml'));
list($ok, $errors) = config_games_save_settings(null, $edit, array('game_name' => 'Renamed & Fixed'), array(), '', '', true);
check('an .inactive file can be edited and saved', $ok && strpos(file_get_contents($edit), '<game_name>Renamed &amp; Fixed</game_name>') !== false && !is_file($dir . 'edit.xml'));
list($ok, $errors) = config_games_save_settings(null, $edit, array('post_install' => "echo a < b\nexit 0"), array(), '', '', true);
check('a script setting is stored as CDATA', $ok && strpos(file_get_contents($edit), "<![CDATA[echo a < b\nexit 0]]>") !== false);
// Shared settings and OS overrides: a tag is shared or set per OS, never both.
list($ok, $errors) = config_games_save_settings(null, $edit, array('os/linux/post_install' => 'echo linux'), array(), '', '', false);
check('setting a shared tag again in one OS section is refused with a plain message', !$ok && strpos(implode(' ', $errors), '<post_install> is set for all OS and again for Linux') !== false);
list($ok, $errors) = config_games_save_settings(null, $edit, array(), array(), '', '', true, 'override:post_install');
$moved = new DOMDocument(); $moved->load($edit);
$sharedLeft = false;
foreach ($moved->documentElement->childNodes as $c) { if ($c instanceof DOMElement && $c->tagName === 'post_install') { $sharedLeft = true; } }
check('Override per OS copies the shared value into every OS section and removes the shared one', $ok && !$sharedLeft && $moved->getElementsByTagName('post_install')->length === 2);
list($ok, $errors) = config_games_save_settings(null, $edit, array('os/windows/post_install' => 'echo windows'), array(), '', '', true);
check('each OS section can then hold its own value', $ok && strpos(file_get_contents($edit), 'echo windows') !== false && strpos(file_get_contents($edit), 'echo a < b') !== false);
list($ok, $errors) = config_games_save_settings(null, $edit, array(), array(), '', '', true, 'share:linux:post_install');
$moved->load($edit);
check('Use one shared value keeps that OS value once, for every OS', $ok && $moved->getElementsByTagName('post_install')->length === 1
    && $moved->getElementsByTagName('post_install')->item(0)->parentNode->tagName === 'game_config' && strpos(file_get_contents($edit), 'echo windows') === false);
check('the exe cannot be shared', !config_games_save_settings(null, $edit, array(), array(), '', '', false, 'share:linux:exe')[0]);
list($ok, $errors) = config_games_save_settings(null, $edit, array(), array('os/linux/configuration_files' => '<configuration_files><file description="Main">server.cfg</file></configuration_files>'), '', '', true);
check('a per-OS configuration_files setting is added inside the OS block', $ok && strpos(file_get_contents($edit), '<configuration_files>') !== false);
$dom = new DOMDocument(); $dom->load($edit);
check('configuration_files is not created at game level', $dom->documentElement->getElementsByTagName('configuration_files')->length === 1 && config_games_child_element($dom->documentElement, 'configuration_files') === null);
list($ok, $errors) = config_games_save_settings(null, $edit, array(), array(), 'os/linux/configuration_files', '', true);
check('a setting can be removed', $ok && strpos(file_get_contents($edit), 'configuration_files') === false);
list($ok, $errors) = config_games_save_settings(null, $edit, array(), array(), 'game_key', '', true);
check('a required setting cannot be removed', !$ok && strpos(file_get_contents($edit), '<game_key>') !== false);
$before = file_get_contents($edit);
list($ok, $errors) = config_games_save_settings(null, $edit, array('game_name' => ''), array(), '', '', true);
check('an invalid edit is refused and the file is unchanged', !$ok && file_get_contents($edit) === $before);
list($ok, $errors) = config_games_save_settings(null, $edit, array('../etc/passwd' => 'x'), array(), '', '', true);
check('a path outside the XML is refused', !$ok && file_get_contents($edit) === $before);
list($ok, $errors) = config_games_save_settings(null, $edit, array('game_name' => 'Dry run'), array(), '', '', false);
check('validate-only writes nothing', $ok && file_get_contents($edit) === $before);
list($ok, $errors) = config_games_save_raw_xml(null, $edit, str_replace('Renamed &amp; Fixed', 'Raw Saved', $before));
check('raw XML save works on an .inactive file', $ok && strpos(file_get_contents($edit), 'Raw Saved') !== false);
list($ok, $errors) = config_games_save_raw_xml(null, $edit, '<game_config><broken>');
check('raw XML that is not valid is rejected', !$ok && strpos(file_get_contents($edit), 'Raw Saved') !== false);

// Adding a platform block.
file_put_contents($edit, '<game_config><game_key>x</game_key><game_name>X</game_name><mods><mod key="default"><name>Default</name></mod></mods><os><linux><exe>x.sh</exe></linux></os></game_config>');
list($ok, $errors) = config_games_save_settings(null, $edit, array(), array(), '', 'windows', true);
$dom = new DOMDocument(); $dom->load($edit);
$names = array();
foreach ($dom->getElementsByTagName('os')->item(0)->childNodes as $c) { if ($c instanceof DOMElement) { $names[] = $c->tagName; } }
check('adding a Windows block puts it before Linux with an exe', $ok && $names === array('windows', 'linux') && $dom->getElementsByTagName('exe')->length === 2);

foreach (glob($dir . '*') as $f) { unlink($f); }
rmdir($dir);
exit($fail ? 1 : 0);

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

require_once("server_config_parser.php");
require_once dirname(__DIR__, 2) . "/includes/game_installation.php";
require_once(__DIR__ . "/xml_tag_descriptions.php");
require_once __DIR__ . "/schema_model.php";
require_once __DIR__ . "/schema_validation.php";
require_once __DIR__ . "/configuration_admin.php";
require_once __DIR__ . "/game_picker.php";
require_once __DIR__ . "/config_editor_ui.php";

function config_games_normalize_newlines($text)
{
    return preg_replace("/\\r\\n?/", "\\n", (string)$text);
}

// Tags of the game_config root (the settings every OS shares) in the order the schema declares
// them, each with whether the schema requires it. Read from the schema (schema_model.php). That
// every OS ends up with its mods is checked after the merge by config_os_layout_problems().
function config_games_schema_order(): array
{
    $order = [];
    foreach (config_games_schema_type(config_games_schema_root_type())['c'] as $child) {
        $order[$child['n']] = $child['min'] > 0;
    }
    return $order;
}

/**
 * Validate an XML file against the game config schema.
 * Returns an empty array on success, or an array of error strings on failure.
 */
function config_games_validate_xml_file(string $config_file): array
{
    if (!file_exists($config_file) || !is_readable($config_file)) {
        return ['Configuration file not found or unreadable: ' . htmlspecialchars($config_file, ENT_QUOTES, 'UTF-8')];
    }
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $dom = new DOMDocument();
    $loaded = $dom->load($config_file, LIBXML_NONET);
    $parseErrors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($loaded === false) {
        return config_games_parse_errors($parseErrors);
    }
    if ($dom->doctype !== null) {
        return ['DOCTYPE declarations are not allowed in game configurations.'];
    }
    $problems = config_games_schema_problems($dom, false);
    if ($problems) {
        return array_map(function ($problem) {
            return $problem['message'] . ($problem['line'] > 0 ? ' (line ' . $problem['line'] . ')' : '');
        }, $problems);
    }
    return array_merge(config_os_layout_problems($dom), config_games_installation_errors($dom));
}

/**
 * Checks the rsync fields the schema cannot check. rsync_protect must be valid whenever it is
 * present; an rsync installer needs a valid rsync_source for each platform the game supports.
 * Steam rules are not enforced here so older games can still be edited; the install path and
 * the creator check them.
 * Returns a list of messages, empty when fine.
 */
function config_games_installation_errors(DOMDocument $dom): array
{
    $errors = [];
    $platforms = config_os_names($dom) ?: [null];
    foreach ($platforms as $platform) {
        $variant = clone $dom;
        apply_os_block($variant, $platform);
        $xml = simplexml_import_dom($variant);
        $label = $platform === null ? 'game' : $platform;
        $problem = isset($xml->rsync_protect) ? validate_rsync_protect((string)$xml->rsync_protect) : '';
        if ($problem === '' && normalize_game_installer((string)$xml->installer, false) === 'rsync') {
            $problem = config_games_rsync_source_error((string)$xml->rsync_source, $platform);
        }
        if ($problem !== '') {
            $errors[] = $label . ': ' . $problem;
        }
    }
    return $errors;
}

/**
 * A game with no os block has no platform to compare with, so its source may point at either.
 */
function config_games_rsync_source_error(string $source, ?string $platform): string
{
    $source = trim($source);
    if ($platform !== null) {
        return validate_rsync_source($source, $platform);
    }
    $linux = validate_rsync_source($source, 'linux');
    return $linux === '' ? '' : (validate_rsync_source($source, 'windows') === '' ? '' : $linux);
}

/**
 * Script-like element names whose text content is shell/batch code.
 * These nodes should be stored as CDATA sections so that characters such as
 * '<', '>', '&', etc. survive round-trips through the XML parser unchanged.
 */
function config_games_script_node_names(): array
{
    return ['pre_install', 'post_install', 'pre_start', 'post_start', 'precmd', 'postcmd'];
}

/**
 * Auto-sanitize raw XML text: for every script-like element whose text content
 * contains a bare '<' outside an existing CDATA block, wrap that content in a
 * CDATA section so the file becomes well-formed.  Non-script elements are left
 * untouched.
 *
 * Assumptions / limitations:
 *  - Script elements are treated as leaf nodes (no child elements expected).
 *    Nested XML tags inside a script block are not supported and the regex
 *    will not handle them correctly.
 *  - The detection of an already-present CDATA section relies on the opening
 *    tag being immediately followed by '<![CDATA[' (with optional whitespace).
 *    If a script block mixes text and CDATA it is left unchanged.
 *
 * This is applied to raw XML submitted through the editor's "Raw XML" path
 * before the validation step, giving a best-effort fix rather than a hard
 * rejection for the most common authoring mistake.
 *
 * @param  string $xml  Raw XML string (may be malformed).
 * @return string       XML string with script content wrapped in CDATA where needed.
 */
function config_games_sanitize_xml_scripts(string $xml): string
{
    $tags = config_games_script_node_names();
    foreach ($tags as $tag) {
        $xml = preg_replace_callback(
            '/<' . preg_quote($tag, '/') . '(\s[^>]*)?>(?!\s*<!\[CDATA\[)(.*?)<\/' . preg_quote($tag, '/') . '>/si',
            function ($m) use ($tag) {
                $attrs   = $m[1];
                $content = $m[2];
                // Only wrap if the content contains a raw '<' character.  XML
                // entities such as &lt; do not contain a literal '<' so they
                // are not matched here and do not trigger CDATA wrapping.
                if (strpos($content, '<') === false) {
                    return $m[0];
                }
                return '<' . $tag . $attrs . '><![CDATA[' . $content . ']]></' . $tag . '>';
            },
            $xml
        );
    }
    return $xml;
}

function config_games_parse_section_payload($sectionName, $sectionXml)
{
    $sectionName = trim((string)$sectionName);
    if ($sectionName === '' || !preg_match('/^[A-Za-z0-9_\\-]+$/', $sectionName)) {
        return array(false, 'Invalid section name.');
    }
    $sectionXml = trim((string)$sectionXml);
    if ($sectionXml === '') {
        return array(false, 'Section XML cannot be empty.');
    }

    $tmpDom = new DOMDocument();
    $tmpDom->preserveWhiteSpace = true;
    $tmpDom->formatOutput = false;
    $wrapped = '<wrapper>' . $sectionXml . '</wrapper>';
    $prev = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $ok = $tmpDom->loadXML($wrapped, LIBXML_NONET);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) {
        // The section is wrapped in one line of its own, so only the line inside the section is meaningful.
        $msg = $errors ? config_games_plain_parse_message($errors[0]->message) : 'The XML is not well-formed.';
        return array(false, $msg);
    }

    $elements = array();
    foreach ($tmpDom->documentElement->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $elements[] = $child;
        }
    }
    if (count($elements) !== 1) {
        return array(false, 'Section XML must contain exactly one top-level element.');
    }
    if ($elements[0]->tagName !== $sectionName) {
        return array(false, 'Section XML root tag must be <' . htmlspecialchars($sectionName, ENT_QUOTES, 'UTF-8') . '>.');
    }
    return array($elements[0], '');
}

function config_games_validate_document_or_errors(DOMDocument $dom)
{
    $tmp = tempnam(sys_get_temp_dir(), 'cfg_section_');
    if ($tmp === false) {
        return array('Could not create temporary file for validation.');
    }
    $dom->save($tmp);
    $errors = config_games_validate_xml_file($tmp);
    @unlink($tmp);
    return $errors;
}

function config_games_save_dom_and_refresh_cfg($db, $configFile, DOMDocument $dom)
{
    if ($dom->save($configFile) === false) {
        return array(false, array('Failed to write configuration file.'));
    }
    $error = configuration_import_saved_file($db, $configFile);
    return $error === '' ? array(true, array()) : array(false, array($error));
}

/**
 * 'game_name' becomes array('game_name'); 'os/linux/exe' becomes array('os', 'linux', 'exe');
 * 'os/linux' is the platform block itself. Anything else returns null.
 */
function config_games_setting_parts(string $path): ?array
{
    if (!preg_match('#\A(?:os/(?:windows|linux)(?:/[A-Za-z_][A-Za-z0-9_-]*)?|(?!os\z)[A-Za-z_][A-Za-z0-9_-]*)\z#', $path)) {
        return null;
    }
    return explode('/', $path);
}

function config_games_find_setting(DOMElement $root, array $parts): ?DOMElement
{
    $node = $root;
    foreach ($parts as $name) {
        $node = config_games_child_element($node, $name);
        if ($node === null) {
            return null;
        }
    }
    return $node;
}

/**
 * Creates the setting, and the os block and platform block it needs, at the end of where it goes.
 * Where it ends up in the file is not decided here: config_games_edit_dom puts every tag in the
 * schema's order once all edits are applied. A new platform block starts with an <exe> copied from
 * the other platform (to be changed), because the schema requires one.
 */
function config_games_create_setting(DOMDocument $dom, array $parts): DOMElement
{
    $root = $dom->documentElement;
    if (count($parts) === 1) {
        return $root->appendChild($dom->createElement($parts[0])); // config_games_edit_dom puts it in schema order
    }
    $os = config_games_child_element($root, 'os');
    if ($os === null) {
        $os = $root->appendChild($dom->createElement('os'));
    }
    $platform = config_games_child_element($os, $parts[1]);
    if ($platform === null) {
        $platform = $os->appendChild($dom->createElement($parts[1]));
        $exec = null;
        foreach ($os->childNodes as $other) {
            if ($other instanceof DOMElement && $other !== $platform && ($exec = config_games_child_element($other, 'exe'))) {
                break;
            }
        }
        $platform->appendChild($dom->createElement('exe'))->appendChild($dom->createTextNode($exec ? trim($exec->textContent) : ''));
    }
    if (count($parts) === 2) {
        return $platform;
    }
    $existing = config_games_child_element($platform, $parts[2]);
    if ($existing !== null) {
        return $existing;
    }
    return $platform->appendChild($dom->createElement($parts[2]));
}

/** Plain-text setting. Script tags are stored as CDATA so < > & survive. Returns an error or ''. */
function config_games_apply_text_setting(DOMDocument $dom, string $path, string $value): string
{
    $parts = config_games_setting_parts($path);
    if ($parts === null) {
        return 'Unknown setting: ' . $path;
    }
    $value = config_games_normalize_newlines($value);
    $node = config_games_find_setting($dom->documentElement, $parts);
    if ($node === null) {
        if (trim($value) === '') {
            return ''; // an added card that was left empty
        }
        $node = config_games_create_setting($dom, $parts);
    } elseif (!config_games_is_text_node($node)) {
        return $path . ' contains tags or attributes and must be saved as XML.';
    } elseif (config_games_normalize_newlines($node->textContent) === $value) {
        return ''; // unchanged: leave the file bytes alone
    }
    while ($node->firstChild) {
        $node->removeChild($node->firstChild);
    }
    if ($value !== '') {
        $isScript = in_array($node->tagName, config_games_script_node_names(), true);
        $node->appendChild($isScript ? $dom->createCDATASection($value) : $dom->createTextNode($value));
    }
    return '';
}

/** Setting kept as XML: the posted text replaces the whole element. Returns an error or ''. */
function config_games_apply_xml_setting(DOMDocument $dom, string $path, string $xml): string
{
    $parts = config_games_setting_parts($path);
    if ($parts === null) {
        return 'Unknown setting: ' . $path;
    }
    $xml = config_games_normalize_newlines($xml);
    $node = config_games_find_setting($dom->documentElement, $parts);
    if ($node === null && trim($xml) === '') {
        return '';
    }
    if ($node !== null && config_games_normalize_newlines($dom->saveXML($node)) === trim($xml)) {
        return ''; // unchanged
    }
    list($new, $error) = config_games_parse_section_payload(end($parts), $xml);
    if ($new === false) {
        return $path . ': ' . $error;
    }
    if ($node === null) {
        $node = config_games_create_setting($dom, $parts);
    }
    $node->parentNode->replaceChild($dom->importNode($new, true), $node);
    return '';
}

/** Removes a setting. The game's required tags and a platform's <exe> stay. Returns an error or ''. */
function config_games_remove_setting(DOMDocument $dom, string $path): string
{
    $parts = config_games_setting_parts($path);
    if ($parts === null) {
        return 'Unknown setting: ' . $path;
    }
    $required = (config_games_schema_order()[$path] ?? null) === true || (count($parts) === 3 && $parts[2] === 'exe');
    if ($required) {
        return 'Required settings cannot be removed: ' . $path;
    }
    $node = config_games_find_setting($dom->documentElement, $parts);
    if ($node === null) {
        return 'Setting not found: ' . $path;
    }
    $node->parentNode->removeChild($node);
    return '';
}

/**
 * Moves a setting between the shared part and the OS sections. "override:TAG" copies the shared
 * value into every OS section (to be changed there) and removes the shared one; "share:OS:TAG"
 * makes that OS's value the shared one and removes TAG from every OS section. Returns an error or ''.
 */
function config_games_move_setting(DOMDocument $dom, string $move): string
{
    $root = $dom->documentElement;
    $os = config_games_child_element($root, 'os');
    $platforms = array();
    foreach ($os ? $os->childNodes : array() as $p) {
        if ($p instanceof DOMElement) {
            $platforms[$p->tagName] = $p;
        }
    }
    $parts = explode(':', $move);
    if ($parts[0] === 'override' && count($parts) === 2) {
        $shared = config_games_child_element($root, $parts[1]);
        if ($shared === null || in_array($parts[1], array('game_key', 'game_name', 'os'), true) || !$platforms) {
            return 'This setting cannot be set per OS: ' . $parts[1];
        }
        foreach ($platforms as $p) {
            if (config_games_child_element($p, $parts[1]) === null) {
                $p->appendChild($shared->cloneNode(true));
            }
        }
        $root->removeChild($shared);
        return '';
    }
    if ($parts[0] === 'share' && count($parts) === 3 && isset($platforms[$parts[1]]) && $parts[2] !== 'exe') {
        $value = config_games_child_element($platforms[$parts[1]], $parts[2]);
        if ($value === null) {
            return 'Setting not found: os/' . $parts[1] . '/' . $parts[2];
        }
        $value = $value->cloneNode(true);
        foreach ($platforms as $p) {
            if ($own = config_games_child_element($p, $parts[2])) {
                $p->removeChild($own);
            }
        }
        if ($old = config_games_child_element($root, $parts[2])) {
            $root->removeChild($old);
        }
        $root->insertBefore($value, $os); // config_games_edit_dom puts it in schema order
        return '';
    }
    return 'Unknown move: ' . $move;
}

/**
 * Applies what the editor form posted to the XML at $path, in memory, and puts every tag in the
 * order the schema declares, whatever order the settings were added or filled in. Returns
 * array(DOMDocument, errors); the document is null when something could not be applied.
 */
function config_games_edit_dom(string $path, array $text, array $xml, string $remove = '', string $addPlatform = '', string $move = ''): array
{
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    $dom->formatOutput = true;
    if (!is_file($path) || @$dom->load($path, LIBXML_NONET) === false) {
        return array(null, array('Could not read or parse the configuration XML.'));
    }
    $errors = array();
    try {
        if ($addPlatform !== '') {
            $parts = config_games_setting_parts('os/' . $addPlatform);
            if ($parts === null || count($parts) !== 2) {
                $errors[] = 'Unknown platform: ' . $addPlatform;
            } else {
                config_games_create_setting($dom, $parts);
            }
        }
        foreach ($text as $settingPath => $value) {
            $errors[] = config_games_apply_text_setting($dom, (string)$settingPath, (string)$value);
        }
        foreach ($xml as $settingPath => $value) {
            $errors[] = config_games_apply_xml_setting($dom, (string)$settingPath, (string)$value);
        }
        if ($remove !== '') {
            $errors[] = config_games_remove_setting($dom, $remove);
        }
        if ($move !== '') {
            $errors[] = config_games_move_setting($dom, $move);
        }
    } catch (DOMException $e) {
        $errors[] = 'Invalid tag name in the submitted settings.';
    }
    $errors = array_values(array_filter($errors));
    if (!$errors) {
        config_games_normalize_order($dom);
    }
    return array($errors ? null : $dom, $errors);
}

/**
 * Validate (and with $write also save and import) the posted editor settings. Nothing is written
 * unless the whole file passes the schema. Returns array(ok, errors).
 */
function config_games_save_settings($db, string $path, array $text, array $xml, string $remove, string $addPlatform, bool $write, string $move = ''): array
{
    list($dom, $errors) = config_games_edit_dom($path, $text, $xml, $remove, $addPlatform, $move);
    if ($dom === null) {
        return array(false, $errors);
    }
    $errors = config_games_validate_document_or_errors($dom);
    if ($errors) {
        return array(false, $errors);
    }
    if (!$write) {
        return array(true, array());
    }
    return config_games_save_dom_and_refresh_cfg($db, $path, $dom);
}

/**
 * Raw XML as it will be saved: script blocks wrapped in CDATA where needed and every tag in the
 * schema's order. Text that cannot be read as XML is returned as it is, for the schema check to refuse.
 */
function config_games_prepare_raw_xml(string $raw): string
{
    $sanitized = config_games_sanitize_xml_scripts($raw);
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    $previous = libxml_use_internal_errors(true);
    $loaded = $dom->loadXML($sanitized, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($loaded && $dom->doctype === null && config_games_normalize_order($dom)) {
        return $dom->saveXML();
    }
    return $sanitized;
}

/** Plain-language problems of raw XML text, empty when it can be saved. Nothing is written. */
function config_games_raw_xml_errors(string $raw): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'xml_');
    file_put_contents($tmp, config_games_prepare_raw_xml($raw));
    $errors = config_games_validate_xml_file($tmp);
    @unlink($tmp);
    return $errors;
}

/** Raw XML save: the schema decides, a file that fails it is never written. */
function config_games_save_raw_xml($db, string $path, string $raw): array
{
    $errors = config_games_raw_xml_errors($raw);
    if ($errors) {
        return array(false, $errors);
    }
    if (file_put_contents($path, config_games_prepare_raw_xml($raw)) === false) {
        return array(false, array('Failed to write configuration file. Check permissions.'));
    }
    $error = configuration_import_saved_file($db, $path);
    return $error === '' ? array(true, array()) : array(false, array($error));
}

function config_games_print_errors(string $title, array $errors): void
{
    echo "<div class='xml-validation-errors'><strong>&#x26A0; " . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "</strong><ul>";
    foreach ($errors as $err) {
        echo "<li>" . htmlspecialchars($err, ENT_QUOTES, 'UTF-8') . "</li>";
    }
    echo "</ul></div>";
}

/** Bulk import, reconcile, delete, retire and live/in-progress actions. */
function config_games_handle_admin_post($db): void
{
    if (isset($_POST['reconfig'])) {
        try {
            $result = configuration_import_all($db, $db->getTablePrefix(), rtrim(SERVER_CONFIG_LOCATION, '/'));
            echo '<p>Imported: ' . count($result['imported']) . '; updated: ' . count($result['updated']) . '; failed: ' . count($result['failed']) . '.</p>';
            foreach ($result['failed'] as $file => $error) {
                print_failure(configuration_escape($file . ': ' . $error));
            }
            if ($result['report'] && $result['report']['synchronized']) {
                print_success('Game configurations are synchronized. Commercial offers were preserved.');
            } else {
                print_failure('Some configurations still require attention.');
            }
        } catch (Throwable $e) {
            print_failure(configuration_escape('Configuration update failed: ' . $e->getMessage()));
        }
    }
    $actions = array(
        'reconcile_removed' => function () use ($db) {
            $error = configuration_reconcile_removed($db, (string)($_POST['removed_xml'] ?? ''), $_POST['reconcile_removed'] === 'remove');
            return array($error, 'Removed configuration safely reconciled. Existing commercial and customer records were retained.');
        },
        'delete_config_file' => function () use ($db) {
            return array(configuration_delete($db, (string)$_POST['delete_config_file']), 'Configuration deleted: XML file and database records removed.');
        },
        'make_inactive' => function () use ($db) {
            return array(configuration_deactivate($db, (string)$_POST['make_inactive']), 'Marked as work in progress: offers are off and the XML is stored as ' . configuration_escape((string)$_POST['make_inactive']) . '.inactive.');
        },
        'make_live' => function () use ($db) {
            return array(configuration_activate_inactive($db, (string)$_POST['make_live']), 'Configuration is live. Its offers stay off until you switch them on in the Billing catalog.');
        },
        'activate_retired' => function () use ($db) {
            return array(configuration_activate_retired($db, (string)$_POST['activate_retired']), 'Configuration is active again. Existing commercial and resource rules still apply.');
        },
    );
    foreach ($actions as $field => $run) {
        if (isset($_POST[$field])) {
            list($error, $done) = $run();
            if ($error !== '') print_failure(configuration_escape($error));
            else print_success($done);
        }
    }
}

/** Save / validate / remove / add-platform from the guided editor, and the raw XML save. */
function config_games_handle_editor_post($db, ?array $target): void
{
    $guided = isset($_POST['save_settings']) || isset($_POST['validate_settings']) || isset($_POST['remove_setting']) || isset($_POST['add_platform']) || isset($_POST['move_setting']);
    if (!$guided && !isset($_POST['raw_xml_content'])) {
        return;
    }
    if ($target === null) {
        print_failure('Configuration file not found.');
        return;
    }
    if (isset($_POST['raw_xml_content'])) {
        list($ok, $errors) = config_games_save_raw_xml($db, $target['path'], (string)$_POST['raw_xml_content']);
        $ok ? print_success(get_lang('configs_updated_ok')) : config_games_print_errors('XML validation failed - file was NOT saved:', $errors);
        return;
    }
    $validateOnly = isset($_POST['validate_settings']);
    list($ok, $errors) = config_games_save_settings($db, $target['path'],
        (array)($_POST['setting_text'] ?? array()), (array)($_POST['setting_xml'] ?? array()),
        (string)($_POST['remove_setting'] ?? ''), (string)($_POST['add_platform'] ?? ''), !$validateOnly, (string)($_POST['move_setting'] ?? ''));
    if (!$ok) {
        config_games_print_errors($validateOnly ? 'Validation failed:' : 'Not saved:', $errors);
    } elseif ($validateOnly) {
        print_success('The XML is valid. Nothing was saved.');
    } else {
        print_success(get_lang('configs_updated_ok'));
    }
}

/**
 * Live check from the editor page (type=cleared&data_type=json). Admin only; the CSRF token was
 * checked by exec_module. Nothing is written.
 */
function config_games_handle_validate_ajax($db, ?array $target): void
{
    if (!$db->isAdmin($_SESSION['user_id'])) {
        echo json_encode(array('ok' => false, 'denied' => 'Only administrators can check game configurations.'));
        return;
    }
    if ($target === null) {
        echo json_encode(array('ok' => false, 'denied' => 'That game configuration was not found.'));
        return;
    }
    echo json_encode(config_games_ajax_validate($target, $_POST), JSON_INVALID_UTF8_SUBSTITUTE);
}

function exec_module() {

    global $db;
    if (empty($_SESSION['configuration_csrf'])) {
        $_SESSION['configuration_csrf'] = bin2hex(random_bytes(24));
    }
    $tokenOk = hash_equals($_SESSION['configuration_csrf'], (string)($_POST['configuration_csrf'] ?? ''));
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$tokenOk) {
        if (isset($_POST['validate_ajax'])) {
            echo json_encode(array('ok' => false, 'denied' => 'Reload this page: the security token has expired.'));
        } else {
            print_failure('Invalid security token. Reload this page before saving.');
        }
        return;
    }
    $request = array_merge($_GET, $_POST);
    $homeCfgId = (int)($request['home_cfg_id'] ?? 0);
    $configFile = (string)($request['config_file'] ?? '');
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['validate_ajax'])) {
        config_games_handle_validate_ajax($db, config_games_resolve_target($db, $homeCfgId, $configFile));
        return;
    }
    // Handle writes first so the page below shows the new state (a renamed file is found again by name).
    ob_start();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        config_games_handle_admin_post($db);
        config_games_handle_editor_post($db, config_games_resolve_target($db, $homeCfgId, $configFile));
    }
    $feedback = ob_get_clean();
    $target = config_games_resolve_target($db, $homeCfgId, $configFile);

    $report = configuration_load_report($db);
    config_games_print_editor_css();
    echo '<h2>' . get_lang('game_config_setup') . '</h2>';
    configuration_render_notice($report, $db);
    $entries = config_games_picker_entries($db);
    $currentName = '';
    foreach ($entries as $entry) {
        if ($target && $entry['f'] === $target['file']) {
            $currentName = $entry['n'];
        }
    }
    echo "<div class='cg-toolbar'>";
    config_games_render_picker($entries, $target, $currentName);
    configuration_render_sync_button($report);
    echo "<form class='cg-toolbar__form' action='' method='GET'><input type='hidden' name='m' value='config_games'><button class='xml-btn' type='submit' name='xml_config_creator' value='1'>" . get_lang('create_xml_configs') . "</button></form>";
    echo "</div>";
    echo $feedback;
    if (($homeCfgId > 0 || $configFile !== '') && $target === null) {
        print_failure('That game configuration was not found.');
    }
    if ($target !== null) {
        config_games_render_editor_page($target);
    }
    if (isset($_GET['xml_config_creator'])) {
        echo "<iframe style='width:100%;height:600px;' frameBorder='0' src='home.php?m=config_games&p=xml_config_creator&type=cleared' ></iframe>";
    }
}
?>

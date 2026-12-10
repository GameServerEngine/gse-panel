<?php
/**
 * The game XML editor page: a sticky header (name, key, platforms, state, Save, validation),
 * tabs for General / Install & Update / Start & Parameters / Windows / Linux / Mods / Advanced,
 * and inside each tab one card per setting that is in the file. Settings that are not in the
 * file wait in one "Add setting" list per tab.
 *
 * Every field is posted as setting_text[PATH] (plain value) or setting_xml[PATH] (XML of the
 * element). PATH is a tag name ("game_name") or a tag inside an OS block ("os/linux/exe").
 * config_games_save_settings() in config_servers.php reads them.
 */

function config_games_tabs(): array
{
    return array(
        'general' => 'General',
        'install' => 'Install & Update',
        'start' => 'Start & Parameters',
        'windows' => 'Windows',
        'linux' => 'Linux',
        'mods' => 'Mods',
        'advanced' => 'Advanced',
    );
}

/** Which tab a game-level tag belongs to. Anything not listed is shown under General. */
function config_games_tag_tab(string $tag): string
{
    $tabs = array(
        'install' => array('installer', 'rsync_source', 'rsync_protect', 'pre_install', 'post_install'),
        'start' => array('exe_location', 'cli_template', 'cli_params', 'cli_allow_chars', 'server_params',
            'reserve_ports', 'query_port', 'maps_location', 'map_list', 'replace_texts', 'environment_variables',
            'pre_start', 'post_start', 'lock_files', 'launch_profiles', 'locked_params'),
        'mods' => array('mods'),
    );
    foreach ($tabs as $tab => $tags) {
        if (in_array($tag, $tags, true)) {
            return $tab;
        }
    }
    return 'general';
}

/** Tags that exist only inside the OS blocks, not at game level. */
function config_games_os_only_tags(): array
{
    return array_values(array_diff(config_games_platform_tags(), array_keys(config_games_schema_order())));
}

function config_games_tag_label(string $tag): string
{
    $labels = array(
        'game_key' => 'Game key', 'game_name' => 'Game name', 'exe' => 'Executable', 'launch_profiles' => 'Start options', 'locked_params' => 'Parameters only GSE sets',
        'cli_template' => 'Command line template', 'cli_params' => 'Command line parameters', 'server_params' => 'Server settings shown in the panel',
        'lgsl_query_name' => 'LGSL query name', 'gameq_query_name' => 'GameQ query name', 'rsync_source' => 'rsync source',
        'rsync_protect' => 'rsync protected files', 'pre_install' => 'Before install (script)', 'post_install' => 'After install (script)',
        'pre_start' => 'Before start (script)', 'post_start' => 'After start (script)', 'lock_files' => 'Locked files',
        'configuration_files' => 'Configuration files', 'max_user_amount' => 'Max players', 'mods' => 'Mods / game variants',
        'replace_texts' => 'Text replacements', 'workshop_support' => 'Workshop support', 'reserve_ports' => 'Reserved ports',
    );
    return $labels[$tag] ?? ucfirst(str_replace('_', ' ', $tag));
}

/** Plain text value: no nested tags and no attributes. Anything else is edited as XML. */
function config_games_is_text_node(DOMElement $node): bool
{
    if ($node->attributes->length > 0) {
        return false;
    }
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement) {
            return false;
        }
    }
    return true;
}

function config_games_child_element(DOMElement $parent, string $name): ?DOMElement
{
    foreach ($parent->childNodes as $child) {
        if ($child instanceof DOMElement && $child->tagName === $name) {
            return $child;
        }
    }
    return null;
}

/** Tags set in at least one OS section, and the OS sections that set them: tag => list of OS names. */
function config_games_per_os_tags(DOMElement $root): array
{
    $tags = array();
    $os = config_games_child_element($root, 'os');
    foreach ($os ? $os->childNodes : array() as $platform) {
        if (!$platform instanceof DOMElement) {
            continue;
        }
        foreach ($platform->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName !== 'exe') {
                $tags[$child->tagName][] = $platform->tagName;
            }
        }
    }
    return $tags;
}

/** The OS sections the game has, in file order. */
function config_games_platform_names(DOMElement $root): array
{
    $names = array();
    $os = config_games_child_element($root, 'os');
    foreach ($os ? $os->childNodes : array() as $platform) {
        if ($platform instanceof DOMElement) {
            $names[] = $platform->tagName;
        }
    }
    return $names;
}

/**
 * The settings of one tab. Each is array(path, tag, node or null, required). "set" settings are in
 * the file; "unset" ones are offered through Add setting. A platform tab with no block returns
 * null for "block". A tag lives either in the shared part or in OS sections, so a shared tab does
 * not offer tags set per OS ("per_os": tag => OS names), and an OS tab does not offer shared tags
 * (they are moved there with Override per OS).
 */
function config_games_tab_settings(DOMElement $root, string $tab): array
{
    $result = array('set' => array(), 'unset' => array(), 'block' => null, 'per_os' => array());
    $schema = config_games_schema_order();
    $perOs = config_games_per_os_tags($root);
    if ($tab === 'windows' || $tab === 'linux') {
        $os = config_games_child_element($root, 'os');
        $block = $os ? config_games_child_element($os, $tab) : null;
        $result['block'] = $block;
        $order = config_games_platform_tags();
        $present = array();
        if ($block) {
            foreach ($block->childNodes as $child) {
                if ($child instanceof DOMElement && !isset($present[$child->tagName])) {
                    $present[$child->tagName] = $child;
                }
            }
        }
        $known = array_merge($order, array_diff(array_keys($present), $order));
        foreach ($known as $tag) {
            if (!isset($present[$tag]) && config_games_child_element($root, $tag) !== null) {
                continue; // shared: Override per OS on its card moves it here
            }
            $row = array('os/' . $tab . '/' . $tag, $tag, $present[$tag] ?? null, $tag === 'exe');
            $result[isset($present[$tag]) ? 'set' : 'unset'][] = $row;
        }
        return $result;
    }
    $present = array();
    foreach ($root->childNodes as $child) {
        if ($child instanceof DOMElement && $child->tagName !== 'os' && !isset($present[$child->tagName])) {
            $present[$child->tagName] = $child;
        }
    }
    $order = array_keys($schema);
    $names = array_merge($order, array_diff(array_keys($present), $order));
    foreach ($names as $tag) {
        if ($tag === 'os' || config_games_tag_tab($tag) !== $tab) {
            continue;
        }
        if (!isset($present[$tag]) && isset($perOs[$tag])) {
            $result['per_os'][$tag] = $perOs[$tag];
            continue;
        }
        $row = array($tag, $tag, $present[$tag] ?? null, ($schema[$tag] ?? false) === true);
        $result[isset($present[$tag]) ? 'set' : 'unset'][] = $row;
    }
    return $result;
}

/** First sentence of the tag description, as the one-line help. */
function config_games_tag_help(string $tag): string
{
    return config_games_hints()[$tag]['help'] ?? 'Not documented yet. See the schema.';
}

function config_games_dom_id(string $path): string
{
    return 'cg-f-' . preg_replace('/[^A-Za-z0-9]+/', '-', $path);
}

/** The value editor of one setting: a text box, a list of allowed values, or an XML box. */
function config_games_render_field(string $path, string $tag, ?DOMElement $node, string $describedBy): string
{
    $id = config_games_dom_id($path);
    $key = htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
    $skeleton = config_games_tag_skeleton($path);
    // A tag the schema gives child tags is edited as XML, with a form built from the schema above it, even when it is empty.
    $hasChildTags = (bool)(config_games_schema_type((string)config_games_schema_setting_type($path))['c'] ?? array());
    if ($node !== null) {
        $asText = config_games_is_text_node($node) && !$hasChildTags;
    } else {
        $asText = $skeleton === null;
    }
    if (!$asText) {
        $xml = $node !== null ? $node->ownerDocument->saveXML($node) : rtrim($skeleton);
        // The browser drops the first line break of a textarea, so one is added in front.
        return "<textarea id='{$id}' name='setting_xml[{$key}]' rows='8' spellcheck='false' aria-describedby='{$describedBy}'>\n" . htmlspecialchars($xml, ENT_QUOTES, 'UTF-8') . "</textarea>";
    }
    $value = $node !== null ? $node->textContent : '';
    $options = config_games_tag_descriptions()[$tag]['options'] ?? array();
    if ($options) {
        $html = "<select id='{$id}' name='setting_text[{$key}]' aria-describedby='{$describedBy}'>";
        if ($value !== '' && !array_key_exists($value, $options)) {
            $options = array($value => $value) + $options;
        }
        foreach ($options as $optionValue => $optionLabel) {
            $selected = (string)$optionValue === $value ? ' selected' : '';
            $html .= "<option value='" . htmlspecialchars((string)$optionValue, ENT_QUOTES, 'UTF-8') . "'{$selected}>" . htmlspecialchars((string)$optionValue . ($optionLabel !== '' ? ' - ' . $optionLabel : ''), ENT_QUOTES, 'UTF-8') . "</option>";
        }
        return $html . "</select>";
    }
    $safe = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    if (in_array($tag, config_games_script_node_names(), true) || in_array($tag, array('lock_files', 'environment_variables', 'rsync_protect'), true) || strpos($value, "\n") !== false || strlen($value) > 100) {
        return "<textarea id='{$id}' name='setting_text[{$key}]' rows='6' spellcheck='false' aria-describedby='{$describedBy}'>\n{$safe}</textarea>";
    }
    return "<input id='{$id}' type='text' name='setting_text[{$key}]' value='{$safe}' aria-describedby='{$describedBy}'>";
}

/**
 * One setting card. A card for a setting that is not in the file is hidden with its fields
 * disabled until "Add setting" shows it; only then is it posted.
 */
function config_games_render_card(string $path, string $tag, ?DOMElement $node, bool $required, string $scope, array $platforms = array()): string
{
    $id = config_games_dom_id($path);
    $helpId = $id . '-help';
    $isNew = $node === null;
    $descriptions = config_games_tag_descriptions()[$tag] ?? array();
    $html = "<div class='cg-card" . ($isNew ? " cg-card--new" : "") . "' id='{$id}-card'" . ($required ? " data-required='1'" : "") . " data-label='" . htmlspecialchars(config_games_tag_label($tag), ENT_QUOTES, 'UTF-8') . "'" . ($isNew ? " hidden" : "") . ">";
    $html .= "<div class='cg-card__head'><label for='{$id}'>" . htmlspecialchars(config_games_tag_label($tag), ENT_QUOTES, 'UTF-8') . "</label>";
    $html .= "<code class='cg-card__tag'>&lt;" . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . "&gt;</code>";
    if ($required) {
        $html .= "<span class='cg-badge'>required</span>";
    }
    if ($scope !== '') {
        $html .= "<span class='cg-badge cg-badge--os'>" . htmlspecialchars(ucfirst($scope), ENT_QUOTES, 'UTF-8') . " only</span>";
    } elseif (in_array($tag, config_games_os_only_tags(), true)) {
        $html .= "<span class='cg-badge cg-badge--os'>per-OS</span>";
    }
    if (!$isNew && $scope === '' && $platforms && !in_array($tag, array('game_key', 'game_name'), true)) {
        $html .= "<button type='submit' form='cg-form' class='cg-card__move' name='move_setting' value='override:" . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8')
            . "' title='Copies this value into every OS section, where each can be changed' onclick=\"return confirm('Set this per OS? The value is copied into every OS section, where you can change it.');\">Override per OS</button>";
    }
    if (!$isNew && $scope !== '' && $tag !== 'exe') {
        $html .= "<button type='submit' form='cg-form' class='cg-card__move' name='move_setting' value='share:" . htmlspecialchars($scope . ':' . $tag, ENT_QUOTES, 'UTF-8')
            . "' title='Makes this value the one every OS uses' onclick=\"return confirm('Use this " . ucfirst($scope) . " value for every OS? The value set in the other OS sections is removed.');\">Use one shared value</button>";
    }
    if (!$required) {
        $html .= "<button type='submit' form='cg-form' class='cg-card__remove' name='remove_setting' value='" . htmlspecialchars($path, ENT_QUOTES, 'UTF-8')
            . "' onclick=\"return confirm('Remove this setting from the XML?');\">Remove</button>";
    }
    $html .= "</div><p class='cg-card__help' id='{$helpId}'>" . htmlspecialchars(config_games_tag_help($tag), ENT_QUOTES, 'UTF-8') . "</p>";
    if (!empty($descriptions['options']) && !isset($descriptions['options'][''])) {
        $html .= "<details class='cg-card__more'><summary>Allowed values</summary><ul>";
        foreach ($descriptions['options'] as $value => $label) {
            $html .= "<li><code>" . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . "</code> " . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</li>";
        }
        $html .= "</ul></details>";
    }
    if (!empty($descriptions['example'])) {
        $html .= "<p class='cg-card__example'>Example: <code>" . htmlspecialchars($descriptions['example'], ENT_QUOTES, 'UTF-8') . "</code></p>";
    }
    $field = config_games_render_field($path, $tag, $node, $helpId);
    if ($isNew) {
        $field = preg_replace('/^<(input|select|textarea)/', '<$1 disabled', $field);
    }
    return $html . "<div class='cg-card__value'>{$field}</div></div>";
}

/** "Add setting" list of one tab: pick a setting that is not in the file and its card appears. */
function config_games_render_add_setting(string $tab, array $unset): string
{
    if (!$unset) {
        return "<p class='cg-muted'>Every available setting is already in this file.</p>";
    }
    $html = "<div class='cg-add'><label for='cg-add-{$tab}'>Add setting <span class='cg-add__count'>(<span data-count>" . count($unset) . "</span> available)</span></label> ";
    $html .= "<select id='cg-add-{$tab}'><option value=''>Choose a setting</option>";
    foreach ($unset as $row) {
        $html .= "<option value='" . config_games_dom_id($row[0]) . "-card'>" . htmlspecialchars(config_games_tag_label($row[1]) . ' <' . $row[1] . '>', ENT_QUOTES, 'UTF-8') . "</option>";
    }
    return $html . "</select> <button type='button' class='xml-btn' data-add-for='cg-add-{$tab}'>Add</button></div>";
}

function config_games_render_tab(DOMElement $root, string $tab): string
{
    $labels = config_games_tabs();
    $settings = config_games_tab_settings($root, $tab);
    $scope = ($tab === 'windows' || $tab === 'linux') ? $tab : '';
    $platforms = config_games_platform_names($root);
    $html = "<section class='cg-panel' id='cg-tab-{$tab}' role='tabpanel' aria-labelledby='cg-tabbtn-{$tab}'>";
    $html .= "<h3>" . htmlspecialchars($labels[$tab], ENT_QUOTES, 'UTF-8') . "</h3>";
    if ($scope !== '') {
        $html .= "<p class='cg-muted'>Only what differs on " . ucfirst($scope) . " is set here; everything else comes from the shared settings in the other tabs. "
            . "The executable is always set here. A setting set per OS is set in each OS section that uses it, not in the shared part; "
            . "use Override per OS on a shared setting to move it here, or Use one shared value to move it back.</p>";
        if ($settings['block'] === null) {
            return $html . "<p>This game has no " . ucfirst($scope) . " block, so it is not offered on " . ucfirst($scope) . ".</p>"
                . "<button type='submit' form='cg-form' class='xml-btn' name='add_platform' value='{$scope}'>Add " . ucfirst($scope) . " block</button></section>";
        }
    } else {
        $html .= "<p class='cg-muted'>Shared settings: every OS uses these unless the setting is set per OS.</p>";
        if ($settings['per_os']) {
            $html .= "<p class='cg-muted'>Set per OS (see those tabs): ";
            $items = array();
            foreach ($settings['per_os'] as $tag => $oses) {
                $items[] = htmlspecialchars(config_games_tag_label($tag), ENT_QUOTES, 'UTF-8') . ' <code>&lt;' . htmlspecialchars($tag, ENT_QUOTES, 'UTF-8') . '&gt;</code> ('
                    . htmlspecialchars(implode(', ', array_map('ucfirst', $oses)) . (count($oses) < count($platforms) ? ' only' : ''), ENT_QUOTES, 'UTF-8') . ')';
            }
            $html .= implode('; ', $items) . "</p>";
        }
    }
    foreach ($settings['set'] as $row) {
        $html .= config_games_render_card($row[0], $row[1], $row[2], $row[3], $scope, $platforms);
    }
    if (!$settings['set']) {
        $html .= "<p class='cg-muted'>Nothing is set here yet.</p>";
    }
    foreach ($settings['unset'] as $row) {
        $html .= config_games_render_card($row[0], $row[1], null, $row[3], $scope);
    }
    return $html . config_games_render_add_setting($tab, $settings['unset']) . "</section>";
}

/** The sticky header: name, key, platform badges, state, Save and the validation result. */
function config_games_render_header(DOMElement $root, array $target, array $errors): string
{
    $esc = function ($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); };
    $name = config_games_child_element($root, 'game_name');
    $key = config_games_child_element($root, 'game_key');
    $os = config_games_child_element($root, 'os');
    $html = "<div class='cg-head'><div class='cg-head__top'><div class='cg-head__title'>";
    $html .= "<h3>" . $esc($name ? $name->textContent : $target['file']) . "</h3>";
    $html .= "<code>" . $esc($key ? $key->textContent : '') . "</code> <span class='cg-muted'>" . $esc($target['file'] . ($target['inactive'] ? '.inactive' : '')) . "</span> ";
    foreach (array('windows', 'linux') as $platform) {
        if ($os && config_games_child_element($os, $platform)) {
            $html .= "<span class='cg-badge cg-badge--os'>" . ucfirst($platform) . "</span>";
        }
    }
    $html .= $target['inactive'] ? "<span class='cg-badge cg-badge--wip'>in progress (.inactive)</span>" : "<span class='cg-badge cg-badge--live'>live</span>";
    $html .= $errors ? "<span class='cg-badge cg-badge--bad' id='cg-status'>" . count($errors) . " validation problem(s)</span>" : "<span class='cg-badge cg-badge--live' id='cg-status'>valid</span>";
    $html .= "<span class='cg-badge' id='cg-warnings' hidden></span>";
    $html .= "</div><div class='cg-head__actions'>";
    $html .= "<button type='submit' form='cg-form' class='xml-btn' name='validate_settings' value='1'>Validate</button>";
    $html .= "<button type='submit' form='cg-form' class='xml-btn xml-btn--primary' name='save_settings' value='1'>Save</button>";
    $html .= "</div></div>";
    $html .= "<details class='cg-head__errors' id='cg-errors'" . ($errors ? '' : ' hidden') . "><summary>Show validation problems</summary><ul>";
    foreach ($errors as $error) {
        $html .= "<li>" . $esc($error) . "</li>";
    }
    $html .= "</ul></details>";
    $html .= "<div class='cg-tabs' role='tablist' aria-label='Sections'>";
    foreach (config_games_tabs() as $tab => $label) {
        $count = '';
        if ($tab !== 'advanced') {
            $count = " <span class='cg-tabs__count'>" . count(config_games_tab_settings($root, $tab)['set']) . "</span>";
        }
        $html .= "<a href='#cg-tab-{$tab}' id='cg-tabbtn-{$tab}' role='tab' data-tab='{$tab}'>" . $esc($label) . $count . "<span class='cg-badge cg-badge--bad' data-tab-errors hidden></span></a>";
    }
    return $html . "</div></div>";
}

/** Small action in the header: mark the open game in progress (.inactive) or make it live. */
function config_games_render_state_action(array $target): string
{
    $file = htmlspecialchars($target['file'], ENT_QUOTES, 'UTF-8');
    if ($target['inactive']) {
        $name = 'make_live';
        $label = 'Make live';
        $note = 'Make live: the file is renamed to ' . $target['file'] . ' and imported. Offers stay off until you switch them on in the Billing catalog.';
    } else {
        $name = 'make_inactive';
        $label = 'Mark as work in progress (.inactive)';
        $note = 'Mark as work in progress: the file is renamed to ' . $target['file'] . '.inactive, its offers are switched off and it is no longer imported or sold. Blocked while a game server uses it.';
    }
    return "<form class='cg-state' method='post' action='" . htmlspecialchars($target['url'], ENT_QUOTES, 'UTF-8') . "' onsubmit=\"return confirm('" . htmlspecialchars(addslashes($note), ENT_QUOTES, 'UTF-8') . "');\">"
        . configuration_csrf_field() . "<button class='xml-btn' name='{$name}' value='{$file}'>{$label}</button></form>";
}

/** Advanced: the whole file as raw XML (with its warning), and delete. Collapsed by default. */
function config_games_render_advanced(array $target, string $raw): string
{
    $url = htmlspecialchars($target['url'], ENT_QUOTES, 'UTF-8');
    $file = htmlspecialchars($target['file'], ENT_QUOTES, 'UTF-8');
    $html = "<section class='cg-panel' id='cg-tab-advanced' role='tabpanel' aria-labelledby='cg-tabbtn-advanced'><h3>Advanced</h3>";
    $html .= "<details class='cg-raw'><summary>Raw XML editor</summary>";
    $html .= "<div class='xml-raw-warning'>&#x26A0; <strong>Warning:</strong> Saving raw XML bypasses the guided editor. The file is validated against the schema before saving; invalid XML is rejected.</div>";
    $html .= "<form action='{$url}' method='post'>" . configuration_csrf_field();
    $html .= "<input type='hidden' name='config_file' value='{$file}'>";
    $html .= "<label for='cg-raw-xml' class='cg-sr'>Raw XML</label>";
    $html .= "<textarea id='cg-raw-xml' name='raw_xml_content' spellcheck='false'>" . htmlspecialchars($raw, ENT_QUOTES, 'UTF-8') . "</textarea>";
    $html .= "<p><button type='submit' name='save_xml' value='1' class='xml-btn xml-btn--primary'>Save Raw XML</button></p></form></details>";
    $html .= "<details class='cg-raw'><summary>Delete this configuration</summary>";
    $html .= "<form method='post' action='?m=config_games' onsubmit=\"return confirm('Delete this configuration, its XML file, and its catalog and billing records? This cannot be undone.');\">" . configuration_csrf_field();
    $html .= "<p>Removes the XML file and all its database records. Blocked while any game server uses it.</p>";
    $html .= "<button class='xml-btn xml-btn--danger' name='delete_config_file' value='{$file}'>Delete this configuration</button></form></details>";
    return $html . "</section>";
}

/** The whole editor for one game file. Returns nothing when the XML cannot be read. */
function config_games_render_editor_page(array $target): void
{
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = true;
    if (!@$dom->load($target['path'], LIBXML_NONET)) {
        print_failure(get_lang_f('error_when_handling_file', $target['path']));
        echo "<p>Fix the file in the raw XML editor below.</p>";
        echo config_games_render_advanced($target, (string)file_get_contents($target['path']));
        return;
    }
    $root = $dom->documentElement;
    $errors = config_games_validate_xml_file($target['path']);
    echo "<div class='cg-editor' id='cg-editor'>";
    echo "<script type='application/json' id='cg-schema'>" . config_games_schema_json() . "</script>";
    echo config_games_render_header($root, $target, $errors);
    echo config_games_render_state_action($target);
    echo "<form id='cg-form' action='" . htmlspecialchars($target['url'], ENT_QUOTES, 'UTF-8') . "' method='post'>" . configuration_csrf_field();
    echo "<input type='hidden' name='config_file' value='" . htmlspecialchars($target['file'], ENT_QUOTES, 'UTF-8') . "'>";
    foreach (array_diff(array_keys(config_games_tabs()), array('advanced')) as $tab) {
        echo config_games_render_tab($root, $tab);
    }
    echo "</form>";
    echo config_games_render_advanced($target, (string)file_get_contents($target['path']));
    echo "</div>";
    config_games_print_editor_script();
}

function config_games_print_editor_script(): void
{
    echo <<<'JS'
<script>
(function () {
    var editor = document.getElementById('cg-editor');
    var tabs = editor.querySelectorAll('.cg-tabs a');
    var panels = editor.querySelectorAll('.cg-panel');
    function open(name) {
        if (!document.getElementById('cg-tab-' + name)) { name = 'general'; }
        Array.prototype.forEach.call(panels, function (p) { p.hidden = p.id !== 'cg-tab-' + name; });
        Array.prototype.forEach.call(tabs, function (t) {
            var on = t.getAttribute('data-tab') === name;
            t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
    }
    function fromHash() { open(window.location.hash.replace('#cg-tab-', '') || 'general'); }
    window.addEventListener('hashchange', fromHash);
    Array.prototype.forEach.call(tabs, function (t) {
        t.addEventListener('click', function (e) { e.preventDefault(); history.replaceState(null, '', '#cg-tab-' + t.getAttribute('data-tab')); fromHash(); });
    });
    fromHash();
    // Add setting: show the hidden card, turn its fields on so they are posted, take it off the list.
    Array.prototype.forEach.call(editor.querySelectorAll('[data-add-for]'), function (button) {
        button.addEventListener('click', function () {
            var select = document.getElementById(button.getAttribute('data-add-for'));
            var card = select.value ? document.getElementById(select.value) : null;
            if (!card) { return; }
            card.hidden = false;
            Array.prototype.forEach.call(card.querySelectorAll('[disabled]'), function (f) { f.disabled = false; });
            select.remove(select.selectedIndex);
            var count = select.parentNode.querySelector('[data-count]');
            count.textContent = String(select.options.length - 1);
            var field = card.querySelector('input,select,textarea');
            if (field) { field.focus(); }
            card.scrollIntoView({block: 'center'});
        });
    });
})();
</script>
JS;
    // Forms built from the schema and the checks while typing (needs the #cg-schema JSON printed with the editor).
    echo "<script src='js/modules/config_games_editor.js?v=" . (int)@filemtime(dirname(__DIR__, 2) . '/js/modules/config_games_editor.js') . "'></script>";
}

function config_games_print_editor_css(): void
{
    static $printed = false;
    if ($printed) {
        return;
    }
    $printed = true;
    echo <<<'CSS'
<style>
.cg-notice{position:relative;margin:10px 0;padding:10px 40px 10px 14px;border:1px solid #7a5a00;border-radius:6px;background:#2d2200;color:#f0c050;font-size:.93rem}
.cg-notice--bad{border-color:#8b1c1c;background:#2d0f0f;color:#ffaaaa}
.cg-notice__close{position:absolute;top:4px;right:8px;background:none;border:0;color:inherit;font-size:1.3rem;cursor:pointer}
.cg-notice table{margin-top:8px;width:100%}
.cg-toolbar{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:12px 0}
.cg-toolbar__form{margin:0}
.cg-picker{position:relative;min-width:280px;flex:1 1 320px;max-width:520px}
.cg-picker label{display:block;font-size:.85rem;margin-bottom:3px}
.cg-picker input{width:100%;padding:8px 10px;border:1px solid #3a3a3a;border-radius:4px;background:#101010;color:#f0f0f0;box-sizing:border-box}
.cg-picker__count{font-size:.8rem;color:#b0b0b0}
.cg-picker ul{position:absolute;z-index:30;left:0;right:0;margin:2px 0 0;padding:0;list-style:none;background:#181818;border:1px solid #3a3a3a;border-radius:4px;max-height:320px;overflow:auto}
.cg-picker li{padding:7px 10px;color:#f0f0f0;cursor:pointer}
.cg-picker li[aria-selected="true"],.cg-picker li:hover{background:var(--skin-primary,#1c6dd0);color:#fff}
.cg-badge{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:10px;font-size:.75rem;background:#2a2a2a;color:#ccc;vertical-align:middle}
.cg-badge[hidden]{display:none}
.cg-badge--os{background:#1c3a6d;color:#9cc4f5}
.cg-badge--wip{background:#5a4300;color:#ffd36b}
.cg-badge--live{background:#17401f;color:#8ee0a0}
.cg-badge--bad{background:#6b1f1f;color:#ffcccc}
.cg-muted{color:#b0b0b0;font-size:.88rem}
.cg-editor{margin:10px 0 24px;border:1px solid #222;border-radius:8px;background:#111;color:#f0f0f0}
.cg-head{position:sticky;top:0;z-index:20;background:#111;border-bottom:1px solid #2a2a2a;border-radius:8px 8px 0 0;padding:10px 14px 0}
.cg-head__top{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center}
.cg-head__title h3{display:inline;margin:0 8px 0 0;font-size:1.15rem}
.cg-head__actions{display:flex;gap:8px}
.cg-head__errors{margin:8px 0;color:#ffaaaa;font-size:.9rem}
.cg-head__errors ul{margin:6px 0 0 18px;padding:0}
.cg-tabs{display:flex;gap:2px;overflow-x:auto;margin-top:10px}
.cg-tabs a{padding:8px 14px;white-space:nowrap;color:#d0d0d0;text-decoration:none;border-bottom:3px solid transparent}
.cg-tabs a[aria-selected="true"]{color:#fff;border-bottom-color:var(--skin-primary,#1c6dd0)}
.cg-tabs__count{font-size:.75rem;color:#b0b0b0}
.cg-state{margin:10px 14px 0}
#cg-form{padding:0 14px}
.cg-panel{padding:6px 14px 16px}
.cg-panel h3{margin:10px 0 6px}
.cg-card{border:1px solid #333;border-radius:6px;padding:12px 14px;margin-bottom:10px;background:#181818}
.cg-card__head{display:flex;flex-wrap:wrap;align-items:center;gap:6px}
.cg-card__head label{font-weight:600;color:#f5f5f5}
.cg-card__tag{color:#8aa;font-size:.8rem}
.cg-card__move,.cg-card__remove{margin-left:auto;background:none;border:0;color:#ff9a9a;cursor:pointer;text-decoration:underline}
.cg-card__move{color:#8ab4ff}.cg-card__move+.cg-card__move,.cg-card__move+.cg-card__remove{margin-left:.8em}
.cg-card__help{margin:4px 0 8px;color:#c8c8c8;font-size:.88rem}
.cg-card__more,.cg-card__example{font-size:.85rem;color:#b0b0b0;margin:0 0 8px}
.cg-card__value input,.cg-card__value select,.cg-card__value textarea,.cg-raw textarea{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #3a3a3a;border-radius:4px;background:#101010;color:#f0f0f0;font-family:monospace;font-size:.93rem}
.cg-tpl{margin:0 0 10px}
.cg-tpl__row{margin:8px 0;padding:4px 0 4px 12px;border-left:2px solid #333}
.cg-tpl .cg-add{margin:8px 0 4px}
.cg-msg{margin:4px 0 0;font-size:.82rem;color:#b0b0b0}
.cg-msg:empty{display:none}
.cg-msg--bad{color:#ffaaaa}
.cg-msg--warn{color:#f0c050}
.cg-card__value .cg-invalid,.cg-raw .cg-invalid{border-color:#c0392b}
.cg-add{margin:14px 0;padding:10px;border:1px dashed #3a3a3a;border-radius:6px}
.cg-add select{min-width:240px;max-width:100%}
.cg-raw{margin:10px 0}
.cg-raw textarea{min-height:320px}
.cg-sr{position:absolute;left:-9999px}
.xml-btn{border:1px solid #3f3f3f;background:#222;color:#e8e8e8;padding:7px 12px;border-radius:4px;cursor:pointer;font-size:.9rem}
.xml-btn:hover{background:#2a2a2a}
.xml-btn--primary{background:var(--skin-primary,#1c6dd0);border-color:#114b99;color:#fff}
.xml-btn--danger{background:#6b1f1f;border-color:#8d2d2d;color:#ffcccc}
.xml-validation-errors{background:#2d0f0f;border:1px solid #8b1c1c;border-radius:6px;padding:12px 16px;margin:10px 0;color:#ffaaaa;font-size:.93rem}
.xml-validation-errors ul{margin:6px 0 0 16px;padding:0}
.xml-raw-warning{background:#2d2200;border:1px solid #7a5a00;border-radius:4px;padding:10px 14px;color:#f0c050;font-size:.9rem;margin:8px 0}
@media (max-width:600px){.cg-head__actions{width:100%}.cg-picker{max-width:none}.cg-add select{min-width:0;width:100%}}
</style>
CSS;
}

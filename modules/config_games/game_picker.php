<?php
/**
 * Which game XML the page edits, and the one searchable game picker in the page header.
 *
 * Every NAME.xml in server_configs is live. NAME.xml.inactive is a manual "work in progress"
 * copy: the panel does not import or sell it, but the editor can open and save it.
 */

/** Directory of the game XML files, always with a trailing slash. */
function config_games_config_dir(): string
{
    return rtrim(SERVER_CONFIG_LOCATION, '/') . '/';
}

/**
 * Find the file for a request. The game is named by its database id (home_cfg_id) or by its file
 * name (config_file); the name works for games that were never imported. Returns null when there
 * is no such game, otherwise: file (NAME.xml), path (real path, live or .inactive), inactive,
 * home_cfg_id and url (the page address that opens this game).
 */
function config_games_resolve_target($db, int $homeCfgId, string $configFile = '', ?string $dir = null): ?array
{
    $dir = $dir ?? config_games_config_dir();
    $file = $configFile;
    if ($file === '' && $homeCfgId > 0) {
        $row = $db->getGameCfg($homeCfgId);
        if ($row === false) {
            return null;
        }
        $file = (string)$row['home_cfg_file'];
    }
    $file = preg_replace('/\.inactive\z/', '', $file);
    if (!preg_match('/\A[A-Za-z0-9_.-]+\.xml\z/', $file)) {
        return null;
    }
    if (is_file($dir . $file)) {
        $inactive = false;
    } elseif (is_file($dir . $file . '.inactive')) {
        $inactive = true;
    } else {
        return null;
    }
    $url = '?m=config_games&home_cfg_id=' . $homeCfgId;
    if ($homeCfgId < 1) {
        $url = '?m=config_games&config_file=' . rawurlencode($file);
    }
    return array(
        'file' => $file,
        'path' => $dir . $file . ($inactive ? '.inactive' : ''),
        'inactive' => $inactive,
        'home_cfg_id' => $homeCfgId,
        'url' => $url,
    );
}

/** The game's name from the top of an XML file, without parsing the whole file. */
function config_games_name_from_file(string $path): string
{
    $head = (string)@file_get_contents($path, false, null, 0, 16384);
    if (preg_match('#<game_name>\s*(.*?)\s*</game_name>#s', $head, $match)) {
        return html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
    return basename($path);
}

/**
 * One entry per game file for the picker: name, file, url, inactive. Live games come from the
 * database (their ids keep old links working); .inactive files are added from the folder.
 */
function config_games_picker_entries($db, ?string $dir = null): array
{
    $dir = $dir ?? config_games_config_dir();
    $byFile = array();
    $rows = $db->getGameCfgs(true, true);
    foreach ((array)$rows as $row) {
        $file = (string)$row['home_cfg_file'];
        if (isset($byFile[$file])) {
            continue; // Windows and Linux rows of one XML share the file; the first id opens it.
        }
        $live = is_file($dir . $file);
        if (!$live && !is_file($dir . $file . '.inactive')) {
            continue;
        }
        $byFile[$file] = array('n' => (string)$row['game_name'], 'f' => $file, 'id' => (int)$row['home_cfg_id'], 'i' => $live ? 0 : 1);
    }
    foreach (glob($dir . '*.xml.inactive') ?: array() as $path) {
        $file = substr(basename($path), 0, -strlen('.inactive'));
        if (!isset($byFile[$file])) {
            $byFile[$file] = array('n' => config_games_name_from_file($path), 'f' => $file, 'id' => 0, 'i' => 1);
        }
    }
    $entries = array();
    foreach ($byFile as $entry) {
        $entry['u'] = $entry['id'] > 0 ? '?m=config_games&home_cfg_id=' . $entry['id'] : '?m=config_games&config_file=' . rawurlencode($entry['f']);
        unset($entry['id']);
        $entries[] = $entry;
    }
    usort($entries, function ($a, $b) { return strcasecmp($a['n'], $b['n']); });
    return $entries;
}

/** The type-ahead picker. The list is sent as one small JSON block and filtered in the browser. */
function config_games_render_picker(array $entries, ?array $target, string $currentName): void
{
    $json = json_encode($entries, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    $value = htmlspecialchars($target ? $currentName : '', ENT_QUOTES, 'UTF-8');
    echo "<div class='cg-picker'>";
    echo "<label for='cg-picker-input'>" . htmlspecialchars(get_lang('select_game'), ENT_QUOTES, 'UTF-8') . "</label>";
    echo "<input id='cg-picker-input' type='text' role='combobox' aria-expanded='false' aria-controls='cg-picker-list' aria-autocomplete='list' autocomplete='off' placeholder='Type a game name' value='{$value}'>";
    echo "<ul id='cg-picker-list' role='listbox' hidden></ul>";
    echo "<span class='cg-picker__count'>" . count($entries) . " games</span>";
    echo "</div>";
    echo "<script type='application/json' id='cg-picker-data'>{$json}</script>";
    echo <<<'JS'
<script>
(function () {
    var input = document.getElementById('cg-picker-input');
    var list = document.getElementById('cg-picker-list');
    var games = JSON.parse(document.getElementById('cg-picker-data').textContent);
    var shown = [];
    var active = -1;
    function close() { list.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }
    function mark() {
        Array.prototype.forEach.call(list.children, function (li, i) { li.setAttribute('aria-selected', i === active ? 'true' : 'false'); });
    }
    function show(text) {
        var words = text.toLowerCase().split(/\s+/).filter(Boolean);
        shown = games.filter(function (g) {
            var hay = (g.n + ' ' + g.f).toLowerCase();
            return words.every(function (w) { return hay.indexOf(w) !== -1; });
        }).slice(0, 12);
        list.textContent = '';
        shown.forEach(function (g) {
            var li = document.createElement('li');
            li.setAttribute('role', 'option');
            li.textContent = g.n + ' (' + g.f + ')';
            if (g.i) {
                var badge = document.createElement('span');
                badge.className = 'cg-badge cg-badge--wip';
                badge.textContent = 'in progress';
                li.appendChild(badge);
            }
            li.addEventListener('mousedown', function (e) { e.preventDefault(); window.location.href = g.u; });
            list.appendChild(li);
        });
        active = shown.length ? 0 : -1;
        list.hidden = !shown.length;
        input.setAttribute('aria-expanded', shown.length ? 'true' : 'false');
        mark();
    }
    input.addEventListener('focus', function () { input.select(); });
    input.addEventListener('input', function () { show(input.value); });
    input.addEventListener('blur', close);
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' && shown.length) { active = (active + 1) % shown.length; mark(); e.preventDefault(); }
        else if (e.key === 'ArrowUp' && shown.length) { active = (active + shown.length - 1) % shown.length; mark(); e.preventDefault(); }
        else if (e.key === 'Enter' && active >= 0) { window.location.href = shown[active].u; e.preventDefault(); }
        else if (e.key === 'Escape') { close(); }
    });
})();
</script>
JS;
}

<?php
/**
 * Pure parsing/grouping functions for game_config XML definitions
 * (modules/config_games/server_configs/*.xml). No file-system scanning or
 * writes here - see scripts/build_game_reference.php for the I/O driver,
 * and tests/GameReferenceParserTest.php for the fixtures that exercise these.
 */

require_once __DIR__ . '/../../../includes/game_installation.php';
require_once __DIR__ . '/../../config_games/server_config_parser.php';

// Platform suffixes recognized in <game_key>, longest/most specific first.
const GAME_REFERENCE_PLATFORM_SUFFIXES = ['_win32', '_win64', '_linux32', '_linux64', '_win', '_linux'];

function game_reference_add_problem(array &$problems, string $file, string $issue): void {
    $problems[] = ['source_file' => $file, 'issue' => $issue];
}

function game_reference_split_platform(string $gameKey): array {
    foreach (GAME_REFERENCE_PLATFORM_SUFFIXES as $suffix) {
        if (str_ends_with($gameKey, $suffix)) {
            $platform = ltrim($suffix, '_');
            return [substr($gameKey, 0, -strlen($suffix)), $platform];
        }
    }
    return [$gameKey, 'generic'];
}

function game_reference_text_or_null(?SimpleXMLElement $node): ?string {
    if ($node === null) {
        return null;
    }
    $value = trim((string)$node);
    return $value === '' ? null : $value;
}

function game_reference_attrs_to_array(SimpleXMLElement $node): array {
    $out = [];
    foreach ($node->attributes() as $k => $v) {
        $out[$k] = (string)$v;
    }
    return $out;
}

/**
 * The configuration files the panel can edit: for each OS of this entry (every OS the game supports
 * when the entry is generic, without repeats) its own list, or else the list shared by every OS.
 */
function game_reference_config_files(SimpleXMLElement $xml, string $platform): array {
    $os = str_starts_with($platform, 'win') ? 'windows' : (str_starts_with($platform, 'linux') ? 'linux' : null);
    $configFiles = [];
    foreach (['windows', 'linux'] as $name) {
            if (($os !== null && $os !== $name) || (isset($xml->os) && !isset($xml->os->$name))) {
            continue;
        }
        // An OS section's own list wins; otherwise the list shared by every OS applies.
        $list = isset($xml->os->$name->configuration_files) ? $xml->os->$name->configuration_files : $xml->configuration_files;
        if (!isset($list->file)) {
            continue;
        }
        foreach ($list->file as $f) {
            $path = trim((string)$f);
            $configFiles[$path] ??= [
                'path' => $path,
                'description' => (string)($f['description'] ?? ''),
            ];
        }
    }
    return array_values($configFiles);
}

function game_reference_is_portish(string $key): bool {
    return stripos($key, 'port') !== false;
}

/**
 * The value of a tag for one operating system: the platform block (<os><linux>) wins over the root.
 */
function game_reference_os_node(SimpleXMLElement $xml, string $os, string $tag): ?SimpleXMLElement {
    if (isset($xml->os->$os->$tag)) {
        return $xml->os->$os->$tag;
    }
    return isset($xml->$tag) ? $xml->$tag : null;
}

/**
 * How one platform is installed, as the customer-facing site may know it. It never carries the
 * rsync source URL (the private file server): only whether a valid source exists.
 *   method               steamcmd, rsync, legacy (install scripts), manual or unknown
 *   auto_provisionable   true only when an order can install this platform without a person
 *   manual_required      the files must be supplied separately
 *   reason               why it is not provisionable ('' when it is)
 */
function game_reference_installation_for_os(SimpleXMLElement $xml, string $os): array {
    $installer = strtolower(trim((string)game_reference_os_node($xml, $os, 'installer')));
    $hasScripts = trim((string)game_reference_os_node($xml, $os, 'pre_install')) !== ''
        || trim((string)game_reference_os_node($xml, $os, 'post_install')) !== '';
    $method = normalize_game_installer($installer, $hasScripts);
    $info = ['method' => $method === '' ? 'unknown' : $method, 'auto_provisionable' => false, 'manual_required' => $method === 'manual', 'reason' => ''];
    if ($method === 'steamcmd') {
        $info['reason'] = game_reference_steam_problem(game_reference_os_node($xml, $os, 'mods'));
    } elseif ($method === 'rsync') {
        $source = trim((string)game_reference_os_node($xml, $os, 'rsync_source'));
        // The checker's own messages name the file server, so only a general text is kept.
        $problem = validate_rsync_source($source, $os);
        if ($problem === '') {
            $problem = validate_rsync_protect((string)game_reference_os_node($xml, $os, 'rsync_protect'));
        }
        $info['reason'] = $problem === '' ? '' : 'The repository source is missing or invalid.';
    } elseif ($method === 'manual') {
        $info['reason'] = 'Game files must be supplied manually.';
    } elseif ($method === 'unknown') {
        $info['reason'] = 'Unknown installer.';
    }
    $info['auto_provisionable'] = ($method === 'steamcmd' || $method === 'rsync' || $method === 'legacy') && $info['reason'] === '';
    return $info;
}

/**
 * '' when every mod in the <mods> element has a valid Steam application ID, otherwise the problem.
 */
function game_reference_steam_problem(?SimpleXMLElement $mods): string {
    if ($mods === null || !isset($mods->mod)) {
        return 'The game has no mod with a Steam application ID.';
    }
    foreach ($mods->mod as $mod) {
        $problem = validate_steam_installation($mod);
        if ($problem !== '') {
            return $problem;
        }
    }
    return '';
}

/**
 * The installation summary for each platform the XML supports: the <os> blocks when present,
 * otherwise both (the rsync source then decides which one is usable).
 */
function game_reference_installation(SimpleXMLElement $xml): array {
    $platforms = [];
    foreach (['linux', 'windows'] as $os) {
        if (!isset($xml->os) || isset($xml->os->$os)) {
            $platforms[$os] = game_reference_installation_for_os($xml, $os);
        }
    }
    return $platforms;
}

/**
 * Parses one game_config XML file into a flat associative array describing that platform variant.
 * Returns null (and records a problem) if the file fails to parse or has no game_key.
 */
function game_reference_parse_xml(string $path, array &$problems): ?array {
    $filename = basename($path);
    libxml_use_internal_errors(true);
    $xml = simplexml_load_file($path);
    if ($xml === false) {
        $errors = array_map(fn($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        game_reference_add_problem($problems, $filename, 'xml_parse_error: ' . implode('; ', $errors));
        return null;
    }
    libxml_clear_errors();

    $gameKey = game_reference_text_or_null($xml->game_key);
    if ($gameKey === null) {
        game_reference_add_problem($problems, $filename, 'missing game_key');
        return null;
    }
    // Settings that differ per OS live in the OS sections: read the file as this entry's OS sees it
    // (the game's default OS for a generic entry). The <os> sections stay for the per-OS readers below.
    $entryPlatform = game_reference_split_platform($gameKey)[1];
    $entryOs = str_starts_with($entryPlatform, 'win') ? 'windows' : (str_starts_with($entryPlatform, 'linux') ? 'linux' : null);
    $raw = $xml; // as written: shared settings and OS sections apart
    $merged = game_xml_merged_view($path, $entryOs);
    if ($merged !== false) {
        $xml = $merged;
    }

    $cliParams = [];
    if (isset($xml->cli_params)) {
        foreach ($xml->cli_params->cli_param as $p) {
            $cliParams[] = game_reference_attrs_to_array($p);
        }
    }

    $reservePorts = [];
    if (isset($xml->reserve_ports)) {
        foreach ($xml->reserve_ports->port as $p) {
            $entry = game_reference_attrs_to_array($p);
            $entry['value'] = trim((string)$p);
            $reservePorts[] = $entry;
        }
    }

    $queryPort = null;
    if (isset($xml->query_port)) {
        $queryPort = game_reference_attrs_to_array($xml->query_port);
        $queryPort['value'] = trim((string)$xml->query_port);
    }

    $serverParamPorts = [];
    $serverParamsAll = [];
    if (isset($xml->server_params)) {
        foreach ($xml->server_params->param as $p) {
            $attrs = game_reference_attrs_to_array($p);
            $options = [];
            foreach ($p->option as $opt) {
                $optAttrs = game_reference_attrs_to_array($opt);
                $optAttrs['label'] = trim((string)$opt);
                $options[] = $optAttrs;
            }
            $entry = $attrs;
            $entry['options'] = $options;
            $entry['desc'] = game_reference_text_or_null($p->desc);
            $entry['default'] = game_reference_text_or_null($p->default);
            $serverParamsAll[] = $entry;
            $key = $attrs['key'] ?? '';
            $id  = $attrs['id'] ?? '';
            if (game_reference_is_portish($key) || game_reference_is_portish($id)) {
                $serverParamPorts[] = $entry;
            }
        }
    }

    [$baseKey, $platform] = game_reference_split_platform($gameKey);
    $configFiles = game_reference_config_files($raw, $platform);

    $customFields = [];
    if (isset($xml->custom_fields)) {
        foreach ($xml->custom_fields->field as $f) {
            $attrs = game_reference_attrs_to_array($f);
            $customFields[] = [
                'key' => $attrs['key'] ?? null,
                'type' => $attrs['type'] ?? null,
                'default' => game_reference_text_or_null($f->default),
                'default_value' => game_reference_text_or_null($f->default_value),
                'var' => game_reference_text_or_null($f->var),
                'filepath' => game_reference_text_or_null($f->filepath),
                'options' => game_reference_text_or_null($f->options),
                'desc' => game_reference_text_or_null($f->desc),
            ];
        }
    }

    $mods = [];
    if (isset($xml->mods)) {
        foreach ($xml->mods->mod as $m) {
            $mods[] = [
                'key' => (string)($m['key'] ?? ''),
                'name' => game_reference_text_or_null($m->name),
                'installer_name' => game_reference_text_or_null($m->installer_name),
                'installer_login' => game_reference_text_or_null($m->installer_login),
            ];
        }
    }

    return [
        'source_file' => $filename,
        'game_key_raw' => $gameKey,
        'base_game_key' => $baseKey,
        'platform' => $platform,
        'game_name' => game_reference_text_or_null($xml->game_name),
        'installer' => game_reference_text_or_null($xml->installer),
        'installation' => game_reference_installation($raw), // per OS: each section over the shared settings
        'protocol' => game_reference_text_or_null($xml->protocol),
        'server_exec_name' => game_reference_text_or_null($xml->server_exec_name),
        'exe_location' => game_reference_text_or_null($xml->exe_location),
        'cli_template' => game_reference_text_or_null($xml->cli_template),
        'cli_params' => $cliParams,
        'ports' => [
            'query_port' => $queryPort,
            'reserve_ports' => $reservePorts,
            'server_param_ports' => $serverParamPorts,
        ],
        'server_params' => $serverParamsAll,
        'config_files' => $configFiles,
        'custom_fields' => $customFields,
        'mods' => $mods,
        'map_list' => game_reference_text_or_null($xml->map_list),
        'maps_location' => game_reference_text_or_null($xml->maps_location),
        'max_user_amount' => game_reference_text_or_null($xml->max_user_amount),
        'control_protocol' => game_reference_text_or_null($xml->control_protocol),
    ];
}

/**
 * Groups already-parsed platform entries (as returned by game_reference_parse_xml) under one
 * game_key per base game. Records duplicate-platform and game_name-mismatch problems rather
 * than guessing which value is correct.
 */
function game_reference_group_entries(array $entries, array &$problems): array {
    $games = [];
    foreach ($entries as $entry) {
        $baseKey = $entry['base_game_key'];
        $platform = $entry['platform'];

        if (!isset($games[$baseKey])) {
            $games[$baseKey] = [
                'game_key' => $baseKey,
                'game_name' => $entry['game_name'],
                'platforms' => [],
            ];
        }

        if (isset($games[$baseKey]['platforms'][$platform])) {
            game_reference_add_problem(
                $problems,
                $entry['source_file'],
                "duplicate_platform: {$baseKey}/{$platform} already defined by " .
                    $games[$baseKey]['platforms'][$platform]['source_file']
            );
            continue;
        }

        if ($games[$baseKey]['game_name'] !== $entry['game_name']) {
            game_reference_add_problem(
                $problems,
                $entry['source_file'],
                "game_name mismatch across platforms for {$baseKey}: " .
                    "'{$games[$baseKey]['game_name']}' vs '{$entry['game_name']}'"
            );
        }

        unset($entry['base_game_key']);
        $games[$baseKey]['platforms'][$platform] = $entry;
    }

    foreach ($games as &$game) {
        $game['platform_list'] = array_keys($game['platforms']);
        ksort($game['platforms']);
    }
    unset($game);

    ksort($games);

    return $games;
}

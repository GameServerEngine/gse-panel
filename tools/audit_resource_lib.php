<?php
// Shared helpers for tools/audit_game_identity.php and tools/audit_resource_coverage.php.
// Read only. No database and no network. Output is the same on every run.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function audit_panel_root(): string
{
    return dirname(__DIR__);
}

// The website repo sits next to the panel repo. Pass another folder as the first
// script argument if yours is somewhere else.
function audit_website_assets(?string $override): string
{
    if ($override !== null && $override !== '') {
        return rtrim($override, '/');
    }
    return dirname(audit_panel_root()) . '/gameserverengine.com/website/assets';
}

// One entry per game XML: key, name, file, and the operating systems it lists.
function audit_load_games(): array
{
    $files = glob(audit_panel_root() . '/modules/config_games/server_configs/*.xml');
    sort($files);
    $games = array();
    foreach ($files as $file) {
        $xml = @simplexml_load_file($file);
        if ($xml === false) {
            $games[] = array('file' => basename($file), 'key' => '', 'name' => '', 'os' => array(), 'broken' => true);
            continue;
        }
        $os = array();
        if (isset($xml->os)) {
            foreach ($xml->os->children() as $osName => $unused) {
                $os[] = (string)$osName;
            }
        }
        $games[] = array('file' => basename($file), 'key' => trim((string)$xml->game_key),
            'name' => trim((string)$xml->game_name), 'os' => $os, 'broken' => false);
    }
    return $games;
}

// Rows of website game-requirements-data.js, keyed by game key. Columns are in that file's header comment.
function audit_load_website_rows(string $assetsDir): array
{
    $file = $assetsDir . '/game-requirements-data.js';
    $rows = array();
    if (!is_file($file)) {
        return $rows;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        if (strpos($line, '["') !== 0) {
            continue;
        }
        $cells = json_decode(rtrim(trim($line), ','), true);
        if (!is_array($cells) || count($cells) < 10) {
            continue;
        }
        $rows[$cells[0]] = array('key' => $cells[0], 'name' => $cells[1], 'category' => $cells[2],
            'cpu' => $cells[3], 'ram_base' => $cells[4], 'ram_player' => $cells[5], 'disk_gb' => $cells[7], 'slots' => $cells[8]);
    }
    return $rows;
}

// The family rules are written inside placement_game_family(). Read them from the source text so the
// audit always shows the rules that are really in the file. Returns family => words and whether the rule is anchored at the end.
function audit_family_rules(): array
{
    $text = file_get_contents(audit_panel_root() . '/modules/billing/includes/placement_estimate.php');
    $rules = array();
    preg_match_all("/'([a-z0-9_]+)' => '\\/\\^\\(?([^']*?)\\)?(\\\$?)\\/'/", $text, $found, PREG_SET_ORDER);
    foreach ($found as $match) {
        $rules[$match[1]] = array('words' => explode('|', $match[2]), 'exact' => $match[3] === '$');
    }
    return $rules;
}

// Same cleaning as placement_game_family(): lower case and no _win/_lin/_linux suffix.
function audit_clean_key(string $key): string
{
    return preg_replace('/_(win|lin|linux)(32|64)?$/', '', strtolower($key));
}

// The family the panel uses today (placement_game_family), plus which word matched and
// whether the whole key equals the word (exact) or the key only starts with it (prefix).
function audit_panel_family(string $key, array $rules): array
{
    $clean = audit_clean_key($key);
    foreach ($rules as $family => $rule) {
        foreach ($rule['words'] as $word) {
            $isExact = ($clean === $word);
            $isPrefix = !$rule['exact'] && $word !== '' && strpos($clean, $word) === 0;
            if ($isExact || $isPrefix) {
                return array('family' => $family, 'word' => $word, 'exact' => $isExact);
            }
        }
    }
    return array('family' => null, 'word' => '', 'exact' => false);
}

// Names compared without punctuation, case, brackets or the words "server" and "dedicated".
function audit_clean_name(string $name): string
{
    $name = strtolower(preg_replace('/\(.*?\)/', ' ', $name));
    $name = preg_replace('/\b(dedicated|server|the)\b/', ' ', $name);
    return trim(preg_replace('/[^a-z0-9]+/', ' ', $name));
}

function audit_name_similarity(string $a, string $b): int
{
    similar_text(audit_clean_name($a), audit_clean_name($b), $percent);
    return (int)round($percent);
}

// Keys in resource_calc.php (bandwidth and storage calculators), read from its source text.
function audit_calc_profile_keys(): array
{
    $text = file_get_contents(audit_panel_root() . '/modules/administration/resource_calc.php');
    preg_match_all("/^\\s*'([a-z0-9_]+)' => \\\$p\\(/m", $text, $found);
    return $found[1];
}

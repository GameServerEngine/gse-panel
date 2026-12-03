<?php
/**
 * Reads install/game-prereqs.json (the master list of game server prerequisites).
 *   php install/read-game-prereqs.php --os=linux [--game=csgo]   one line per prerequisite: id, check, install method
 * Include it and call gp_load() / gp_for_game() from panel code to show what a game needs on an agent's OS.
 */
function gp_load(?string $path = null): array
{
    $path = $path ?: __DIR__ . '/game-prereqs.json';
    $d = json_decode((string)@file_get_contents($path), true);
    if (!is_array($d) || !isset($d['prereqs'])) {
        throw new RuntimeException("Bad or missing prerequisite manifest: $path");
    }
    return $d;
}

/** Prerequisites for one OS ('linux'|'windows'), optionally only those a game needs. */
function gp_for_game(array $manifest, string $os, string $game = ''): array
{
    $out = [];
    foreach ($manifest['prereqs'] as $p) {
        if (($p['os'] ?? '') !== $os) continue;
        $a = $p['applies_to'] ?? [];
        if ($game === '' || !empty($a['all']) || in_array($game, $a['games'] ?? [], true)) $out[] = $p;
    }
    return $out;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $o = getopt('', ['os:', 'game::']);
    $m = gp_load();
    foreach (gp_for_game($m, $o['os'] ?? 'linux', $o['game'] ?? '') as $p) {
        echo $p['id'], "\t", $p['check']['type'] ?? '', "\t", $p['install']['method'] ?? '', "\t", $p['description'], "\n";
    }
}

#!/usr/bin/env php
<?php
/*
 * Copies a local game-configs checkout into knowledge/games/ for a release build.
 * Usage: php tools/knowledge_snapshot.php /path/to/game-configs
 * Copies index.json and every <game_key>/facts.json listed in it, checks each file against the index
 * (JSON, supported schema, sha256) and replaces the old snapshot only when everything passed.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once(__DIR__ . '/../includes/game_knowledge.php');

$source = isset($argv[1]) ? rtrim($argv[1], '/') : '';
if ($source === '' || !is_file($source . '/index.json')) {
    fwrite(STDERR, "Usage: php tools/knowledge_snapshot.php /path/to/game-configs (needs index.json)\n");
    exit(1);
}
$index = json_decode((string)file_get_contents($source . '/index.json'), true);
if (!is_array($index)) {
    fwrite(STDERR, "index.json is not valid JSON.\n");
    exit(1);
}

// Build the new snapshot in a temporary folder first.
$new = dirname(__DIR__) . '/knowledge/games.new';
$old = dirname(__DIR__) . '/knowledge/games';
exec('rm -rf ' . escapeshellarg($new));
mkdir($new, 0775, true);
$count = 0;
foreach ($index as $entry) {
    $key = isset($entry['game_key']) ? $entry['game_key'] : '';
    $body = gk_valid_key($key) ? @file_get_contents($source . '/' . $key . '/facts.json') : false;
    $facts = is_string($body) ? json_decode($body, true) : null;
    if (!is_array($facts) || !in_array((int)($facts['schema'] ?? 0), array(GK_LEGACY_SCHEMA, GK_SCHEMA), true) || $facts['game_key'] !== $key) {
        fwrite(STDERR, "Bad or missing facts for '{$key}'. Nothing was changed.\n");
        exec('rm -rf ' . escapeshellarg($new));
        exit(1);
    }
    if (hash('sha256', $body) !== strtolower((string)$entry['sha256'])) {
        fwrite(STDERR, "sha256 for '{$key}' does not match index.json. Nothing was changed.\n");
        exec('rm -rf ' . escapeshellarg($new));
        exit(1);
    }
    mkdir($new . '/' . $key, 0775, true);
    file_put_contents($new . '/' . $key . '/facts.json', $body);
    $count++;
}
copy($source . '/index.json', $new . '/index.json');
copy($old . '/README.md', $new . '/README.md');
exec('rm -rf ' . escapeshellarg($old));
rename($new, $old);
echo "Snapshot written: {$count} games in knowledge/games/\n";
?>

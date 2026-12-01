<?php
// Offline audit: find games whose resource data may belong to a different, similarly named game.
// Usage: php tools/audit_game_identity.php [website_assets_dir]
// Each finding is a suspicion to confirm by hand, not a verdict:
//   A  prefix family match: the panel gave a game a family only because its key starts with a short word
//   B  website name differs from the game XML name, or the website row calls it a mod
//   C  two game XMLs with very similar names (variants, mods, ports)
//   D  required cases, always printed: citadelfwf and harsh
require_once __DIR__ . '/audit_resource_lib.php';

$games = audit_load_games();
$web = audit_load_website_rows(audit_website_assets($argv[1] ?? null));
$rules = audit_family_rules();
$byKey = array();
foreach ($games as $game) {
    $byKey[$game['key']] = $game;
}

echo "A. Panel family matched by key prefix only (key is not exactly the listed word)\n";
foreach ($games as $game) {
    $match = audit_panel_family($game['key'], $rules);
    if ($match['family'] !== null && !$match['exact']) {
        echo sprintf('  %-28s family=%-10s prefix=%-14s %s', $game['key'], $match['family'], $match['word'], $game['name']), "\n";
    }
}

echo "\nB. Website row name does not match the game XML name (similarity under 60% or a mod label)\n";
foreach ($web as $key => $row) {
    if (!isset($byKey[$key])) {
        continue;
    }
    $score = audit_name_similarity($row['name'], $byKey[$key]['name']);
    $modLabel = stripos($row['name'], 'mod') !== false && stripos($byKey[$key]['name'], 'mod') === false;
    if ($score < 60 || $modLabel) {
        echo sprintf('  %-22s %3d%%  website="%s" [%s]  xml="%s"', $key, $score, $row['name'], $row['category'], $byKey[$key]['name']), "\n";
    }
}

echo "\nC. Game XML pairs with similar names (85% or more, different keys)\n";
$list = array_values(array_filter($games, function ($g) { return !$g['broken']; }));
for ($i = 0; $i < count($list); $i++) {
    for ($j = $i + 1; $j < count($list); $j++) {
        $score = audit_name_similarity($list[$i]['name'], $list[$j]['name']);
        if ($score >= 85) {
            echo sprintf('  %3d%%  %s "%s"  <->  %s "%s"', $score, $list[$i]['key'], $list[$i]['name'], $list[$j]['key'], $list[$j]['name']), "\n";
        }
    }
}

echo "\nD. Required cases\n";
foreach (array('citadelfwf', 'harsh') as $key) {
    if (!isset($byKey[$key])) {
        echo "  $key: no game XML found\n";
        continue;
    }
    $match = audit_panel_family($key, $rules);
    echo '  ', $key, ': xml name="', $byKey[$key]['name'], '"', "\n";
    echo '    panel family: ', $match['family'] ?? 'none (general fallback)', ($match['family'] !== null && !$match['exact']) ? ' (prefix match)' : '', "\n";
    if (isset($web[$key])) {
        $row = $web[$key];
        echo '    website row: "', $row['name'], '" [', $row['category'], '] ram ', $row['ram_base'], ' MB + ', $row['ram_player'], '/player, disk ', $row['disk_gb'], " GB\n";
    } else {
        echo "    website row: none\n";
    }
}

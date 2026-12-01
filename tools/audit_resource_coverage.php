<?php
// Offline audit: does every imported game XML have an effective resource profile, and from which source?
// Usage: php tools/audit_resource_coverage.php [website_assets_dir]
// Sources compared (see docs/plans/COMMERCIAL_INTELLIGENCE_PROGRESS.md):
//   panel    placement_estimate.php family guess, else general fallback (what placement uses today)
//   website  game-requirements-data.js row with the same game key (bundled game-specific estimate)
//   calc     resource_calc.php bandwidth/storage profile
// Database tables (placement_requirements, placement_measured) are NOT read: no database here.
require_once __DIR__ . '/audit_resource_lib.php';

$games = audit_load_games();
$web = audit_load_website_rows(audit_website_assets($argv[1] ?? null));
$rules = audit_family_rules();
$calcKeys = audit_calc_profile_keys();

$counts = array('games' => 0, 'broken_xml' => 0, 'website_row' => 0, 'panel_family' => 0, 'panel_general_fallback' => 0,
    'calc_profile' => 0, 'family_and_website_both' => 0, 'no_game_specific_source' => 0);
$byFamily = array();
$lines = array();
foreach ($games as $game) {
    $counts['games']++;
    if ($game['broken']) {
        $counts['broken_xml']++;
        $lines[] = sprintf('%-30s BROKEN XML', $game['file']);
        continue;
    }
    $match = audit_panel_family($game['key'], $rules);
    $hasWeb = isset($web[$game['key']]);
    $hasCalc = in_array($game['key'], $calcKeys, true);
    $panel = $match['family'] === null ? 'general-fallback' : 'family:' . $match['family'];
    $counts[$match['family'] === null ? 'panel_general_fallback' : 'panel_family']++;
    $counts['website_row'] += $hasWeb ? 1 : 0;
    $counts['calc_profile'] += $hasCalc ? 1 : 0;
    $counts['family_and_website_both'] += ($hasWeb && $match['family'] !== null) ? 1 : 0;
    $counts['no_game_specific_source'] += ($hasWeb || $hasCalc) ? 0 : 1;
    $byFamily[$panel] = ($byFamily[$panel] ?? 0) + 1;
    $lines[] = sprintf('%-28s panel=%-22s website=%-3s calc=%-3s %s', $game['key'], $panel,
        $hasWeb ? 'yes' : 'no', $hasCalc ? 'yes' : 'no', $game['name']);
}
$orphans = array_values(array_diff(array_keys($web), array_column($games, 'key')));
sort($orphans);
ksort($byFamily);

echo "RESOURCE COVERAGE (effective source per imported game XML)\n";
echo "Every game has an effective profile (panel falls back to the general fallback). Nothing here is measured.\n\n";
foreach ($counts as $name => $value) {
    echo sprintf('%-28s %d', $name, $value), "\n";
}
echo "\nPanel source by family:\n";
foreach ($byFamily as $name => $value) {
    echo sprintf('  %-26s %d', $name, $value), "\n";
}
echo "\nWebsite rows whose key is not an imported game XML (" . count($orphans) . "): " . implode(', ', $orphans) . "\n";
echo "\nPer game:\n", implode("\n", $lines), "\n";

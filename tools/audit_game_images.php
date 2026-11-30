<?php
/** Run from any directory: php tools/audit_game_images.php [--json] [--strict]. No database or network. */
require_once dirname(__DIR__) . '/modules/billing/includes/catalog_games.php';

function audit_game_images(string $root): array
{
    $dir = $root . '/images/games';
    $images = array();
    $hashes = array();
    $invalid = array();
    foreach (scandir($dir) as $name) {
        if (!game_image_filename($name)) {
            continue;
        }
        $images[] = $name;
        $hashes[hash_file('sha256', "$dir/$name")][] = $name;
        if (!game_image_valid("$dir/$name", true)) {
            $invalid[] = $name;
        }
    }
    sort($images);
    $rows = array();
    $used = array();
    $corresponding = array();
    foreach (glob($root . '/modules/config_games/server_configs/*.xml') as $file) {
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($file, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $base = pathinfo($file, PATHINFO_FILENAME);
        foreach ($images as $candidate) {
            if (catalog_image_key(pathinfo($candidate, PATHINFO_FILENAME)) === catalog_image_key($base) ||
                (game_image_aliases()[$base] ?? '') === $candidate) {
                $corresponding[$candidate] = true;
            }
        }
        $image = catalog_guess_image(basename($file), $images);
        if ($image !== '') {
            $used[$image] = true;
        }
        $valid = $image !== '' && !in_array($image, $invalid, true);
        $dimensions = $valid ? getimagesize("$dir/$image") : null;
        $rows[] = array('game_name' => $xml ? (string)$xml->game_name : '',
            'game_key' => $xml ? (string)$xml->game_key : '', 'xml_file' => basename($file),
            'expected_image' => $base . '.jpg', 'matched_image' => $image, 'valid' => $valid,
            'legacy_alias' => $image !== '' && pathinfo($image, PATHINFO_FILENAME) !== $base,
            'width' => $dimensions ? $dimensions[0] : null, 'height' => $dimensions ? $dimensions[1] : null,
            'low_resolution' => $dimensions && min($dimensions[0], $dimensions[1]) < 64,
            'large_file' => $image !== '' && filesize("$dir/$image") > 1024 * 1024,
            'actual_format' => $dimensions ? image_type_to_extension($dimensions[2], false) : null,
            'reason' => $valid ? '' : ($image === '' ? 'No verified matching local artwork; source/reuse review required' : 'Image fails decoding or format/size validation'));
    }
    $duplicates = array_values(array_filter($hashes, function ($names) { return count($names) > 1; }));
    foreach ($duplicates as $names) {
        if (array_intersect($names, array_keys($corresponding))) {
            foreach ($names as $name) $corresponding[$name] = true;
        }
    }
    return array('summary' => array('configurations' => count($rows),
        'valid_matching_images' => count(array_filter($rows, function ($r) { return $r['valid']; })),
        'missing_images' => count(array_filter($rows, function ($r) { return $r['matched_image'] === ''; })),
        'invalid_files' => count($invalid),
        'legacy_aliases' => count(array_filter($rows, function ($r) { return $r['legacy_alias']; }))),
        'configurations' => $rows, 'invalid_images' => $invalid, 'duplicate_images' => $duplicates,
        'unused_images' => array_values(array_diff($images, array_keys($used))),
        'unmatched_images' => array_values(array_diff($images, array_keys($corresponding))));
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $report = audit_game_images(dirname(__DIR__));
    if (in_array('--json', $argv, true)) {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        foreach ($report['summary'] as $key => $count) {
            echo str_replace('_', ' ', $key) . ': ' . $count . "\n";
        }
        foreach ($report['configurations'] as $row) {
            if (!$row['valid']) {
                echo $row['xml_file'] . ': ' . $row['reason'] . "\n";
            }
        }
    }
    exit(in_array('--strict', $argv, true) && ($report['summary']['valid_matching_images'] !== $report['summary']['configurations'] || $report['invalid_images']) ? 1 : 0);
}

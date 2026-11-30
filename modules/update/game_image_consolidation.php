<?php
require_once dirname(__DIR__, 2) . '/includes/game_images.php';

/** Remove only known, unchanged bundled duplicates. Custom files remain backed up in the legacy folder. */
function consolidate_game_images(string $root, $connection, string $prefix): array
{
    require_once dirname(__DIR__) . '/config_games/configuration_sync.php';
    configuration_prefix($prefix);
    $old = $root . '/modules/billing/images/games';
    $target = $root . '/images/games';
    $report = array('copied' => array(), 'removed_bundled' => array(), 'retained_custom' => array(), 'errors' => array());
    if (!is_dir($old)) return $report;
    $known = json_decode(file_get_contents(__DIR__ . '/../../images/legacy_game_images.json'), true);
    foreach (scandir($old) as $name) {
        $source = "$old/$name";
        if (!game_image_filename($name) || !game_image_valid($source, true)) continue;
        $hash = hash_file('sha256', $source);
        $bundled = ($known[$name] ?? '') === $hash;
        $destinationName = $name;
        if (file_exists("$target/$name") && hash_file('sha256', "$target/$name") !== $hash) {
            // Keep both files, then preserve the picture the old catalog selector actually showed.
            $destinationName = 'legacy_billing_' . substr($hash, 0, 12) . '_' . $name;
        }
        $destination = "$target/$destinationName";
        if (!file_exists($destination)) {
            // Exclusive creation avoids overwriting a concurrent administrator upload.
            $handle = @fopen($destination, 'x');
            if (!$handle) {
                $report['errors'][] = $name . ': could not copy artwork';
                continue;
            }
            $content = file_get_contents($source);
            $written = fwrite($handle, $content);
            fclose($handle);
            if ($written !== strlen($content)) {
                $report['errors'][] = $name . ': incomplete copy; legacy file retained';
                continue;
            }
            $report['copied'][] = $destinationName;
        }
        if (hash_file('sha256', $destination) !== $hash) {
            $report['errors'][] = $name . ': content conflict; legacy file retained';
            continue;
        }
        if ($destinationName !== $name) {
            configuration_query($connection, "UPDATE `{$prefix}catalog_game` SET img_url = ? WHERE img_url = ?", array($destinationName, $name));
        }
        if ($bundled && $destinationName === $name) {
            if (@unlink($source)) $report['removed_bundled'][] = $name;
            else $report['errors'][] = $name . ': bundled duplicate could not be removed';
        } else {
            $report['retained_custom'][] = $name;
        }
    }
    if (count(scandir($old)) === 2) @rmdir($old);
    return $report;
}

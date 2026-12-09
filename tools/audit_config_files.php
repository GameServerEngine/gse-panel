<?php
// Lists every game XML that declares <configuration_files> and whether anything creates those files.
// Usage: php tools/audit_config_files.php   (prints a Markdown table; see docs/plans/CONFIG_FILES_AUDIT.md)
// "Created by post_install" means the file name appears in the platform's post_install script.
// For rsync games the files may come from the repository folder (rsync_source); that cannot be checked here.
chdir(dirname(__DIR__));
require_once 'modules/config_games/server_config_parser.php';

$rows = array();
foreach (glob('modules/config_games/server_configs/*.xml') as $path) {
    $dom = new DOMDocument();
    if (!$dom->load($path, LIBXML_NONET)) {
        continue;
    }
    $platforms = config_os_names($dom) ?: array(null);
    foreach ($platforms as $platform) {
        $variant = clone $dom;
        apply_os_block($variant, $platform);
        $xml = simplexml_import_dom($variant);
        $declared = array();
        if (isset($xml->configuration_files->file)) {
            foreach ($xml->configuration_files->file as $file) {
                $declared[] = trim((string)$file);
            }
        }
        $declared = array_values(array_filter($declared));
        if (!$declared) {
            continue;
        }
        $script = str_replace('\\', '/', (string)($xml->post_install ?? ''));
        $missing = array();
        foreach ($declared as $file) {
            if (stripos($script, str_replace('\\', '/', $file)) === false && stripos($script, basename(str_replace('\\', '/', $file))) === false) {
                $missing[] = $file;
            }
        }
        $installer = strtolower(trim((string)($xml->installer ?? '')));
        $rows[] = array(basename($path, '.xml'), $platform ?? 'all', $installer ?: 'none', count($declared), $missing, trim($script) !== '');
    }
}
echo "| Game XML | Platform | Installer | Declared | Has post_install | Declared but not created by post_install |\n|---|---|---|---|---|---|\n";
foreach ($rows as $r) {
    if (!$r[4]) {
        continue;
    }
    echo '| ' . $r[0] . ' | ' . $r[1] . ' | ' . $r[2] . ' | ' . $r[3] . ' | ' . ($r[5] ? 'yes' : 'no') . ' | ' . implode(', ', $r[4]) . " |\n";
}
fwrite(STDERR, count($rows) . " platform blocks declare config files; " . count(array_filter($rows, function ($r) { return $r[4]; })) . " have files nothing creates.\n");

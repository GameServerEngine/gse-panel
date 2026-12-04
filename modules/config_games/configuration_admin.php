<?php
require_once __DIR__ . '/configuration_import.php';

function configuration_escape($text): string
{
    return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8');
}

function configuration_csrf_field(): string
{
    return '<input type="hidden" name="configuration_csrf" value="' . configuration_escape($_SESSION['configuration_csrf']) . '">';
}

function configuration_render_status($panelDb): void
{
    $connection = $panelDb->getMysqli();
    $prefix = $panelDb->getTablePrefix();
    $report = configuration_recheck($connection, $prefix);
    echo '<section><h3>Game Configuration Status</h3>';
    if ($report === null || !isset($report['counts'])) {
        echo '<p class="failure">Synchronization status could not be checked. Verify that panel database migrations have completed and review the panel error log.</p></section>';
        return;
    }
    echo '<p>XML configuration files: ' . (int)$report['xml_count'] . '<br>Imported configuration files: ' . (int)$report['imported_files']
        . '<br>Imported database records: ' . (int)$report['imported_variants'] . '<br>Inactive configuration files (.xml.inactive): ' . (int)($report['inactive_count'] ?? 0) . '</p>';
    echo '<p><strong>Status: ' . ($report['synchronized'] ? 'Synchronized' : 'Update required') . '</strong></p>';
    foreach ($report['counts'] as $label => $count) {
        echo configuration_escape(ucfirst(str_replace('_', ' ', $label))) . ': ' . (int)$count . ' &nbsp; ';
    }
    echo '<p>Update Configurations imports valid files in bulk, preserves configuration IDs and commercial settings, and reports failed files. Importing makes a game configurable in the Game Catalog; it does not publish an offer.</p>';
    if ($report['issues']) {
        echo '<table><thead><tr><th>Game</th><th>Configuration</th><th>Status</th><th>Action / details</th></tr></thead><tbody>';
        foreach ($report['issues'] as $issue) {
            echo '<tr><td>' . configuration_escape($issue['game_name']) . '</td><td>' . configuration_escape($issue['xml_file']) . '</td><td>'
                . configuration_escape(str_replace('_', ' ', $issue['status'])) . '</td><td>';
            if ($issue['status'] === 'removed') {
                $dependencies = configuration_dependencies($connection, $prefix, $issue['xml_file']);
                echo $dependencies ? 'Referenced by: ' . configuration_escape(implode(', ', array_keys($dependencies))) : 'No configuration references found.';
                echo '<form method="post">' . configuration_csrf_field() . '<input type="hidden" name="removed_xml" value="' . configuration_escape($issue['xml_file']) . '">'
                    . '<button name="reconcile_removed" value="retain">Retain for existing installations</button> ';
                if (!$dependencies) {
                    echo '<button name="reconcile_removed" value="remove">Remove unused database configuration</button>';
                }
                echo '</form>';
            } else {
                echo $issue['status'] === 'invalid' ? 'Correct XML before importing. ' : 'Import / update using the bulk action below. ';
            }
            echo configuration_escape($issue['error']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    if ($report['retired']) {
        echo '<p>Retired / reconciled configurations (existing records retained): ' . configuration_escape(implode(', ', $report['retired'])) . '</p>';
        foreach ($report['retired'] as $name) {
            if (is_file(__DIR__ . '/server_configs/' . $name)) {
                echo '<form method="post">' . configuration_csrf_field() . '<button name="activate_retired" value="' . configuration_escape($name) . '">Make ' . configuration_escape($name) . ' active again</button> Existing enabled commercial offers will apply again.</form>';
            }
        }
    }
    configuration_render_live_toggle();
    echo '</section>';
}


/**
 * Every game configuration, live or inactive, with one button to switch it. Live is NAME.xml; inactive is
 * NAME.xml.inactive (kept on disk with its database records, not sold, not scanned).
 */
function configuration_render_live_toggle(): void
{
    $dir = __DIR__ . '/server_configs';
    $live = array();
    foreach (glob($dir . '/*.xml') ?: array() as $file) $live[basename($file)] = true;
    $inactive = array();
    foreach (glob($dir . '/*.xml.inactive') ?: array() as $file) $inactive[substr(basename($file), 0, -strlen('.inactive'))] = true;
    $names = array_keys($live + $inactive);
    sort($names);
    if (!$names) return;
    echo '<h3>Live / Inactive games</h3>';
    echo '<p>Live games are imported and can be sold. Inactive games stay on disk as NAME.xml.inactive with their records kept, '
        . 'and are not sold. A game with servers on it cannot be made inactive.</p>';
    echo '<table class="center"><thead><tr><th>Configuration</th><th>State</th><th></th></tr></thead><tbody>';
    foreach ($names as $name) {
        $isLive = isset($live[$name]);
        echo '<tr><td>' . configuration_escape($name) . '</td><td>' . ($isLive ? 'Live' : 'Inactive') . '</td><td>'
            . '<form method="post">' . configuration_csrf_field() . '<button name="' . ($isLive ? 'make_inactive' : 'make_live') . '" value="'
            . configuration_escape($name) . '">' . ($isLive ? 'Make inactive' : 'Make live') . '</button></form></td></tr>';
    }
    echo '</tbody></table>';
}

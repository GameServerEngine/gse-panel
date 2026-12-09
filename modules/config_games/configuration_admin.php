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

/** The latest sync report, or null when the check could not run. */
function configuration_load_report($panelDb): ?array
{
    $report = configuration_recheck($panelDb->getMysqli(), $panelDb->getTablePrefix());
    return ($report === null || !isset($report['counts'])) ? null : $report;
}

/** XML files the bulk import has not picked up yet (new, changed or never verified). */
function configuration_pending_count(?array $report): int
{
    if ($report === null) {
        return 0;
    }
    return (int)$report['counts']['new'] + (int)$report['counts']['modified'] + (int)$report['counts']['unverified'];
}

/** Small button that imports pending files; the count is only a hint, never a banner. */
function configuration_render_sync_button(?array $report): void
{
    $pending = configuration_pending_count($report);
    $label = htmlspecialchars(get_lang('update_configs'), ENT_QUOTES, 'UTF-8') . ($pending > 0 ? ' (' . $pending . ')' : '');
    echo '<form class="cg-toolbar__form" action="?m=config_games" method="post">' . configuration_csrf_field()
        . '<button class="xml-btn" type="submit" name="reconfig" value="1" title="Import changed XML files into the panel database. Does not publish offers.">' . $label . '</button></form>';
}

/**
 * Shown only when something is wrong: the check failed, a file is invalid or failed to import, a
 * database record lost its XML, or a retired configuration can be activated. Files that merely
 * changed are not reported here. The message can be dismissed.
 */
function configuration_render_notice(?array $report, $panelDb): void
{
    if ($report === null) {
        echo '<div class="cg-notice cg-notice--bad" role="alert">' . configuration_dismiss_button()
            . 'The configuration check could not run. Verify that panel database migrations have completed and review the panel error log.</div>';
        return;
    }
    $problems = array();
    foreach ($report['issues'] as $issue) {
        if (in_array($issue['status'], array('invalid', 'failed', 'missing_database', 'removed'), true)) {
            $problems[] = $issue;
        }
    }
    $retired = array();
    foreach ($report['retired'] as $name) {
        if (is_file(__DIR__ . '/server_configs/' . $name)) {
            $retired[] = $name;
        }
    }
    if (!$problems && !$retired) {
        return;
    }
    echo '<div class="cg-notice ' . ($problems ? 'cg-notice--bad' : '') . '" role="alert">' . configuration_dismiss_button();
    if ($problems) {
        echo '<strong>' . count($problems) . ' configuration file(s) need attention.</strong>';
        configuration_render_problem_table($problems, $panelDb);
    }
    foreach ($retired as $name) {
        echo '<form method="post">' . configuration_csrf_field() . '<button class="xml-btn" name="activate_retired" value="' . configuration_escape($name)
            . '">Make ' . configuration_escape($name) . ' active again</button> It was retired; existing records are kept.</form>';
    }
    echo '</div>';
}

function configuration_dismiss_button(): string
{
    return '<button type="button" class="cg-notice__close" aria-label="Dismiss this message" onclick="this.parentNode.remove()">&times;</button>';
}

function configuration_render_problem_table(array $problems, $panelDb): void
{
    $connection = $panelDb->getMysqli();
    $prefix = $panelDb->getTablePrefix();
    echo '<details open><summary>Show details</summary><table><thead><tr><th>Game</th><th>File</th><th>Problem</th></tr></thead><tbody>';
    foreach ($problems as $issue) {
        echo '<tr><td>' . configuration_escape($issue['game_name']) . '</td><td>' . configuration_escape($issue['xml_file']) . '</td><td>'
            . configuration_escape($issue['error']);
        if ($issue['status'] === 'removed') {
            $dependencies = configuration_dependencies($connection, $prefix, $issue['xml_file']);
            echo $dependencies ? ' Referenced by: ' . configuration_escape(implode(', ', array_keys($dependencies))) . '.' : ' No references found.';
            echo '<form method="post">' . configuration_csrf_field() . '<input type="hidden" name="removed_xml" value="' . configuration_escape($issue['xml_file']) . '">'
                . '<button class="xml-btn" name="reconcile_removed" value="retain">Retain for existing installations</button> ';
            if (!$dependencies) {
                echo '<button class="xml-btn" name="reconcile_removed" value="remove">Remove unused database configuration</button>';
            }
            echo '</form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></details>';
}

<?php
/** Uses the existing notification tables, ntfy transports and panel mailer. */
require_once __DIR__ . '/ntfy_helpers.php';

function configuration_notice_message(array $report): string
{
    $labels = array('new' => 'New', 'modified' => 'Modified', 'removed' => 'Removed', 'invalid' => 'Invalid',
        'missing_database' => 'Missing/incomplete database', 'unverified' => 'Baseline requires import', 'failed' => 'Failed imports');
    $lines = array('The game configuration files and panel database are not synchronized.');
    foreach ($labels as $key => $label) {
        $lines[] = $label . ' configurations: ' . $report['counts'][$key];
    }
    foreach ($report['issues'] as $issue) {
        $lines[] = $issue['game_name'] . ' (' . $issue['xml_file'] . '): ' . $issue['status']
            . ($issue['error'] !== '' ? ' - ' . substr($issue['error'], 0, 180) : '');
    }
    $lines[] = 'Review and update configurations to make the changes available in the Game Catalog. Importing does not publish offers.';
    return implode("\n", $lines);
}

/** Called under the configuration lock. Reading the notice never changes its issue state. */
function configuration_update_notice($connection, string $prefix, array $report): void
{
    $active = configuration_query($connection, "SELECT notification_id FROM `{$prefix}notification` WHERE issue_key = ? AND resolved_at = 0", array('game_configurations'));
    if ($report['synchronized']) {
        foreach ($active as $row) {
            configuration_query($connection, "UPDATE `{$prefix}notification` SET resolved_at = ? WHERE notification_id = ?", array(time(), $row['notification_id']));
            configuration_query($connection, "UPDATE `{$prefix}notification_recipients` SET status = 1 WHERE notification_id = ?", array($row['notification_id']));
        }
        return;
    }
    $title = 'Game configurations require updating';
    $message = configuration_notice_message($report);
    $html = ntfy_latin1_safe(nl2br(htmlspecialchars(substr($message, 0, 45000), ENT_QUOTES, 'UTF-8')))
        . '<p><a href="home.php?m=config_games">Review Game Configurations</a></p>';
    if ($active) {
        $id = (int)$active[0]['notification_id'];
        configuration_query($connection, "UPDATE `{$prefix}notification` SET message = ? WHERE notification_id = ? AND message <> ?", array($html, $id, $html));
    } else {
        configuration_query($connection, "INSERT INTO `{$prefix}notification` (subject, message, level, issue_key, resolved_at) VALUES (?, ?, 'yellow', ?, 0)", array($title, $html, 'game_configurations'));
        $id = (int)$connection->insert_id;
        if ($id < 1) {
            throw new RuntimeException('Could not record configuration warning');
        }
    }
    $admins = configuration_query($connection, "SELECT user_id, users_email FROM `{$prefix}users` WHERE users_role = 'admin'");
    foreach ($admins as $admin) {
        $exists = configuration_query($connection, "SELECT user_id FROM `{$prefix}notification_recipients` WHERE notification_id = ? AND user_id = ?", array($id, $admin['user_id']));
        if (!$exists) {
            configuration_query($connection, "INSERT INTO `{$prefix}notification_recipients` (user_id, notification_id, status) VALUES (?, ?, 0)", array($admin['user_id'], $id));
        }
    }
    if (!$active) {
        // The in-panel issue is durable before delivery. Never resend the same issue at each check.
        configuration_deliver_notice($connection, $prefix, $admins, $title, $message);
    }
}

function configuration_deliver_notice($connection, string $prefix, array $admins, string $title, string $message): void
{
    try {
        $rows = configuration_query($connection, "SELECT setting, value FROM `{$prefix}settings`");
        $settings = array_column($rows, 'value', 'setting');
        $link = rtrim($settings['panel_url'] ?? '', '/') . '/home.php?m=config_games';
        $message .= "\nReview Game Configurations: " . $link;
        $config = array('enabled' => ($settings['ntfy_enabled'] ?? '') === '1' && !empty($settings['ntfy_base_url']),
            'publish_url' => $settings['ntfy_base_url'] ?? '', 'publish_token' => $settings['ntfy_publish_token'] ?? '',
            'secret' => $settings['ntfy_topic_secret'] ?? '');
        foreach (ntfy_notice_requests($config, array_column($admins, 'user_id'), $title, $message, 'yellow') as $item) {
            try { ntfy_send_request($item['request']); } catch (Throwable $e) { error_log('Configuration warning push failed'); }
        }
        if (!empty($settings['smtp_server']) && function_exists('mymail')) {
            foreach ($admins as $admin) {
                if (filter_var($admin['users_email'], FILTER_VALIDATE_EMAIL)) {
                    ob_start(); // The legacy mailer prints failures; keep transport details out of panel responses.
                    try {
                        if (!mymail($admin['users_email'], $title, nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')), $settings, false, null, 10)) {
                            error_log('Configuration warning email failed');
                        }
                    } catch (Throwable $e) {
                        error_log('Configuration warning email failed');
                    } finally {
                        ob_end_clean();
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Configuration warning delivery failed');
    }
}

<?php
/*
 * Security check (Administration > Settings > Security check): what protects this panel and what still needs
 * doing, with a fix for each item. Reads only. See includes/security_check.php.
 */
function exec_module()
{
	global $db;
	require_once('includes/security_check.php');
	$checks = panel_security_checks($db);
	$labels = array('ok' => array('OK', '#2e7d32'), 'warn' => array('Improve', '#b26a00'), 'fail' => array('Fix now', '#c62828'), 'unknown' => array('Check by hand', '#666'));
	$counts = array_count_values(array_map(function ($c) { return $c['status']; }, $checks));
	echo "<h2>Security check</h2>";
	echo "<p>" . (int)($counts['ok'] ?? 0) . " of " . count($checks) . " checks pass."
		. (!empty($counts['fail']) ? " <strong>" . (int)$counts['fail'] . " need fixing now.</strong>" : '')
		. " <a href='?m=settings'>Settings</a> &middot; <a href='home.php?m=billing&amp;p=billing&amp;s=config_protection'>Order protection</a></p>";
	echo "<table class='center' style='width:100%;max-width:1000px'><tr><th style='text-align:left'>Status</th><th style='text-align:left'>Check</th><th style='text-align:left'>Details and fix</th></tr>";
	$order = array('fail' => 0, 'warn' => 1, 'unknown' => 2, 'ok' => 3);
	uasort($checks, function ($a, $b) use ($order) { return $order[$a['status']] <=> $order[$b['status']]; });
	foreach ($checks as $c) {
		list($label, $color) = $labels[$c['status']] ?? $labels['unknown'];
		echo "<tr><td style='white-space:nowrap;color:{$color};font-weight:bold;vertical-align:top'>{$label}</td>"
			. "<td style='vertical-align:top'>" . htmlspecialchars($c['title']) . "</td>"
			. "<td>" . htmlspecialchars($c['detail'])
			. ($c['fix'] !== '' ? "<br><small><strong>Fix:</strong> " . htmlspecialchars($c['fix']) . "</small>" : '') . "</td></tr>";
	}
	echo "</table>";
}

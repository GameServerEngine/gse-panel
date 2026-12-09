<?php
require_once dirname(__DIR__, 2) . '/includes/game_knowledge.php';

function billing_game_knowledge_public(array $facts)
{
    $eligibility = gk_public_eligibility($facts);
    if (!$eligibility['public']) return array('eligible' => false, 'reasons' => $eligibility['reasons'], 'facts' => array());
    $allowed = array('name', 'platforms', 'version', 'install', 'executable', 'launch_example', 'main_config', 'key_settings', 'ports', 'known_issue_fix_confirmed');
    $out = array();
    foreach ($allowed as $key) if (array_key_exists($key, $facts)) $out[$key] = $facts[$key];
    return array('eligible' => true, 'reasons' => array(), 'facts' => $out);
}

function billing_game_knowledge_meta(array $facts)
{
    $sources = array();
    foreach (array('install', 'executable', 'launch_example', 'main_config', 'key_settings', 'ports') as $section) {
        $items = isset($facts[$section]) && is_array($facts[$section]) ? $facts[$section] : array($facts[$section] ?? array());
        foreach ($items as $item) if (is_array($item)) foreach (gk_fact_sources($item, $facts) as $source) $sources[$source['id']] = $source;
    }
    return array_values($sources);
}

function billing_game_knowledge_render(array $facts)
{
    $public = billing_game_knowledge_public($facts);
    if (!$public['eligible']) return '<p>Documentation is being reviewed and is not published yet.</p>';
    $h = function ($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); };
    $html = '<h2>How to install and launch ' . $h($facts['name'] ?? 'this game') . '</h2>';
    $html .= '<p>Applicable systems: ' . $h(implode(', ', (array)($facts['platforms'] ?? array()))) . '</p>';
    $html .= '<h3>Launch example</h3><pre><code>' . $h($facts['launch_example']) . '</code></pre>';
    $html .= '<h3>Main configuration</h3><p>' . $h($facts['main_config']) . '</p>';
    $html .= '<h3>Ports and settings</h3><ul>';
    foreach ((array)$facts['ports'] as $port) $html .= '<li>' . $h($port['purpose'] ?? 'Port') . ': ' . $h($port['port'] ?? 'configured value') . ' (' . $h($port['protocol'] ?? '') . ')</li>';
    $html .= '</ul><h3>Sources</h3><ul>';
    foreach (billing_game_knowledge_meta($facts) as $source) $html .= '<li><a rel="nofollow" href="' . $h($source['url']) . '">' . $h($source['id']) . '</a>' . ($source['checked'] ? ' (checked ' . $h($source['checked']) . ')' : '') . '</li>';
    return $html . '</ul>';
}

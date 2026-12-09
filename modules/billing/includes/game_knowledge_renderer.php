<?php
require_once dirname(__DIR__, 3) . '/includes/game_knowledge.php';

function billing_game_key(string $value): ?string {
    $value = basename(trim($value));
    return gk_valid_key($value) ? $value : null;
}

function billing_game_fact_text($value): string {
    if (is_array($value)) $value = $value['value'] ?? $value['text'] ?? '';
    return is_scalar($value) ? trim((string)$value) : '';
}

function billing_game_fact_sources(array $fact, array $facts): array { return gk_fact_sources($fact, $facts); }

function billing_game_render(array $facts, string $requested = ''): array {
    $eligibility = gk_public_eligibility($facts);
    $name = billing_game_fact_text($facts['name'] ?? $facts['game_name'] ?? $requested) ?: $requested;
    $out = ['name' => $name, 'key' => (string)($facts['game_key'] ?? $requested), 'eligible' => $eligibility['public'], 'reasons' => $eligibility['reasons'], 'html' => ''];
    if (!$out['eligible']) {
        $reason = htmlspecialchars(implode('; ', $eligibility['reasons']), ENT_QUOTES, 'UTF-8');
        $out['html'] = '<h1>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</h1><p>Game documentation is being reviewed and is not published yet.</p><p class="knowledge-status">' . $reason . '</p>';
        return $out;
    }
    $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $html = '<h1>' . $h($name) . '</h1><p class="knowledge-scope">Evidence-backed game documentation';
    if (!empty($facts['os'])) $html .= ' for ' . $h($facts['os']);
    if (!empty($facts['version'])) $html .= ', version ' . $h($facts['version']);
    $html .= '.</p>';
    $sections = [['install','Installation'],['executable','Executable'],['launch_example','Launch example'],['main_config','Main configuration'],['key_settings','Key settings']];
    foreach ($sections as [$key, $title]) { $v = billing_game_fact_text($facts[$key] ?? ''); if ($v !== '') $html .= '<h2>' . $h($title) . '</h2><p>' . $h($v) . '</p>'; }
    if (!empty($facts['ports']) && is_array($facts['ports'])) { $html .= '<h2>Ports</h2><ul>'; foreach ($facts['ports'] as $port) { $v = billing_game_fact_text($port); if ($v !== '') $html .= '<li>' . $h($v) . '</li>'; } $html .= '</ul>'; }
    $sources = [];
    foreach (['install','executable','launch_example','main_config','key_settings'] as $key) foreach (billing_game_fact_sources((array)($facts[$key] ?? []), $facts) as $source) $sources[$source['id']] = $source;
    foreach ((array)($facts['ports'] ?? []) as $port) foreach (billing_game_fact_sources((array)$port, $facts) as $source) $sources[$source['id']] = $source;
    if ($sources) { $html .= '<h2>Sources</h2><ul>'; foreach ($sources as $source) $html .= '<li><a rel="noopener noreferrer" href="' . $h($source['url']) . '">' . $h($source['id']) . '</a>' . ($source['version'] !== '' ? ' — ' . $h($source['version']) : '') . ($source['checked'] !== '' ? ' (checked ' . $h($source['checked']) . ')' : '') . '</li>'; $html .= '</ul>'; }
    $out['html'] = $html;
    return $out;
}

function billing_game_render_json(string $key): ?array { $facts = gk_get($key); return $facts === null ? null : billing_game_render($facts, $key); }

<?php
/**
 * Hardware classes. Each agent is class A (high end), B, C (low-end VPS) or D (bottom line); the administrator
 * classifies the hardware once. Each game gets the lowest class it may run on ("C or better" = A, B or C).
 * Applying a class to games puts them on every qualifying agent that supports their operating system.
 * The Game Catalog grid still lets the administrator tweak any single game on any single agent afterwards.
 */
if (!function_exists('hardware_classes')) {
    /** class letter => label, best first. */
    function hardware_classes(): array
    {
        return array('A' => 'A - high end', 'B' => 'B - mid range', 'C' => 'C - low-end VPS', 'D' => 'D - bottom line');
    }

    function hardware_class_clean($value): ?string
    {
        $value = strtoupper(trim((string)$value));
        return isset(hardware_classes()[$value]) ? $value : null;
    }

    /** True when an agent of $agentClass may run a game that needs $minClass or better. An unclassified agent never qualifies. */
    function hardware_class_allows($agentClass, $minClass): bool
    {
        $agentClass = hardware_class_clean($agentClass);
        $minClass = hardware_class_clean($minClass);
        return $agentClass !== null && $minClass !== null && $agentClass <= $minClass;
    }

    function hardware_class_options(?string $selected, bool $withBlank = true): string
    {
        $html = $withBlank ? '<option value="">(not classified)</option>' : '';
        foreach (hardware_classes() as $letter => $label) {
            $html .= '<option value="' . $letter . '"' . ($letter === $selected ? ' selected' : '') . '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        return $html;
    }

    function hardware_class_save_agent(mysqli $db, string $prefix, int $agentId, $class): void
    {
        $class = hardware_class_clean($class);
        $stmt = $db->prepare("UPDATE `{$prefix}remote_servers` SET hardware_class = ? WHERE remote_server_id = ?");
        if ($stmt) {
            $stmt->bind_param('si', $class, $agentId);
            $stmt->execute();
            $stmt->close();
        }
    }

    /** home_cfg_id => min class for the games that were classified. */
    function hardware_class_game_map(mysqli $db, string $prefix): array
    {
        $map = array();
        $result = @$db->query("SELECT home_cfg_id, min_class FROM `{$prefix}catalog_game_class`");
        while ($result && ($row = $result->fetch_assoc())) {
            $map[(int)$row['home_cfg_id']] = (string)$row['min_class'];
        }
        return $map;
    }

    /**
     * Records the minimum class of the games and puts each game that is already on sale on every qualifying agent
     * (same price as its current offer; agents whose OS the game does not support are skipped).
     * Returns array(number of games, number of new game-on-agent offers).
     */
    function hardware_class_apply(mysqli $db, string $prefix, array $homeIds, string $minClass): array
    {
        $homeIds = array_values(array_unique(array_filter(array_map('intval', $homeIds))));
        if (!$homeIds || hardware_class_clean($minClass) === null) {
            return array(0, 0);
        }
        $agents = array();
        foreach (catalog_admin_agents($db, $prefix) as $agent) {
            if (hardware_class_allows($agent['hardware_class'] ?? null, $minClass)) {
                $agents[] = $agent;
            }
        }
        $games = bulk_actions_load_games($db, $prefix, $homeIds);
        $created = 0;
        $db->begin_transaction();
        try {
            foreach ($homeIds as $id) {
                catalog_admin_run($db, "INSERT INTO `{$prefix}catalog_game_class` (home_cfg_id, min_class, updated_at) VALUES (?, ?, NOW())
                    ON DUPLICATE KEY UPDATE min_class = VALUES(min_class), updated_at = NOW()", 'is', array($id, $minClass));
                if (!isset($games[$id])) {
                    continue;
                }
                foreach ($agents as $agent) {
                    $change = bulk_assign_agent_changes($games[$id], array($agent))[0] ?? null;
                    if ($change !== null && $change['status'] === 'will_change') {
                        bulk_actions_copy_offer($db, $prefix, $games[$id], (int)$agent['remote_server_id']);
                        $created++;
                    }
                }
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
        return array(count($homeIds), $created);
    }

    /** Saves the class of several agents from the wizard form (agent_class[agent_id] = letter or ''). */
    function hardware_class_save_agents_post(mysqli $db, string $prefix, array $post): int
    {
        $count = 0;
        foreach ((array)($post['agent_class'] ?? array()) as $agentId => $class) {
            hardware_class_save_agent($db, $prefix, (int)$agentId, $class);
            $count++;
        }
        return $count;
    }

    /** The one-time hardware setup: classify agents, then classify games until none are left. */
    function hardware_class_render(mysqli $db, string $prefix, string $csrf): void
    {
        $agents = catalog_admin_agents($db, $prefix);
        $classed = hardware_class_game_map($db, $prefix);
        $games = array();
        foreach (catalog_admin_rows($db, "SELECT ch.home_cfg_id, COALESCE(NULLIF(cg.display_name, ''), ch.game_name) AS shown, ch.game_name
             FROM `{$prefix}config_homes` ch LEFT JOIN `{$prefix}catalog_game` cg ON cg.home_cfg_id = ch.home_cfg_id ORDER BY ch.game_name") as $row) {
            if (!isset($classed[(int)$row['home_cfg_id']])) {
                $games[] = $row;
            }
        }
        $h = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        $unclassed = 0;
        foreach ($agents as $agent) {
            if (hardware_class_clean($agent['hardware_class'] ?? null) === null) {
                $unclassed++;
            }
        }
        echo '<details class="cat-box"><summary><strong>Hardware setup (one-time)</strong> '
            . '<span class="cat-muted">' . $unclassed . ' agent(s) not classified, ' . count($games) . ' game(s) not classified</span></summary>';
        echo '<p class="cat-muted">Class A is high end, B mid range, C low-end VPS, D bottom line. You decide the class of each agent. '
            . 'A game set to "C or better" is offered on every A, B and C agent that supports its operating system. Do this when hardware is added, not every day.</p>';
        echo '<h3>Step 1: classify the agents</h3>';
        echo '<form method="post"><input type="hidden" name="csrf" value="' . $h($csrf) . '"><input type="hidden" name="action" value="hw_save_agents">';
        echo '<table class="cat-table"><thead><tr><th>Agent</th><th>Operating system</th><th>Class</th></tr></thead><tbody>';
        foreach ($agents as $agent) {
            echo '<tr><td>' . $h($agent['remote_server_name']) . '</td><td>' . $h($agent['server_os'] ?: 'not set') . '</td><td><select name="agent_class[' . (int)$agent['remote_server_id'] . ']">'
                . hardware_class_options(hardware_class_clean($agent['hardware_class'] ?? null)) . '</select></td></tr>';
        }
        echo '</tbody></table><p><button class="cat-button" type="submit">Save agent classes</button> '
            . '<span class="cat-muted">The operating system of each agent is set on its own Edit page.</span></p></form>';
        echo '<h3>Step 2: set the lowest class each game can run on</h3>';
        if (!$games) {
            echo '<p class="cat-ok">Every game has a class. Change one by editing the game, or add hardware and classify it above.</p>';
        } else {
            echo '<p>Tick the games that share a requirement, choose the lowest class they can run on, and press Apply. They leave this list; repeat for the next group until none are left.</p>';
            echo '<form method="post"><input type="hidden" name="csrf" value="' . $h($csrf) . '"><input type="hidden" name="action" value="hw_apply_games">';
            echo '<p class="cat-bulk">Class <select name="min_class">' . hardware_class_options(null, false) . '</select> or better '
                . '<button class="cat-button" type="submit">Apply to ticked games</button> '
                . '<a href="#" onclick="document.querySelectorAll(\'.hw-game\').forEach(function(c){c.checked=true});return false;">tick all</a></p>';
            echo '<div style="columns:3 240px;">';
            foreach ($games as $game) {
                echo '<label style="display:block"><input type="checkbox" class="hw-game" name="home_cfg_ids[]" value="' . (int)$game['home_cfg_id'] . '"> ' . $h($game['shown']) . '</label>';
            }
            echo '</div></form>';
        }
        echo '</details>';
    }
}

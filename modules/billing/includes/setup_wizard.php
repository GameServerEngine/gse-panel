<?php
/**
 * The one-time setup wizard of the Billing administration (Hardware > Setup wizard).
 *
 * Steps: 1 classify agents and games, 2 bring over old services (optional), 3 check the first prices.
 * This file only counts what is done; admin_catalog.php draws the page.
 */
if (!function_exists('setup_wizard_steps')) {
    /**
     * Which steps are done, from the counts of setup_wizard_counts().
     *
     * @param array{agents:int,agents_classified:int,games_classified:int,offers_enabled:int} $counts
     * @return array{classes:bool,prices:bool}
     */
    function setup_wizard_steps(array $counts): array
    {
        $agents = (int)($counts['agents'] ?? 0);
        return array(
            'classes' => $agents > 0
                && (int)($counts['agents_classified'] ?? 0) >= $agents
                && (int)($counts['games_classified'] ?? 0) > 0,
            'prices' => (int)($counts['offers_enabled'] ?? 0) > 0,
        );
    }
}

if (!function_exists('setup_wizard_counts')) {
    function setup_wizard_counts(mysqli $db, string $prefix): array
    {
        $one = function (string $sql) use ($db): int {
            $result = @$db->query($sql);
            $row = $result ? $result->fetch_row() : null;
            return $row ? (int)$row[0] : 0;
        };
        return array(
            'agents' => $one("SELECT COUNT(*) FROM {$prefix}remote_servers"),
            'agents_classified' => $one("SELECT COUNT(*) FROM {$prefix}remote_servers WHERE hardware_class IS NOT NULL AND hardware_class <> ''"),
            'games_classified' => $one("SELECT COUNT(*) FROM {$prefix}catalog_game_class"),
            'offers_enabled' => $one("SELECT COUNT(*) FROM {$prefix}catalog_offer WHERE enabled = 1"),
        );
    }
}

<?php
/**
 * Storefront collections: named sets of games an administrator builds (for example "Free to Play" or
 * "Classic Gameservers"). The order page shows each collection as a checkbox filter next to the locations.
 */
if (!function_exists('collections_ensure_tables')) {
    function collections_ensure_tables(mysqli $db, string $prefix): void
    {
        $db->query("CREATE TABLE IF NOT EXISTS `{$prefix}billing_collections` (
            `collection_id` int NOT NULL AUTO_INCREMENT,
            `name` varchar(120) NOT NULL,
            `sort_order` int NOT NULL DEFAULT 0,
            `enabled` tinyint NOT NULL DEFAULT 1,
            PRIMARY KEY (`collection_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->query("CREATE TABLE IF NOT EXISTS `{$prefix}billing_collection_games` (
            `collection_id` int NOT NULL,
            `home_cfg_id` int NOT NULL,
            PRIMARY KEY (`collection_id`, `home_cfg_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    /** Enabled collections with their game ids: array of array(collection_id, name, games => int[]). */
    function collections_load(mysqli $db, string $prefix, bool $onlyEnabled = true): array
    {
        collections_ensure_tables($db, $prefix);
        $out = array();
        $res = $db->query("SELECT collection_id, name, enabled FROM `{$prefix}billing_collections`"
            . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort_order, name');
        while ($res && ($r = $res->fetch_assoc())) {
            $out[(int)$r['collection_id']] = array('collection_id' => (int)$r['collection_id'], 'name' => (string)$r['name'],
                'enabled' => (int)$r['enabled'], 'games' => array());
        }
        $res = $db->query("SELECT collection_id, home_cfg_id FROM `{$prefix}billing_collection_games`");
        while ($res && ($r = $res->fetch_assoc())) {
            if (isset($out[(int)$r['collection_id']])) {
                $out[(int)$r['collection_id']]['games'][] = (int)$r['home_cfg_id'];
            }
        }
        return array_values($out);
    }

    function collections_save(mysqli $db, string $prefix, int $id, string $name, array $games, int $enabled = 1): int
    {
        collections_ensure_tables($db, $prefix);
        $name = mb_substr(trim($name), 0, 120);
        if ($name === '') {
            return 0;
        }
        if ($id > 0) {
            $s = $db->prepare("UPDATE `{$prefix}billing_collections` SET name = ?, enabled = ? WHERE collection_id = ?");
            $s->bind_param('sii', $name, $enabled, $id);
            $s->execute();
            $s->close();
        } else {
            $s = $db->prepare("INSERT INTO `{$prefix}billing_collections` (name, enabled, sort_order) VALUES (?, ?, 0)");
            $s->bind_param('si', $name, $enabled);
            $s->execute();
            $id = (int)$db->insert_id;
            $s->close();
        }
        $db->query("DELETE FROM `{$prefix}billing_collection_games` WHERE collection_id = " . (int)$id);
        $ins = $db->prepare("INSERT IGNORE INTO `{$prefix}billing_collection_games` (collection_id, home_cfg_id) VALUES (?, ?)");
        foreach (array_unique(array_map('intval', $games)) as $g) {
            if ($g > 0) {
                $ins->bind_param('ii', $id, $g);
                $ins->execute();
            }
        }
        $ins->close();
        return $id;
    }

    function collections_delete(mysqli $db, string $prefix, int $id): void
    {
        $db->query("DELETE FROM `{$prefix}billing_collection_games` WHERE collection_id = " . (int)$id);
        $db->query("DELETE FROM `{$prefix}billing_collections` WHERE collection_id = " . (int)$id);
    }
}

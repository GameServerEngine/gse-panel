<?php
/* One bounded, global record for the latest public game page viewed. */
if (!function_exists('billing_featured_recent_game_key')) {
    function billing_featured_recent_game_key(mysqli $db, string $prefix): string
    {
        try {
            $result = $db->query("SELECT game_key FROM `{$prefix}billing_featured_recency` WHERE recency_id = 1 LIMIT 1");
            $row = $result ? $result->fetch_assoc() : null;
            return $row ? billing_product_clean_key((string)$row['game_key']) : '';
        } catch (Throwable $e) { return ''; }
    }
}
if (!function_exists('billing_featured_record_view')) {
    function billing_featured_record_view(mysqli $db, string $prefix, string $gameKey): void
    {
        $gameKey = billing_product_clean_key($gameKey);
        if ($gameKey === '') return;
        try {
            $stmt = $db->prepare("INSERT INTO `{$prefix}billing_featured_recency` (recency_id, game_key) VALUES (1, ?) ON DUPLICATE KEY UPDATE game_key = VALUES(game_key), viewed_at = CURRENT_TIMESTAMP");
            if ($stmt) { $stmt->bind_param('s', $gameKey); $stmt->execute(); $stmt->close(); }
        } catch (Throwable $e) { /* Recency must never break ordering. */ }
    }
}

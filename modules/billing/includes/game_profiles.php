<?php
/*
 * Reads the bundled game resource dataset (data/game_resource_profiles.php). Plain functions, no database.
 * placement_estimate.php turns what is found here into requirements; this file only answers
 * "which profile row belongs to this exact game key".
 *
 * Matching is by EXACT game key. There is no matching by prefix or by similar name, because that gave
 * Citadel: Forged with Fire the profile of a Source mod. The only cleaning is: lower case, and a platform
 * suffix (_win32, _lin64 ...) is removed when the key with the suffix is not listed itself.
 */
if (!function_exists('game_profiles_dataset')) {
    /**
     * The whole bundled dataset (version, date, default_evidence, families, general, games). Read once per request.
     * Only tests pass $replace, to try a dataset with a researched game row in it.
     */
    function game_profiles_dataset(?array $replace = null): array
    {
        static $dataset = null;
        if ($replace !== null) {
            $dataset = $replace;
        }
        if ($dataset === null) {
            $dataset = require __DIR__ . '/data/game_resource_profiles.php';
        }
        return $dataset;
    }
}

if (!function_exists('game_profile_find')) {
    /** The dataset row of exactly this game key (platform suffix ignored), or null when the game is not listed. */
    function game_profile_find(string $gameKey): ?array
    {
        $games = game_profiles_dataset()['games'];
        $key = strtolower($gameKey);
        if (isset($games[$key])) {
            return $games[$key];
        }
        $withoutSuffix = preg_replace('/_(win|lin|linux)(32|64)?$/', '', $key);
        return $games[$withoutSuffix] ?? null;
    }
}

if (!function_exists('game_profile_family_name')) {
    /** The family name of a game, or 'general' (the conservative fallback) for a game that is not listed. */
    function game_profile_family_name(string $gameKey): string
    {
        $row = game_profile_find($gameKey);
        return $row === null ? 'general' : (string)$row['family'];
    }
}

if (!function_exists('game_profile_evidence')) {
    /**
     * Where the numbers of a game come from: class (estimated, researched, measured, approved), source, date,
     * confidence, samples, approval. A game row's own evidence beats the family's, which beats the dataset default.
     */
    function game_profile_evidence(string $gameKey): array
    {
        $data = game_profiles_dataset();
        $row = game_profile_find($gameKey);
        $family = $row === null ? 'general' : (string)$row['family'];
        $evidence = $data['default_evidence'];
        if (isset($data['families'][$family]['evidence'])) {
            $evidence = array_merge($evidence, $data['families'][$family]['evidence']);
        }
        if (isset($row['evidence'])) {
            $evidence = array_merge($evidence, $row['evidence']);
        }
        return $evidence;
    }
}

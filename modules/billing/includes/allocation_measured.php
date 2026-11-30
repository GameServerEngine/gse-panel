<?php
/**
 * Measured game requirements: collect, review, approve.
 *
 * game_sample keeps raw rows for only a few hours, so every finished hour the status poller hands those rows to
 * measured_roll_up_hour(). It keeps one small summary row per game + build + operating system + day in
 * game_measurement_day (kept 90 days). The review adds up the last 30 days of one build and compares them with
 * what the game is expected to need now. Nothing is changed until an administrator approves.
 *
 * A measurement is only trusted when: the build is known, the operating system is known, enough samples have
 * players on the server, the newest sample is recent, and the numbers are complete. Idle servers, one sample and
 * unknown occupancy never change a requirement.
 *
 * The pure functions (measured_summarize, measured_merge, measured_review) take arrays and touch no database.
 */

const MEASURED_MIN_ACTIVE_SAMPLES = 30;      // samples with players on the server
const MEASURED_FRESH_SECONDS = 7 * 86400;    // the newest sample must be this recent
const MEASURED_WINDOW_SECONDS = 30 * 86400;  // the review looks at this much history
const MEASURED_KEEP_SECONDS = 90 * 86400;    // summary rows older than this are deleted

/* ---------------------------------------------------------------------------
   Pure functions
--------------------------------------------------------------------------- */

/** The empty summary every other function starts from. */
function measured_empty_summary(): array
{
    return array('idle_samples' => 0, 'active_samples' => 0, 'unknown_samples' => 0, 'max_players' => 0, 'instances' => array(),
        'ram_peak_b' => 0, 'ram_p95_b' => 0, 'cpu_peak' => 0.0, 'cpu_p95' => 0.0, 'install_b' => 0, 'last_sample_at' => 0);
}

/** The 95th percentile of a list of numbers (the value 95% of them are at or below). */
function measured_percentile_95(array $values): float
{
    if (!$values) {
        return 0.0;
    }
    sort($values, SORT_NUMERIC);
    return (float)$values[(int)ceil(count($values) * 0.95) - 1];
}

/**
 * Sums up some samples of ONE game. Each sample is array(instance, state, players, ram_b, cpu_cores, disk_b, sampled_at).
 * Only RUNNING samples count. Peak and P95 come from samples that had players on the server.
 * A running sample with unknown players or missing RAM or CPU is counted as unknown and gives no numbers.
 */
function measured_summarize(array $samples): array
{
    $summary = measured_empty_summary();
    $ramValues = array();
    $cpuValues = array();
    foreach ($samples as $sample) {
        if (($sample['state'] ?? '') === 'RUNNING' && is_numeric($sample['disk_b'] ?? null)) {
            $summary['install_b'] = max($summary['install_b'], (int)$sample['disk_b']);
        }
        if (($sample['state'] ?? '') !== 'RUNNING') {
            continue;
        }
        $complete = is_numeric($sample['players'] ?? null) && is_numeric($sample['ram_b'] ?? null)
            && (float)$sample['ram_b'] > 0 && is_numeric($sample['cpu_cores'] ?? null);
        if (!$complete) {
            $summary['unknown_samples']++;
            continue;
        }
        $summary['last_sample_at'] = max($summary['last_sample_at'], (int)$sample['sampled_at']);
        if ((int)$sample['players'] === 0) {
            $summary['idle_samples']++;
            continue;
        }
        $summary['active_samples']++;
        $summary['max_players'] = max($summary['max_players'], (int)$sample['players']);
        $summary['instances'][(string)$sample['instance']] = true;
        $ramValues[] = (float)$sample['ram_b'];
        $cpuValues[] = (float)$sample['cpu_cores'];
    }
    $summary['instances'] = array_keys($summary['instances']);
    $summary['ram_peak_b'] = $ramValues ? (int)max($ramValues) : 0;
    $summary['ram_p95_b'] = (int)measured_percentile_95($ramValues);
    $summary['cpu_peak'] = $cpuValues ? round(max($cpuValues), 3) : 0.0;
    $summary['cpu_p95'] = round(measured_percentile_95($cpuValues), 3);
    return $summary;
}

/**
 * Joins two summaries. Counts add up, peaks keep the larger. The merged P95 is the larger of the two: the raw
 * samples are gone, so this can only err high, which never lowers a requirement by mistake.
 */
function measured_merge(array $first, array $second): array
{
    $merged = array();
    foreach (array('idle_samples', 'active_samples', 'unknown_samples') as $field) {
        $merged[$field] = $first[$field] + $second[$field];
    }
    foreach (array('max_players', 'ram_peak_b', 'ram_p95_b', 'cpu_peak', 'cpu_p95', 'install_b', 'last_sample_at') as $field) {
        $merged[$field] = max($first[$field], $second[$field]);
    }
    $merged['instances'] = array_values(array_unique(array_merge($first['instances'], $second['instances'])));
    return $merged;
}

/**
 * Judges a summary. $current is the game's present requirement for ONE player slot (the six placement fields);
 * $platforms the operating systems the samples came from; $build the installed build ('' = unknown).
 * Returns reliable (bool), problems (why not, in words), figures (what was measured) and recommended
 * (the six fields, or null when not reliable).
 */
function measured_review(array $summary, array $current, string $build, array $platforms, int $now): array
{
    $problems = array();
    if ($build === '') {
        $problems[] = 'The game build is not set, so measurements cannot be matched to a build.';
    }
    if (!$platforms) {
        $problems[] = 'No measurement has a known operating system.';
    }
    if ($summary['active_samples'] < MEASURED_MIN_ACTIVE_SAMPLES) {
        $problems[] = 'Only ' . $summary['active_samples'] . ' sample(s) with players on the server; at least ' . MEASURED_MIN_ACTIVE_SAMPLES . ' are needed. Idle servers do not count.';
    }
    if (!$summary['instances']) {
        $problems[] = 'No game instance has been measured with players online.';
    }
    if ($summary['active_samples'] > 0 && $summary['unknown_samples'] > $summary['active_samples'] + $summary['idle_samples']) {
        $problems[] = 'Most samples have unknown player counts or incomplete numbers.';
    }
    if ($summary['last_sample_at'] === 0 || $now - $summary['last_sample_at'] > MEASURED_FRESH_SECONDS) {
        $problems[] = 'The newest measurement is older than ' . (MEASURED_FRESH_SECONDS / 86400) . ' days or missing.';
    }
    $figures = $summary + array('platforms' => $platforms, 'build' => $build);
    $reliable = !$problems;
    return array('reliable' => $reliable, 'problems' => $problems, 'figures' => $figures,
        'recommended' => $reliable ? measured_recommend($summary, $current) : null);
}

/**
 * The six requirement numbers a reliable summary suggests. Per-player amounts stay as they are now (the samples
 * cannot separate them); the base is what the P95 usage at the busiest tested occupancy needs beyond them.
 * Disk is the measured install size when known.
 */
function measured_recommend(array $summary, array $current): array
{
    $players = max(1, $summary['max_players']);
    $ramTotalMb = $summary['ram_p95_b'] / 1048576;
    $ramBase = max(0.0, $ramTotalMb - $current['ram_slot_mb'] * $players);
    $cpuBase = max(0.0, $summary['cpu_p95'] - $current['cpu_slot'] * $players);
    $diskGb = $summary['install_b'] > 0 ? $summary['install_b'] / 1073741824 : $current['disk_gb'];
    return array('ram_base_mb' => round($ramBase, 1), 'ram_slot_mb' => (float)$current['ram_slot_mb'],
        'cpu_base' => round($cpuBase, 3), 'cpu_slot' => (float)$current['cpu_slot'],
        'disk_gb' => round($diskGb, 1), 'staging_gb' => (float)$current['staging_gb']);
}

/** True when an approved profile was made for another build than the one installed now. */
function measured_needs_review(?array $profile): bool
{
    return $profile !== null && (int)$profile['approved_at'] > 0 && (string)$profile['approved_build'] !== (string)$profile['current_build'];
}

/** A build label an administrator may type: letters, digits . _ - and nothing else, up to 64 characters. Blank = unknown. */
function measured_valid_build(string $build): bool
{
    return $build === '' || preg_match('/^[A-Za-z0-9._-]{1,64}$/', $build) === 1;
}

/* ---------------------------------------------------------------------------
   Collecting (called by the status poller, once for each finished hour)
--------------------------------------------------------------------------- */

/** Reads one finished hour of game_sample, sums it per game and adds it to that day's summary row. Never throws. */
function measured_roll_up_hour(mysqli $db, string $prefix, int $hourStart): void
{
    try {
        $builds = array();
        $result = $db->query("SELECT ch.game_key, pm.current_build FROM `{$prefix}placement_measured` pm
            JOIN `{$prefix}config_homes` ch ON ch.home_cfg_id = pm.home_cfg_id");
        while ($result && ($row = $result->fetch_assoc())) {
            $builds[$row['game_key']] = (string)$row['current_build'];
        }
        $systems = array();
        $result = $db->query("SELECT remote_server_id, server_os FROM `{$prefix}remote_servers`");
        while ($result && ($row = $result->fetch_assoc())) {
            $systems[(int)$row['remote_server_id']] = $row['server_os'];
        }
        $groups = array();
        $stmt = $db->prepare("SELECT remote_server_id, home_id, game_key, state, players, ram_b, cpu_cores, disk_b, sampled_at
            FROM `{$prefix}game_sample` WHERE sampled_at >= ? AND sampled_at < ? AND home_id > 0 AND game_key <> ''");
        $end = $hourStart + 3600;
        $stmt->bind_param('ii', $hourStart, $end);
        $stmt->execute();
        $samples = $stmt->get_result();
        while ($samples && ($sample = $samples->fetch_assoc())) {
            $system = $systems[(int)$sample['remote_server_id']] ?? '';
            $platform = in_array($system, array('linux', 'windows'), true) ? $system : '';
            $sample['instance'] = $sample['remote_server_id'] . '/' . $sample['home_id'];
            $groups[$sample['game_key']][$builds[$sample['game_key']] ?? ''][$platform][] = $sample;
        }
        $stmt->close();
        foreach ($groups as $gameKey => $byBuild) {
            foreach ($byBuild as $build => $byPlatform) {
                foreach ($byPlatform as $platform => $rows) {
                    measured_add_to_day($db, $prefix, (string)$gameKey, (string)$build, (string)$platform, $hourStart - $hourStart % 86400, measured_summarize($rows));
                }
            }
        }
        $oldest = $hourStart - MEASURED_KEEP_SECONDS;
        $db->query("DELETE FROM `{$prefix}game_measurement_day` WHERE day_start < {$oldest}");
    } catch (Throwable $e) {
        error_log('measured_roll_up_hour failed: ' . $e->getMessage());
    }
}

/** Adds a summary to the day's row (creating it when needed). */
function measured_add_to_day(mysqli $db, string $prefix, string $gameKey, string $build, string $platform, int $dayStart, array $summary): void
{
    $stored = measured_load_day_rows($db, $prefix, $gameKey, $build, $dayStart, $dayStart)[$platform] ?? null;
    $merged = $stored === null ? $summary : measured_merge($stored, $summary);
    $instances = json_encode($merged['instances']);
    $stmt = $db->prepare("REPLACE INTO `{$prefix}game_measurement_day`
        (game_key, build, platform, day_start, idle_samples, active_samples, unknown_samples, max_players, instances_json,
         ram_peak_b, ram_p95_b, cpu_peak, cpu_p95, install_b, last_sample_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('sssiiiiisiiddii', $gameKey, $build, $platform, $dayStart, $merged['idle_samples'], $merged['active_samples'],
        $merged['unknown_samples'], $merged['max_players'], $instances, $merged['ram_peak_b'], $merged['ram_p95_b'],
        $merged['cpu_peak'], $merged['cpu_p95'], $merged['install_b'], $merged['last_sample_at']);
    $stmt->execute();
    $stmt->close();
}

/** Stored day summaries of one game and build between two day starts, one merged summary per operating system. */
function measured_load_day_rows(mysqli $db, string $prefix, string $gameKey, string $build, int $fromDay, int $toDay): array
{
    $found = array();
    $stmt = $db->prepare("SELECT * FROM `{$prefix}game_measurement_day` WHERE game_key = ? AND build = ? AND day_start >= ? AND day_start <= ?");
    $stmt->bind_param('ssii', $gameKey, $build, $fromDay, $toDay);
    $stmt->execute();
    $rows = $stmt->get_result();
    while ($rows && ($row = $rows->fetch_assoc())) {
        $summary = array('idle_samples' => (int)$row['idle_samples'], 'active_samples' => (int)$row['active_samples'],
            'unknown_samples' => (int)$row['unknown_samples'], 'max_players' => (int)$row['max_players'],
            'instances' => json_decode((string)$row['instances_json'], true) ?: array(),
            'ram_peak_b' => (int)$row['ram_peak_b'], 'ram_p95_b' => (int)$row['ram_p95_b'],
            'cpu_peak' => (float)$row['cpu_peak'], 'cpu_p95' => (float)$row['cpu_p95'],
            'install_b' => (int)$row['install_b'], 'last_sample_at' => (int)$row['last_sample_at']);
        $platform = $row['platform'];
        $found[$platform] = isset($found[$platform]) ? measured_merge($found[$platform], $summary) : $summary;
    }
    $stmt->close();
    return $found;
}

/* ---------------------------------------------------------------------------
   Review and approval (Game Catalog)
--------------------------------------------------------------------------- */

/** The game's measured-requirements row (current build and approved numbers), or null. */
function measured_load_profile(mysqli $db, string $prefix, int $homeCfgId): ?array
{
    $stmt = $db->prepare("SELECT * FROM `{$prefix}placement_measured` WHERE home_cfg_id = ?");
    $stmt->bind_param('i', $homeCfgId);
    $stmt->execute();
    $result = $stmt->get_result();
    $row = $result ? $result->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

/**
 * Review of one game for the installed build. $current is the present requirement for one slot (six fields).
 * Only operating systems that are known are used; when a game ran on both, the larger numbers win (never lower).
 */
function measured_review_game(mysqli $db, string $prefix, int $homeCfgId, string $gameKey, array $current, int $now): array
{
    $profile = measured_load_profile($db, $prefix, $homeCfgId);
    $build = (string)($profile['current_build'] ?? '');
    $summary = measured_empty_summary();
    $platforms = array();
    if ($build !== '') {
        $byPlatform = measured_load_day_rows($db, $prefix, $gameKey, $build, $now - MEASURED_WINDOW_SECONDS, $now);
        foreach ($byPlatform as $platform => $platformSummary) {
            if ($platform === '') {
                $summary['unknown_samples'] += $platformSummary['active_samples'] + $platformSummary['idle_samples'] + $platformSummary['unknown_samples'];
                continue;
            }
            $platforms[] = $platform;
            $summary = measured_merge($summary, $platformSummary);
        }
    }
    $review = measured_review($summary, $current, $build, $platforms, $now);
    $review['profile'] = $profile;
    $review['needs_review'] = measured_needs_review($profile);
    return $review;
}

/** Saves the build installed now (blank = unknown). A different build from the approved one flags the profile for review. */
function measured_save_build(mysqli $db, string $prefix, int $homeCfgId, string $build): string
{
    $build = trim($build);
    if (!measured_valid_build($build)) {
        return 'The build may only use letters, digits, dots, dashes and underscores (64 characters at most).';
    }
    $stmt = $db->prepare("INSERT INTO `{$prefix}placement_measured` (home_cfg_id, current_build) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE current_build = VALUES(current_build)");
    $stmt->bind_param('is', $homeCfgId, $build);
    $stmt->execute();
    $stmt->close();
    return '';
}

/**
 * Approve Measured: stores the recommended numbers of a RELIABLE review and switches the game to MEASURED mode.
 * Returns '' on success or the reason nothing was changed. The caller re-evaluates availability afterwards.
 */
function measured_approve(mysqli $db, string $prefix, int $homeCfgId, string $gameKey, array $review, int $userId, int $now): string
{
    if (!$review['reliable'] || $review['recommended'] === null) {
        return 'The measurements are not reliable enough to approve: ' . implode(' ', $review['problems']);
    }
    $numbers = $review['recommended'];
    $build = (string)$review['figures']['build'];
    $evidence = json_encode(array('active_samples' => $review['figures']['active_samples'], 'max_players' => $review['figures']['max_players'],
        'ram_peak_b' => $review['figures']['ram_peak_b'], 'ram_p95_b' => $review['figures']['ram_p95_b'],
        'cpu_peak' => $review['figures']['cpu_peak'], 'cpu_p95' => $review['figures']['cpu_p95'],
        'platforms' => $review['figures']['platforms'], 'last_sample_at' => $review['figures']['last_sample_at']));
    $stmt = $db->prepare("UPDATE `{$prefix}placement_measured` SET approved_build = ?, ram_base_mb = ?, ram_slot_mb = ?, cpu_base = ?,
        cpu_slot = ?, disk_gb = ?, staging_gb = ?, evidence_json = ?, approved_by = ?, approved_at = ? WHERE home_cfg_id = ?");
    $stmt->bind_param('sddddddsiii', $build, $numbers['ram_base_mb'], $numbers['ram_slot_mb'], $numbers['cpu_base'], $numbers['cpu_slot'],
        $numbers['disk_gb'], $numbers['staging_gb'], $evidence, $userId, $now, $homeCfgId);
    $stmt->execute();
    $stmt->close();
    // The mode lives with the other requirement settings; manual numbers already saved are kept.
    $stmt = $db->prepare("INSERT INTO `{$prefix}placement_requirements` (home_cfg_id, mode, updated_at) VALUES (?, 'measured', ?)
        ON DUPLICATE KEY UPDATE mode = 'measured', updated_at = VALUES(updated_at)");
    $stmt->bind_param('ii', $homeCfgId, $now);
    $stmt->execute();
    $stmt->close();
    return '';
}

/**
 * The six requirement numbers the game uses before measurements: the family or general default, with the
 * administrator's manual numbers on top when the mode is manual. The review compares measurements with these.
 */
function measured_current_fields(string $gameKey, ?array $requirementRow, ?array $generalRow): array
{
    $family = placement_game_family($gameKey);
    $fields = $family === null ? placement_general_fallback($generalRow) : placement_family_requirement($family);
    if (($requirementRow['mode'] ?? '') === 'manual') {
        foreach ($fields as $name => $value) {
            if (isset($requirementRow[$name]) && is_numeric($requirementRow[$name])) {
                $fields[$name] = (float)$requirementRow[$name];
            }
        }
    }
    return $fields;
}

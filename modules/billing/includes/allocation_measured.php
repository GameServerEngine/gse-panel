<?php
/**
 * Measured game usage: collect it and show it as a hint. It never changes a requirement by itself.
 *
 * game_sample keeps raw rows for only a few hours, so every finished hour the status poller hands those rows to
 * measured_roll_up_hour(). It keeps one small summary row per game + operating system + day in
 * game_measurement_day (kept 90 days). The Game Catalog review table shows the RAM seen in the last 30 days next to
 * the RAM box ("seen: 2.1 GB"). The administrator decides what number to save.
 *
 * Only samples with players on the server count for the hint, because an idle server says little about real use.
 *
 * The pure functions (measured_summarize, measured_merge) take arrays and touch no database.
 */

const MEASURED_WINDOW_SECONDS = 30 * 86400;  // the hint looks at this much history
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
 * CPU is summed up and stored, but nothing decides on it.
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
 * samples are gone, so this can only err high.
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

/** "2.1 GB" from bytes, for the "seen" hint. */
function measured_gb_text(int $bytes): string
{
    return number_format($bytes / 1073741824, 1, '.', '') . ' GB';
}

/* ---------------------------------------------------------------------------
   Collecting (called by the status poller, once for each finished hour)
--------------------------------------------------------------------------- */

/** Reads one finished hour of game_sample, sums it per game and adds it to that day's summary row. Never throws. */
function measured_roll_up_hour(mysqli $db, string $prefix, int $hourStart): void
{
    try {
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
            $groups[$sample['game_key']][$platform][] = $sample;
        }
        $stmt->close();
        foreach ($groups as $gameKey => $byPlatform) {
            foreach ($byPlatform as $platform => $rows) {
                measured_add_to_day($db, $prefix, (string)$gameKey, (string)$platform, $hourStart - $hourStart % 86400, measured_summarize($rows));
            }
        }
        $oldest = $hourStart - MEASURED_KEEP_SECONDS;
        $db->query("DELETE FROM `{$prefix}game_measurement_day` WHERE day_start < {$oldest}");
    } catch (Throwable $e) {
        error_log('measured_roll_up_hour failed: ' . $e->getMessage());
    }
}

/** Adds a summary to the day's row (creating it when needed). The build column is kept for old rows and is always ''. */
function measured_add_to_day(mysqli $db, string $prefix, string $gameKey, string $platform, int $dayStart, array $summary): void
{
    $stored = measured_load_day_row($db, $prefix, $gameKey, $platform, $dayStart);
    $merged = $stored === null ? $summary : measured_merge($stored, $summary);
    $instances = json_encode($merged['instances']);
    $stmt = $db->prepare("REPLACE INTO `{$prefix}game_measurement_day`
        (game_key, build, platform, day_start, idle_samples, active_samples, unknown_samples, max_players, instances_json,
         ram_peak_b, ram_p95_b, cpu_peak, cpu_p95, install_b, last_sample_at)
        VALUES (?, '', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('ssiiiiisiiddii', $gameKey, $platform, $dayStart, $merged['idle_samples'], $merged['active_samples'],
        $merged['unknown_samples'], $merged['max_players'], $instances, $merged['ram_peak_b'], $merged['ram_p95_b'],
        $merged['cpu_peak'], $merged['cpu_p95'], $merged['install_b'], $merged['last_sample_at']);
    $stmt->execute();
    $stmt->close();
}

/** The stored summary of one game, operating system and day, or null when there is none yet. */
function measured_load_day_row(mysqli $db, string $prefix, string $gameKey, string $platform, int $dayStart): ?array
{
    $stmt = $db->prepare("SELECT * FROM `{$prefix}game_measurement_day` WHERE game_key = ? AND build = '' AND platform = ? AND day_start = ?");
    $stmt->bind_param('ssi', $gameKey, $platform, $dayStart);
    $stmt->execute();
    $rows = $stmt->get_result();
    $row = $rows ? $rows->fetch_assoc() : null;
    $stmt->close();
    if (!$row) {
        return null;
    }
    return array('idle_samples' => (int)$row['idle_samples'], 'active_samples' => (int)$row['active_samples'],
        'unknown_samples' => (int)$row['unknown_samples'], 'max_players' => (int)$row['max_players'],
        'instances' => json_decode((string)$row['instances_json'], true) ?: array(),
        'ram_peak_b' => (int)$row['ram_peak_b'], 'ram_p95_b' => (int)$row['ram_p95_b'],
        'cpu_peak' => (float)$row['cpu_peak'], 'cpu_p95' => (float)$row['cpu_p95'],
        'install_b' => (int)$row['install_b'], 'last_sample_at' => (int)$row['last_sample_at']);
}

/* ---------------------------------------------------------------------------
   The hint on the review table
--------------------------------------------------------------------------- */

/**
 * The RAM seen per game in the last 30 days, as game_key => bytes (the largest daily P95 of samples with players on).
 * Games with no such samples are not listed. One query for the whole table.
 */
function measured_seen_ram_by_game(mysqli $db, string $prefix, int $now): array
{
    $seen = array();
    try {
        $since = $now - MEASURED_WINDOW_SECONDS;
        $stmt = $db->prepare("SELECT game_key, MAX(ram_p95_b) AS ram_b FROM `{$prefix}game_measurement_day`
            WHERE day_start >= ? AND active_samples > 0 GROUP BY game_key");
        $stmt->bind_param('i', $since);
        $stmt->execute();
        $rows = $stmt->get_result();
        while ($rows && ($row = $rows->fetch_assoc())) {
            $seen[(string)$row['game_key']] = (int)$row['ram_b'];
        }
        $stmt->close();
    } catch (Throwable $e) {
        error_log('measured_seen_ram_by_game failed: ' . $e->getMessage());
    }
    return $seen;
}

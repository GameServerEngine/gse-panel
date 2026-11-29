<?php
/*
 * Placement by estimate: allow unless proven otherwise.
 *
 * A machine that nobody has benchmarked yet (no calibration, or the temporary "bootstrap" purpose), and a game on
 * a calibrated machine that has no approved profile yet, are judged here. Missing data is not a reason to refuse an
 * order:
 *   - no reading of the machine, or a reading that is old: not proof of anything, the order is allowed;
 *   - a game nobody has measured or guessed: it needs 0 and counts as installed;
 *   - a game with an initial guess (below): the guess is what it is expected to need, until measurements replace it.
 * An order is refused only when the machine is proven unable to take it: a fresh reading says it is not
 * answering, or its RAM, disk or CPU use plus what the game is expected to need (and what other reserved orders
 * need) is over the limits set on the Game Catalog page.
 *
 * placement_estimate_decide() is plain logic with no database, so it is unit tested directly.
 */
if (!defined('PLACEMENT_ESTIMATE_SAMPLE_FRESH')) {
    define('PLACEMENT_ESTIMATE_SAMPLE_FRESH', 600); // seconds: a machine reading older than this proves nothing
}

if (!function_exists('placement_guess_families')) {
    /**
     * INITIAL GUESSES of what a game server needs, by kind of game. They are expectations, not measurements, and
     * exist so capacity is not oversold while there is no data. Per family: RAM in MB (base, then per player
     * slot), install size in GB, CPU cores (base, then per player slot). One place to edit.
     */
    function placement_guess_families(): array
    {
        return array(
            //               ram_mb  per_slot  disk_gb  cpu    per_slot
            'goldsrc'    => array(256,    8,      2.0,   0.25,  0.01),  // CS 1.6, DoD, Half-Life mods
            'quake3'     => array(256,    6,      2.0,   0.25,  0.01),  // Urban Terror, Quake 3 and friends
            'cod'        => array(512,   12,      4.0,   0.50,  0.02),  // Call of Duty 1 to 4
            'source'     => array(1024,  24,     15.0,   1.00,  0.03),  // CS:S, TF2, HL2DM, L4D, DoD:S, ...
            'garrysmod'  => array(1536,  32,      8.0,   1.00,  0.04),
            'csgo'       => array(1536,  24,     35.0,   1.00,  0.04),
            'cs2'        => array(3072,  40,     66.2,   2.00,  0.05),  // 71,106,011,864 bytes installed
            'minecraft'  => array(2048,  64,      2.0,   1.00,  0.05),
            'modpack'    => array(4096,  64,      4.0,   2.00,  0.05),  // Feed The Beast and other modpacks
            'arma2'      => array(2048,  30,      8.0,   1.50,  0.03),  // Arma 2, OA, CO, DayZ mod
            'arma3'      => array(4096,  40,     20.0,   2.00,  0.04),
            'dayz'       => array(6144,  40,     20.0,   2.00,  0.04),  // DayZ standalone
            'rust'       => array(6144,  30,     15.0,   2.00,  0.04),
            'ark'        => array(8192,  80,     60.0,   2.00,  0.05),  // ARK, Atlas
            'survival'   => array(4096,  70,     15.0,   2.00,  0.05),  // 7 Days to Die, Eco, Empyrion, Conan Exiles
            'light_misc' => array(1024,  16,      4.0,   1.00,  0.03),  // Battlefield 2, AvP, Assetto Corsa, FiveM, ...
            'voice'      => array(128,    0,      0.2,   0.10,  0.00),  // TeamSpeak, Mumble
        );
    }
}

if (!function_exists('placement_game_family')) {
    /** The family of a game key (platform suffixes like _win32 are ignored), or null when nothing is known. */
    function placement_game_family(string $gameKey): ?string
    {
        $k = preg_replace('/_(win|lin|linux)(32|64)?$/', '', strtolower($gameKey));
        $rules = array(
            'cs2' => '/^cs2$/',
            'csgo' => '/^csgo/',
            'garrysmod' => '/^garrysmod/',
            'goldsrc' => '/^(cstrike|czero|cspromod|cs16|cs2d|dod|hldm|hl1|tfc|valve|ricochet|svencoop|brainbread)$/',
            'quake3' => '/^(urban_terror|ut4|quake|q3|et|etqw|wolfet|nexuiz|xonotic|openarena|warsow|alienarena)/',
            'cod' => '/^(callofduty|cod)/',
            'source' => '/^(css|dods|hl2dm|tf2|l4d|left4dead|insurgency|doi|brainbread2|nmrih|zps|fof|synergy|dystopia|pvkii|hidden|ageofchivalry|bmdm|obsidian|cstrike_source)/',
            'modpack' => '/^(feedthebeast|ftb|tekkit)/',
            'minecraft' => '/^(minecraft|bukkit|spigot|craftbukkit|paper|mc)/',
            'arma3' => '/^arma3/',
            'arma2' => '/^(arma2|dayzmod|dayzepoch|arma2oa|arma2co)/',
            'dayz' => '/^dayz/',
            'rust' => '/^rust/',
            'ark' => '/^(ark|atlas)/',
            'survival' => '/^(7daystodie|eco|empyrion|conanexiles|valheim|colonysurvival|projectzomboid|unturned|stationeers)/',
            'voice' => '/^(ts3|teamspeak|mumble|ventrilo)/',
            'light_misc' => '/^(bf2|bfbc2|aliensvspredator|avp|assettocorsa|fivem|citadelfwf|bf1942|bfv)/',
        );
        foreach ($rules as $family => $regex) {
            if (preg_match($regex, $k)) {
                return $family;
            }
        }
        return null;
    }
}

if (!function_exists('placement_guess_demand')) {
    /** What a game server with $slots player slots is expected to need. A game nobody knows needs 0. */
    function placement_guess_demand(string $gameKey, int $slots): array
    {
        $family = placement_game_family($gameKey);
        if ($family === null) {
            return array('ram_bytes' => 0, 'disk_bytes' => 0, 'cpu_cores' => 0.0, 'source' => 'none');
        }
        list($ramMb, $ramSlotMb, $diskGb, $cpu, $cpuSlot) = placement_guess_families()[$family];
        $slots = max(0, $slots);
        return array(
            'ram_bytes' => (int)round(($ramMb + $ramSlotMb * $slots) * 1048576),
            'disk_bytes' => $family === 'cs2' ? 71106011864 : (int)round($diskGb * 1073741824),
            'cpu_cores' => round($cpu + $cpuSlot * $slots, 3),
            'source' => 'guess:' . $family,
        );
    }
}

if (!function_exists('placement_estimate_decide')) {
    /**
     * '' when the order is allowed, else why not. $sample is the machine's latest status sample (sampled_at, is_up,
     * cores, cpu_pct, mem_total_b, mem_used_b, disk_total_b, disk_used_b) or null. $demand is what the game is
     * expected to need, $held what other reserved orders on the machine need (ram_bytes, disk_bytes, cpu_cores),
     * $limits the headroom percentages (cpu, ram, disk).
     */
    function placement_estimate_decide(?array $sample, array $demand, array $held, array $limits, int $now): string
    {
        if ($sample === null) {
            return ''; // no reading: not proof of anything
        }
        $age = $now - (int)($sample['sampled_at'] ?? 0);
        if ($age < 0 || $age > PLACEMENT_ESTIMATE_SAMPLE_FRESH) {
            return ''; // an old reading proves nothing either
        }
        if (array_key_exists('is_up', $sample) && $sample['is_up'] !== null && (int)$sample['is_up'] !== 1) {
            return 'the machine is not answering';
        }
        $num = function ($v) { return ($v !== null && $v !== '' && is_numeric($v)) ? (float)$v : null; };

        $total = $num($sample['mem_total_b'] ?? null);
        $used = $num($sample['mem_used_b'] ?? null);
        if ($total !== null && $total > 0 && $used !== null
            && $used + (float)($held['ram_bytes'] ?? 0) + (float)($demand['ram_bytes'] ?? 0) > $total * (float)($limits['ram'] ?? 100) / 100) {
            return 'not enough RAM left (estimated)';
        }
        $total = $num($sample['disk_total_b'] ?? null);
        $used = $num($sample['disk_used_b'] ?? null);
        if ($total !== null && $total > 0 && $used !== null
            && $used + (float)($held['disk_bytes'] ?? 0) + (float)($demand['disk_bytes'] ?? 0) > $total * min(100.0, (float)($limits['disk'] ?? 100)) / 100) {
            return 'not enough disk left (estimated)';
        }
        $cores = $num($sample['cores'] ?? null);
        $cpu = $num($sample['cpu_pct'] ?? null);
        if ($cores !== null && $cores > 0 && $cpu !== null
            && $cpu + 100 * ((float)($held['cpu_cores'] ?? 0) + (float)($demand['cpu_cores'] ?? 0)) / $cores > (float)($limits['cpu'] ?? 100)) {
            return 'not enough CPU left (estimated)';
        }
        return '';
    }
}

if (!function_exists('placement_estimate')) {
    /** The database part: reads the machine's latest sample and the reservations, decides, and keeps the reservation. */
    function placement_estimate(mysqli $db, string $prefix, array $o, int $slots, int $invoiceId, int $expires): string
    {
        $sid = (int)$o['remote_server_id'];
        $id = (int)$o['offer_id'];
        $lock = $expires ? ' FOR UPDATE' : '';
        $sample = $db->query("SELECT sampled_at, is_up, cores, cpu_pct, mem_total_b, mem_used_b, disk_total_b, disk_used_b
            FROM `{$prefix}status_sample` WHERE remote_server_id=$sid ORDER BY sampled_at DESC LIMIT 1")->fetch_assoc() ?: null;
        $held = array('ram_bytes' => 0, 'disk_bytes' => 0, 'cpu_cores' => 0.0);
        $res = $db->query("SELECT invoice_id,offer_id,slots,demand_json FROM `{$prefix}placement_hold`
            WHERE remote_server_id=$sid AND expires_at >= UNIX_TIMESTAMP()" . $lock);
        while ($row = $res->fetch_assoc()) {
            if ($invoiceId && (int)$row['invoice_id'] === $invoiceId) {
                if ((int)$row['offer_id'] !== $id || (int)$row['slots'] !== $slots) {
                    return 'reservation mismatch';
                }
                continue;
            }
            $d = json_decode((string)$row['demand_json'], true);
            foreach (array('ram_bytes', 'disk_bytes', 'cpu_cores') as $k) {
                if (is_array($d) && isset($d[$k]) && is_numeric($d[$k])) { // a hold in another format counts as 0
                    $held[$k] += (float)$d[$k];
                }
            }
        }
        $demand = placement_guess_demand((string)($o['game_key'] ?? ''), $slots);
        $why = placement_estimate_decide($sample, $demand, $held, storefront_load_headroom($db, $prefix), time());
        if ($why !== '' || !$expires) {
            return $why;
        }
        if ($invoiceId <= 0) {
            return 'missing invoice';
        }
        $prior = $db->query("SELECT remote_server_id,offer_id,slots FROM `{$prefix}placement_hold`
            WHERE invoice_id=$invoiceId FOR UPDATE")->fetch_assoc();
        if ($prior && ((int)$prior['remote_server_id'] !== $sid || (int)$prior['offer_id'] !== $id || (int)$prior['slots'] !== $slots)) {
            return 'invoice already bound to a different allocation';
        }
        $json = json_encode(array('mode' => 'estimate-v1', 'ram_bytes' => $demand['ram_bytes'], 'disk_bytes' => $demand['disk_bytes'],
            'cpu_cores' => $demand['cpu_cores'], 'source' => $demand['source']), JSON_THROW_ON_ERROR);
        $stmt = $db->prepare("INSERT INTO `{$prefix}placement_hold`
            (invoice_id,remote_server_id,offer_id,slots,expires_at,demand_json) VALUES (?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE expires_at=GREATEST(expires_at,VALUES(expires_at)),demand_json=VALUES(demand_json)");
        $stmt->bind_param('iiiiis', $invoiceId, $sid, $id, $slots, $expires, $json);
        return $stmt->execute() ? '' : 'reservation failed';
    }
}

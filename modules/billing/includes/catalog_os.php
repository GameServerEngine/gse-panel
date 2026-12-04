<?php
/**
 * The OS rule for the game catalog.
 *
 * A game's XML has an <os> tag with a <windows> and/or a <linux> child. A game may only be
 * offered on an agent whose OS (remote_servers.server_os: linux or windows; anything else is unknown and refused) is one of those.
 * Missing or unreadable configurations cannot be ordered; valid legacy XML without OS blocks keeps its existing behavior.
 */
if (!function_exists('catalog_game_os_list')) {
    /** The OS names a game's XML supports, for example array('windows', 'linux'). Empty when unknown. */
    function catalog_game_os_list(string $configFile): array
    {
        static $cache = array();
        if (isset($cache[$configFile])) {
            return $cache[$configFile];
        }
        $found = array();
        $path = dirname(__DIR__, 2) . '/config_games/server_configs/' . basename($configFile);
        if ($configFile !== '' && is_file($path)) {
            $xml = @simplexml_load_file($path, 'SimpleXMLElement', LIBXML_NONET);
            if ($xml === false) {
                return $cache[$configFile] = array('invalid');
            }
            if ($xml !== false && isset($xml->os)) {
                foreach ($xml->os->children() as $child) {
                    $name = strtolower($child->getName());
                    if ($name === 'windows' || $name === 'linux') {
                        $found[$name] = $name;
                    }
                }
            }
        }
        $cache[$configFile] = array_values($found);
        return $cache[$configFile];
    }
}

if (!function_exists('catalog_agent_os')) {
    /** 'windows', 'linux' or 'unknown' from a remote_servers.server_os value. An empty or unrecognised OS is unknown and never matches a game. */
    function catalog_agent_os(string $serverOs): string
    {
        $value = strtolower(trim($serverOs));
        if (strpos($value, 'win') === 0) {
            return 'windows';
        }
        if (strpos($value, 'lin') === 0) {
            return 'linux';
        }
        return 'unknown';
    }
}

if (!function_exists('catalog_os_matches')) {
    /** True when an agent with this server_os can run a game that supports $gameOs. */
    function catalog_os_matches(array $gameOs, string $serverOs): bool
    {
        $agentOs = catalog_agent_os($serverOs);
        return $agentOs !== 'unknown' && (!$gameOs || in_array($agentOs, $gameOs, true));
    }
}

if (!function_exists('catalog_offer_os_reason')) {
    /** Why an offer's agent cannot run its game, or '' when the OS matches. $offer needs home_cfg_file and server_os. */
    function catalog_offer_os_reason(array $offer): string
    {
        $file = (string)($offer['home_cfg_file'] ?? '');
        if ($file === '' || !is_file(dirname(__DIR__, 2) . '/config_games/server_configs/' . basename($file))) {
            return 'Game configuration has been removed; administrator review is required';
        }
        if (catalog_configuration_retired($file)) {
            return 'Game configuration is retired from new orders';
        }
        $gameOs = catalog_game_os_list($file);
        if (in_array('invalid', $gameOs, true)) {
            return 'Game configuration cannot be parsed; administrator review is required';
        }
        if (catalog_os_matches($gameOs, (string)($offer['server_os'] ?? ''))) {
            return '';
        }
        if (catalog_agent_os((string)($offer['server_os'] ?? '')) === 'unknown') {
            return 'The server\'s operating system is not known';
        }
        return catalog_os_missing_reason($gameOs);
    }
}

if (!function_exists('catalog_os_missing_reason')) {
    /** The text shown when no agent at a location matches the game, for example "No Windows server at this location". */
    function catalog_os_missing_reason(array $gameOs): string
    {
        $names = array();
        foreach ($gameOs as $os) {
            $names[] = ucfirst($os);
        }
        return 'No ' . implode(' or ', $names) . ' server at this location';
    }
}

/** One database lookup per configuration per request; no filesystem catalog scan on storefront requests. */
function catalog_configuration_retired(string $file): bool
{
    global $db, $table_prefix;
    static $cache = array();
    if ($file === '' || !is_object($db)) return false;
    if (isset($cache[$file])) return $cache[$file];
    try {
        require_once dirname(__DIR__, 2) . '/config_games/configuration_sync.php';
        $connection = method_exists($db, 'getMysqli') ? $db->getMysqli() : $db;
        $prefix = method_exists($db, 'getTablePrefix') ? $db->getTablePrefix() : ($table_prefix ?? '');
        configuration_prefix($prefix);
        $rows = configuration_query($connection, "SELECT retired_at FROM `{$prefix}configuration_import` WHERE xml_file = ?", array($file));
        return $cache[$file] = !empty($rows[0]['retired_at']);
    } catch (Throwable $e) {
        return false; // Existing installations can upgrade before the new tracking table is created.
    }
}

if (!function_exists('catalog_game_max_players')) {
    /** Player cap a game's XML declares (<max_user_amount>); 0 when the XML sets none. */
    function catalog_game_max_players(string $configFile): int
    {
        static $cache = array();
        if (isset($cache[$configFile])) {
            return $cache[$configFile];
        }
        $max = 0;
        $path = dirname(__DIR__, 2) . '/config_games/server_configs/' . basename($configFile);
        if ($configFile !== '' && is_file($path)) {
            $xml = @simplexml_load_file($path, 'SimpleXMLElement', LIBXML_NONET);
            if ($xml !== false && isset($xml->max_user_amount)) {
                $max = max(0, (int)$xml->max_user_amount);
            } elseif ($xml !== false) {
                // Some games declare the cap inside their per-OS block instead of at the top level.
                foreach ((array)$xml->xpath('//max_user_amount') as $node) {
                    $max = max($max, (int)$node);
                }
            }
        }
        return $cache[$configFile] = $max;
    }
}

if (!function_exists('catalog_offer_apply_game_cap')) {
    /** Clamp an offer's slot range to the game's XML player cap. Offers keep their own lower limit. */
    function catalog_offer_apply_game_cap(array $offer): array
    {
        $cap = catalog_game_max_players((string)($offer['home_cfg_file'] ?? ''));
        if ($cap > 0) {
            $offer['slot_max_qty'] = min((int)$offer['slot_max_qty'], $cap);
            $offer['slot_min_qty'] = min((int)$offer['slot_min_qty'], $offer['slot_max_qty']);
        }
        return $offer;
    }
}

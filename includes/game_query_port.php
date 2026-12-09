<?php
/*
 * The query port of a game server, from its game XML (the OS section read_server_config returns).
 *
 * The port the panel puts on the start command is the one the game answers queries on, so it comes
 * first: the QUERY_PORT / QUERYPORT entry of <reserve_ports> (game port + offset). Then the older
 * <query_port> tag. Without either, the game answers queries on its game port.
 */

if (!function_exists('xml_query_port_offset')) {
	/** The query port's offset from the game port set in the XML, or null when the XML sets none. */
	function xml_query_port_offset($server_xml)
	{
		if (isset($server_xml->reserve_ports->port)) {
			foreach ($server_xml->reserve_ports->port as $port) {
				if (preg_match('/^QUERY_?PORT$/i', (string)$port['id'])) {
					$value = (int)trim((string)$port);
					return (string)$port['type'] === 'subtract' ? -$value : $value;
				}
			}
		}
		if (isset($server_xml->query_port) && trim((string)$server_xml->query_port) !== '') {
			$value = (int)trim((string)$server_xml->query_port);
			return (string)$server_xml->query_port['type'] === 'subtract' ? -$value : $value;
		}
		return null;
	}
}

if (!function_exists('get_query_port')) {
	function get_query_port($server_xml, $server_port)
	{
		$offset = xml_query_port_offset($server_xml);
		return (int)$server_port + ($offset === null ? 0 : $offset);
	}
}

if (!function_exists('reserved_port_values')) {
	/**
	 * Every <reserve_ports> entry of a game XML as id => port, the number the start command gets for
	 * %ID% (game port plus the offset, or minus it for type="subtract"). cfg_text_replace.php offers
	 * these as keys, so a config file can be told the same port the start line uses.
	 */
	function reserved_port_values($server_xml, $server_port)
	{
		$values = array();
		if (!isset($server_xml->reserve_ports->port)) {
			return $values;
		}
		foreach ($server_xml->reserve_ports->port as $port) {
			$id = (string)$port['id'];
			if ($id === '') {
				continue;
			}
			$offset = (int)trim((string)$port);
			$values[$id] = (int)$server_port + ((string)$port['type'] === 'add' ? $offset : -$offset);
		}
		return $values;
	}
}

/**
 * Game queries (LGSL, GameQ, TeamSpeak 3 ServerQuery) only add hostname, map and players.
 * They are off unless the panel setting "game_query_enabled" is 1, and they never decide
 * whether a server is running: that comes from the agent only.
 */
if (!function_exists('game_query_enabled')) {
	function game_query_enabled()
	{
		global $settings;
		return isset($settings['game_query_enabled']) && (string)$settings['game_query_enabled'] === '1';
	}
}

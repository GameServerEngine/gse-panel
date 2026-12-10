<?php
/*
 * GSP / GSP – Config Games XML tag descriptions
 *
 * Each entry maps an XML element name to an array with:
 *   'desc'    – Short human-readable description of what the element does.
 *   'options' – (optional) array of allowed values with labels.
 *   'example' – (optional) A short illustrative value.
 *
 * Sourced from the GSP XML documentation and the schema in
 * modules/config_games/schema_server_config.xml.
 */

/**
 * Return the description map for all known game-config XML tags.
 *
 * @return array<string, array{desc: string, options?: array<string,string>, example?: string}>
 */
function config_games_tag_descriptions(): array
{
    return [
        'game_key' => [
            'desc'    => 'Unique lowercase identifier for this game configuration. Used internally to link homes, mods, and Workshop profiles.',
            'example' => 'arma3_linux64',
        ],
        'protocol' => [
            'desc'    => 'Query protocol used to monitor server status.',
            'options' => [
                'lgsl'  => 'LGSL – Lightweight Game Server Library',
                'gameq' => 'GameQ – PHP-based multi-protocol server query',
                ''      => 'None (server is not queryable)',
            ],
        ],
        'lgsl_query_name' => [
            'desc'    => 'LGSL type string identifying the game in the LGSL library (only used when protocol is "lgsl").',
            'example' => 'arma3',
        ],
        'gameq_query_name' => [
            'desc'    => 'GameQ protocol name identifying the game (only used when protocol is "gameq").',
            'example' => 'arma3',
        ],
        'installer' => [
            'desc'    => 'How the game files are installed and updated. The game XML and the agent operating system decide the method; there is no customer or admin selector. A platform block (os/linux or os/windows) may set its own installer, which replaces this one.',
            'options' => [
                'steamcmd' => 'SteamCMD: installs the Steam application ID found in each mod installer_name',
                'steam'    => 'SteamCMD (older spelling, same as steamcmd)',
                'rsync'    => 'rsync from the private file repository, using rsync_source',
                ''         => 'None (manual installation, files supplied separately)',
            ],
        ],
        'installer_name' => [
            'desc'    => 'Inside a mod: the Steam application ID (a positive number) that SteamCMD installs. Only used when the installer is steamcmd. The game key or mod key is never used in its place.',
            'example' => '740',
        ],
        'installer_login' => [
            'desc'    => 'Inside a mod: the Steam login used by SteamCMD. "anonymous" for games that allow it; when absent the configured Steam account is used. Never put a password in the XML.',
            'example' => 'anonymous',
        ],
        'rsync_source' => [
            'desc'    => 'Complete rsync URL of the game files for this platform. Only used when the installer is rsync. It must be rsync://files.vpn.isaserver.net/repository/games/<repository-key>/<linux|windows>/ with a trailing slash, and the folder must match the platform. The repository key may differ from the game key. Never built from customer input.',
            'example' => 'rsync://files.vpn.isaserver.net/repository/games/urban_terror_4/linux/',
        ],
        'rsync_protect' => [
            'desc'    => 'Customer data an rsync install or update must not overwrite. One relative path per line; a folder ending in / protects its contents. Missing protected files are still installed. Not the same as lock_files.',
            'example' => "server.cfg\nconfig/server.ini\nsaves/",
        ],
        'game_name' => [
            'desc'    => 'Display name shown in the panel UI for this game.',
            'example' => 'Arma 3',
        ],
        'server_exec_name' => [
            'desc'    => 'Filename of the server executable (without path). The panel uses this to detect whether the server process is running.',
            'example' => 'arma3server_x64',
        ],
        'query_port' => [
            'desc'    => 'Number added to (or taken from) the game port to get the port the panel queries for server status. The type attribute says which.',
            'example' => '1',
        ],
        'exe' => [
            'desc'    => 'The server executable or start script for this operating system. Set only inside the Windows or Linux block.',
            'example' => 'srcds_run',
        ],
        'cli_template' => [
            'desc'    => 'Command-line template used to launch the server. Supports placeholder tokens such as %ip%, %port%, %slots%.',
            'example' => '-ip=%ip% -port=%port% -maxPlayers=%slots%',
        ],
        'cli_params' => [
            'desc'    => 'The values the panel puts on the command line when it starts the server, one cli_param row for each (IP, port, map, player slots and so on).',
        ],
        'reserve_ports' => [
            'desc'    => 'Extra ports this server needs besides the game port. The panel keeps them free for this server. One port row for each.',
        ],
        'cli_allow_chars' => [
            'desc'    => 'Extra characters that are safe to include in command-line parameter values (extends the default whitelist).',
            'example' => '@_-.',
        ],
        'maps_location' => [
            'desc'    => 'Path inside the server directory where map files are stored. The panel uses this to populate map-selection dropdowns.',
            'example' => 'Maps',
        ],
        'map_list' => [
            'desc'    => 'Path of the text file in the server folder that lists the maps (one map per line). The panel reads it to fill the map drop-down.',
            'example' => 'cstrike/mapcycle.txt',
        ],
        'console_log' => [
            'desc'    => 'Relative path to the server log file that the panel displays in the console viewer.',
            'example' => 'logs/console.log',
        ],
        'exe_location' => [
            'desc'    => 'Subdirectory within the server installation where the executable resides. Leave empty if the executable is at the root.',
            'example' => 'Binaries/Win64',
        ],
        'max_user_amount' => [
            'desc'    => 'Maximum player slots the panel will allow for this game type. Enforced in the panel UI when creating or editing a server.',
            'example' => '64',
        ],
        'control_protocol' => [
            'desc'    => 'Protocol used to send RCON/admin commands to the running server.',
            'options' => [
                'rcon'   => 'RCON for Half-Life and Quake 1/2/3',
                'rcon2'  => 'RCON for Source games',
                'lcon'   => 'Legacy console',
                'armabe' => 'Arma 2 BattlEye',
            ],
        ],
        'control_protocol_type' => [
            'desc'    => 'Which generation of the control protocol the game speaks.',
            'options' => [
                'new' => 'Half-Life 1.1.0.6 or newer',
                'old' => 'Quake 1/2/3 or old Half-Life',
            ],
        ],
        'mods' => [
            'desc'    => 'The game variants (mods) a server can run. Every game needs at least one mod, for example Default.',
        ],
        'replace_texts' => [
            'desc'    => 'Rules that write panel values (port, name, slots) into the game\'s own config files before it starts.',
        ],
        'server_params' => [
            'desc'    => 'Settings the customer can change in the panel (checkboxes, lists, text) that become command-line parameters. Use group to bundle related ones.',
        ],
        'custom_fields' => [
            'desc'    => 'Extra settings shown in the panel that are written into a config file of the game, one field for each.',
        ],
        'list_players_command' => [
            'desc'    => 'RCON command sent to the server to retrieve the current player list.',
            'example' => 'players',
        ],
        'player_info_regex' => [
            'desc'    => 'Regular expression used to parse each line of the player-list response into name and other fields.',
        ],
        'player_info' => [
            'desc'    => 'Names the capture groups of player_info_regex (index 1, 2 ...) so the panel knows which is the user id, name, score and so on.',
        ],
        'player_commands' => [
            'desc'    => 'Commands the panel offers for a single player (kick, ban ...), one command for each.',
        ],
        'pre_install' => [
            'desc'    => 'Shell/batch script executed on the agent BEFORE the game server files are installed or updated. It prepares the home and must not download the game.',
        ],
        'post_install' => [
            'desc'    => 'Shell/batch script executed on the agent AFTER the game server files are installed or updated. It only configures the installed files and must not download the game. Not run when the install fails.',
        ],
        'pre_start' => [
            'desc'    => 'Shell/batch script executed on the agent BEFORE the game server process is started.',
        ],
        'post_start' => [
            'desc'    => 'Shell/batch script executed on the agent AFTER the game server process has started.',
        ],
        'environment_variables' => [
            'desc'    => 'Environment variables set for the server process when it starts. One NAME=value per line.',
            'example' => "LD_LIBRARY_PATH=./linux64\nSteamAppId=740",
        ],
        'lock_files' => [
            'desc'    => 'Files the agent makes read-only after installing (for example the server executable). They are unlocked briefly during an install or update. Paths are relative to the server installation directory. Customer data that an update must not replace belongs in rsync_protect instead.',
        ],
        'configuration_files' => [
            'desc'    => 'The server configuration files the panel can show and edit in the config-file editor. Set once for all OS, or in each OS section when the files differ.',
        ],
        'os' => [
            'desc'    => 'One section per operating system the game runs on (windows and linux). A section holds the executable and only the settings that differ for that OS; everything else is shared.',
        ],
        'windows' => [
            'desc'    => 'Settings for the Windows version of the game. The executable (exe) is required.',
        ],
        'linux' => [
            'desc'    => 'Settings for the Linux version of the game. The executable (exe) is required.',
        ],
        'workshop_support' => [
            'desc'    => 'Says whether the game has Steam Workshop content and how the Server Content manager installs it. Customer Workshop item IDs never go in the XML.',
        ],

        // Inside mods
        'mod' => [
            'desc'    => 'One game variant. The key is the short name the game uses for it (for example cstrike).',
            'example' => 'cstrike',
        ],
        'mod>name' => [
            'desc'    => 'Display name of this mod in the panel.',
            'example' => 'Counter-Strike',
        ],
        'betaname' => [
            'desc'    => 'Name of the Steam beta branch to install instead of the public version.',
            'example' => 'experimental',
        ],
        'betapwd' => [
            'desc'    => 'Password of the Steam beta branch, if it has one. Only use branch passwords that are meant to be shared.',
        ],
        'steam_bitness' => [
            'desc'    => 'Forces the SteamCMD platform: 32 or 64 (bit). Leave out to use the agent\'s own.',
            'example' => '64',
        ],

        // Inside cli_params, reserve_ports and query_port
        'cli_param' => [
            'desc'    => 'One value the panel adds to the command line. id says which value, cli_string is the switch in front of it.',
            'example' => '<cli_param id="PORT" cli_string="-port" options="s"/>',
        ],
        'cli_param@id' => [
            'desc'    => 'Which panel value is put on the command line.',
            'example' => 'PORT',
        ],
        'cli_param@cli_string' => [
            'desc'    => 'The switch written in front of the value. Leave empty when the value stands alone.',
            'example' => '-port',
        ],
        '@options' => [
            'desc'    => 'Letters that change how the value is written: s = a space between switch and value, q = value in quotes, sq = both.',
            'example' => 'sq',
        ],
        'port' => [
            'desc'    => 'One extra port. The number is added to (or taken from) the game port; id names it and cli_string is the switch that passes it to the server.',
            'example' => '10',
        ],
        'port@type' => [
            'desc'    => 'Whether the number is added to or taken from the game port.',
            'example' => 'add',
        ],
        'port@id' => [
            'desc'    => 'Short name of this port, shown in the panel and usable in the command line.',
            'example' => 'RCON_PORT',
        ],
        'port@cli_string' => [
            'desc'    => 'The switch that passes this port to the server. Leave empty when the port is only reserved.',
            'example' => '-rconport',
        ],
        'query_port@type' => [
            'desc'    => 'Whether the number is added to or taken from the game port.',
            'example' => 'add',
            'options' => [
                'add'      => 'Query port = game port + the number',
                'subtract' => 'Query port = game port - the number',
            ],
        ],

        // Inside replace_texts and custom_fields
        'text' => [
            'desc'    => 'One replacement rule. The key says which panel value is written (port, home_name, max_players ...).',
            'example' => 'port',
        ],
        'alltext' => [
            'desc'    => 'A group of replacement rules that are applied together under one key.',
        ],
        'var' => [
            'desc'    => 'Name of the setting to change inside the config file.',
            'example' => 'ServerPort',
        ],
        'filepath' => [
            'desc'    => 'Config file to change, relative to the server folder.',
            'example' => 'serverconfig.xml',
        ],
        'options' => [
            'desc'    => 'How the setting is found and written in the file (for example tagValueByName, or a pattern ending in .*).',
            'example' => 'tagValueByName',
        ],
        'occurrence' => [
            'desc'    => 'Which match to change when the setting appears more than once in the file. Leave out for the first.',
            'example' => '1',
        ],
        'default' => [
            'desc'    => 'The value used when nothing else is set (or the pattern to look for, depending on the rule).',
            'example' => 'hostname.*',
        ],
        'default_value' => [
            'desc'    => 'The value the field has before the customer changes it.',
            'example' => 'false',
        ],
        'option' => [
            'desc'    => 'One choice of a drop-down list. The value attribute is what is stored, the text is what the customer sees.',
            'example' => '<option value="true">True</option>',
        ],
        'option@value' => [
            'desc'    => 'What is stored (written to the command line or file) when this choice is picked.',
            'example' => 'true',
        ],
        'field' => [
            'desc'    => 'One extra setting. key is its label in the panel; type says how it is shown (text, select, checkbox_key_value ...).',
            'example' => 'Telnet Enabled',
        ],
        'access' => [
            'desc'    => 'Who may change the setting: admin means only administrators, leave out for everyone.',
            'example' => 'admin',
        ],
        'desc' => [
            'desc'    => 'Help text shown to the customer under the setting.',
            'example' => 'Number of seconds before the server restarts.',
        ],
        'mod@key' => [
            'desc'    => 'Short name the game uses for this mod. Servers pass it on the command line.',
            'example' => 'cstrike',
        ],
        'text@key' => [
            'desc'    => 'Which panel value this rule writes into the file (port, home_name, max_players ...).',
            'example' => 'port',
        ],
        'alltext@key' => [
            'desc'    => 'Name of the group of rules.',
            'example' => 'server_cfg',
        ],
        'field@key' => [
            'desc'    => 'Label of the setting in the panel.',
            'example' => 'Telnet Enabled',
        ],
        'command@key' => [
            'desc'    => 'Label of the button in the panel.',
            'example' => 'Kick',
        ],
        'param@key' => [
            'desc'    => 'The switch written on the command line when the setting is used.',
            'example' => '-noBackground',
        ],
        'group@key' => [
            'desc'    => 'Short identifier of the group.',
            'example' => 'gameplay',
        ],
        '@key' => [
            'desc'    => 'Name of this entry. It is the label or the identifier the panel uses for it.',
            'example' => 'port',
        ],
        '@id' => [
            'desc'    => 'Short identifier the panel uses for this entry.',
            'example' => 'map',
        ],
        '@type' => [
            'desc'    => 'How the setting is shown in the panel: text, select, checkbox, checkbox_key_value, hidden ...',
            'example' => 'select',
        ],

        // Inside server_params
        'group' => [
            'desc'    => 'Bundles related settings under one heading in the panel. It needs at least one param.',
            'example' => '<group name="Gameplay">...</group>',
        ],
        'group@name' => [
            'desc'    => 'Heading shown above the settings of the group.',
            'example' => 'Gameplay',
        ],
        'param' => [
            'desc'    => 'One setting the customer can change. key is the switch written on the command line; type says how it is shown.',
            'example' => '-noBackground',
        ],
        'attribute' => [
            'desc'    => 'The text added to the command line when the setting is switched on.',
        ],
        'caption' => [
            'desc'    => 'Label shown next to the setting in the panel.',
            'example' => 'Enable cheats',
        ],

        // Inside player_info and player_commands
        'index' => [
            'desc'    => 'Names one capture group of player_info_regex. The key is the group number, the text is the meaning (userid, name, score ...).',
            'example' => 'userid',
        ],
        'index@key' => [
            'desc'    => 'Number of the capture group in player_info_regex, counting from 1.',
            'example' => '1',
        ],
        'command' => [
            'desc'    => 'One command offered for a player. key is the button label; the string tag holds the RCON command, with %Name% for the player.',
            'example' => 'Kick',
        ],
        'string' => [
            'desc'    => 'The RCON command text. %Name% is replaced with the player\'s name.',
            'example' => 'kick "%Name%"',
        ],

        // Inside configuration_files
        'file' => [
            'desc'    => 'One config file of the server, relative to the server folder. description is the name shown in the panel.',
            'example' => 'cfg/server.cfg',
        ],
        'file@description' => [
            'desc'    => 'Name of the file as the customer sees it in the config editor.',
            'example' => 'Main server config',
        ],

        // Inside workshop_support
        'enabled' => [
            'desc'    => 'Switches Workshop support on (1) or off (0) for this game.',
            'example' => '1',
        ],
        'provider' => [
            'desc'    => 'Where the Workshop content comes from. Only steam is supported.',
            'example' => 'steam',
        ],
        'steam_app_id' => [
            'desc'    => 'Steam application ID of the game server.',
            'example' => '233780',
        ],
        'workshop_app_id' => [
            'desc'    => 'Steam application ID of the game that owns the Workshop items (often the client game, not the server).',
            'example' => '107410',
        ],
        'download_method' => [
            'desc'    => 'How the Workshop files are downloaded.',
            'options' => [
                'steamcmd'              => 'SteamCMD downloads them',
                'game_managed_workshop' => 'The game server downloads them itself',
                'manual'                => 'The customer supplies the files',
            ],
        ],
        'install_strategy' => [
            'desc'    => 'How a downloaded item is put into the server folder.',
            'options' => [
                'game_managed_workshop'  => 'The game loads Workshop items by ID, nothing is copied',
                'steamcmd_download_only' => 'Only download, do not copy',
                'copy_to_game_root'      => 'Copy into the server root',
                'copy_to_mod_folder'     => 'Copy into the mod folder',
                'dayz_mod_folder'        => 'DayZ style @mod folder',
                'arma_mod_folder'        => 'Arma style @mod folder',
                'config_only'            => 'Only write the item ID into a config file',
                'custom_scripted_install' => 'A script does the install',
            ],
        ],
        'install_path' => [
            'desc'    => 'Folder inside the server where Workshop items are put, relative to the server folder.',
            'example' => 'steamapps/workshop/content',
        ],
        'startup_param_format' => [
            'desc'    => 'How the list of installed items is written on the command line. %mods% is the list.',
            'example' => '-mod=%mods%',
        ],
        'mod_separator' => [
            'desc'    => 'Character between items in the list.',
            'example' => ';',
        ],
        'mod_prefix' => [
            'desc'    => 'Text put in front of every item name in the list.',
            'example' => '@',
        ],
        'mod_folder_format' => [
            'desc'    => 'Name of the folder made for each item. %id% is the Workshop item ID.',
            'example' => '@%id%',
        ],
        'copy_keys' => [
            'desc'    => 'Copies key files (for example .bikey) from each item to a folder of the server.',
        ],
        'copy_keys@enabled' => [
            'desc'    => 'Switches key copying on or off.',
            'example' => '1',
        ],
        'source_pattern' => [
            'desc'    => 'Which files inside the item are copied, as a pattern.',
            'example' => '*.bikey',
        ],
        'target_path' => [
            'desc'    => 'Folder the files are copied into, relative to the server folder.',
            'example' => 'keys',
        ],
        'post_install_action' => [
            'desc'    => 'Name of an extra action to run after an item is installed.',
        ],
        'launch_profiles' => [
            'desc'    => 'Start options shown as "Start with" on the start page, for example plain or with BepInEx mods. Automatic picks the first one whose files exist.',
            'example' => '<profile key="bepinex" name="With BepInEx mods" mode="wrap" file="run_bepinex.sh" requires="BepInEx/core/BepInEx.Preloader.dll"/>',
        ],
        'profile' => [
            'desc'    => 'One start option: a key, the name customers see, how it starts (mode) and the files it needs.',
        ],
        'profile@key' => [
            'desc'    => 'Identifier of the start option: lowercase letters, digits and _ (saved per server).',
            'example' => 'standard',
        ],
        'profile@name' => [
            'desc'    => 'Name of the start option on the start page.',
            'example' => 'Standard game',
        ],
        '@mode' => [
            'desc'    => 'How the option starts: normal (the game), wrap (file starts the game), environment (file is loaded first), replace (file instead of the game).',
            'options' => ['normal' => 'start the game itself', 'wrap' => 'start file, which starts the game', 'environment' => 'load file, then start the game', 'replace' => 'start file instead of the game'],
        ],
        '@file' => [
            'desc'    => 'The start script or file, relative to the game folder. Links and paths outside the game folder are refused.',
            'example' => 'run_bepinex.sh',
        ],
        '@requires' => [
            'desc'    => 'Files that must exist for this option to be offered, separated by spaces.',
            'example' => 'BepInEx/core/BepInEx.Preloader.dll',
        ],
        '@args' => [
            'desc'    => 'Extra parameters added to the command line for this option.',
            'example' => '--doorstop-enabled false',
        ],
        'locked_params' => [
            'desc'    => 'Parameters only GSE may set (besides the IP and port ones it always locks). Customers cannot add them to the start parameters.',
            'example' => '-telnetport',
        ],
        '@arch' => [
            'desc'    => 'Whether the server files are for 64-bit (x64) or 32-bit (x86) systems.',
            'example' => 'x64',
        ],
    ];
}

/**
 * First sentence of every description, with its example and allowed values, for the browser.
 * Lookup order in the editor: "parent>tag", "tag", then for attributes "tag@attribute" and "@attribute".
 *
 * @return array<string, array{help: string, example?: string, options?: array<string,string>}>
 */
function config_games_hints(): array
{
    $hints = [];
    foreach (config_games_tag_descriptions() as $key => $info) {
        $sentence = preg_split('/(?<=[.!?])\s/', $info['desc'], 2);
        $hints[$key] = ['help' => mb_strimwidth($sentence[0], 0, 220, '...')];
        if (isset($info['example'])) {
            $hints[$key]['example'] = $info['example'];
        }
        if (!empty($info['options'])) {
            $hints[$key]['options'] = $info['options'];
        }
    }
    return $hints;
}

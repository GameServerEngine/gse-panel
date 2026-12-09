# Configuration files audit (2026-12-09)

Question: which game XMLs declare `<configuration_files>` that nothing in the install creates, and what does the
panel do for a declared-but-missing file?

## How the panel treats `<configuration_files>`

- The XML is the only controller. `modules/editconfigfiles/monitor_buttons.php` shows the "Edit Configuration Files"
  button only when the game XML, read for that server's operating system (`read_server_config` + `apply_os_block`),
  declares at least one non-empty `<file>`. No other place renders a config-file link or menu entry (checked
  gamemanager/server_monitor.php, user_games, the four themes: they only style the existing button).
- `<configuration_files>` exists only inside `<os><windows>` / `<os><linux>` (the schema has no root-level element;
  decision 2026-12-09, all game XMLs migrated). `apply_os_block` copies the platform's list into the merged config. A Windows server never sees the Linux list and the other way round.
- Before this change a declared file that was not on the server was handled badly: the agent's `readfile` creates an
  empty file when it is missing (so merely opening the page created it), and when the folder was missing too
  (`profile/` before the first start) the page failed with "Failed to read the file".
- Now: the list marks such files "not on the server yet" with a Create link; the edit page does not read the file, says
  that saving creates it, and creates the folder (`mkdir -p`) before saving. An offline agent still lists every file.

## Where the files come from

Mechanical check (`php tools/audit_config_files.php`): the file name never appears in the platform's `post_install`.
This does NOT mean the file is really missing. Three cases are mixed in the table and need a look per game on a test
server:

1. The game's own files include it (for steamcmd games, most `cfg/server.cfg` style files do not ship; `serverconfig.xml`
   of 7 Days to Die does).
2. The game writes it on first start (Unreal `*.ini` under `Saved/Config`, `PalWorldSettings.ini`, ...). Until then the
   Create link opens an empty editor; the game may overwrite it later.
3. Nothing creates it (the Arma 3 case): the file is declared, never written, and content that edits it (the Wasteland
   mission post script edits `profile/server.cfg`) silently does nothing.

For rsync games (`installer` = rsync) the files may come from the repository folder; the audit cannot see that.

## Fixed: arma3.xml

`post_install` (Windows and Linux) now creates every declared file when it does not exist yet (never overwrites):
`profile/server.cfg`, `profile/basic.cfg`; Windows also `profile/users/player/player.arma3profile` and
`bec/config/{scheduler.xml,admins.xml,whitelist.xml,config.cfg}`. BEC files are not added for Linux (BEC is Windows
only in the catalog). The Windows agent runs post_install with bash (Cygwin), so one script serves both. The BEC file
contents are neutral skeletons; check them against a real BEC install. A server whose post_install was saved in the
database (`postcmd`) keeps that script; only XML-driven installs pick up the change.

## Declared files that nothing in `post_install` creates (not fixed, report only)

| Game XML | Platform | Installer | Declared | Has post_install | Declared but not created by post_install |
|---|---|---|---|---|---|
| 7daystodie | windows | steamcmd | 2 | no | serverconfig.xml, Saves/serveradmin.xml |
| 7daystodie | linux | steamcmd | 2 | yes | Saves/serveradmin.xml |
| action_source | linux | steamcmd | 1 | yes | ahl2/cfg/server.cfg |
| arma2oa | windows | steamcmd | 10 | yes | cfg\server.cfg, cfg\basic.cfg, cfg\battleye\beserver.cfg, cfg\hiveext.ini, cfg\users\dayz\dayz.arma2oaprofile, steam_appid.txt, bec\config\scheduler.xml, bec\config\admins.xml, bec\config\whitelist.xml, bec\config\fortune.txt |
| arma2oa_mod_dayzmod | windows | steamcmd | 10 | yes | cfg\server.cfg, cfg\basic.cfg, cfg\battleye\beserver.cfg, cfg\hiveext.ini, cfg\users\dayz\dayz.arma2oaprofile, steam_appid.txt, bec\config\scheduler.xml, bec\config\admins.xml, bec\config\whitelist.xml, bec\config\fortune.txt |
| arma2oa_mod_epochmod | windows | steamcmd | 10 | yes | cfg\server.cfg, cfg\basic.cfg, cfg\battleye\beserver.cfg, cfg\hiveext.ini, cfg\users\dayz\dayz.arma2oaprofile, steam_appid.txt, bec\config\scheduler.xml, bec\config\admins.xml, bec\config\whitelist.xml, bec\config\fortune.txt |
| ballisticoverkill | linux | steamcmd | 1 | yes | config.txt |
| barotrauma | linux | steamcmd | 1 | yes | serversettings.xml |
| basedefense | linux | steamcmd | 1 | yes | bdef/server.cfg |
| bfvietnam | linux | rsync | 1 | no | mods/bfvietnam/settings/serversettings.con |
| blackmesa_dm | linux | steamcmd | 1 | yes | bms/cfg/server.cfg |
| brainbread | linux | steamcmd | 1 | yes | brainbread/server.cfg |
| brainbread2 | windows | steamcmd | 1 | no | brainbread2/cfg/server.cfg |
| brainbread2 | linux | steamcmd | 1 | no | brainbread2/cfg/server.cfg |
| chivalry_mw | linux | steamcmd | 1 | yes | UDKGame/Config/gse/PCServer-UDKGame.ini |
| codenamecure | linux | steamcmd | 1 | yes | cure/cfg/server.cfg |
| conanexiles | windows | steamcmd | 3 | no | ConanSandbox\Config\DefaultEngine.ini, ConanSandbox\Config\DefaultGame.ini, ConanSandbox\Config\DefaultServerSettings.ini |
| conanexiles | linux | steamcmd | 1 | yes | ConanSandbox/Saved/Config/LinuxServer/ServerSettings.ini |
| counterstrike_source | linux | steamcmd | 4 | yes | cstrike/cfg/server.cfg, cstrike/mapcycle.txt, cstrike/motd.txt, cstrike/addons/sourcemod/configs/admins_simple.ini |
| craftopia | linux | steamcmd | 1 | yes | ServerSetting.ini |
| cs2 | linux | steamcmd | 1 | yes | game/csgo/cfg/server.cfg |
| csgo | linux | steamcmd | 5 | yes | csgo/cfg/server.cfg, csgo/cfg/autoexec.cfg, csgo/gamemodes_server.txt, csgo/mapcycle.txt, workshop_installed.txt |
| cstrike | linux | steamcmd | 3 | yes | cstrike/server.cfg, cstrike/mapcycle.txt, cstrike/motd.txt |
| cswon | linux | rsync | 1 | no | cstrike/server.cfg |
| dayofdragons | linux | steamcmd | 1 | yes | Dragons/Saved/Config/LinuxServer/Game.ini |
| dayz | windows | steamcmd | 1 | yes | serverDZ.cfg |
| dayz | linux | steamcmd | 1 | yes | serverDZ.cfg |
| dods | linux | steamcmd | 3 | no | dod/cfg/server.cfg, dod/cfg/mapcycle.txt, dod/cfg/motd.txt |
| empires | linux | steamcmd | 1 | yes | empires/cfg/server.cfg |
| factorio | linux | rsync | 4 | yes | data/server-whitelist.json, data/server-adminlist.json, data/server-banlist.json |
| fistful_of_frags | linux | steamcmd | 1 | no | fof/cfg/server.cfg |
| garrysmod | linux | steamcmd | 1 | no | garrysmod/cfg/server.cfg |
| harsh | windows | steamcmd | 5 | yes | HarshDoorstop\Saved\Config\WindowsServer\Game.ini, HarshDoorstop\Saved\Config\WindowsServer\Engine.ini, HarshDoorstop\Saved\Config\WindowsServer\Admins.cfg, HarshDoorstop\Saved\Config\WindowsServer\Mapcycle.cfg |
| harsh | linux | steamcmd | 4 | yes | HarshDoorstop\Saved\Config\WindowsServer\Game.ini, HarshDoorstop\Saved\Config\WindowsServer\Engine.ini, HarshDoorstop\Saved\Config\WindowsServer\Mapcycle.cfg |
| hldm_source | linux | steamcmd | 1 | yes | hl1mp/cfg/server.cfg |
| hlwon | linux | rsync | 1 | no | valve/server.cfg |
| humanitz | linux | steamcmd | 1 | yes | HumanitZServer/GameServerSettings.ini |
| hurtworld | windows | steamcmd | 1 | yes | autoexec.cfg |
| hurtworld | linux | steamcmd | 1 | no | autoexec.cfg |
| hypercharge | linux | steamcmd | 1 | yes | Unboxed/Saved/Config/LinuxServer/GameUserSettings.ini |
| iosoccer | linux | steamcmd | 1 | yes | iosoccer/cfg/server.cfg |
| justcause3mp | linux | steamcmd | 1 | yes | config.json |
| left4dead | linux | steamcmd | 1 | no | left4dead/cfg/server.cfg |
| mcvietnam | linux | steamcmd | 1 | yes | vietnam/cfg/server.cfg |
| multitheftauto | windows | rsync | 1 | no | mods/deathmatch/mtaserver.conf |
| multitheftauto | linux | rsync | 1 | no | mods/deathmatch/mtaserver.conf |
| necesse | linux | steamcmd | 1 | yes | cfg/server.cfg |
| palworld | linux | steamcmd | 1 | yes | Pal/Saved/Config/LinuxServer/PalWorldSettings.ini |
| projectcars | linux | steamcmd | 1 | yes | server.cfg |
| projectzomboid | linux | steamcmd | 1 | yes | Zomboid/Server/server.ini |
| quakelive | linux | steamcmd | 1 | yes | baseq3/server.cfg |
| redorchestra | linux | steamcmd | 1 | yes | system/default.ini |
| rs_dragonwilds | linux | steamcmd | 1 | yes | RSDragonwilds/Saved/Config/LinuxServer/DedicatedServer.ini |
| satisfactory | linux | steamcmd | 1 | yes | FactoryGame/Saved/Config/LinuxServer/GameUserSettings.ini |
| sof2 | linux | rsync | 1 | no | base/server.cfg |
| squad | windows | steamcmd | 5 | yes | SquadGame/ServerConfig/Server.cfg, SquadGame/ServerConfig/Admins.cfg, SquadGame/ServerConfig/MapRotation.cfg, SquadGame/ServerConfig/ServerMessages.cfg |
| squad | linux | steamcmd | 5 | yes | SquadGame/ServerConfig/Server.cfg, SquadGame/ServerConfig/Admins.cfg, SquadGame/ServerConfig/MapRotation.cfg, SquadGame/ServerConfig/ServerMessages.cfg |
| squad44 | linux | steamcmd | 1 | yes | PostScriptum/ServerConfig/Server.cfg |
| survivethenights | linux | steamcmd | 1 | yes | Config/ServerConfig.txt |
| svencoop | linux | steamcmd | 1 | yes | svencoop/server.cfg |
| teeworlds | linux | rsync | 1 | no | tw/server.cfg |
| tf2 | linux | steamcmd | 4 | yes | tf/addons/sourcemod/configs/admins_simple.ini |
| towerunite | linux | steamcmd | 1 | yes | Tower/Binaries/Linux/TowerServer.ini |
| urban_terror_4 | windows | rsync | 4 | yes | spunkybot/conf/settings.conf, spunkybot/conf/rules.conf |
| urban_terror_4 | linux | rsync | 4 | yes | spunkybot/conf/settings.conf, spunkybot/conf/rules.conf |
| ut4 | linux | rsync | 1 | yes | LinuxServer/UnrealTournament/Saved/Config/LinuxServer/Game.ini |
| warfork | linux | steamcmd | 1 | yes | basewf/server.cfg |

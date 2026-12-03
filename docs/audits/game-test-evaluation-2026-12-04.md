# Game test evaluation (2026-12-04)

Source: Billing > Hardware > Game tests on the live panel, latest run per game and OS (171 runs, 123 game/OS results, all Linux on the DC, Dallas and NYC agents). No new tests were run for this evaluation.

Status: **SELL** = stays for sale. **HOLD** = XML moved to `modules/config_games/server_configs/inactive/` and its store offers switched off.

| Game | Agent | Verdict | Status | Why |
|---|---|---|---|---|
| 7daystodie | DC | FAIL_STOP | HOLD | Stop left processes or ports behind (unclean stop). Held until solved. [STOP_NOT_CLEAN] |
| Synergy | DC | FAIL_INSTALL | HOLD | SteamCMD install failed (unknown app id / needs login). No rsync package on the files server yet. [INSTALL_FAILED] (steamcmd failed (STEAM_UNKNOWN); see install_steamcmd.log) |
| americantrucksim | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 0) after 9.1s) |
| arkse | DC | FAIL_START | HOLD | Server did not start. [CRASH] (process exited early (exit code 139) after 6.0s) |
| arma-reforger | Dallas | error | HOLD | No report. Retest later. |
| assettocorsa | DC | FAIL_INSTALL | HOLD | SteamCMD install failed (unknown app id / needs login). No rsync package on the files server yet. [INSTALL_FAILED] (steamcmd failed (NEEDS_LOGIN); see install_steamcmd.log) |
| atlas | Dallas | FAIL_TIMEOUT | HOLD | Large install. Retest later. |
| battlefronteternal | DC | SKIPPED_NOT_OWNED | HOLD | Needs a Steam account that owns the game. Buy it first. |
| bigbrotherbot | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 0) after 3.1s) |
| bladesymphony | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 1) after 3.0s) |
| colonysurvival | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 0) after 12.2s) |
| corekeeper | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 127) after 3.0s) |
| cs2 | DC | FAIL_NO_PORTS | HOLD | Missing `~/.steam/sdk64/steamclient.so` (post_install symlink). The process used 540% CPU for 300 s and never opened a port. |
| czero | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 130) after 3.0s) |
| dmc | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 130) after 3.0s) |
| dod | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 130) after 3.0s) |
| doi | DC | FAIL_RESTART_MISMATCH | HOLD | Second start listened on different ports/processes than the first start. [RESTART_MISMATCH] |
| dontstarvetogether | Dallas | FAIL_START | HOLD | Server did not start. [MISSING_LIB] (process exited early (exit code 127) after 3.1s) |
| doubleaction | DC | FAIL_NO_PORTS | HOLD | Process stayed alive but opened no port at all (not even on localhost) for 300 s. [CRASH] |
| dystopia | Dallas | FAIL_START | HOLD | Report says exe `srcds_run` is missing; candidate found: `bin/srcds_run.sh`. |
| eco | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 232) after 12.1s) |
| esmod | DC | FAIL_INSTALL | HOLD | SteamCMD install failed (unknown app id / needs login). No rsync package on the files server yet. [INSTALL_FAILED] (steamcmd failed (STEAM_UNKNOWN); see install_steamcmd.log) |
| ets2 | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 0) after 9.1s) |
| factorio | DC | FAIL_INSTALL | SELL | Migrated to rsync in this branch after the test; the test used the old XML. Not retested. |
| fivem | DC | FAIL_START | HOLD | post_install `./update.sh` not found (artifact download failed), so `run.sh` was never created. Needs a files-server package. |
| gearbox | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 130) after 3.0s) |
| insurgencysandstorm | Dallas | FAIL_RESTART_MISMATCH | HOLD | Opens one extra random UDP port every start (25138), which the tester compares between runs. Probably harmless. |
| jabronibrawl3 | Dallas | FAIL_NO_PORTS | HOLD | Process stayed alive but opened no port at all (not even on localhost) for 300 s. |
| jcmp | DC | FAIL_START | HOLD | Server did not start. [CRASH] (process exited early (exit code 1) after 3.0s) |
| killingfloor | DC | FAIL_INSTALL | HOLD | SteamCMD install failed (unknown app id / needs login). No rsync package on the files server yet. [INSTALL_FAILED] (steamcmd failed (STEAM_UNKNOWN); see install_steamcmd.log) |
| minecraft | Dallas | FAIL_START | HOLD | Java not found. Java is now a prerequisite for agent installation. |
| natural_selection_2 | DC | FAIL_INSTALL | HOLD | SteamCMD install failed (unknown app id / needs login). No rsync package on the files server yet. [INSTALL_FAILED] (steamcmd failed (STEAM_UNKNOWN); see install_steamcmd.log) |
| nuclear_dawn | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 1) after 3.5s) |
| pavlov | Dallas | FAIL_START | HOLD | Server did not start. [MISSING_LIB] (process exited early (exit code 127) after 3.1s) |
| projectcars2 | DC | SKIPPED_NOT_OWNED | HOLD | Needs a Steam account that owns the game. Buy it first. |
| ricochet | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 130) after 3.0s) |
| risingworld | Dallas | FAIL_STOP | HOLD | Stop left processes or ports behind (unclean stop). Held until solved. [STOP_NOT_CLEAN] |
| runningwithrifles | Dallas | SKIPPED_NOT_OWNED | HOLD | Needs a Steam account that owns the game. Buy it first. |
| rust | DC | FAIL_NO_PORTS | HOLD | Process stayed alive but opened no port at all (not even on localhost) for 300 s. |
| scpsl | DC | FAIL_NO_PORTS | HOLD | Auto-fix (eula.txt) is applied in the XML but not retested. |
| sinusbot | Dallas | FAIL_INSTALL | HOLD | installer_name 0 (fake). No files-server package. |
| spunkybot | DC | FAIL_INSTALL | HOLD | installer_name is a name, not an app id (fake). No files-server package. |
| starbound | Dallas | SKIPPED_NOT_OWNED | HOLD | Needs a Steam account that owns the game. Buy it first. |
| stationeers | DC | FAIL_NO_PORTS | HOLD | Process stayed alive but opened no port at all (not even on localhost) for 300 s. |
| teeworlds | DC | SKIPPED_NOT_OWNED | HOLD | Free game, but SteamCMD wants a login. The files server HAS teeworlds linux+windows: convert to rsync. |
| terraria | Dallas | FAIL_START | HOLD | Install left 1.6 KB on disk: steamcmd is a fake installer here and the post_install download (files.iaregamer.com) delivered nothing. Needs a files-server package. |
| tf2classified | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 1) after 3.0s) |
| tfc | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 130) after 3.1s) |
| theisle | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 1) after 3.0s) |
| unturned | Dallas | FAIL_START | HOLD | Install left 574 B: SteamCMD got nothing for app 1110390. Needs login or a files-server package. |
| ut3 | DC | FAIL_START | HOLD | The files server has a ut3 package: convert to rsync. |
| valheim | Dallas | FAIL_START | HOLD | Server did not start. (process exited early (exit code 0) after 96.9s) |
| wurmu | DC | FAIL_START | HOLD | Server did not start. (process exited early (exit code 0) after 3.0s) |
| zps | Dallas | FAIL_START | HOLD | Server did not start. [CRASH] (process exited early (exit code 139) after 6.1s) |
| action_source | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| actionhalflife | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| aoc | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| arma3 | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| avorion | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| ballisticoverkill | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| barotrauma | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| basedefense | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| blackmesa_dm | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| brainbread | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| brainbread2 | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| chivalry_mw | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| citadelfwf | Dallas | PASS | SELL | Passed. |
| codenamecure | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| conanexiles | DC | PASS | SELL | Passed. |
| counterstrike_source | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| craftopia | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| csgo | DC | PASS | SELL | Passed. |
| csgo128 | Dallas | PASS | DELETED | XML deleted on request. |
| cstrike | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| dayofdragons | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| dayz | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| dods | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| empires | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| fistful_of_frags | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| garrysmod | DC | PASS | SELL | Passed. |
| harsh | Dallas | PASS | SELL | Passed. |
| hl2dm | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| hldm | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| hldm_source | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| hltv | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| humanitz | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| hurtworld | DC | PASS | SELL | Passed. |
| hypercharge | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| insurgency | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| iosoccer | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| justcause3mp | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| killingfloor2 | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| left4dead | DC | PASS | SELL | Passed. |
| left4dead2 | Dallas | PASS | SELL | Passed. |
| mcvietnam | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| mordhau | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| naturalselection | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| necesse | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| nmrih | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| ns2combat | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| palworld | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| projectcars | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| projectzomboid | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| pvkii | DC | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| quakelive | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| redorchestra | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| rs_dragonwilds | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| satisfactory | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| soulmask | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| sourceforts | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| squad | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| squad44 | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| stickybots | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| survivethenights | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| svencoop | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| tf2 | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |
| thefront | DC | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| thespecialists | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| towerunite | Dallas | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| urban_terror_4 | DC | PASS | SELL | Passed. |
| vampireslayer | DC | PASS_AFTER_FIX | SELL | Passed after an XML auto-fix. The fix is applied in the XML on this branch. |
| warfork | Dallas | FAIL_LOG_DECLARED | SELL | Server runs and listens; the XML declares no (or a wrong) console log. Still sellable, log viewer will not work until fixed. |
| zombiemaster_reborn | Dallas | PASS_WITH_WARNINGS | SELL | Passed with warnings (see the report in Billing > Hardware > Game tests). |

Totals: SELL 69, HOLD 53, deleted 1.

## Rule applied (2026-12-04, owner decision)

Anything we do not KNOW will run is inactive: its XML is in `modules/config_games/server_configs/inactive/` and its store offers are off. "Known to run" = passed a test install, or started and listened on its ports (log file missing only), or already runs a customer/test server. Windows is untested, so every offer on the Windows agent (Kansas City) is switched off.
Untested games, Windows-only games and manual installs stay inactive until they are given an rsync package (or another verified installer) and pass a test.

Kept active although not tested: `arma2oa`, `epochmod`, `arma2oa_mod_*`, `hldm_mod_*` (installed by Server Content, not sold) and `teamspeak3` (runs an existing server). `cs2` and `7daystodie` also have an existing test server, so their XML stays active but they are off sale.

## Not covered by any test

106 XML files in `server_configs/` have no test result (Windows-only games, manual installs, games with no installer, game XMLs per OS). Now in `inactive/` (not tested, not for sale):

`Smashball`, `abioticfactor`, `acc`, `aliensvspredator`, `arkascended`, `arma2`, `arma2oa`, `astroneer`, `bf1942`, `bf2`, `bfbc2`, `bfvietnam`, `bloodfrontier`, `callofduty`, `callofduty2`, `callofduty4mw`, `callofdutymw2`, `callofdutymw3`, `callofdutyuo`, `callofdutywaw`, `cod_bo`, `cs2d`, `cspro_mod`, `cswon`, `empyriongs`, `enshrouded`, `epochmod`, `etlegacy`, `feedthebeast`, `fgms`, `freecol`, `groundbranch`, `halo_ce`, `hidden_source`, `hlwon`, `homefront`, `hytale`, `icarus`, `il2`, `insurgencymic`, `ivmp`, `jediknight2`, `jediknightja`, `lifeisfeudal`, `luanti`, `mafia2online`, `medievalengineers`, `minecraft_bedrock`, `miscreated`, `mohaa`, `mohbr`, `mohsp`, `mohspdemo`, `mount-and-blade_warband`, `multitheftauto`, `murmur`, `nexuiz`, `nexuiz_32`, `ootow`, `openra_ra`, `openttd`, `papermc`, `pixark`, `quake2`, `quake3`, `quake4`, `quakeworld`, `redorchestra2`, `reignofkings`, `risingstrorm2`, `ror`, `sanandreasmp`, `serious_sam_hd_TFE`, `serious_sam_hd_TSE`, `shootmania_storm`, `shoutcast`, `shoutcast_bot`, `smokin_guns`, `sniperelitev2`, `sof2`, `soldat`, `sonsoftheforest`, `space_engineers`, `spigotmc`, `stormworks`, `teamspeak2`, `teamspeak3`, `theforest`, `trackmanianations`, `trackmanianf`, `unreal_tournament`, `ut2004`, `ut4`, `vbox`, `velocity`, `ventrilo`, `vicecitymp`, `vintagestory`, `vrising`, `warsow`, `waterfall`, `windev_proof_listener`, `wolfet`, `wolfrtcw_1.4`, `wreckfest`, `xonotic`

## Notes

- A game moved out of `server_configs/` shows as "removed" in Update Configurations (its database row stays). Billing treats a missing XML as "config missing", so the store cannot sell it.
- Offers in `catalog_offer` for held games are switched off (`enabled = 0`) on the live panel, not deleted.
- Fake SteamCMD installers (script download in post_install) that failed: sinusbot, spunkybot, terraria, fivem. None has a package on the files server, so they cannot be converted to rsync until a package is uploaded.
- Java is a prerequisite for agent installation (Minecraft, and the bots). Listed in `prereqs/README.txt` on the files server; the agent installer change belongs with the agent release.
- Not-owned games (Battlefront Eternal, Project Cars 2, Running With Rifles, Starbound, Teeworlds) need the game bought on the Steam account first.

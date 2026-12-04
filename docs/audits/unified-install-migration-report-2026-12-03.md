# Unified installation: catalog migration report (2026-12-03)

Spec section 31 fields. Source data: `docs/audits/unified-install-catalog.json` (listing captured 2026-12-03, `tests/fixtures/repository/games-listing-2026-12-03.txt.gz`). Written by Claude. **Nothing here is deployed.** Windows platforms are migrated in the XML but NOT PILOTED: they are blocked for production until the Windows pilot (game3, as the gameserver account) passes.

## A. Migrated platforms (APPLIED in the XML on this branch)

| XML | Game key | OS | Arch | Old installer | New installer | Steam app ID | Login | Repository source | Package version | Required executable | Protection rules | License status | Test result | Outstanding |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| urban_terror_4.xml | urban_terror_4 | linux | x64 | steamcmd, no Steam ID (script download of the full game) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/urban_terror_4/linux/` | not recorded in the listing | `Quake3-UrT-Ded.x86_64` (verified in listing) | q3ut4/server.cfg, q3ut4/mapcycle.txt, q3ut4/autoexec.cfg, spunkybot/ | Urban Terror 4 (owner to confirm) | Linux pilot PASSED on game4 (tester run: install 59 s, 2 start/stop cycles, uninstall) | real-host pilot beyond the tested game, license confirmation |
| urban_terror_4.xml | urban_terror_4 | windows | x64 | steamcmd, no Steam ID (script download) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/urban_terror_4/windows/` | not recorded in the listing | `Quake3-UrT-Ded.exe` (verified in listing) | q3ut4/server.cfg, q3ut4/mapcycle.txt, q3ut4/autoexec.cfg, spunkybot/ | Urban Terror 4 (owner to confirm) | NOT PILOTED: game3 VM powers itself off | Windows pilot required |
| factorio.xml | factorio | linux | x64 | steamcmd, installer_name "none" (script download) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/factorio/linux/` | not recorded in the listing | `bin/x64/factorio` (verified in listing) | data/server-settings.json, data/server-whitelist.json, data/server-adminlist.json, data/server-banlist.json, data/map-gen-settings.json, data/map-settings.json, saves/, mods/, config/, script-output/, player-data.json | Factorio headless is a free download from factorio (owner to confirm) | not piloted; offline tests only | real-host pilot beyond the tested game, license confirmation |
| etlegacy.xml | etlegacy | linux | x64 | none (script download of a GitHub release) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/etlegacy/linux/` | not recorded in the listing | `etlded` (verified in listing) | etmain/server.cfg, etmain/etl_server.cfg, etmain/campaigncycle.cfg, etmain/lmscycle.cfg, etmain/mapvotecycle.cfg, etmain/objectivecycle.cfg, etmain/etconfig.cfg, etmain/etkey, legacy/banners.toml, legacy/greetings.toml, legacy/rules.toml, legacy/wolfadmin.toml | ET: Legacy is GPLv3 (owner to confirm) | not piloted; offline tests only | real-host pilot beyond the tested game, license confirmation |
| quakeworld.xml | quakeworld | linux | x64 | none (script download of a GitHub release) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/quakeworld/linux/` | not recorded in the listing | `mvdsv` (verified in listing) | ktx/server.cfg, ktx/ktx.cfg, ktx/mvdsv.cfg, ktx/ban_ip.cfg, ktx/listip.cfg, ktx/vip_ip.cfg, ktx/demos/, logs/ | mvdsv, KTX and QTV are GPL (owner to confirm) | not piloted; offline tests only | real-host pilot beyond the tested game, license confirmation |
| unreal_tournament.xml | unreal_tournament | linux | x86 | rsync without source (invalid) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/unreal_tournament_99/linux/` | not recorded in the listing | `System/ucc-bin` (verified in listing) | System/UnrealTournament.ini, System/User.ini, ut.log | Unreal Tournament 99 game data is commercial (Epic/Atari) (owner to confirm) | not piloted; offline tests only | real-host pilot beyond the tested game, license confirmation |
| teamspeak3.xml | teamspeak3 | linux | x64 | rsync in the block, no source (invalid) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/teamspeak3/linux/` | not recorded in the listing | `ts3server_minimal_runscript.sh` (verified in listing) | ts3server.sqlitedb, ts3server.sqlitedb-shm, ts3server.sqlitedb-wal, ts3server.ini, licensekey.dat, query_ip_whitelist.txt, query_ip_blacklist.txt, query_ip_allowlist.txt, query_ip_denylist.txt, ssh_host_rsa_key, files/, logs/ | TeamSpeak 3 server: the customer accepts the TeamSpeak licence (license_accepted) (owner to confirm) | not piloted; offline tests only; old-subfolder carry-over untested | real-host pilot beyond the tested game, license confirmation |
| teamspeak3.xml | teamspeak3 | windows | x64 | none (manual) | rsync | none (rsync needs none) | none | `rsync://files.vpn.isaserver.net/repository/games/teamspeak3/windows/` | not recorded in the listing | `ts3server.exe` (verified in listing) | ts3server.sqlitedb, ts3server.sqlitedb-shm, ts3server.sqlitedb-wal, ts3server.ini, licensekey.dat, query_ip_whitelist.txt, query_ip_blacklist.txt, query_ip_allowlist.txt, query_ip_denylist.txt, ssh_host_rsa_key, files/, logs/ | TeamSpeak 3 server: the customer accepts the TeamSpeak licence (license_accepted) (owner to confirm) | NOT PILOTED (Windows) | Windows pilot required |

Not migrated although listed in Batch 2: **murmur.xml** (linux: no repository package; windows: the package is `mumble_server-1.5.939.x64.exe`, an installer, not a server tree). **teeworlds.xml** keeps its valid SteamCMD definition (app 380840, anonymous); `tests/fixtures/installation/teeworlds_rsync.xml` is the isolated rsync fixture (pilot install ok on game4; its verdict FAIL_LOG_DECLARED is a fixture defect: no console_log, query or port argument).

Pilot facts (game4 Linux, 2026-12-03, handoff `/home/dev/projects/handoffs/unified-install/pilot-2026-12-03.md`): the migrated urban_terror_4.xml passed the game tester; the agent installer passed fresh install, update that keeps protected files, repair of a damaged file, 9 invalid sources rejected with nothing written, missing package failing without post_install and without a SteamCMD fallback, interrupt then resume, two simultaneous installs, and a busy home refused. The SteamCMD regression was only partial (anonymous login refused, SKIPPED_NEEDS_LOGIN). game3 (Windows) was not tested: the VM powered itself off twice (suspected evaluation licence).

## B. Counts after Phase 5

| Class | Platforms |
|---|---:|
| Invalid or incomplete installer | 8 |
| Legacy compatibility required | 19 |
| Manual installation | 83 |
| Missing platform support | 119 |
| Missing repository package | 0 |
| Valid SteamCMD | 221 |
| Valid rsync | 8 |

Before Phase 5: Valid SteamCMD 221, Valid rsync 0, Manual 84, Legacy 21, Invalid 13, Missing platform 119 (229 XML, 339 effective).

## C. PROPOSED, NOT APPLIED (batches 3 to 6 are not edited until the Phase 4 pilot is complete and the owner approves each batch)

### C1. Verified repository packages that could become rsync (batch 4; PROPOSED, NOT APPLIED)

Package and executable are in the listing; every row still needs: protect list, license check (many are commercial games whose data is in the package, e.g. Call of Duty, Quake, MOHAA, UT2004, Soldier of Fortune 2), a real install test.

| XML | OS | Now | Proposed source | Executable in listing |
|---|---|---|---|---|
| bf1942.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/bf1942/linux/` | `start.sh` |
| bfvietnam.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/bfvietnam/linux/` | `start.sh` |
| callofduty.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/callofduty/linux/` | `cod_lnxded` |
| callofduty2.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/callofduty2/linux/` | `cod2_lnxded` |
| callofdutyuo.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/callofdutyuo/linux/` | `coduo_lnxded` |
| callofdutywaw.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/callofdutywaw/linux/` | `codwaw_lnxded` |
| cs2d.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/cs2d/linux/` | `cs2d_dedicated` |
| cs2d.xml | windows | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/cs2d/windows/` | `cs2d_dedicated.exe` |
| cswon.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/cswon/linux/` | `hlds_run` |
| hlwon.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/hlwon/linux/` | `hlds_run` |
| minecraft_bedrock.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/minecraft_bedrock/linux/` | `bedrock_server` |
| mohaa.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/mohaa/linux/` | `mohaa_lnxded` |
| multitheftauto.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/multitheftauto/linux/` | `mta-server64` |
| openttd.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/openttd/linux/` | `openttd` |
| openttd.xml | windows | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/openttd/windows/` | `openttd.exe` |
| quake2.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/quake2/linux/` | `quake2` |
| quake3.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/quake3/linux/` | `q3ded` |
| quake4.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/quake4/linux/` | `q4ded.x86` |
| sanandreasmp.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/sanandreasmp/linux/` | `samp03svr` |
| shoutcast.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/shoutcast/linux/` | `sc_serv` |
| sof2.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/sof2/linux/` | `sof2ded` |
| ut2004.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/ut2004/linux/` | `System/ucc-bin` |
| ut3.xml | linux | Invalid or incomplete installer | `rsync://files.vpn.isaserver.net/repository/games/ut3/linux/` | `Binaries/ut3` |
| ut4.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/ut4/linux/` | `LinuxServer/Engine/Binaries/Linux/UE4Server-Linux-Shipping` |
| vintagestory.xml | linux | Legacy compatibility required | `rsync://files.vpn.isaserver.net/repository/games/vintagestory/linux/` | `VintagestoryServer` |
| warsow.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/warsow/linux/` | `wsw_server.x86_64` |
| wolfet.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/wolfet/linux/` | `etded` |
| xonotic.xml | linux | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/xonotic/linux/` | `xonotic-linux64-dedicated` |
| xonotic.xml | windows | Manual installation | `rsync://files.vpn.isaserver.net/repository/games/xonotic/windows/` | `xonotic.exe` |

### C2. Invalid or missing Steam IDs (batch 3; PROPOSED, NOT APPLIED; the proposals come from general knowledge of these games and were NOT checked online or with SteamCMD in this run)

| XML | Finding | Proposal |
|---|---|---|
| factorio, urban_terror_4 | done in Phase 5c | rsync (applied) |
| sinusbot | installer_name `0`; not a Steam game | no Steam; keep its script installer or package SinusBot in the repository, then rsync |
| minecraft | no ID; Mojang server jar, not Steam | package server.jar plus a Java wrapper in the repository, or keep manual |
| spunkybot | installer_name `spunkybot`; Python bot | repository package or keep script (it is installed beside Urban Terror) |
| fivem | no ID; Cfx.re artifacts, not Steam | repository package of a pinned artifact build, or manual |
| bigbrotherbot | no ID; Python bot | repository package (`tools/bigbrotherbot` exists on the file server) or manual |
| ut3 | no ID; repository package `ut3` has the executable | rsync after license check (UT3 data is commercial) |
| terraria | no ID; LinuxGSM uses app 105600 | verify the official dedicated server download or a repository package; do not guess an ID |

### C3. Other batches (counts from the audit, rows in the JSON report)

- Batch 5 (valid numeric ID that differs from LinuxGSM, to verify with SteamCMD before changing anything): starbound (533830 vs 211820, both OS), killingfloor windows (215350 vs 215360), unturned windows (304930 vs 1110390), teeworlds (spec batch 1, left as SteamCMD).
- Batch 6: 73 platforms with no package or extra downloads (manual or legacy script); listed in the JSON with `batch` 6.
- Legacy compatibility required: 19 platforms, Invalid or incomplete: 8 (murmur linux, 6 batch-3 games above, ut3); these keep today's behaviour.
- Every valid SteamCMD row stays SteamCMD (221). No global replacement of the installer tag was made.


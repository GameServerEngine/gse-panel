# Game catalog and configuration synchronization audit — 2026-11-30

Recorded 2026-11-30 13:16 UTC. Branch: `feature/game-catalog-sync`. Base: `4528c7e51668c9fb857893f198e573f4b2acead9`. Implementation is prepared for review on this branch. **The original task remains open**: artwork acquisition/provenance, real MySQL/upgrade checks, production data, live routing and installation/runtime evidence are not verified. Nothing has been merged, pushed, released or deployed by this task.

## A. Game images

| Measure | Actual local result |
|---|---:|
| XML configurations | 236 |
| Configurations with valid local matching artwork | 147 |
| Distinct matched image filenames | 138 |
| Missing matching artwork | 89 |
| Invalid/undecodable image files | 0 |
| Configurations using legacy filename matches | 82 |
| Explicit reviewed alias mappings | 52 |
| Canonical local image files | 179 |
| Added canonical files, all from existing repository assets | 22 |
| New externally downloaded artwork | 0 |
| Redundant bundled billing files removed from Git | 53 |
| Directories used for catalog artwork | 2 → 1 (`images/games/`) |
| Byte-identical duplicate groups retained for compatibility | 11 |
| Images not associated with any current XML by matching/aliases/content identity | 24 |
| Small matched defaults requiring quality review | 3 |

The two original directories contained 52 identical filename/content pairs, one billing-only file (`half_life_deathmatch.jpg`) and no filename conflicts. All 158 filenames in their original union are retained in the canonical directory. No original canonical image was overwritten. The 22 additions comprise that one billing-only image, 15 visually reviewed 256×256 named game/service icons and six reviewed 460×215 canonical `.jpeg` headers. Existing small `.jpg` selections stay valid. PaperMC/Spigot intentionally share Minecraft Java artwork; Bedrock and Minecraft proxies do not receive that alias.

Two existing `.jpg` files actually contain valid PNG data (`minecraft_bg.jpg`, `space_engineers.jpg`); they decode successfully and their legacy filenames remain valid. Generic documentation letter tiles, a gear and a VMware-marked VirtualBox icon were rejected as game coverage.

Sources, hashes and reuse limitations: [game_image_sources.json](../../images/game_image_sources.json). Original third-party reuse grants are unverified; repository presence and LinuxGSM's software license are not asserted as publisher permission. External retrieval is blocked by DNS. Missing artwork is a separate development/administrative issue and does not disable valid hosting.

Low-resolution matches: doi.xml (120×45), risingstrorm2.xml (120×45), unturned.xml (120×45). These remain readable legacy assets, not newly claimed high-resolution artwork.

## B. LinuxGSM coverage

The independently retrieved [LinuxGSM servers page](https://linuxgsm.com/servers/) at 09:36 UTC listed **148 identifiers**. The dated reference was manually transcribed from that successful retrieval, not generated from the import mapping. Subsequent live shell retrieval fails DNS resolution. The saved comparison is explicitly an offline dated audit, not a claim of a later fresh fetch.

| Measure | Result |
|---|---:|
| LinuxGSM identifiers in dated website reference | 148 |
| Identifiers with matching GSE Linux configurations | 148 |
| Missing identifiers / missing Linux blocks | 0 |
| Mapped GSE XML files (includes alternate configurations) | 152 |
| Mapped XMLs also containing Windows blocks | 86 |
| XML configurations added or changed | 0 |
| Existing configurations whose OS-profile import behavior was corrected | 3 |
| Game installations/runtime tests performed in this task | 0 |

The three importer corrections affect `dayz_arma2co.xml`, `harsh.xml` and `ut3.xml`: Windows-specific mod keys were omitted by the default-Linux import view. The database import now includes all OS profiles, retains legacy empty/trailing-space keys and preserves IDs. Runtime assignment/provisioning filters to the chosen agent OS; no new Windows hosting support was invented.

Every one of the 236 XMLs passes schema and static startup-placeholder checks. Those checks do not establish installation or runtime success. No per-configuration installation/runtime evidence was verified in this task, including the 152 mapped XMLs. The current-upstream LinuxGSM installation-method/start-parameter comparison could not be refreshed over the blocked network. Do not call this verified working support for 148 games.

Full identifiers, game names, GSE keys/files and separate stage fields: [LinuxGSM comparison](linuxgsm-2026-11-30.json), [dated source](linuxgsm-2026-11-30-reference.json).

## C. Database and product coverage

| Stage | Development checkout | Production |
|---|---:|---|
| XML configurations | 236 | Unverified |
| Different XML game-name strings | 230 | Unverified |
| Explicit Linux XML blocks | 194 | Unverified |
| Explicit Windows XML blocks | 153 | Unverified |
| Total explicit OS variants | 347 | Unverified |
| Imported database configuration records | Unverified | Unverified |
| Administrative Game Catalog entries (grouped by XML) | Unverified | Unverified |
| Commercial offers (one per configuration/agent) | Unverified | Unverified |
| Enabled offers | Unverified | Unverified |
| Enabled storefront product cards | Unverified | Unverified |
| Games currently orderable | Unverified | Unverified |
| Games unavailable because of resources | Unverified | Unverified |
| Games unavailable because of telemetry | Unverified | Unverified |
| Missing image matches | 89 | Unverified |
| Public game image references / HTTP responses | Unverified | Unverified |

The 230 names are distinct XML title labels, not an independently deduplicated game-title census. The in-memory test imports 236 configurations with no offers, but that number is **not** an observed development or production panel database count.

Production XML presence/content, `config_homes`, administrative catalog, offers, compatible sell-enabled Linux agents, resource restrictions, public product counts and assigned image references were not queried. Local database socket access is denied; the isolated checkout has no panel configuration. Both public host image probes fail DNS. No production database mutation or deployment was attempted.

Consequently the lists of LinuxGSM games missing at the database, admin-catalog, offer, enabled-offer, storefront and purchase stages are **unknown (`null`)**, not verified empty lists. The comparison artifact preserves this distinction. 72 LinuxGSM identifiers have at least one missing artwork match; their full stable identifiers are listed in the JSON. No current production count is inferred from the user's older observations of 138 storefront products / 124 image references.

## D. Luanti

| Question | Verified result |
|---|---|
| Exists in development XML library | Yes, `luanti.xml`, key `luanti` |
| Exists in current production release | Unverified |
| Validates against configuration schema | Yes, locally |
| Can existing importer process it | Yes, existing database writer exercised with an in-memory prepared-statement adapter |
| Linux executable | `luantiserver` |
| Production `config_homes` entry | Unverified |
| Production administrative Game Catalog visibility | Unverified |
| Production commercial offer exists / enabled | Unverified / unverified |
| Compatible Linux agents configured to sell it | Unverified |
| Resource restrictions | Unverified |
| Matching local artwork | Missing; production references unverified |
| Exact reason it was absent from the public storefront | **Not established without production state** |

This work proves Luanti's XML/import path, not its production import, pricing, enabled offer or availability. Missing artwork does not itself filter a game out of the storefront. It would therefore be incorrect to state that either missing artwork, an unimported XML or absent pricing is the verified production cause.

Remaining administrative investigation: read the actual production file/configuration/offer/agent/availability records, compare with the public storefront, import only if needed through the existing update workflow, and configure an offer only using approved pricing/settings. Acquire verified matching artwork. No Luanti offer, price, agent permission or resource override was created.

## E. Synchronization and correction workflow

SHA-256 hashes and actual expected game/mod identities detect new, modified, removed, invalid, failed and incomplete imports independently of counts/timestamps. OS-block changes and missing Windows-specific mod representations are included. Successful import metadata and the database writes commit together; failure preserves prior successful state. Missing rows can be repaired with recorded original IDs; reused conflicting IDs require review. A renamed file with the same stable key can be reconciled after successful administrator import.

The existing poller invokes the panel-level check outside agent reports, with a five-minute persistent cache and named lock. Supported XML writes/imports and post-update operations force checks. Failure is contained. There is no cron addition or customer-request synchronization scan.

One existing Yellow notification (`issue_key=game_configurations`) is updated with affected names/counts. Reading it does not resolve the issue. In-panel notification works with ntfy off; configured push/mail is attempted once per newly opened issue. Successful correction sets its resolution timestamp and retains it in history. New later drift creates a new notice.

Administration > Game/Mod Config now shows status and the bulk update action; response rendering occurs after writes so it shows the resulting comparison. Importing configurations and configuring sale offers remain separate. Removed XML triggers dependency review, safe retention/retirement or explicit deletion of unused configuration records. Customer data/pricing is never deleted. Archived successfully imported source keeps removed definitions readable for existing installations. Restoring/importing a deliberately retired definition does not reactivate offers: that is a separate explicit action.

Workflow, migration, routing and artwork procedures: [Game configuration management](../GAME_CONFIGURATION_MANAGEMENT.md).

## F. Validation and remaining blockers

Final run: **25 suites passed, 0 failed**. This includes 71 synchronization/import checks, 28 image checks, four provisioning OS-profile checks, four Python LinuxGSM audit tests, real importer SQL via a SQLite adapter, all-XML schema/startup checks, existing allocation/admin/measurement/commitment/reservation tests, billing lifecycle, notifications, map images and update-content protection. All 40 changed PHP files pass lint. [Commands/results](validation-2026-11-30.json).

The strict artwork gate intentionally exits 1 for the 89 unresolved configurations. Live LinuxGSM retrieval and database snapshot return explicit unavailable status; both public image probes fail DNS. These are outstanding acceptance gates, not successful verification.

Not performed: real MySQL migration/replay/fresh installation/rollback, browser workflow, actual SMTP/ntfy transport delivery, live HTTP/routing, production catalog comparison, or game installation/runtime tests. Existing Windows assignments for the three corrected configurations need read-only review; incorrect prior assignments were not silently changed.

The first upgrade runs the old deployed updater. Its treatment of customized artwork must be checked before rollout, as must the live storefront vhost alias. No unfinished implementation was deployed to close these gaps.

## G. Development status

Only this isolated worktree was edited. The owner's completed allocation work remains the branch base, and the shared `working` checkout remains unchanged. Allocation decision, estimate, allowance, alert, measured-profile and placement files are unchanged. The provisioning body has only two call-site edits passing the selected agent into OS-profile selection; it does not alter allocation arithmetic, policies or reservations.

Database changes are migration `0024_configuration_sync` and the matching fresh-install schema. The tables are `configuration_import` and `configuration_check`; existing `notification` gains issue/resolution fields, and configuration tables become transactional. No production migration ran.

Implementation is ready for code review and later merge consideration into `working`; merge/release/deployment gates remain open. No push to `testing` or production action occurred. Commit identity is reported by the final feature-branch commit containing this report; no commit from the allocation work is staged separately.

## Explicit unresolved artwork

Each row lacks a verified matching local image. External source/identity/reuse verification is blocked by network access. Generic letter/gear placeholders are not counted. For `testing_app` and `windev_proof_listener`, these are internal helper/test programs rather than published games; no game artwork has been fabricated. VirtualBox's misleading VMware icon was rejected.

| Game | Game key | XML configuration | Reason |
|---|---|---|---|
| Abiotic Factor | `abioticfactor` | `abioticfactor.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Assetto Corsa Competizione | `acc` | `acc.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Action: Source | `action_source` | `action_source.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Action Half-Life | `actionhalflife` | `actionhalflife.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| American Truck Simulator | `americantrucksim` | `americantrucksim.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| ARK: Survival Ascended | `arkascended` | `arkascended.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| ASTRONEER | `astroneer` | `astroneer.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Ballistic Overkill | `ballisticoverkill` | `ballisticoverkill.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Barotrauma | `barotrauma` | `barotrauma.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Base Defense | `basedefense` | `basedefense.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Battlefront Eternal | `battlefronteternal` | `battlefronteternal.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Battlefield 1942 | `bf1942` | `bf1942.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Battlefield: Vietnam | `bfvietnam` | `bfvietnam.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Black Mesa: Deathmatch | `blackmesa_dm` | `blackmesa_dm.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Blade Symphony | `bladesymphony` | `bladesymphony.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| BrainBread | `brainbread` | `brainbread.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Codename CURE | `codenamecure` | `codenamecure.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Core Keeper | `corekeeper` | `corekeeper.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Craftopia | `craftopia` | `craftopia.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Counter-Strike 2 | `cs2` | `cs2.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Counter-Strike: WON2 | `cswon` | `cswon.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Day of Dragons | `dayofdragons` | `dayofdragons.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Double Action: Boogaloo | `doubleaction` | `doubleaction.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Empires Mod | `empires` | `empires.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Enshrouded | `enshrouded` | `enshrouded.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| ET: Legacy | `etlegacy` | `etlegacy.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| FiveM | `fivem` | `fivem.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Gearbox | `gearbox` | `gearbox.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| GROUND BRANCH | `groundbranch` | `groundbranch.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Half-Life Deathmatch: Source | `hldm_source` | `hldm_source.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Half-Life: WON2 | `hlwon` | `hlwon.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| HumanitZ | `humanitz` | `humanitz.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| HYPERCHARGE: Unboxed | `hypercharge` | `hypercharge.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Hytale | `hytale` | `hytale.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Icarus | `icarus` | `icarus.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| IOSoccer | `iosoccer` | `iosoccer.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Jabroni Brawl: Episode 3 | `jabronibrawl3` | `jabronibrawl3.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Just Cause 3 Multiplayer | `justcause3mp` | `justcause3mp.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Luanti | `luanti` | `luanti.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Military Conflict: Vietnam | `mcvietnam` | `mcvietnam.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Medieval Engineers | `medievalengineers` | `medievalengineers.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Minecraft Bedrock | `minecraft_bedrock` | `minecraft_bedrock.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Natural Selection | `naturalselection` | `naturalselection.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Necesse | `necesse` | `necesse.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| NS2: Combat | `ns2combat` | `ns2combat.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| OpenRA: Red Alert | `openra_ra` | `openra_ra.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Palworld | `palworld` | `palworld.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Pavlov VR | `pavlov` | `pavlov.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Project CARS | `projectcars` | `projectcars.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Project CARS 2 | `projectcars2` | `projectcars2.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Project Zomboid | `projectzomboid` | `projectzomboid.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Quake 2 | `quake2` | `quake2.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Quake Live | `quakelive` | `quakelive.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| QuakeWorld | `quakeworld` | `quakeworld.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Red Orchestra: Ostfront 41-45 | `redorchestra` | `redorchestra.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Rising World | `risingworld` | `risingworld.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| RuneScape: Dragonwilds | `rs_dragonwilds` | `rs_dragonwilds.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Running With Rifles | `runningwithrifles` | `runningwithrifles.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Satisfactory | `satisfactory` | `satisfactory.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| SCP: Secret Laboratory | `scpsl` | `scpsl.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Shoutcast server | `shoutcast` | `shoutcast.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Shoutcast server Bot | `shoutcast_bot` | `shoutcast_bot.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| SinusBot for TS 3 and Discord | `sinusbot` | `sinusbot.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Soldier of Fortune 2: Gold Edition | `sof2` | `sof2.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Sons Of The Forest | `sonsoftheforest` | `sonsoftheforest.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Soulmask | `soulmask` | `soulmask.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| SourceForts Classic | `sourceforts` | `sourceforts.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Squad 44 | `squad44` | `squad44.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| StickyBots | `stickybots` | `stickybots.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Stormworks: Build and Rescue | `stormworks` | `stormworks.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Survive the Nights | `survivethenights` | `survivethenights.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Sven Co-op | `svencoop` | `svencoop.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Teeworlds | `teeworlds` | `teeworlds.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Testing App | `testing_app` | `testing_app.xml` | Internal test/helper configuration; no verified game artwork; no placeholder counted. |
| Team Fortress 2 Classified | `tf2classified` | `tf2classified.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| The Front | `thefront` | `thefront.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| The Isle | `theisle` | `theisle.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| The Specialists | `thespecialists` | `thespecialists.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Tower Unite | `towerunite` | `towerunite.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Unreal Tournament (UT4 pre-alpha) | `ut4` | `ut4.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Vampire Slayer | `vampireslayer` | `vampireslayer.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| VirtualBox | `vbox` | `vbox.xml` | VirtualBox artwork not verified; existing VMware-marked icon rejected. |
| Velocity Proxy (Minecraft) | `velocity` | `velocity.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Vintage Story | `vintagestory` | `vintagestory.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| V Rising | `vrising` | `vrising.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Warfork | `warfork` | `warfork.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| Waterfall Proxy (Minecraft) | `waterfall` | `waterfall.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |
| WinDev Proof Listener (test only) | `windev_proof_listener` | `windev_proof_listener.xml` | Internal test/helper configuration; no verified game artwork; no placeholder counted. |
| Zombie Master: Reborn | `zombiemaster_reborn` | `zombiemaster_reborn.xml` | No matching local artwork; source/reuse permission unverified; network retrieval blocked. |

## Retained duplicate and unmatched assets

These are reported for review, not automatically removed because filenames may be administrator-selected. Full duplicate groups, unused images and genuinely unmatched assets are in the development snapshot. Existing custom assignments on production are not known until its read-only audit is available.

## Changed files for review

The 53 deleted module paths are bundled artwork retained in the canonical directory. No original canonical image was overwritten.

```text
M CHANGELOG.md
A docs/GAME_CONFIGURATION_MANAGEMENT.md
M docs/NTFY.md
M docs/TODO.md
A docs/WORKLOG.md
M docs/WORK_STATUS.md
A docs/audits/development-2026-11-30.json
A docs/audits/game-catalog-2026-11-30.md
A docs/audits/linuxgsm-2026-11-30-reference.json
A docs/audits/linuxgsm-2026-11-30.json
A docs/audits/validation-2026-11-30.json
A docs/codex-history/2026/2026-11-30-1316-game-catalog-sync.md
A docs/features/game-catalog-sync.md
M examples/apache/gameservers.world-billing-vhost.conf
A images/game_image_aliases.json
A images/game_image_sources.json
A images/games/bf2.png
A images/games/bloodfrontier.png
A images/games/brainbread2.jpeg
A images/games/cspro_mod.png
A images/games/dmc.jpeg
A images/games/dods.jpeg
A images/games/half_life_deathmatch.jpg
A images/games/halo_ce.png
A images/games/hidden_source.png
A images/games/hl2dm.jpeg
A images/games/hltv.png
A images/games/hurtworld.jpeg
A images/games/mohaa.png
A images/games/mohbr.png
A images/games/mohsp.png
A images/games/mohspdemo.png
A images/games/smokin_guns.png
A images/games/teamspeak2.png
A images/games/tf2.jpeg
A images/games/trackmanianf.png
A images/games/urban_terror_4.png
A images/games/ventrilo.png
A images/legacy_game_images.json
M includes/database_mysqli.php
M includes/functions.php
A includes/game_images.php
M includes/helpers.php
M install/gse_panel.sql
M install/vhost-templates/storefront.conf.tpl
M modules/billing/admin_catalog.php
M modules/billing/bootstrap.php
M modules/billing/content/default.php
M modules/billing/content/gameservers-world.php
M modules/billing/create_servers.php
M modules/billing/docs.php
D modules/billing/images/games/7dtd.jpg
D modules/billing/images/games/arkse.jpg
D modules/billing/images/games/arma2.jpg
D modules/billing/images/games/arma2_operation_arrowhead.jpg
D modules/billing/images/games/arma_3.jpg
D modules/billing/images/games/asseto.jpg
D modules/billing/images/games/avorion.jpg
D modules/billing/images/games/brainbread_2.jpg
D modules/billing/images/games/chivalry.jpg
D modules/billing/images/games/citadel.jpg
D modules/billing/images/games/colonysurvival.jpg
D modules/billing/images/games/conanexiles.jpg
D modules/billing/images/games/cs_go.jpg
D modules/billing/images/games/cstrike.jpg
D modules/billing/images/games/cstrikesource.jpg
D modules/billing/images/games/day_of_defeat_source.jpg
D modules/billing/images/games/day_z.jpg
D modules/billing/images/games/dayz_epochmod.jpg
D modules/billing/images/games/dayz_mod.jpg
D modules/billing/images/games/deathmatch_classic.jpg
D modules/billing/images/games/dst.jpg
D modules/billing/images/games/eco.jpg
D modules/billing/images/games/eurotruck2.jpg
D modules/billing/images/games/factorio.jpg
D modules/billing/images/games/fistful_of_frags.jpg
D modules/billing/images/games/garrys_mod.jpg
D modules/billing/images/games/half-life2_deathmatch.jpg
D modules/billing/images/games/half_life_deathmatch.jpg
D modules/billing/images/games/harsh.jpg
D modules/billing/images/games/hurt_world.jpg
D modules/billing/images/games/insurgency.jpg
D modules/billing/images/games/insurgency_sandstorm.jpg
D modules/billing/images/games/killing_floor.jpg
D modules/billing/images/games/killing_floor_2.jpg
D modules/billing/images/games/left_4_dead.jpg
D modules/billing/images/games/left_4_dead_2.jpg
D modules/billing/images/games/minecraft.jpg
D modules/billing/images/games/miscreated_server.jpg
D modules/billing/images/games/mordhau.jpg
D modules/billing/images/games/nomoreroominhell.jpg
D modules/billing/images/games/ootow.jpg
D modules/billing/images/games/rust_header.jpg
D modules/billing/images/games/scp.jpg
D modules/billing/images/games/squad.jpg
D modules/billing/images/games/starbound.jpg
D modules/billing/images/games/stationeers.jpg
D modules/billing/images/games/team_fortress_2.jpg
D modules/billing/images/games/team_fortress_classic.jpg
D modules/billing/images/games/terraria.jpg
D modules/billing/images/games/urt.jpg
D modules/billing/images/games/valheim.jpg
D modules/billing/images/games/wurmu.jpg
D modules/billing/images/games/zombie_panic_source.jpg
M modules/billing/includes/catalog_admin.php
M modules/billing/includes/catalog_games.php
M modules/billing/includes/catalog_os.php
M modules/billing/includes/catalog_storefront.php
M modules/billing/includes/provision_body.php
M modules/billing/index.php
M modules/billing/order.php
M modules/billing/serverlist.php
M modules/billing/tests/CatalogOsTest.php
A modules/billing/tests/GameImagesTest.php
A modules/billing/tests/ModOsTest.php
M modules/config_games/config_servers.php
A modules/config_games/configuration_admin.php
A modules/config_games/configuration_import.php
A modules/config_games/configuration_sync.php
M modules/config_games/create.php
M modules/config_games/module.php
M modules/config_games/server_config_parser.php
M modules/config_games/set_params.php
A modules/config_games/tests/ConfigurationSyncTest.php
M modules/dsi/image.php
A modules/notifications/configuration_notice.php
M modules/notifications/functions.php
M modules/notifications/my_notifications.php
M modules/notifications/tests/my_notifications_page_test.php
M modules/status_history/poller.php
A modules/update/game_image_consolidation.php
M modules/update/update_user_content.php
A sql/migrations/0024_configuration_sync.sql
A tools/audit_game_catalog.php
A tools/audit_game_images.php
M tools/find_missing_game_icons.py
M tools/lgsm_xml/README.md
A tools/lgsm_xml/audit_catalog.py
A tools/lgsm_xml/test_audit_catalog.py
```

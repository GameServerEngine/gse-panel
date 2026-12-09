# Query library update investigation (2026-12-06)

Scope: read-only research on the ChatGPT handoff "GSE Game Server Query Library Modernization". Upstreams were cloned into `/tmp/upstream` (scratch, not in the repo); nothing in production was changed. This covers the first stage of the handoff only (inventory, comparison, what our code has to change). Benchmarks, fixtures, the knowledge base and MCP work have NOT been started.

## Verdict
- **GameQ: worth updating, but not as a drop-in.** Ours is Austinb GameQ 3.1.0-era with GSE patches (113 protocol ids). SoftCreatR GameQ 5.4.0 has 197 ids, needs PHP 8.1+ (core and dev are 8.3.6) and replaces every protocol file.
- **LGSL: do NOT replace.** Upstream is nearly dormant, and our copy has 47 types upstream does not have. Replacing it would remove 38 types our XMLs use. Cherry-pick instead.
- **GameDig: already current on npm** (5.3.3). Repo head adds 4 games.
- **Everything the handoff states about versions and revisions checked out**, with two corrections below.

## Verified versions
| Library | Version | Date | Revision | License | Needs | Ids |
|---|---|---|---|---|---|---|
| Local LGSL | 5.8 Beta 21 | n/a | n/a | GPL-3 | PHP | 154 types, 163 protocol entries |
| Upstream LGSL (tltneon) | 6.2.1 (tag 2023-12-19); master 71ea5eb 2025-12-09 | | 71ea5eb | GPL-3 | PHP | 136 types, 144 protocol entries |
| Local GameQ | composer says 2.0.4; code is v3.1.0-era | | n/a | LGPL-3.0+ | PHP | 113 |
| Austinb GameQ | v3.1.0; v3.2.0-beta.2 = master 223ef52 (2026-12-04) | | 223ef52 | LGPL-3.0+ | PHP >=5.6, ext-bz2, ext-xml | 140 files at 3.1.0, 158 ids at head |
| SoftCreatR GameQ (SoftCreatRMedia/GameQ) | 5.4.0 | 2026-11-28 | 4dcf342 | LGPL-3.0-or-later | PHP ^8.1, ext-curl, libxml, simplexml, xml | 197 ids (204 protocol files) |
| GameDig | 5.3.3 (npm, 2026-05-26); repo head 22e455f (2026-11-16) | | 22e455f | MIT | node | 358 bundled, 362 at head |

Corrections to the handoff: (1) LGSL "7.0.0 development" is a tag dated 2023-11-11, older than 6.2.1, with a restructured `src/` tree; it is not newer code. (2) The old `SoftCreatR/GameQ` repo is frozen at v3.1.0 (2025-02); the live one is `SoftCreatRMedia/GameQ`.
Not reviewed: Pine Hosting, Gasjki, MTXServ, t0xicVybez GameQuery (xPaw SourceQuery 6.0.0 and Minecraft Query 5.0.0 were only cloned).

## What GSE changed locally
GameQ (baseline Austinb v3.1.0: 86 of our 113 protocol files are byte-identical, 27 differ, 2 are ours):
- Added protocols: `Homefront`, `Starbound` (both missing from every newer upstream; our XMLs use them).
- `GameQ.php`: `mbstring` instead of `utf8_encode` (deprecated in PHP 8.2), `(array)` casts, shims `requestData()` and `setFilter()`; lacks upstream `getServers()`/`getOptions()`.
- `Server.php`, `Buffer.php`: PHP 8 null safety, hostname resolution; `Source.php`: A2S challenge in the info request.
- Several protocol files differ because ours are older or patched (Arma3 lacks upstream's DLC table, Rust lacks upstream's keyword parsing, plus Ventrilo, TeamSpeak 2/3, Mumble, Unreal2, Gamespy and others). Each needs a diff review before anything is dropped.
- A legacy-looking `protocol/GameQ/gameq/` subtree sits next to the modern files.
LGSL: 47 types that upstream lacks, so GSE (or OGP before it) added them. Four stray backup copies sit in `protocol/lgsl/` (`lgsl_protocol.php.080723`, `.save.1`, `.save.2`, `lgsl_protocol.save`).

## Coverage findings
- Our XMLs use 18 distinct GameQ names. All exist in Austinb head and SoftCreatR except `homefront` and `starbound`.
- Our XMLs use 74 distinct LGSL names; all exist locally; 38 are missing from upstream LGSL (7dtd, rust, valheim, dayz, ns2, squad, theforest, unturned, wreckfest, xonotic, and others).
- SoftCreatR GameQ adds 87 ids over ours, among them: cs2, valheim, palworld, enshrouded, satisfactory, vrising, zomboid, factorio, arksa, armareforger, hll, scum, luanti, vintagestory, openrct2, mindustry, fs13 to fs25, ets2, ats, subnautica2, stormworks, stationeers, wreckfest. Austinb head adds 47 over ours.
- Upstream LGSL adds 29 types: arkascended, avp2010, beammp, bf4, callofduty4, callofdutybo3, callofdutyiw, cryofall, discord, eco, factorio, farmsim, gtac, m2mp, mafiac, minecraft, mumble, necesse, palworld, rallym, scum, sf, srb2, stalkercop, teaspeak, terraria, ts, ts3, wow. It also changed the protocol function for 5 shared ids (jc2mp, bf3, ragemp, fivem, arma2) and fixed RTCW Coop max players (2025-12-09).
- Of the 16 XMLs with no query today: GameDig covers Luanti (`minetest`), Vintage Story, Hytale, Trackmania Nations/Forever, ShootMania and Mafia 2 Online; SoftCreatR GameQ covers Luanti, Vintage Story and Mafia 2. Nothing I checked covers UT4, OpenRA, FreeCol, FlightGear or CoD Black Ops 1.
- "Supported in source" only. Nothing here was tested against a live server.

## What our code has to change
GameQ to SoftCreatR 5.4.0:
1. Both versions use the `GameQ\` namespace, so they cannot be loaded in one PHP process. Side by side needs a renamed namespace (for example `GameQ5\`) or a separate process.
2. API: same `addServer`/`process`, but typed signatures, no `requestData()`/`setFilter()` (keep our shims in one adapter, `GameQMonitor`), and a configurable HTTP client. Result array keys must be fixture-compared against ours before the switch (not yet done).
3. Keep `Homefront` and `Starbound` as local protocol files; check how 5.4.0 registers extra protocols.
4. New options worth using: `timeout` (default 3 s), `max_servers_per_batch` (50), `max_follow_up_rounds`.
5. Dev server PHP has no `bz2` (core does); 5.4.0 does not require it.
6. Delete `protocol/GameQ/gameq/` after confirming no caller uses it.
LGSL: keep ours; port the 29 new types and 5 changed protocols into our file as documented patches; delete the four backup copies.
GameDig: rebuild the bundle with `protocol/gamedig/build.sh` when a release adds ats, mindustry, tce, vein.
Query layer (`protocol/query.php`): add `gameq` and `lgsl` adapters beside `gamedig`; today it returns 0 for unknown player counts (the handoff wants null), so consumers need checking first.
XML: add `<query_provider>` and `<gamedig_query_name>` to `config_servers.php`, `schema_server_config.xml` (two places) and `xml_tag_descriptions.php`, `xml_config_creator.php`.
Places that branch on `<protocol>` `lgsl`/`gameq` today: `includes/api_functions.php`, `includes/lifecycle_contract_helpers.php`, `modules/dsi/*` (image, list, user, admin), `modules/dashboard/query_ref.php`, `modules/gamemanager/` (`server_monitor.php`, `stop_server.php`, `mini_start.php`, `start_server.php`, `restart_server.php`), `modules/rcon/rcon.php`.

## Suggested order
1. Fixtures: capture result arrays from the current GameQ and LGSL for the 11 handoff test games, as the regression baseline.
2. GameQ 5.4.0 under a renamed namespace, with an adapter, and compare against the baseline.
3. Add the `gamedig_query_name` and `query_provider` XML fields and the adapter-based provider selection.
4. Cherry-pick LGSL additions.
5. Switch the monitors one game family at a time; never on production without approval.

## Not done
Live-server testing, benchmarks, license review beyond the headers above, the other four PHP libraries, the knowledge-base extraction and the MCP tools.

## Deeper review (2026-12-06, later)
Plain-language verdict: update GameQ (it is compatible once an adapter exists), keep LGSL and borrow from it, GameDig is current.

Tested, not just read:
- SoftCreatR GameQ 5.4.0 copied with its namespace renamed `GameQ\` to `GameQ5\` (635 references, every file lints). Both libraries then ran in ONE PHP process, so the side-by-side install works.
- Both queried the same fake Steam server that demands the modern A2S challenge. For every field `GameQMonitor.php` reads (`gq_online`, `gq_numplayers`, `gq_maxplayers`, `gq_hostname`, `gq_mapname`, `gq_password`, `gq_joinlink`, and the `players` list) the results are identical. Top-level result keys are identical too. The new one took about 800 ms against 400 ms (it negotiates the challenge step by step); real servers still need measuring.
- Port offset and transport match for 16 of our 18 GameQ names (the other two are Homefront and Starbound, which stay ours).
- Player names are already escaped when shown (`htmlentities` in both player-list helpers). Not checked: how the server hostname is shown.
- Harness (scratch, in `/tmp/gqcmp`, not committed): fake Steam server in Node, `cmp.php` comparing both results, `ports.php`. Worth turning into the regression fixtures.

What our 73 active games would actually gain:
- 46 games use LGSL and 25 use GameQ, and most of both groups use the generic Source (Steam A2S) query. That one protocol path serves about 60 of 73 games, so the Source rework is the biggest single win: server-driven challenges, validated reassembly of split and bzip2 responses (checksum, count, size limits), per-socket size and packet limits, bounded batches of 50 servers. `ext-bz2` becomes optional, which also removes a difference between the dev server (no bz2) and core (has it).
- Satisfactory: our XML queries it as plain Source. 5.4.0 implements the game's own Lightweight Query API. If Satisfactory does not answer Steam queries, it shows as not responding today; needs a live test.
- Minecraft Bedrock (our `minecraftpe`): 5.0 updated it to the current RakNet framing.
- Squad (and Squad 44): updated Epic Online Services session matching with Source fallback.
- 35 of our 48 non-GameQ active games have a GameQ 5.4.0 id of their own (cs2, csgo, tf2, dods, hl2dm, nmrih, insurgency, arma3, dayz, conanexiles, avorion, hurtworld, mordhau, squad, urbanterror and the generic `source` ones), so they can move to GameQ without losing anything. Games with no GameQ id stay on LGSL.
- Luanti is the one active game with no query at all; GameQ 5.1 (official directory) and GameDig (`minetest`) can both cover it.
- Also added upstream and useful as we add games: Palworld REST, Factorio, Enshrouded, Arma Reforger, FiveM/RageMP updates, Farming Simulator 13 to 25, Windrose, Dragonwilds.

One existing behavior to know: the game monitor skips queries entirely when a user owns 15 or more servers (`query_num_servers_stop`), so those servers show as "half" whatever library is used.

Recommended path (nothing here deployed):
1. Vendor GameQ 5.4.0 as `protocol/GameQ5/` with the namespace renamed and a one-line patch note, plus a `GameQ5Adapter` that returns today's result shape. Keep `Homefront`/`Starbound` as local protocols and check how 5.4.0 registers them.
2. Add the `gameq5` option next to `gameq` in `protocol/query.php`; switch `GameQMonitor.php` per game with an XML flag, starting with `source`-only games on the dev server.
3. Measure real latency and false-offline rate on a few live servers per family before changing defaults.
4. LGSL: keep, port the 29 new types and 5 changed protocols, delete the four backup copies.
5. Leave `protocol/GameQ/` (old) in place until every XML is switched, then remove it.

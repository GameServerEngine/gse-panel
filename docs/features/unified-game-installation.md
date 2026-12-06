# Unified game installation (SteamCMD + native rsync)

## Request and scope
Owner: Claude (via Leroy), requested by Frank 2026-12-03. Restore rsync as a native installation method in the central install controller (`gamemanager_trigger_update_install`). The game XML plus the destination agent OS decide the installer; no admin or customer method selector. SteamCMD stays for Steam games, rsync installs from the private file repository (`rsync://files.vpn.isaserver.net/repository/`), post_install only configures. Spans three repos: this panel, gse-agent-linux, gse-agent-windows. Full specification: the owner's "GSE UNIFIED STEAMCMD AND RSYNC INSTALLATION" implementation document (33 sections, 8 phases, section 32 definition of done). Stored verbatim at docs/plans/unified-game-installation-spec.md (the authoritative spec for all phases; read it before any phase).

Acceptance criteria: section 32 of that document. Production deployment is NOT authorized. No existing customer game server is touched; tests use isolated homes on game4 (Linux) and game3 (Windows).

## Branch and worktrees

**2026-12-06 correction: this is no longer branch-only.** The panel branch was merged into `working` and deployed (core 2.48.1 has `includes/game_installation.php`, `rsync_source` in the schema and the `start_rsync_install_v2` wrappers; luanti, teamspeak3 and urban_terror_4 use `<rsync_source>`). Both agents' `working` have `GSE/Installation.pm` and the RPC; the last stranded agent commit (mods/ and tools/ sources) was landed on `working` today (Linux 04fb9fc, Windows 5170a8a). Whether the game hosts run that agent build is not verified. The three worktree folders were removed 2026-12-06; the branch is still there for reference (`git worktree add <path> feature/unified-game-installation`). The sections below are the 2026-12-03 checkpoints and are out of date.

Branch `feature/unified-game-installation` in all three repos, isolated worktrees (nothing pushed; pushing `working` auto-syncs `testing`):
- Panel: /home/dev/projects/gse-panel-unified-install, base 277fab53
- Linux agent: /home/dev/projects/gse-agent-linux-unified-install, base 34ad52a
- Windows agent: /home/dev/projects/gse-agent-windows-unified-install, base 0c58538
The original panel checkout (`working`) holds unrelated uncommitted billing/allocation work by another engine (18 modified, 4 untracked files). It was not touched.

## Baseline differs from the spec
Spec baselines: panel 277fab53, Linux 24b2f9f, Windows 87b28ab. Linux and Windows `working` are 2 commits ahead of those (prerequisite manifest, game tester 1.3.2), local only, not pushed. Panel matches.

## Dependencies and next steps
1. Phase 1 (panel): add `rsync_source` to schema, editor, parser, tag docs; conditional validator; fix OS resolution (agent OS first, then load XML; reject unknown OS instead of defaulting to Linux).
2. Phase 2: shared `GSE/Installation.pm` and `start_rsync_install_v2` + `installation_status` on both agents.
3. Phase 3: RPC wrapper, controller dispatch, manual/reseller/API/billing entry points.
4. Later phases per spec section 29.

## Checkpoints
### 2026-12-03 07:30 UTC, Claude, Phase 0 baseline
Read project and workspace AGENTS.md, WORK_STATUS, TODO. Created the three worktrees. Ran existing relevant tests in the worktrees (clean trees at the base commits). Nothing implemented.

Baseline failures (all present before any change):
| Repo | Test | Result |
|---|---|---|
| Panel | modules/gamemanager/tests/get_server_log_endpoint_test.php | exit 255, uncaught exception from get_server_log.php line 123 |
| Panel | modules/gamemanager/tests/start_port_test.php | exit 1, "start with the configured port is sent" |
| Panel | tools/agent_parity_check.py | exit 1, differences grew 171 > 165 (sub_different 73>72, sub_only_linux 61>60, sub_only_windows 37>33) |
| Linux | tests/validate_lifecycle_game_key_contract.sh | exit 1, cannot extract game-key path helper block |
| Linux | tests/validate_linux_agent_contract.sh | exit 2, Cfg/Config.pm not on @INC when run from the worktree |
| Windows | tests/validate_agent_scripts_layout.sh | exit 1, stale ~/GSP path in scripts/game-tester/README.md |
| Windows | tests/validate_offline_installer_contract.sh | exit 1, missing is_managed_script_path() in agent_launch.sh |
| Windows | tests/validate_release_update_contract.sh | exit 1, missing release URL message in agent_core.pl |

All other panel (tests/*_test.php, config_games, billing GameReference/OrderOptionsInstall), Linux and Windows tests passed. The parity failure matters: the new RPCs must not widen it unnecessarily. Not yet determined whether the log-endpoint and start-port failures are environment related.

Uncommitted changes in this worktree before this record: none.
Next safe action: Phase 1, starting with the schema and the OS-resolution fix in update_actions.php.

## XML contract (Phase 1, implemented 2026-12-03)
Decides nothing at runtime yet; Phase 3 wires it into the controller.
- `<rsync_source>` (nonEmptyString, optional) directly after `<installer>` at root and inside `<os><linux|windows>`. `<rsync_protect>` (nonEmptyString, optional) directly after it, same two places. A platform block replaces the root value (existing `apply_os_block`).
- `<installer>`: `steamcmd` (`steam` is the old spelling), `rsync`, or absent (legacy script install when a pre/post script exists, otherwise manual). Anything else is refused by the resolver.
- Only the ACTIVE installer is checked. steamcmd ignores `rsync_source`/`rsync_protect` (even garbage inherited from the root); rsync ignores `installer_name`, `installer_login`, `betaname`, `betapwd`, `steam_bitness`.
- Source shape (the only one accepted, `validate_rsync_source($source, $os)`): `rsync://files.vpn.isaserver.net/repository/games/<key>/<linux|windows>/`. Key is `[A-Za-z0-9][A-Za-z0-9_-]*` (no dots, so no traversal or hidden/maintenance folders), trailing slash required, folder must equal the agent OS. No user, port, query, fragment, `%` encoding, spaces or shell characters. The key may differ from the XML `game_key`.
- `rsync_protect`: one relative path per line, trailing `/` protects a folder; allowed characters letters, digits, `. _ + = , @ ( )`, space and `/`; no absolute, drive, `.`/`..`, empty segments, leading dash, wildcards or shell characters; at most 200 paths. Separate from `lock_files`.
- Steam: `installer_name` must be a positive integer (1 to 10 digits, no leading zero). The game key or mod key is never substituted.
- Resolver `includes/game_installation.php`: `resolve_game_installation_definition($server_xml, $os, $mod_key, $architecture, $mod_row)` returns `['ok','error','definition']`. Definition keys: game_key, os, architecture (x86/x64 from the agent), installer (steamcmd|rsync|manual|legacy), mod_key, app_id, installer_login, beta, beta_password, steam_bitness, rsync_source, rsync_protect (list), executable, executable_location, pre_install, post_install, lock_files. `beta_password` and `installer_login` are needed by the controller, so use `game_installation_log_view()` before logging or returning a definition. The Steam account and password come from panel settings and are never in the definition. The OS must be exactly linux or windows (never guessed).
- Editor: `config_games_validate_xml_file()` also checks `rsync_protect` whenever present and, for an rsync installer, a valid source per platform (a game with no os block may point at either). Steam rules are deliberately NOT enforced in the editor so unmigrated games stay editable (Phase 5 corrects the catalog). New sections are inserted in schema order by `config_games_insert_in_schema_order()`; `os` and `workshop_support` are now in the editor's order list. Unknown tags and platform blocks are kept (DOM edit). The source is a game-definition tag, not a customer setting.
- XML creator wizard: installer is None, SteamCMD (`steamcmd`) or rsync; SteamCMD needs a numeric application ID on every mod (the old default of the game key as ID is gone); rsync needs a valid source (and optional protect list), passed through the wizard pages.
- Install OS order in `gamemanager_trigger_update_install()`: agent, status check, `gamemanager_agent_os()` (live `what_os`, cross-checked with the saved server OS; unknown or disagreeing is refused), `read_server_config($xml, $os)`, game root, rest unchanged. `game_host_platform()` returns `unknown` for an empty, failed, unrecognised or contradictory answer; `assign_server.php` (its two callers) stops on unknown.

## Checkpoint 2026-12-03 07:50 UTC, Claude, Phase 1 XML contract
Implemented and tested locally; one commit on the feature branch; not pushed or deployed.
Files changed: modules/config_games/{schema_server_config.xml, server_config_parser.php (comment only), config_servers.php, xml_tag_descriptions.php, create.php, set_mods.php, set_params.php, cli-params.php, xml_config_creator.php}, modules/gamemanager/update_actions.php, modules/reseller/assign_server.php, includes/{functions.php, game_path_helpers.php (stale comment), game_installation.php (new)}, tests (new): tests/game_installation_test.php, modules/config_games/tests/installation_editor_test.php, modules/gamemanager/tests/update_install_os_test.php, tests/fixtures/installation/*.xml; CHANGELOG.md, docs/TODO.md, docs/WORK_STATUS.md, this record, docs/codex-history/2026/2026-12-03-0750-unified-install-phase1-xml-contract.md. No file in modules/config_games/server_configs/ changed.
Commands: `php` on every tests/*_test.php, modules/config_games/tests/*.php, modules/gamemanager/tests/*.php, the three billing tests, `python3 tools/agent_parity_check.py`, `php -l` on changed files.
Results: all pass except the baseline failures (get_server_log_endpoint_test.php exit 255, start_port_test.php exit 1, agent_parity_check.py same 171 > 165 numbers as the baseline, not worse). New tests: 109 + 29 + 21 checks, all pass. validate_server_configs.php: every catalog XML valid.
Not done on purpose: the controller does not call the resolver and still falls back to the mod key when `installer_name` is missing (Phase 3); no rsync RPC or dispatch; reseller `assign_server.php` and billing paths unchanged except the unknown-OS stop; no catalog migration.
Next safe action: Phase 2, shared `GSE/Installation.pm` and `start_rsync_install_v2` + `installation_status` in both agent worktrees, using `validate_rsync_source` and `validate_rsync_protect` here as the contract for the agent-side checks.

## Checkpoint 2026-12-03 08:17 UTC, Claude, Phase 3 panel integration
Implemented and tested with mocks only; one commit on the feature branch; not pushed or deployed. No agent was contacted and no agent worktree was changed.

### What exists now
- `includes/lib_remote.php`: `start_rsync_install_v2()` (arguments in the agent contract order, each encrypted, check last; returns `accepted`, `rejected`, `start_failed`, `bad_key`, `agent_fault`, `no_reply` or `unexpected_reply`, and only an integer 1 is `accepted`), `installation_status()`, `installation_cancel()` (decoded like `agent_version`; a fault or no answer is `agent_unreachable`), `rsync_install_capability()` (`agent_version` must report `rsync_install_v2` and `install_contract` both 1). The legacy `start_rsync_install` wrapper stays absent: nothing needs it.
- `includes/installation_state.php` (new): state groups (active, completed, failure), `installation_status_read()`, `installation_screen_state()`, last rejection reader. A failed, cancelled, interrupted, unknown or missing state is never "completed".
- `includes/game_installation.php`: `rsync_source_key()` added. The agent requires the `game_key` it receives to equal the key inside `rsync_source`, so that repository key is sent (it may differ from the XML `game_key`).
- `modules/gamemanager/update_actions.php`, `gamemanager_trigger_update_install()`, split into short functions. Order: home and mod checks, agent online, live agent OS (cross-checked), XML for that OS, game root, running-server protection, running update screen (`already_running`), mod, then dispatch. `master_server_home_id` goes to the master copy before any installer logic.
  - `steamcmd`: definition validated by the resolver (numeric `installer_name`), the existing `steam_cmd` RPC with the same arguments as before.
  - `rsync`: capability check, `installation_status` (active job gives `already_running`, no second job), `start_rsync_install_v2` with `management_home` (the home folder, never `gamefiles`), repository key, source, exec paths, hooks from `resolve_installation_hooks`, XML `lock_files`, `rsync_protect` as lines, `install_mode`. `accepted` gives `ok`, `started`, `completed` false plus `installation_id` and `installation_state` read back from the agent. `rejected` re-reads the status: an active job is `already_running` (race), otherwise `rsync_rejected` with the agent's recorded reason. Every other outcome is an `rsync_*` error. Never a fallback to SteamCMD or scripts.
  - `manual`: `ok` false, `error_code` `manual_install_required`, never started or completed.
  - legacy (explicit, logged as `DEPRECATED legacy installation path used`): a steamcmd XML whose mod has no `installer_name` (mod key used, as before), an installer tag the resolver does not know with scripts, and an XML with no installer tag but scripts. Scripts are run as before; they are never returned or logged.
  - Result keys: `trigger, home_id, mod_id, ok, pending, started, already_running, completed, message, output` plus `installer, installation_id, installation_state, error_code`. `install_mode` option: `install` for a first install (billing, reseller), otherwise `update`.
- Entry points: `update_server.php` (one Update button, `monitor_buttons.php` neutral icon; method, phase, progress, log tail, failure reason, cancel through `installation_cancel` for rsync, `stop_update` for the others, Steam Guard SteamCMD only; a finished screen without an agent record is "ended, result cannot be verified", never "completed"), `group_operations.php` (inspected: only start, stop, restart, no install path, unchanged), `modules/reseller/assign_server.php` (controller as `install`; the `installation` field, rsync.list, the public mirror and the direct rsync call are gone; the form XML preview still reads the XML only for `max_user_amount`), `api.php` update (every type except `master` goes through the controller, `type` optional, no key suffix OS guess, answers 200 only for an accepted or running install, else 335 with `error_code`; the master copy keeps its own code and rights check), billing (`provision_body.php` passes `install_mode` install on both calls and maps started/already_running/completed/pending/failed as before; `billing_detect_install_state()` reads the XML for the agent OS and, for rsync games, requires the agent record to say completed, so a failed or running job is not "complete" even when the executable exists; the new-server email says "created" and that files are still installing).
- Hooks: `modules/user_games/install_cmds.php` now uses `resolve_installation_hooks()`, which fixes the post-install display using `def_precmd`. `tools/audit_install_hooks.php`: read-only audit (live database in a read-only transaction, or `--dump file.sql|file.json`), reports the row, column and line numbers of saved scripts that run SteamCMD, run rsync, download, extract, remove files or overwrite config files unconditionally; it never prints script text and never writes.
- Billing game reference: per platform `installation` summary (`method`, `auto_provisionable`, `manual_required`, `reason`), never the file server address (the public JSON and docs page); a platform with a manual, unknown or invalid method is not provisionable. `modules/billing/docs.php` shows the method.

### Hook migration procedure (do not erase administrator customisations)
1. Run `php tools/audit_install_hooks.php` on each panel (or with `--dump` on a backup copy). Review every reported row: `config_mods.def_precmd/def_postcmd` (default for a game mod) and `game_mods.precmd/postcmd` (one home).
2. Back up first: `mysqldump --single-transaction <db> <prefix>config_mods <prefix>game_mods > hooks-backup-DATE.sql`, plus a CSV of the reported rows. Keep it until the rollout is accepted.
3. For each reported script decide: obsolete game download (SteamCMD, rsync, wget/curl plus extract, rm of game files): clear it, but only for games whose XML now has an rsync or SteamCMD installer (Phase 5); a legitimate customisation (config tweaks, permissions): keep it, and make it repeatable (guard config copies with `[ -f file ] ||`, no `rm` of customer files). Never a bulk SQL update.
4. Change one game at a time with the panel's own editor (Game Settings > install commands) or a reviewed SQL statement per row, then run an update on a test home (game4/game3) and read the installation log.
5. Rollback: restore the saved text of the changed rows from the backup (`UPDATE ... SET precmd=... WHERE mod_id=...` from the dump) or re-import the two tables from the backup. No migration changes the database schema.

### Commands and results
`php` on tests/*_test.php, modules/config_games/tests/*.php, modules/gamemanager/tests/*.php, includes/tests/*.php, three billing tests and all 65 modules/billing/tests/*.php; `php -l` on every changed file; `python3 tools/agent_parity_check.py`. Results: all pass except the known failures get_server_log_endpoint_test.php (255), start_port_test.php (1), agent_parity_check.py (same 171 > 165) and includes/tests/game_path_helpers_test.php and lifecycle_contract_helpers_test.php (these two also fail on the Phase 1 commit, found by running them in a clean archive of HEAD). New: tests/installation_rpc_test.php, tests/installation_controller_test.php, tests/installation_entry_points_test.php, tests/hook_audit_test.php, modules/billing/tests/GameReferenceInstallationTest.php.

### Decisions on spec ambiguities
- "Migrated" XML = a steamcmd XML whose mod has a numeric `installer_name`. Missing `installer_name` is the explicit legacy path (mod key, logged deprecated); a present but non numeric one is refused (`invalid_installation_definition`).
- `game_key` in the RPC is the repository key from `rsync_source` (agent contract), not always the XML `game_key`.
- Running-game protection keeps `is_screen_running`: the lifecycle status needs ip and port, which a fresh billing home may not have. The installation-running check uses `installation_status` for rsync and the update screen for the rest.
- A manual game is a failed start (`ok` false). Billing therefore marks such an order failed with a clear reason instead of calling it completed.
- Capability is read from `agent_version` only when the XML selects rsync, so SteamCMD homes make no extra call to old agents.

### Not tested (needs real agents)
Real RPC replies and base64 decoding from the Linux and Windows agents, `installation_status`/`installation_cancel` against a live job, the update screen in a browser, the reseller and billing flows against a database, real rsync from the file server, the audit tool against a live database. The retry guarantees (no duplicate homes, FTP users, ports, charges) rest on the existing billing code; only the install part (no second job while one runs) is tested here.

### Next action
Phase 4 pilot: install an rsync fixture game on game4 (Linux) and game3 (Windows) through the panel Update button, then run the hook audit on a copy of the live database. Commit: see git log (`Phase 3: panel integration for native rsync installs`).


### 2026-12-03 08:30 UTC, Claude, Phases 1-3 reviewed and merged locally; push blocked
Reviewed each phase commit and re-ran the tests myself: panel 108 scripts pass; Linux agent installation_test 221/0; Windows agent installation_test 220/0 (2 REQUIRES-WINDOWS lines not run). Failing before and after, not caused by this work: panel get_server_log_endpoint_test, start_port_test, includes/tests/game_path_helpers_test, includes/tests/lifecycle_contract_helpers_test, agent_parity_check (171 > 165); Linux validate_lifecycle_game_key_contract.sh, validate_linux_agent_contract.sh; Windows validate_agent_scripts_layout.sh, validate_offline_installer_contract.sh, validate_release_update_contract.sh.
Merged github/working (2.43.1, 2.43.2, game tests) into feature/unified-game-installation in this worktree; only CHANGELOG.md conflicted (kept both). Tip 7168b26e plus this note. Agent repos: local `working` fast-forwarded to the feature tips (Linux 2c06fed, Windows 81de84d); these also carry the two earlier local-only commits (prerequisite manifest, game tester 1.3.2).
NOT pushed: the leroy account has no GitHub credentials (HTTPS prompts for a username; its SSH key is rejected). No deploy done. The original panel checkout /home/dev/projects/gse-panel was not touched (working at 277fab53 with 22 uncommitted billing files). Next action: someone with GitHub access pushes (panel: `git push github HEAD:refs/heads/working` from this worktree, a fast-forward of github/working e567f836; agents: `git push origin working` in each main checkout). Then Phase 4 once hosts and release steps are authorised.

## Phase 5c: Batch 1 catalog migration (2026-12-03, Claude)
Migrated from the repository listing captured 2026-12-03 (`tests/fixtures/repository/games-listing-2026-12-03.txt.gz`; the executable of every platform below is in that listing). Nothing was installed on a real host; the Phase 4 pilot has not happened.

| XML | Platforms | Old installer | New | Source (repository key) | Executable verified |
|---|---|---|---|---|---|
| urban_terror_4.xml | linux, windows | steamcmd with no Steam id (post_install downloaded UrbanTerror434_full.zip) | rsync | games/urban_terror_4/<os>/ | Quake3-UrT-Ded.x86_64 / Quake3-UrT-Ded.exe |
| factorio.xml | linux | steamcmd, `installer_name` none (post_install wget of an unreachable mirror plus factorio.com) | rsync | games/factorio/linux/ | bin/x64/factorio |
| etlegacy.xml | linux | none, post_install downloaded a GitHub release | rsync | games/etlegacy/linux/ | etlded |
| quakeworld.xml | linux | none, post_install downloaded a GitHub release | rsync | games/quakeworld/linux/ | mvdsv |

Teeworlds was NOT changed (valid SteamCMD, app 380840). `tests/fixtures/installation/teeworlds_rsync.xml` is the isolated rsync fixture for the pilot (game key `teeworlds_rsync_fixture`, repository key teeworlds, flat layout `teeworlds_srv` / `teeworlds_srv.exe`).

Changed per XML: root `<installer>rsync</installer>`, per-platform `<rsync_source>` and `<rsync_protect>`, Steam fields removed (urban_terror_4 had none, factorio lost `installer_name` none), the game download removed from post_install. Kept untouched: game keys, mod identities, query setup, ports, start lines, configuration files, custom fields, replace_texts, pre_start, lock_files.

post_install now only creates the customer's config files when they are missing (`[ -f x ] || cp ...`), so a repeat install or update never overwrites them. Added by this migration (they did not exist before): the `etmain/server.cfg` copy for ET: Legacy and the Factorio `data/*.json` creation from the shipped examples (the old Factorio script fetched them from a mirror). Not done on purpose: creating a Factorio save (`saves/save.zip` is the default start argument; the pilot must show whether the first start needs one).

### Protection per game (`rsync_protect`; an existing protected path is never overwritten, a missing one is installed from the package)
| Game | Path | Reason |
|---|---|---|
| urban_terror_4 | q3ut4/server.cfg, q3ut4/mapcycle.txt | created from the shipped examples, edited by the customer and by panel settings (hostname, rcon, slots) |
| | q3ut4/autoexec.cfg | optional customer file in the same folder as the game paks |
| | spunkybot/ | customer-installed bot (settings.conf, rules.conf, database); not in the package |
| factorio | data/server-settings.json, server-whitelist.json, server-adminlist.json, server-banlist.json | the panel edits these (custom fields, configuration_files); they sit inside the package folder `data/`, so only these files are protected, not the folder |
| | data/map-gen-settings.json, data/map-settings.json | customer map settings (the package ships `.example.json` only) |
| | saves/, mods/, config/, script-output/, player-data.json | worlds, customer mods, game config and player data written beside the game |
| etlegacy | etmain/server.cfg | the file the start line executes and the panel edits |
| | etmain/etl_server.cfg, campaigncycle.cfg, lmscycle.cfg, mapvotecycle.cfg, objectivecycle.cfg | shipped example and map-cycle configs that customers edit |
| | etmain/etconfig.cfg, etmain/etkey | written by the game on first run (profile, player key) |
| | legacy/banners.toml, greetings.toml, rules.toml, wolfadmin.toml | WolfAdmin settings customers edit |
| quakeworld | ktx/server.cfg, ktx/ktx.cfg, ktx/mvdsv.cfg | shipped server configs that customers edit |
| | ktx/ban_ip.cfg, ktx/listip.cfg, ktx/vip_ip.cfg | ban and VIP lists written while the server runs |
| | ktx/demos/, logs/ | recorded demos and logs |

Logs the game writes are not deleted by an install (rsync runs without `--delete`). License notes: see `docs/audits/unified-install-catalog-2026-12-03.md` and `tools/lgsm_xml/audit_install.py` (`LICENSE_NOTES`); Factorio, ET: Legacy (pak0.pk3) and Urban Terror redistribution from the private repository are for the owner to confirm.

Tests: `tests/catalog_installation_test.php` (panel parser + resolver for every migrated platform, source per OS, protect list, no Steam fields, no download in post_install, executable in the listing) and `tools/lgsm_xml/test_audit_install.py`.

## Phase 5d: Batch 2 existing rsync declarations (2026-12-03, Claude)
| XML | Platform | Before | After | Source | Executable verified |
|---|---|---|---|---|---|
| unreal_tournament.xml | linux (x86) | `installer` rsync, no source (invalid) | valid rsync | games/**unreal_tournament_99**/linux/ (the XML source is authoritative, the XML game key stays `unreal_tournament`) | System/ucc-bin |
| teamspeak3.xml | linux | `installer` rsync in the platform block, no source (invalid) | valid rsync, root installer | games/teamspeak3/linux/ | ts3server_minimal_runscript.sh (package root) |
| teamspeak3.xml | windows | no installer (manual) | valid rsync | games/teamspeak3/windows/ | ts3server.exe (package root) |
| murmur.xml | linux, windows | NOT CHANGED | see below | | |

**Murmur not migrated.** Linux: the repository has no `murmur/linux` package, so the Linux block keeps its rsync declaration without a source (the resolver refuses it, billing does not advertise it as automatic). Windows: `murmur/windows/` holds only `mumble_server-1.5.939.x64.exe`, an installer, not a server tree; the XML starts `murmur.bat` which expects `murmur.exe` beside it. A folder is not proof of installability and the installer cannot be extracted without downloading it, so the Windows block keeps its current behaviour. Needed: a package that contains the extracted server (murmur.exe / mumble-server.exe and its DLLs) for windows, and a static Linux build for linux.

**TeamSpeak 3 layout change (owner decision).** The repository packages are flat (`ts3server` / `ts3server.exe` sit in the package root). The XML used the official archive folders (`teamspeak3-server_linux_amd64/`, `teamspeak3-server_win64/`) as `exe_location`, `console_log` and the Windows whitelist path. Those are removed, so a home installed by rsync starts from its game folder root. A home installed the old way, with its data in the subfolder, would not start with the new XML until it is updated; the post_install therefore copies the database, ini, licence key, whitelist/blacklist and `files/` from the old subfolder into the root once (`cp -a`, never over an existing file). This carry-over is untested; verify it in the pilot with a copy of an old home before activating the XML on production. Window of risk: from XML activation until each existing TeamSpeak home is updated.

**Unreal Tournament 99 licence.** The package holds the commercial game data (Maps, Textures, Sounds, Music); the owner chose it in the spec, but hosting and redistribution rights must be confirmed (docs/TODO.md).

### Protection per game (continued)
| Game | Path | Reason |
|---|---|---|
| unreal_tournament | System/UnrealTournament.ini, System/User.ini | server settings and admin password live in these files, which the package also ships (first install gets them, later installs keep them) |
| | ut.log | start line writes `-log=../ut.log` |
| teamspeak3 | ts3server.sqlitedb (+ -shm, -wal), ts3server.ini, licensekey.dat | server database, settings and licence key written by the server |
| | query_ip_whitelist/blacklist/allowlist/denylist.txt | ServerQuery IP lists (the panel writes the whitelist; names differ by server version) |
| | ssh_host_rsa_key, files/, logs/ | generated SSH host key, uploaded files, logs |

## Phase 6: compatibility cleanup (2026-12-03, Claude)
Searched the whole repo for `rsync.gameserverpanel.org`, `rsync.list`, `rsync_sites*.list`, public mirror selection and old rsync install pages. The reseller code, the update screen, the API and billing no longer use any of them (Phase 3). Removed now because nothing refers to them:
- `modules/update/blacklist.php`: the default blacklist entry `/modules/gamemanager/rsync_sites_local.list` (file does not exist).
- Unused language strings in every language: `LANG_rsync_install`, `unknown_rsync_mirror`, `update_from_selected_rsync_server`, `refresh_rsync_status`, `failed_to_start_rsync_update`, and the mirror-list settings texts `all_available_servers`, `only_remote_servers`, `only_local_servers` (they named rsync_sites.list).
- Dead theme rules for the removed page `?m=gamemanager&p=rsync_install` in MasterControlProgram, AdminLTE, AdminLTE-2 and SimpleBootstrap, and `themes/Evolution/modules/gamemanager/rsync_install.css`.
Kept on purpose: the `noreply@gameserverpanel.org` mail default and the Evolution theme author comment (unrelated), `images/rsync.png` (used by the Obsidian theme script), and the tests that assert the old mirror strings are gone.

### The deprecated legacy script-install path stays
`gamemanager_dispatch_installation()` still runs the explicit, logged legacy path (steamcmd XML whose mod has no `installer_name`, an unknown installer tag with scripts, or no installer tag with scripts). It may be removed only when ALL of these are true:
1. Every XML platform that is classed "Legacy compatibility required" or "Invalid or incomplete installer" in the audit (`docs/audits/unified-install-catalog.json`, 21 + 13 before Phase 5, 19 + 8 now) has been migrated to rsync or SteamCMD with a real ID, or is declared manual, and has passed a real install test on that OS.
2. `php tools/audit_install_hooks.php` on the production database reports no saved hook that downloads a game, and each reported hook was handled one row at a time (see the hook migration procedure).
3. The Windows pilot (game3, as the gameserver account) and the SteamCMD regression with a real Steam account have passed.
4. No existing home still depends on it: homes whose game was installed by script need only an update, never a reinstall, so check that no customer update flow calls it (the `DEPRECATED legacy installation path used` log line must have been absent for one release cycle).
5. The strict SteamCMD failure handling in spec section 18 is evaluated only after 1-4.

## Real pilot on game4 (Linux), 2026-12-03 (Claude via Leroy; handoff /home/dev/projects/handoffs/unified-install/pilot-2026-12-03.md)
Done as user leroy in a scratch folder, ports 31000-31300, running agent untouched. Agent code: feature branch, Installation.pm hash matches `tests/installation_core.sha256`.
- Game tester on the migrated `urban_terror_4.xml`: PASS (install 59 s, 2 start/stop cycles, uninstall). Found: pre_start `rm q3ut4/games.log` warned when the file was missing; fixed (`rm -f`, test added).
- Game tester on `tests/fixtures/installation/teeworlds_rsync.xml`: install ok (4 s), clean start/stop; verdict FAIL_LOG_DECLARED only because the fixture declares no console_log, query or port (fixture defect, not the installer).
- Agent installer driven directly (27 checks, 25 pass, 2 were false positives of the check script itself, re-verified): fresh install, update keeps protected server.cfg, mapcycle.txt and a customer file, damaged repository file repaired, 9 invalid sources rejected with nothing written, missing package = failed (phase repository_check) without post_install and without a steamcmd fallback, TERM mid-transfer = interrupted then a rerun completes, 2 simultaneous installs complete, second install on a busy home refused (installation_in_progress), 1.49 GB for a fresh UrT.
- SteamCMD regression: only partial (catalog teeworlds through the tester took the steamcmd path; anonymous login refused: SKIPPED_NEEDS_LOGIN).
- NOT driven through the panel (no Update button, billing, reseller or API on a real panel database).
- **game3 (Windows) NOT TESTED.** Read-only probe fine (Server 2022 Standard Evaluation, Cygwin perl/rsync 3.3.0, new Installation.pm loads). The VM powered itself off twice with no Proxmox task (suspected evaluation licence). Never done and still required: run as the gameserver account, icacls/take_ownership, fsutil junction refusal, taskkill /T, Cygwin rsync flags. Windows platforms (urban_terror_4 windows, teamspeak3 windows) are migrated in the XML but BLOCKED for production until this passes. Leftover to clean: C:\GSE\pilot\.
- Game tester 1.4.0 (rsync support) was done in the agents (Linux a7f994e, Windows 6070e5c) and synced into `modules/billing/tools/game-tester/`; `test_rsync_install.py` only runs in an agent checkout.

## Phase 7: release preparation documents (2026-12-03, Claude)
Written: `docs/audits/unified-install-migration-report-2026-12-03.md` (spec 31 fields per migrated platform, proposals clearly PROPOSED, NOT APPLIED), `docs/UNIFIED_INSTALLATION_RELEASE.md` (compatibility, deployment order, backups, rollback, required-before-production checklist, updater race options with a recommendation), CHANGELOG unreleased entry, TODO rows. No release, version bump, push or deploy.

### Definition of done (spec 32), ticked only where proven by tests run in this repository on 2026-12-03
Tests run: 92 required scripts (validate_server_configs, game_installation, catalog_installation, installation_editor, tests/*_test.php, billing tests) all pass; 18 gamemanager/includes scripts pass; failures that are not from this work: get_server_log_endpoint_test, start_port_test, game_path_helpers_test, lifecycle_contract_helpers_test, agent_parity_check (171 > 165), test_audit_catalog (145 != 148, l4d/l4d2/vh have no Linux block, not loosened). Python: test_audit_install 18, test_install_guard 24 pass.

- [ ] Both agents implement the same rsync RPC contract: agent suites passed in the agent repos (Phase 2 review, 221/220 checks) but were not rerun in this panel repository; panel-side contract tests pass; agent parity check still fails (171 > 165).
- [x] The panel can invoke native rsync installation (tests/installation_rpc_test.php, installation_controller_test.php with mocks; real agent only via the Linux pilot directly, not the panel).
- [x] XML determines the installation method (resolver tests).
- [x] XML contains the correct installation source: for the 9 migrated platforms (catalog_installation_test.php, against the listing).
- [x] Linux and Windows platform selection is correct (resolver and catalog tests, controller test with live OS).
- [ ] SteamCMD games retain their existing functionality: mocked tests only; real regression needs a Steam account.
- [x] Rsync games never invoke SteamCMD (controller tests; Linux pilot: no steamcmd after a failed rsync).
- [x] Rsync does not require Steam credentials (resolver ignores them; pilot).
- [x] Post-install runs only after successful rsync (agent tests; Linux pilot: not run after a failed transfer).
- [x] Failed installations are never reported as completed (installation_state and controller tests).
- [x] Customer configuration and saved data are preserved (agent tests; Linux pilot with protected files). Windows: not tested.
- [x] Installation logs and status are isolated per job (agent tests; pilot with two simultaneous installs).
- [ ] Installation cancellation works: agent unit tests only; not tried through the panel.
- [ ] Installation retries work: Linux interrupt and resume proven directly; billing retry path not run.
- [ ] Billing automatically installs rsync games: mocked tests only.
- [ ] Reseller provisioning uses the shared controller: code and entry-point test (source check), no real run.
- [ ] API installation/update uses the shared controller: same.
- [x] Legacy public mirror dependencies are removed (Phase 3 and 6; grep and tests).
- [x] XML generation preserves the new installer definitions (test_install_guard.py).
- [ ] The game tester supports rsync: done and tested in the agent repos (1.4.0); in the panel copy only the Steam login tests run.
- [ ] Teeworlds passes panel-driven Linux and Windows tests: fixture installs on game4 via the tester, not panel-driven; Windows not tested.
- [ ] Urban Terror passes panel-driven Linux and Windows tests: Linux passed through the tester, not panel-driven; Windows not tested.
- [ ] Windows installation is tested as the gameserver account: no.
- [ ] Existing SteamCMD regression tests pass: partial (SKIPPED_NEEDS_LOGIN).
- [x] All 229 XML files audited (docs/audits/unified-install-catalog.json, 339 effective configurations). The Steam IDs were cross-checked with LinuxGSM only, not with SteamCMD.
- [ ] Every automatically installable platform has a verified installation source: the 9 migrated platforms have a listing-verified executable, but only urban_terror_4 Linux was installed for real.
- [x] Remaining unsupported games are documented (migration report section C, audit JSON).
- [ ] Agent parity checks pass: no, 171 > 165 baseline failure.
- [ ] All changes are documented and committed: panel committed locally, not pushed.
- [x] No unrelated development changes were overwritten (original checkout untouched; only this worktree).

## 2026-12-06 verification against the live files server (Linux, repo agent build)
Run from the dev server with `tools/rsync_install_matrix.py` (real installs through `GSE/Installation.pm` into scratch homes, exactly the arguments the panel sends: blank exec paths, source `rsync://files.vpn.isaserver.net/repository/<area>/<key>/<os>/`). 19 of 21 completed and each transferred exactly the byte count the server lists: games luanti and teamspeak3; mods actionhalflife, naturalselection, thespecialists, vampireslayer, the four wasteland404 and four a3wasteland missions, amxmodx, metamod, sourcemod, sourceforts; tools spunkybot, bigbrotherbot. Skipped by the 600 MB cap: urban_terror_4 (1.5 GB), zombiemaster_reborn (1.7 GB).
- All five live agents (game3 Windows/Cygwin, game4, game5, game6, Local Demo) answer `agent_version` with `rsync_install_v2` 1 and `install_contract` 1, so **games install over rsync today**.
- The agent build on those hosts predates commit bf17e69: it rejects `mods/` and `tools/` sources (`invalid_rsync_source`), so **mods and tools do not install on the hosts until the agents are updated**. The repo build installs them.
- Not covered: Windows (needs game3 and its updated agent), the panel UI path, ownership/sudo/chattr as the agent's service user.

## 2026-12-07 files server games activated
The files server now holds 43 game folders. Real installs through the agent (`tools/rsync_install_matrix.py`, Linux repo build, 30 games, 41 GB) all completed; three (bf1942, openttd, xonotic) showed a byte difference of 20, 261 and 300 bytes, which is only the length of their symlinks that the listing counts and the transfer does not. 27 games were made live, priced at 0.25 per slot monthly and published on agents 8, 9 and 11 (the Linux agents). Not activated: ut3 (XML still SteamCMD in its mod blocks), minecraft_bedrock and vintagestory (their XML downloads the current release from upstream, which stays current where a repository copy would age), callofduty4mw, jediknight2, jediknightja, soldat, wolfrtcw_1.4, openra_ra, papermc, velocity, waterfall (the start file the XML names is not in the folder), and unreal_tournament_99 (no XML). Launching a game server from these installs has not been tested.


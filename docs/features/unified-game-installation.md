# Unified game installation (SteamCMD + native rsync)

## Request and scope
Owner: Claude (via Leroy), requested by Frank 2026-12-03. Restore rsync as a native installation method in the central install controller (`gamemanager_trigger_update_install`). The game XML plus the destination agent OS decide the installer; no admin or customer method selector. SteamCMD stays for Steam games, rsync installs from the private file repository (`rsync://files.vpn.isaserver.net/repository/`), post_install only configures. Spans three repos: this panel, gse-agent-linux, gse-agent-windows. Full specification: the owner's "GSE UNIFIED STEAMCMD AND RSYNC INSTALLATION" implementation document (33 sections, 8 phases, section 32 definition of done). Stored verbatim at docs/plans/unified-game-installation-spec.md (the authoritative spec for all phases; read it before any phase).

Acceptance criteria: section 32 of that document. Production deployment is NOT authorized. No existing customer game server is touched; tests use isolated homes on game4 (Linux) and game3 (Windows).

## Branch and worktrees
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

# Task

## User Request
Implement Phase 3 (panel integration) of the GSE unified SteamCMD + rsync installation project in the panel worktree: RemoteLibrary wrappers for start_rsync_install_v2, installation_status and installation_cancel; explicit controller dispatch; every entry point (update screen, group actions, reseller, API, billing) through the controller; def_postcmd fix and a read-only hook audit tool; billing game reference parser; tests. Spec: docs/plans/unified-game-installation-spec.md sections 10, 11, 12.1 to 12.4, 13, 19, 20, 24, 27 and 29 (Phase 3).

## Problem
The panel could start only SteamCMD installs from the controller. rsync had no RPC wrapper, the reseller screen used an obsolete public mirror and a client-supplied method, the API duplicated SteamCMD logic and guessed the OS from the game key, the update screen reported "completed" whenever the screen session was gone, and the post-install display used def_precmd.

## Root Cause
Installation logic was copied into each entry point instead of living in one controller, and the controller assumed that installer == steamcmd or scripts. Completion was inferred from a missing screen session instead of an agent reported state.

## Repositories Inspected
Panel (this worktree, edited). gse-agent-linux-unified-install and gse-agent-windows-unified-install (read only): the Contract section of docs/features/unified-game-installation.md and the dispatch code in agent_core.pl.

## Files Read
AGENTS.md (workspace and project), docs/TODO.md, docs/WORK_STATUS.md, the feature record, the spec sections above, includes/game_installation.php, includes/lib_remote.php, modules/gamemanager/update_actions.php, update_server.php, monitor_buttons.php, group_operations.php, modules/reseller/assign_server.php, api.php, includes/api_functions.php, modules/billing/create_servers.php, includes/provision_body.php, payment_success.php, includes/game_reference_parser.php, docs.php, modules/user_games/install_cmds.php, the existing lib_remote and install tests.

## Files Changed
includes/lib_remote.php, includes/installation_state.php (new), includes/game_installation.php, modules/gamemanager/update_actions.php, update_server.php, monitor_buttons.php, modules/reseller/assign_server.php, api.php, includes/api_functions.php, modules/billing/create_servers.php, includes/provision_body.php, includes/game_reference_parser.php, docs.php, modules/user_games/install_cmds.php, lang/English/modules/gamemanager.php, tools/audit_install_hooks.php (new), tests: tests/installation_rpc_test.php, installation_controller_test.php, installation_entry_points_test.php, hook_audit_test.php, modules/billing/tests/GameReferenceInstallationTest.php, fixtures tests/fixtures/hooks/*, tests/fixtures/installation/{manual_game,legacy_script,steam_ok,steam_no_appid}.xml; CHANGELOG.md, docs/TODO.md, docs/WORK_STATUS.md, docs/features/unified-game-installation.md, this record.

## Architecture Decisions
One controller with short per-installer functions; the installer comes only from the XML and the live agent OS. The panel never falls back to another installer. rsync results come from the agent's installation_status; the start reply is only an acceptance. The agent's repository key is sent as game_key. Legacy compatibility is explicit and logged as deprecated. The game reference carries a public-safe summary and never the file server address. The hook audit prints no script text and is read-only. Details and ambiguity decisions: docs/features/unified-game-installation.md, Phase 3 checkpoint.

## Validation Performed
All panel tests listed in the feature record. New tests pass; the only failures are the baseline ones (get_server_log_endpoint_test.php, start_port_test.php, agent_parity_check.py unchanged at 171 > 165) and two includes/tests scripts that also fail on the previous commit. Mocks only: no agent, database or file server was contacted.

## Git Commits
Repository | Commit | Hash
Panel (feature/unified-game-installation) | Phase 3: panel integration for native rsync installs | see git log

## Remaining Work
Phase 4 pilot with real agents; run the hook audit on a copy of the live database; remove the deprecated legacy path in Phase 6; regenerate reference/games.json; installation status for SteamCMD and script installs; an owner decision on a "game installed" customer notice. See docs/TODO.md.

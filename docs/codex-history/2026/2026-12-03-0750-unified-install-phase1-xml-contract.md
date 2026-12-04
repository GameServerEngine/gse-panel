# Task

## User Request
Implement Phase 1 (XML contract) of the GSE unified SteamCMD + rsync installation project in the panel worktree: schema, parser, editor, resolver, OS-selection fix, stale comment, tests. Spec: docs/plans/unified-game-installation-spec.md sections 6, 7, 8, 9, 17.1, 17.2, 27, 29 (Phase 1).

## Problem
Games had no way to name an rsync source or protected files. The install path loaded the game XML before knowing the agent OS, so dual-platform games got the Linux block; an agent that did not answer was treated as Linux. The XML creator wrote the game key as the Steam application ID.

## Root Cause
`gamemanager_trigger_update_install()` called `read_server_config()` without an OS; `game_host_platform()` mapped everything that was not Cygwin to Linux; `create.php` defaulted `installer_name` to the key.

## Repositories Inspected
Panel (this worktree); Linux and Windows agents read-only for the `what_os` answer format.

## Files Read
AGENTS.md (workspace and repo), docs/TODO.md, docs/WORK_STATUS.md, the feature record, the spec, schema, parser, config_servers.php, xml_tag_descriptions.php, create/set_mods/set_params/cli-params/xml_config_creator, update_actions.php, assign_server.php, functions.php, game_path_helpers.php, lib_remote.php.

## Files Changed
See docs/features/unified-game-installation.md, checkpoint 2026-12-03 07:50 UTC.

## Architecture Decisions
One shared resolver (includes/game_installation.php); only the active installer is validated; editor enforces rsync rules only (Steam rules stay in the resolver and the creator so unmigrated games remain editable); OS comes from the live agent answer cross-checked with the saved OS.

## Validation Performed
All panel tests listed in the feature record pass except the three known baseline failures (unchanged). New tests: tests/game_installation_test.php, modules/config_games/tests/installation_editor_test.php, modules/gamemanager/tests/update_install_os_test.php.

## Git Commits
Repository: panel. Commit: "Phase 1: XML contract for rsync installs" (hash in `git log` on feature/unified-game-installation).

## Remaining Work
Phase 2 agents, Phase 3 controller wiring and entry points, later phases per spec section 29.

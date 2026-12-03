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

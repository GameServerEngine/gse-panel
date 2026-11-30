# Agent parity: Linux and Windows

Owner rule (2026-11-29): the Linux and Windows agents are the same, apart from what the operating system forces (the main case:
how the server start script is written), and the panel never needs to know which one it is talking to. Windows is the agent that
has been tested most; the Linux agent has to match it in function.

## How it is measured

`python3 tools/agent_parity_check.py` compares the two agents (the sibling folders `../gse-agent-linux` and `../gse-agent-windows`)
and exits 1 when they drifted further apart than `tools/agent_parity_baseline.json`. It is a ratchet: after a change that reduces
the differences, run it with `--update-baseline` and commit the new numbers. It checks:
- `GameManager.pm` is byte for byte the same in both agents;
- the RPC methods the panel can call: any new one-sided method is a failure;
- functions in `agent_core.pl` (nested ones included): the total of different plus one-sided functions may not grow (removing dead code that was identical in both agents is fine);
- the `AGENT_LOG_FILE` line is the same in both.

## Where they stand (2026-11-29)

- RPC methods: 74 in both. Only Linux: `container_game_command`, `container_game_logs`, `container_game_remove`, `container_game_start`,
  `container_game_status`, `container_game_stop`, `lock_additional_files`, `renice_process`. Only Windows: `agent_release_update`
  (the panel never calls it).
- `agent_core.pl` functions: 98 identical, 74 different, 96 only in Linux, 72 only in Windows (after the dead code was removed, 2026-11-29: 268 and 244 functions).
- `GameManager.pm` is identical. The OS-specific part is already split out: `GameManagerLinux.pm` and `GameManagerWin.pm`.
- The log is `agent_core.log` in the agent's own folder on both, fixed in the code (it was a `logfile` setting; a machine whose config
  said otherwise, Kansas City, wrote `gsp_agent.log`). The update log is `agent_core_update.log`.

## The plan Linux has to follow

`docs/GAME_SERVER_LIFECYCLE_CONTRACT.md` in the Windows agent repository (641 lines): "the authoritative lifecycle contract for the simplified
GSE game-server runtime", written from the Windows agent, for Windows first, then the panel and Linux. The Linux repository has an adapted copy
(371 lines) that lacks the sections Runtime Filenames, Screen Naming, Optional Bot Contract, Replacement Tokens, Panel And Linux Handoff, Status
Contract and Error Responses. Startup methods may use a Windows batch file or a shell script; what must match is the function and the program flow.

## Found and fixed on 2026-11-29

- Dead code removed in both agents (Linux 225 lines, Windows 616 lines): functions nothing calls, constants nothing uses, and the unreachable
  blocks after `return` in the Windows `server_status_without_decrypt` and `stop_server_without_decrypt`. Found by script
  (`tools/agent_dead_code.py`: a function nothing mentions, a constant nothing uses, statements after an unconditional `return`), compile
  checked, every agent test gives the same result as before.
- **A crashed server showed as OFFLINE on Windows.** Windows kept an inline copy of the state-to-status mapping with no CRASHED and no HUNG; the
  shared `GameManager.pm` has both. `gm_status_reply` now uses `GameManager::panel_status_for` and is identical in both agents.

## Fixed 2026-11-29 (second session): agent events for status changes

`record_server_state_transition` was never called on either agent. Now every state change goes through `GameManager::_set`, which calls
`state_change_event` (which event a change means, in the shared file) and the agent's `report_event` callback (both agents pass their own
`queue_agent_event`). The table is in `docs/AGENT_ACTIVITY_EVENTS.md` of both agents (the same file). The old function, its state files and
the status-hint helpers are removed from both. Start and Stop no longer send their own start/stop events (they would arrive twice). There is
no `server_port_restored` any more: a port closed for three checks is a crash, its return is `automatic_restart_succeeded`.
Panel: `includes/agent_event_log.php` accepts the new types (`server_start_failed`, `server_stop_failed`) and the Force Stop types (refused
before, so the agents re-sent them for ever; the agents now drop an event the panel refuses with HTTP 400), stores the event, then tells the
server's owners through `gse_notify_user` (crash and failures high, start and stop low). How ntfy is reached is unchanged.

Also found and fixed: Windows `universal_start_without_decrypt` returned from a bare block at its top, so about 300 lines (the old watchdog
batch generator and its helpers) never ran; `tools/agent_dead_code.py` did not see it because the `return` was inside a `{ }` block. Removed with
the twelve helpers only it used; Windows no longer replays old startup flags at agent start (Linux already did not). Windows `stop_server`
always answered success; it now answers 1 when the port is still in use, as Linux does.

## What is still different (the work queue, in the order to take it)

1. **Lifecycle** (desired state, watchdog, stop evidence, killing a server's processes): written twice with different names
   (Linux `write_desired_state_*`, `lifecycle_stop_evidence_*`, `kill_pid_tree_*`; Windows `set_desired_state`, `read_desired_state`,
   `apply_watchdog_status`, `verify_runtime_stop_complete`). Aim: one shared module, identical in both agents like `GameManager.pm`,
   with the process handling per OS behind it. `universal_start` (104 lines on Linux, 275 on Windows) and
   `record_server_state_transition` are the biggest differences.
2. **Status for the panel** (`status_sample`, `mon_stats`, `agent_resource_snapshot`, `status_home_disk`): the reply must be field for
   field the same. Needs a contract test that runs both against fixtures.
3. **Backups** (`restic_job_*`): two designs (`restic_job_status` is 153 lines on Linux and 19 on Windows).
4. **Updates** (`agent_self_update`, `component_update`, `agent_restart`, `agent_release_update`): differ.
5. **Linux-only methods**: the six `container_game_*`, `renice_process`, `lock_additional_files`. The Windows agent should offer the same
   methods (working, or the standard "not supported on this host" reply) so the panel can call them on any agent.
6. **Linux-only resource statistics database**: removed 2026-11-29 (owner's decision). Proof it was unused: its tables (`machines`,
   `machine_samples`, `process_samples`) were read only by `php_aggregator.php`, a page with no login that nothing linked to; the charts
   and placement read the status samples. Removed: eleven agent functions, the collection job, six `stats_db_*` settings, the installer
   lines, `db/`, `resource_usage_test.pl`, the DBI prerequisites, the panel page and the three tables in the install schema (existing
   panels keep theirs until an admin drops them). Kept: the startup flags `startups/<ip>-<port>`, which the panel reads (delete-home stops
   a server first only when its flag exists).
7. **Dead code**: the Windows `server_status_without_decrypt` has about 120 unreachable lines after its `return gm_status_reply(...)`.
8. **Stale tests** (checked 2026-11-29). Fixed: Linux `validate_get_log_wildcard.pl` and `validate_restic_argv_allowlist.pl` (usage error without
   the agent_core.pl argument; now default to it); Windows `gamemanager_bot_test.pl` scenario 5 (expected a 30 s crash backoff; rewritten to the
   current miss_limit rule). All Linux Perl tests now pass; `prove` also flags `inventory_linux_test.pl` and `status_main_thread_test.pl`
   for printing no TAP plan (they exit 0). Still failing, not fixed (not small, need a decision on the intended code):
   - Windows `tests/validate_agent_scripts_layout.sh`: a doc (`docs/AGENT_HOW_IT_WORKS.md:125`) names the old application folder.
   - Windows `tests/validate_offline_installer_contract.sh`: looks for `is_managed_script_path()` in `AgentScripts/agent_launch.sh`; the string is gone.
   - Windows `tests/validate_release_update_contract.sh`: looks for the message "Release archive URL must be an http(s) .zip URL." in
     `agent_core.pl`; the string is gone. Check whether the archive URL check moved or was removed.
   - Windows `tests/validate_default_archive_payload.sh`: needs the network (SKIPs when the download fails); not run in this session.
   - Windows `tests/watchdog/test_watchdog_linux.sh`: 1 pass, 8 fail (`/tmp/.../watchdog.pid` missing); needs a look at the script setup.
   - Windows `tests/watchdog/test_watchdog_windows.sh`: 1 pass, 7 fail ("game still running"), yet it exits 0, so a failing run looks like a pass.
   - Windows `AgentScripts/tests/port_validation_smoke.sh`: not run (the tool needed approval).
9. **Settings drift**: Dallas and NYC call the panel at `panel.gameservers.world` (a parked domain), Kansas City at `panel.iaregamer.com`;
   see docs/TODO.md.

End state: `agent_core.pl` itself identical in both repositories, OS-specific code only in the per-OS modules, and the parity check
showing no differences beyond the start script.
- apply_lock_list exists only on Windows (a small wrapper); Linux applies the same lock list inline in its lock code. Move Linux onto the same wrapper so both agents match (2026-11-30).

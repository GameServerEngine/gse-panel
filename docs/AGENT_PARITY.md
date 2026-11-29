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

## Found, not fixed yet: agent events for status changes are silent on BOTH agents

`record_server_state_transition` (it reports `server_crash_detected`, `server_start_confirmed`, `server_port_restored`, `server_unresponsive`,
`automatic_restart_started/succeeded/failed` to the panel) is never called. On Windows its only caller sat inside the unreachable block that was
removed; on Linux nothing ever called it. The shared game manager replaced the old status code and event reporting was left behind. What still
emits: `server_process_started`, `server_stop_confirmed`, `server_unresponsive` (stop path), `server_force_stop_*`, `automatic_restart_*` (restart
path). Fix: report from the game manager's state changes (one hook, in the shared `GameManager.pm`), so both agents do it the same way.
Both agents keep the old function and its hint helpers until that is done.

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
6. **Linux-only resource statistics database** (`submit_resource_stats_to_db`, `ensure_machine_registered`, ...): every Linux agent logs
   "Resource stats database not configured - skipping" every ten minutes. The panel reads status over RPC, so this looks unused.
   Candidate to remove from Linux rather than add to Windows. Needs the owner's decision.
7. **Dead code**: the Windows `server_status_without_decrypt` has about 120 unreachable lines after its `return gm_status_reply(...)`.
8. **Stale tests**: 7 Windows tests and 4 Linux Perl tests fail on the untouched code (checked: same result with and without the log
   change). Several are about generating the start script, so they probably describe code that moved into the game manager modules.
9. **Settings drift**: Dallas and NYC call the panel at `panel.gameservers.world` (a parked domain), Kansas City at `panel.iaregamer.com`;
   see docs/TODO.md.

End state: `agent_core.pl` itself identical in both repositories, OS-specific code only in the per-OS modules, and the parity check
showing no differences beyond the start script.

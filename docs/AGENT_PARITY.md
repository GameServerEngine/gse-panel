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
- functions in `agent_core.pl` (nested ones included): identical, different, one-sided; none of the three may grow;
- the `AGENT_LOG_FILE` line is the same in both.

## Where they stand (2026-11-29)

- RPC methods: 74 in both. Only Linux: `container_game_command`, `container_game_logs`, `container_game_remove`, `container_game_start`,
  `container_game_status`, `container_game_stop`, `lock_additional_files`, `renice_process`. Only Windows: `agent_release_update`
  (the panel never calls it).
- `agent_core.pl` functions: 101 identical, 85 different, 97 only in Linux, 81 only in Windows.
- `GameManager.pm` is identical. The OS-specific part is already split out: `GameManagerLinux.pm` and `GameManagerWin.pm`.
- The log is `agent_core.log` in the agent's own folder on both, fixed in the code (it was a `logfile` setting; a machine whose config
  said otherwise, Kansas City, wrote `gsp_agent.log`). The update log is `agent_core_update.log`.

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

# Agent parity: events, lifecycle audit, old stats database, old and broken code

Selected feature (2026-11-29). Owner: Claude. Branch `working` in gse-panel, gse-agent-linux, gse-agent-windows. No push, no live hosts.

## Original request (summary)
1. Reconnect status-change events through one hook in the shared GameManager.pm; panel stores them and notifies the server's owners
   (crash high, start/stop low) through the existing notifications functions. Do not change how ntfy is reached.
2. Audit Linux against the Windows lifecycle contract section by section and work the AGENT_PARITY.md queue in order; ratchet the parity baseline.
3. Remove the old resource stats database system if the panel does not use it.
4. Fix or rewrite the failing tests; sweep the three repos for old and broken code; run every test suite.

## Acceptance
- GameManager.pm identical in both agents and reports every state change; the panel accepts, stores and notifies.
- Parity numbers lower than before (baseline 98 identical / 74 different / 96 Linux only / 72 Windows only; RPC 8 Linux only, 1 Windows only).
- Every test suite passes, or the failures are listed with the reason.

Baseline commits: panel 58699cc3, Windows and Linux: see the codex-history note of this session.

## Log
- 2026-11-29 (Claude): read AGENTS.md, TODO.md, AGENT_PARITY.md, the 1600 history note and the Windows lifecycle contract. Found: Windows
  `universal_start_without_decrypt` returns from a bare block at the top, about 300 lines after it never run; the panel rejects
  `server_force_stop_*` events (not in its allowed list) and the agent re-queues rejected events forever.

## 2026-11-29 (UTC, Claude): stale tests (AGENT_PARITY.md item 8)

- Linux: `validate_get_log_wildcard.pl` and `validate_restic_argv_allowlist.pl` now default to agent_core.pl when no argument is given. Both pass.
- Windows: `gamemanager_bot_test.pl` scenario 5 rewritten to the current crash rule (no backoff, CRASHED after miss_limit 3). 12 of 12 pass.
- Still failing, recorded as remaining work in AGENT_PARITY.md item 8: four Windows shell validators (layout doc text, `is_managed_script_path()`, archive URL message, watchdog_linux script). Not fixed: each needs a decision on the intended code.
- Agent repo records: gse-agent-linux and gse-agent-windows docs/features/stale-tests.md.
- Not committed yet at the time of this entry.

## 2026-11-29 (UTC, Claude): old and broken code sweep (panel, Linux and Windows agents)

- Ran agent_dead_code.py on both agents: clean. php -l on all 2707 panel PHP files: 0 failures.
- Compared panel RPC names with the agents' dispatch tables in both directions. Removed the unused panel `renice_process` wrapper (committed on `working`). Open items recorded in docs/TODO.md: diag_capabilities/diag_run missing on both agents, lock_additional_files missing on Windows, rsync_progress missing from the panel's RemoteLibrary (addons installer crash), agent RPCs with no panel caller, PHPMailer NTLM file missing.
- Include check: the flagged paths in paid-ipn.php (include_path set to includes/) and the teamspeak3 module (module-root paths) are fine. Agents' FastDownload/Settings.pm is written at runtime, so its absence is expected.
- Agent repos: no changes in this pass.

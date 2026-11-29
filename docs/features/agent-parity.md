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

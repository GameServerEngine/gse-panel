# Server state from the agent only (2.47.1)

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: a4875c3a.
- Original request: the expanded server box in the Game Monitor decided its state from a live LGSL/GameQ query and showed "Server is starting .." for a running server. GSE decides running/starting/stopped/failed only from the agent (process, ports, status file). Game queries become optional extras, off by default (panel setting `game_query_enabled`).

## Acceptance criteria
Box and list dot share one state source; no query call when the setting is off; a failed query changes nothing and shows nothing; state text Running/Starting/Stopping/Stopped/Failed: reason; `LANG_failed_querying_server` no longer says "Server is starting"; dashboard widget and DSI image fixed the same way; tests; VERSION 2.47.1, CHANGELOG, TODO.

## Log
- 2026-12-05 UTC, Claude: implemented. Re-enabled by commit 27ceea9f (2026-11-28, "restore game queries"). Tests: modules/gamemanager/tests/agent_state_kind_test.php (new), start_status_answer_test.php, tests/game_query_port_test.php pass; php -l clean. NOT verified: the box in a browser or against a real agent, the settings page toggle, the DSI image. Not deployed.

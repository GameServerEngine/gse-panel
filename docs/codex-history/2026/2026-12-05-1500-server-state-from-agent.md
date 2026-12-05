# Task
Server state in the Game Monitor box comes from the agent only; game query optional.

## User Request
The expanded server box decided status from an LGSL/GameQ query and showed "Server is starting .." while the list dot (agent) showed running. Use the agent for state, make the game query an optional extra off by default (setting game_query_enabled), fix the wording, fix other users of LGSLMonitor/GameQMonitor, test, bump to 2.47.1, commit.

## Problem
ref_servermonitor.php took `$status` from the monitor files; no query answer meant "half" and the text "Server is starting ..".

## Root Cause
Commit 27ceea9f (2026-11-28, "restore game queries (hostname, map, players) on the game monitor") put a protocol back on 196 game XMLs, so the monitor query ran for almost every game, and the box state depended on its answer.

## Repositories Inspected
gse-panel only (agents not needed: the status RPC is unchanged).

## Files Read
modules/gamemanager/ref_servermonitor.php, server_monitor.php, home_handling_functions.php, protocol/lgsl/LGSLMonitor.php, protocol/GameQ/GameQMonitor.php, modules/dashboard/query_ref.php, modules/dsi/image.php, modules/settings/settings.php, includes/game_query_port.php.

## Files Changed
See CHANGELOG 2.47.1.

## Architecture Decisions
One classifier, `agent_state_kind()` / `agent_state_text()` in home_handling_functions.php, used by the list and the box. `game_query_enabled()` in includes/game_query_port.php reads the setting (missing = off, no migration). Monitors are not required at all when off.

## Validation Performed
php -l on changed files; agent_state_kind_test.php, start_status_answer_test.php, game_query_port_test.php pass. No browser or live agent check.

## Git Commits
gse-panel, "gamemanager: server state comes from the agent only; game query is optional extras (off by default)", hash in the final report.

## Remaining Work
Browser check of the box and the settings toggle; DSI image check; TS3Monitor itself is unchanged (only gated by callers).

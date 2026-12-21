# Stop is always available

Rule: **Stop is always offered and always sent to the agent**, whatever state the agent reports
(online, starting, stopping, FAILED, CRASHED, STOPPED, UNKNOWN, agent unreachable).
The panel never decides that a server "is not running" and hides Stop. Rights checks are unchanged.

## Incident (home 52 on game3, 2026-12-20)
CJB could not stop server 52. The agent status file said status=FAILED, pid=0, desired=RUNNING,
process_running=1, port_listening=0 (a crashed DayZ whose processes never exited). The Game Monitor
only drew Stop/Restart when the state was online; FAILED fell into the "STOPPED" branch that drew only
Start. No stop request reached the agent.

## What the panel does now
- `modules/gamemanager/stop_controls.php` builds the controls (list view and single-server view).
- Game Monitor list (admins): Stop and Force Stop in every state, also when the agent is offline.
  Start only when the game is not online. Restart when online/starting, or when FAILED/CRASHED or processes are alive.
- Not-online state label shows the real state and warns when processes live, e.g. `FAILED (processes still running)`;
  Stop is highlighted then. Single-server view (all users who may control the server) shows the same.
- Force Stop: list radio `force_stop-<home>-<mod>-<ip>-<port>` (group runner) and a confirmed POST form
  (`p=stop`, `force=1`) in the single view. It uses `lifecycle_remote_stop_verified(..., $force=true)` which calls the agent
  `force_stop_server` RPC and then verifies. Allowed for whoever may Stop that server (admin, owner, permitted sub-user/group
  member); no rights bypass. The Agent Interface page keeps its admin Force Stop.
- Stop failures (stop_not_verified, port in use, kill failure) show the agent's reason (`lifecycle_stop_failure_text`);
  the stop page stays open with a Force Stop button. `lifecycle_remote_stop_verified` semantics are unchanged.
- `api.php` stop no longer requires the agent status check to pass before attempting; failure text includes the reason.
  Group operations and cron call `exec_operation('stop'|'force_stop')`, which never looks at the displayed state.

## Tests
`php modules/gamemanager/tests/stop_always_available_test.php` (FAILED with live process, STOPPED clean, UNKNOWN,
online, starting/stopping, crashed, single view, group runner). Pre-existing unrelated failures:
`modules/addonsmanager/tests/rsync_content_test.php`, `modules/gamemanager/tests/start_port_test.php`.

## Deploy (not done; copy to /var/www/html/GSE/Panel on core, keeping the same relative paths)
- api.php
- lang/English/modules/gamemanager.php
- modules/gamemanager/stop_controls.php (new)
- modules/gamemanager/server_monitor.php
- modules/gamemanager/ref_servermonitor.php
- modules/gamemanager/stop_server.php
- modules/gamemanager/home_handling_functions.php
- modules/gamemanager/group_operations.php
Other language files fall back to the missing key text; add `force_stop_server`, `force_stop_confirm`,
`stop_not_verified_force`, `group_results_force_stop` there if needed. No database change, no agent change.

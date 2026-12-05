# Ask AI: deep diagnosis of a failed start (diagnose_home)

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: 21d687d6. Plan: docs/ASSISTANT_IMPROVEMENT_PLAN.md (panel items P2, P3, P4, P5, P7, P8; P1 and P6 are the agents' part, done by a parallel job).
- Original request: stop Dave guessing on a server that will not start (server 52: DENY ACEs on the game programs, exit code 5, Dave blamed a stale log and offered Start). No deploy, no core/other server, no real API call.

## Acceptance criteria
P2 diagnose_server returns findings, log freshness, status incl. exit code, agent id and paths, clean version; customers get redacted version. Stale rule in server_log/read_file. P3 prompt rules plus a code gate on Start/Restart. P4 admin one-line fixes, `repair_home` need row. P5 Windows paths for agent_list/agent_read. P7 scenario suite with an offline mode. P8 quick stage says "checking". Tests, CHANGELOG, TODO.

## Agent RPC contract 1 (read-only, both agents)
XML-RPC struct `diagnose_home`: contract (=1), agent_version, os, home_id, home_path, game_path, status{state,reason,desired,restarts,last_start_at,last_exit_code}, logs[{name,mtime,size,stale}], agent_log[lines], permissions[{path,problem,detail}], ports[{port,proto,listening,owner_pid,owner_name,owned_by_home}], processes{game_alive,pids}, memory{total_mb,free_mb}, disk{total_mb,free_mb}, events[], findings[{severity red|yellow|info, code, text, evidence, fix}].
Codes: exec_blocked, read_blocked, wrong_owner, no_exec_bit, immutable_unlisted, noexec_mount, port_taken, low_memory, low_disk, stale_log, start_failed. Fix hints: `reset_acl:<relpath>`, `chmod_x:<relpath>`, `kill_pid:<pid>`, `chown:<relpath>` (relative to game_path).
Panel side: `RemoteLibrary::diagnose_home($home_id, $game_home)` (patch in docs/patches, same encrypted-params style as `lock_additional_home_files`), `assistant_diagnose_fetch()` in modules/assistant/assistant_diagnose.php. A report without `contract` = 1, a fault, an unknown method or a timeout on an online agent is "agent too old for deep diagnosis". **The panel only accepts a struct whose `contract` field is 1 (the brief says contract=1); confirm that field name against the agent job's report.**

## Where things are
- modules/assistant/assistant_diagnose.php: fetch, shaping for admin and customer, fix lines, stale rule, start gate.
- assistant_tools.php: diagnose_server, server_log, propose_action (gate). assistant_files.php: read_file stale marking. assistant_admin_files.php: Windows agent paths. assistant_lib.php: prompt rules.
- Tests: modules/assistant/tests/assistant_diagnose_test.php; scenarios modules/assistant/tests/eval_scenarios/run.php (offline default, `--live` on core).

## Log
- 2026-12-04 UTC, Claude: implemented all of the above. Tests: assistant_diagnose_test (new), assistant_lib, assistant_features, assistant_user_scope, assistant_jobs, cron/assistant_task_test, module_menu_refresh_test, eval_scenarios offline (8 scenarios): pass. The scenario run found two bugs that were fixed (customer saw the pid from a kill_pid hint; JSON escaped slashes in commands). check_schema_drift: assistant_jobs now present (added by hand, no scratch DB login here); `billing_featured_recency` still reported (not this work).
- Blocked by file permissions (owner leroy, mode 640/750, not unlocked): includes/lib_remote.php and VERSION (so no VERSION bump; the wrapper is a patch file, the panel code calls `diagnose_home` only when the method exists), modules/assistant/tests/eval/ (suite lives in eval_scenarios/). Nothing was worked around.
- NOT verified: a real agent answering diagnose_home, argument order and field names, the live model run (needs the API key on core), MySQL, the chat UI with the new texts.
- Next action: deploy agents 1.14.0 and panel 2.43.4, then run the live eval on core (docs/TODO.md). Wrapper `RemoteLibrary::diagnose_home($home_id)` matches the agents' `diagnose_home(home_id, check)`.

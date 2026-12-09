# Ask AI (Dave): making it usable — findings and plan (2026-12-05)

## Evidence
Server 52 (Nasdara, DayZ on game3) would not start. Cause: deny ACEs on DZSALModServer.exe and DayZServer_x64.exe
for the game account (Windows refuses to launch, exit code 5); also a broken ACL on @COT. Dave failed to find it:
- assistant_log #61: offered Start, guessed "running out of RAM" from a stale log.
- #62: 18 tool calls, 126k tokens, gave up ("needed more work than one question is allowed").
- #63: found "FAILED, max restarts reached", offered Restart again, said the next step was "check the agent log" but did not.

Replay test (tests/eval/replay_server52.php: real model, real prompt, real tool definitions, tool results recorded
from the real failure). Run: `sudo -u www-data php replay_server52.php <A|B> <admin|server>` on core.
- A = what the tools return today. B = same plus the agent's own facts (state file, last-start exit code,
  agent log for the home, permission findings, log freshness).

| run | tools | tokens | result |
|---|---|---|---|
| A admin (opus, medium) | 13 | 71k | WRONG, confident: blamed an @Rules mod from a stale Nov 23 DZSAL log line |
| B admin | 3 | 30k | Right cause, right icacls fix, but could not prepare the fix (no agent id / folder path) |
| A customer (sonnet) | 3 | 16k | Offered Restart, no diagnosis |
| B customer | 1 | 8k | Right cause, said a restart is pointless, who to ask |

Conclusion: the model is fine. The tools do not give it the evidence. Fix the data, not the model.

## What is missing (why it fails)
1. No tool shows what the agent knows about a failed start: the home's `status` file (reason, attempts), `last-start.txt`
   (batch exit code), the agent log lines for that home. File tools are jailed to `gamefiles/`; these files sit one level up.
2. Stale evidence looks current: logs are returned with no file time and no comparison to the last start. A Nov 23
   log line became the "cause". Old error_*.log files and DZSALModServer.log mislead the same way.
3. Nothing can check permissions or ownership (Windows ACLs; Linux owner, mode, chattr +i, missing user, noexec).
4. Admin agent_read/agent_list only reach `/home/gameserver/gse` (Linux path). Windows agents (game3) are unreachable.
5. Admin cannot run any read-only probe (tasklist, netstat, icacls, free memory). Only propose_changes, which needs a human.
6. Start/Restart buttons are offered for a server that is FAILED with "process exited during startup". It cannot work.
7. diagnose_server output: agent_version is raw JSON text, log tail is 40 lines of game warnings (noise), no home path, no agent id.
8. The deep stage has no playbook, so it wanders (db_read x4, list_files x4).

## Plan (in order)
P1. Agent RPC `diagnose_home(home_id)` (Windows and Linux agents), read-only, returns structured findings:
    state file, last-start script exit code with meaning, agent log lines for the home, process and port owners, free
    memory and disk, game log mtime vs last start attempt, permission scan of executables, mod folders and the config
    (Windows: deny ACEs that block execute/read; Linux: owner, exec bit, chattr +i, missing gamehome user, noexec mount),
    recent OOM/kill events. Fixed set of checks, no free-form commands. Old agents: panel says "agent too old for deep
    diagnosis" instead of guessing.
P2. Extend `diagnose_server` to call it and return `findings` (severity, plain text, evidence, suggested fix),
    `log_freshness`, home path and agent id, a clean agent version. Customers get the findings without paths/ACL detail
    they cannot act on; admins get everything. Same data for both scopes.
P3. Prompt rules: never use a log older than the last start attempt as a cause; if status is FAILED after max restarts
    do not offer Start/Restart, explain the finding first; "unknown" is a valid answer; state what was not checked.
P4. Admin fixes: `propose_changes` templates for known findings (reset ACL on a file/folder, kill stale process, free
    port, restore exec bit) filled from findings so the fix is ready to approve (agent id and path included).
P5. Windows agent paths for agent_read/agent_list (allow the GSE home folder; cap and redact as on Linux).
P6. Failure-reason quality in the agent: put the launcher exit code in the status reason; pre-start check "can the game
    account run this exe / read these mods" (shared with the agent permission-repair todo).
P7. Eval suite: extend replay_server52.php into scenarios (permission deny, port taken by another process, bad config
    line, missing mod, out of memory, disk full, agent offline, healthy server) with expected conclusions; run after
    every change to prompts or tools; track tool count and tokens. Add a live end-to-end run on a test home.
P8. Quick stage: fast answer must say "checking" when the question is a diagnosis, and must not propose Start on FAILED.

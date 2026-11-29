# Task
Status; fix the panel address on Dallas and NYC; check the agents against the Windows plan; remove dead code in both agents.

## User Request
"Status? Well the startup methods need to use windows or shell so that's acceptable as long as the functionality and program flow is the same. Let's check all the code and make sure linux follows the windows plan. Remove dead code in both. What do you mean nyc and dallas point at parked panel address? If you know the change to make, make it."

## What was done
- Dallas and NYC: web_api_url and agent_event_url changed from panel.gameservers.world (now a domain-for-sale parking page at 103.224.212.141) to panel.gameserverengine.com; Config.pm backed up first; both agents restarted. Checked first: no queued events on either (nothing to flood the panel), the games run in login-session cgroups outside the agent's service so a restart cannot touch them, and after the restart every game process from before was still running (up 23 hours to a day). Kansas City: address, event address and remote_server_id 2 -> 7 in its config (backup kept), effective at its next restart.
- The plan Linux has to follow is docs/GAME_SERVER_LIFECYCLE_CONTRACT.md in the Windows repository.
- Dead code removed from both agents by tools/agent_dead_code.py (token count of every identifier in the agents' code files; nothing dynamic dispatches calls, which was checked). Three passes: removing a function can leave its callees uncalled.
- Windows status mapping fixed (see docs/AGENT_PARITY.md).
- Found: status-change events are silent on both agents.

## Method notes
- The first dead-code search timed out (a regex per function); counting identifiers once takes about a second.
- My first "games before and after" check for the restarts was empty both times (game processes run as other users), so it proved nothing; the real check used the process IDs seen earlier.
- tools/agent_parity_check.py rule changed: the measure is different plus one-sided functions, because deleting dead code that was identical in both lowers the identical count.

## Validation
Both agent_core.pl compile; all agent test results are the same as before (Windows: the same 7 failures; Linux: all 10 shell tests pass; one Linux test that asserted the presence of removed dead code was updated and passes); parity and dead-code checks pass and were shown to fail on planted drift and a planted unused function.

## Not done
Events reconnection; the section-by-section contract audit; the agent releases (changes are on `working`).

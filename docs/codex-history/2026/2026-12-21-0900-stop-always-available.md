# Task
## User Request
Stop must ALWAYS be available in the panel whatever state the agent reports; fix panel side only; no deploy; commit on working.
## Problem
Home 52 (FAILED, process_running=1) had no Stop control in the Game Monitor.
## Root Cause
Stop/Restart rendered only in the agent_state_kind()==='online' branch; the offline branch drew only Start.
## Repositories Inspected
gse-panel
## Files Read
AGENTS.md, server_monitor.php, ref_servermonitor.php, stop_server.php, home_handling_functions.php, group_operations.php, api.php, agent_interface.php, lib_remote.php
## Files Changed
api.php, lang/English/modules/gamemanager.php, modules/gamemanager/{stop_controls,server_monitor,ref_servermonitor,stop_server,home_handling_functions,group_operations}.php, tests, docs
## Architecture Decisions
One helper file builds all stop controls; Force Stop is allowed for whoever may Stop (no rights bypass), via POST in single view.
## Validation Performed
New test passes; sweep of all *_test.php: two failures, both pre-existing.
## Git Commits
gse-panel / see git log (message "Stop is always offered and sent to the agent")
## Remaining Work
Deploy, browser check, other-language keys.

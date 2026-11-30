# Task
Chart links from the Remote servers admin page; find out why View Log is blank.

## User Request
"I like the remote agents admin display and it has the resources and shows what is under pressure. Maybe the admin displays could be chart links here might make more sense?" (with a screenshot of the Remote servers page and a blank View Log page)

## Problem
The Remote servers page shows CPU, RAM, disk and load as numbers only. History exists (status_sample, status_hour, status_day) but only as tables. View Log showed an empty box.

## Root Cause (View Log)
modules/server/view_log.php read ./agent.log. The Linux agent (agent_core.service) writes agent_core.log and agent_core_update.log in /home/gameserver/GSP (about 30 KB each). On game5 agent.log exists with 0 bytes, on game6 it does not exist. The Windows agent keeps no log file in its folder.

## Files Changed
modules/status_history/chart.php, includes/chart_lib.php, navigation.xml (new admin page "chart"), modules/server/servers.php (figures are links, Charts button), modules/server/view_log.php and agent_helpers.php (agent_log_files, agent_log_tail), tests (chart_lib_test, agent_log_test), CHANGELOG.md, docs/TODO.md.

## Architecture Decisions
- Charts are server-side SVG: no scripts or libraries, readable on a phone. Plain logic in chart_lib.php with no database; chart.php only reads rows.
- Ranges: 6 hours from status_sample (live, about every 130 s), 24 hours and 7 days from status_hour, 30 days from status_day. A silence longer than 2.5 times the step, or a missing reading, is a gap.
- Limits on CPU, RAM and disk come from billing_config headroom (defaults 70, 70, 85), the same numbers placement uses. Each chart reports how often the peak passed the limit.
- The page is not in module_menus (not in the menu); it is reached from links, like the other hidden pages.
- View Log is read-only and shows the last 300 lines. The old editable box saved the whole text, so saving a shortened view would have cut the log.

## Validation Performed
php -l; chart_lib_test (28 checks) and agent_log_test pass. Charts rendered with cairosvg from production rows (Kansas City, Local Demo) and one was looked at: grid, limit line, average and peak lines, time labels, and the gap where game3 was misreported. Not done: the pages in a browser.

## Remaining Work
Local Demo disk: 86% (agent snapshot) against 80.9% (status poller). Current hour missing from the hourly charts. Windows agent log. Notification events for admins and customers.

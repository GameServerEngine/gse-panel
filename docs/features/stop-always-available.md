# Stop always available
Request: a user/admin must always be able to Stop a server whatever the agent reports (incident home 52, game3, 2026-12-20). Panel only; no deploy, no live DB.
Owner: Claude. Branch: working. Baseline: d66a3746. Design: docs/STOP_ALWAYS_AVAILABLE.md.
Acceptance: Stop control in all states; Force Stop; stop failure shows reason + Force Stop; api/group/cron attempt stop regardless of state; tests.

## Log
- 2026-12-21 Claude: implemented stop_controls.php, wired server_monitor/ref_servermonitor/stop_server/api/group ops/exec_operation, lang keys. Test stop_always_available_test.php passes; full PHP test sweep: only rsync_content_test and start_port_test fail, both also fail on the baseline. Not browser-tested, not deployed.
- Next: deploy per docs, verify in browser.
- 2026-12-29 Claude (2.55.2): controls are text buttons (modules/gamemanager/control_buttons.css), images and old theme rules removed, test extended. Not browser-tested.

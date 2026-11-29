# Task
Notifications by owner: one level up from the servers, current and expired notifications on the page, no admin-wide notification.

## User Request
"maybe we need it up one level instead of the servers themselves; the notification goes to the user, the server owner, and at the top of the page it should show current notifications and a link to show expired notifications that have been sent." Answers to my questions: "Expired means read already" and "No admins should have an overall admin notification."

## Problem
The Notifications page listed a subscribe link per server (topic gse-<home_id>, guessable) and a shared announcements topic (gse-notices); administrators also had gse-admin that received every event for every server. Nothing showed the notifications themselves.

## Root Cause
The ntfy design was per server and per panel, not per person.

## Repositories Inspected
gse-panel (working).

## Files Read
modules/notifications/{ntfy_helpers,ntfy_admin,my_notifications,inbox,functions,module}.php, lang/English/modules/notifications.php, modules/assistant/{assistant_tools,assistant_catalog,assistant_lib}.php and tests, includes/database_mysqli.php (getUsersByHomeId, getGroupUsersByHomeId, getAdmins).

## Files Changed
modules/notifications/{ntfy_helpers,ntfy_admin,my_notifications,functions}.php, lang/English/modules/notifications.php, modules/assistant/{assistant_tools,assistant_catalog,assistant_lib}.php, tests (ntfy_helpers_test, my_notifications_page_test, assistant_lib_test), CHANGELOG.md, docs/TODO.md.

## Architecture Decisions
- One topic per user: gse-u<user_id>-<20 hex of HMAC-SHA256(user id, panel secret)>. The secret is made once and kept in the settings table (ntfy_topic_secret); no new table or migration.
- Server events go to the users assigned to the server (direct and through groups). Announcements go to their recipients' own topics. gse-admin, gse-notices and gse-<home_id> are gone from the code.
- Every notification is also kept in the existing notification and notification_recipients tables (status 0 unread, 1 read). The page lists unread ones as current and, behind a link, the read ones as expired. Event messages are escaped before they are stored (the inbox prints them as HTML).
- The assistant's notify_admins tool now sends to each administrator's own topic and Notifications page; notify_server sends to the server's owners.
- Admin page: the only topic is the admin's own, to send a test.

## Validation Performed
php -l on every changed file. php modules/notifications/tests/ntfy_helpers_test.php, php modules/notifications/tests/my_notifications_page_test.php and php modules/assistant/tests/assistant_lib_test.php pass. assistant_features_test.php fails 11 checks (panel path tests) the same way on the last commit. Not done: the page in a browser, a real ntfy push to a phone.

## Git Commits
See git log on working.

## Remaining Work
Subscribers of the old links must subscribe to their personal link once. Nothing calls ntfy_publish_event for server events yet (docs/TODO.md). Page not yet seen in a browser.

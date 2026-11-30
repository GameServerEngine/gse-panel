# ntfy redesign: optional, panel-only publishing, customer read tokens, admin levels

Owner: Claude. Branch `working` in gse-panel. Baseline commit: 58699cc3 (before this work). No push, no live host touched, installer not run.
Design document: [docs/NTFY.md](../NTFY.md).

## Original request (summary)
Owner's design: ntfy optional (panel notice always works); only the panel publishes (publish-only token, internal address), agents never hold ntfy tokens; customers read their own topic with a read-only token on a public address and can renew it; admin topics Blue/Yellow/Red with own read tokens, issues also go there; admin settings page with Check connection and a publish-address warning; token/account management; re-runnable install-ntfy.sh (deny-all, local listener, Apache read-only vhost); tests; docs/NTFY.md.

## Acceptance
- ntfy off or down: panel notice made, no HTTP call (off) or no failure (down).
- Event levels in one table (`ntfy_event_levels()`); yellow/red also go to the admin level topic.
- Publish uses the publish token; user link uses the user's read token and the public address; rotation works; warning for non-VPN publish address.
- php -l on every changed file; all notifications tests pass.

## Decisions
- Accounts are made by a helper on the ntfy host (`scripts/gse-ntfy-admin.sh`), not by ntfy's HTTP API: the open-source ntfy server has no user-creation call. The helper wraps the `ntfy user/access/token` commands.
- ntfy has one listen address, so it listens on 127.0.0.1 (Apache on the same host proxies to it); `--listen` picks a VPN address instead.
- Password is stored with the token because the ntfy phone app signs in with user name and password.
- `ntfy_base_url` keeps its name but now means the internal publish address; new settings `ntfy_public_url`, `ntfy_publish_token`, `ntfy_admin_token_<level>`, `ntfy_admin_pass_<level>`; new table `ntfy_user_tokens` (base schema + notifications db_version 2).

## Log
- 2026-11-29 (UTC, Claude): read ntfy_helpers, ntfy_admin, my_notifications, user_notify, the three tests and the old installer. Implemented: level table and publish token in ntfy_helpers.php; ntfy_accounts.php (helper runner, per-user and admin tokens, subscribe links); rewrote ntfy_admin.php and the customer page section; delUser removes the ntfy account; agent_event_log.php uses the level table; new installer, helper, Apache vhost template; docs/NTFY.md.
- Tests run (php): modules/notifications/tests/*.php (4 files), includes/tests/agent_event_notify_test.php, modules/tickets/tests/ticket_notify_test.php, modules/assistant/tests/assistant_lib_test.php: all pass. `bash -n` on both scripts passes. Installer, helper and Apache config were NOT run (no ntfy, no root, no Apache here).
- Not verified: the `?auth=` link form against a real ntfy; ntfy CLI output parsing (`tk_...` token) against a real ntfy.

## Next safe action
Owner or Claude follows "Switching the live core server over" in docs/NTFY.md on core.

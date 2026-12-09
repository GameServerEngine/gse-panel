# Task

## User Request
Fix ordered Server Content never being installed (A3Wasteland, BEC) and the configuration_files handling (XML editor per-OS sections, Edit Configuration Files button/missing files, arma3.xml post_install, audit of all game XMLs).

## Problem
Ordered content was stored and linked to the home but nothing installed it. arma3.xml declared config files nothing created; the editor called per-OS sections missing.

## Root Cause
order_content_link_home only links rows; the install code lived inside the Install page. The editor looked at top-level children only. The agent's readfile creates empty files and fails when the folder is missing.

## Repositories Inspected
gse-panel; gse-agent-linux and gse-agent-windows (readfile/writefile, post_install runs through bash).

## Files Read
modules/billing/includes/order_content.php, provision_body.php, create_servers.php; modules/addonsmanager/*; cron/cron-backups.php; modules/config_games/config_servers.php, server_config_parser.php; modules/editconfigfiles/*.

## Files Changed
See docs/features/order-content-auto-install.md.

## Architecture Decisions
Cron step machine (no new tables; install history is the state); the Install page and the cron share scm_rsync_content_begin/complete and scm_server_bot_install. Panel XML stays the only controller of the config-file button.

## Validation Performed
php -l on changed files; OrderContentInstallTest, OrderContentTest, installation_editor_test, addonsmanager tests (3 old failures in rsync_content_test), validate_server_configs, arma3.xml schema-validated with DOMDocument::schemaValidate (xmllint not installed), arma3 post_install run in a temp dir (creates files, keeps edits), Wasteland script run on the created server.cfg.

## Git Commits
Repository: gse-panel; Commit: Install ordered Server Content automatically and create Arma 3 config files; Hash: see git log.

## Remaining Work
Live order test, cron install on the test panel, BEC download URL, per-game audit follow-up (docs/TODO.md).

# Task

## User Request
Improve the panel's Ask AI ("Dave") module (modules/assistant) for both surfaces (Server AI and Dashboard AI): quick first answer then a background deeper stage (A), investigations that finish (B), new chat UI (C), per-person on-screen history (D), Dashboard AI for everyone (E), tests (F), commits and `git push github working` (G). No deploy, no production access.

## Problem
A real "server won't start" question used 18 tool calls and 128k tokens and gave no answer; tool results were re-sent every step; the chat was a single line with plain-text buttons; the Dashboard AI returned 403 for non-admins.

## Root Cause
Tool results grew the request quadratically, a cap threw all work away, there was no overview or diagnose tool, one long synchronous request did everything, and `assistant_scope_resolve` had no branch for the `user` token (a dead branch sat in `assistant_scope_open_server`).

## Repositories Inspected
- `/home/dev/projects/gse-panel`

## Files Read
modules/assistant (ask, lib, boot, settings, catalog, tools, ui, usage, scheduled, admin, monitor_buttons, chat, product, module, tests), modules/dashboard/dashboard.php, includes/api_functions.php, lib_remote.php, lifecycle_contract_helpers.php, themes' .monitorbutton rules, install/gse_panel.sql.

## Files Changed
modules/assistant: ask.php, assistant_lib.php, assistant_settings.php, assistant_catalog.php, assistant_tools.php, assistant_admin.php, assistant_boot.php, assistant_usage.php, assistant_ui.php, module.php; new assistant_request.php, assistant_jobs.php, assistant_history.php, deep.php, job.php, history.php, deep_worker.php, assistant_chat.css, assistant_chat.js, tests/assistant_jobs_test.php; tests updated. docs: ASSISTANT.md, TODO.md, WORK_STATUS.md, features/assistant-quick-deep.md, CHANGELOG.md.

## Architecture Decisions
- Quick stage is `ask.php`; deep stage is a job row plus a PHP CLI worker (no existing mechanism: scheduled runs arrive as agent HTTP calls). Inline fallback when no process can be started.
- Pace limits of the deep stage read the jobs table; "(deeper)" log rows are stored before the chat key so a user cannot forge one.
- The model's memory (session) is only extended with a deep exchange when job.php first delivers it.
- Final summary call keeps the tools listed with tool_choice none, because the conversation contains tool blocks.
- JS and CSS live in their own files and are inlined by assistant_ui.php.

## Validation Performed
PHP lint on all changed files, node --check, assistant_lib/features/user_scope/jobs tests, cron assistant_task_test, module_menu_refresh_test, chat UI in headless Chromium with a fake fetch. Not run: MySQL, real API, real themes, worker spawn on a web server. check_schema_drift fails because install/gse_panel.sql is read-only for this user.

## Git Commits
See `git log` on `working` (feat(assistant) commits).

## Remaining Work
Regenerate install/gse_panel.sql; dev-panel round with MySQL and a real key; see docs/TODO.md.

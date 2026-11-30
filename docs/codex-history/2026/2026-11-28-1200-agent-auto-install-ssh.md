# Task

Automatic agent installation over SSH/SFTP, Linux pilot (branch `feature/panel-ssh-agent-install`, worktree `/home/dev/projects/gse-panel-agent-deploy`).

## User Request

Implement GSE Panel automatic agent installation via SSH/SFTP using the existing installer and enrollment endpoint; admin-only, CSRF-protected, host-key pinning, sudo preflight, durable bounded background job, redacted logs, no arbitrary commands, ephemeral credentials, idempotent retries, unique <=16-char agent key, verified agent before sales, port allocator kept, Windows not claimed, tests and docs. No production deploy, no network changes, do not touch the other checkout.

## Problem

Adding a server needed the admin to run the agent installer by hand on the machine.

## Root Cause

No panel-side install path existed; only the manual Add Server form and `agent_enroll.php`.

## Repositories Inspected

Panel only (this worktree). GSE-Agent-Linux was not available here, so the installer's command line could not be checked.

## Files Read

AGENTS.md, CLAUDE.md, docs/TODO.md, agent_enroll.php, modules/server/{add_server,servers,navigation.xml}, includes/{port_allocator,game_ip,database_mysqli (parts),diagnostics/csrf}.php, modules/update/release_source.php, sql/migrations/0016, port allocator tests.

## Files Changed

New: includes/ssh_deploy.php, includes/agent_deploy_job.php, scripts/agent_deploy_worker.php, modules/server/deploy_server.php, modules/server/deploy_job.php, sql/migrations/0017_agent_deploy_job.sql, tests/agent_deploy_test.php, docs/AGENT_AUTO_INSTALL.md, this record.
Edited: agent_enroll.php, modules/update/release_source.php (shared `release_pick_asset_with_checksum`), modules/server/navigation.xml, modules/server/servers.php, CHANGELOG.md, docs/TODO.md.

## Architecture Decisions

- PHP has no ssh2 extension: run system `ssh`/`sftp` with argument lists, no shell.
- Credentials in a 0600 file, not in the database; deleted at job end.
- Job is a DB row claimed with a token and an expiring lock; `--resume` for cron.
- Enrollment release choice moved into one shared function so the ZIP and installer use the same rule.
- Management ports reserved through the existing `static_port_reservations`; the allocator itself is unchanged.
- Sales (`install_enabled`) forced to 0 at registration and set only after RPC verification and only if requested.

## Validation Performed

`php tests/agent_deploy_test.php`: all checks passed (fakes for DB and SSH, plus the real `ssh` binary against a closed local port). `php -l` on every changed PHP file. No real SSH session, no database migration run, no browser test.

## Git Commits

Repository: Panel. Commit: see `git log` on the branch. Hash: recorded in the final report.

## Remaining Work

Verify the installer's real arguments; real SSH/SFTP end-to-end on a dev machine; run migration 0017 on a dev DB; browser test of the two pages; ProxyJump support if the panel cannot reach the private address directly; add the table to install/gse_panel.sql; Windows.

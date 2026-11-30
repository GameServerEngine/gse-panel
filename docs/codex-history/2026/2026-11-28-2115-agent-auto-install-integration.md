# Task

Resume the automatic agent installation feature (branch feature/panel-ssh-agent-install, checkout /home/dev/projects/gse-panel-agent-deploy). Engine: Claude Sonnet 5.5. 2026-11-28 21:12 UTC.

## User Request

Resume the feature in the isolated checkout. Read the AGENTS.md files and both feature docs. Keep the 15 earlier changes. Integrate the latest `working` safely with a local checkpoint commit after tests, resolve the docs and migration number collision (0019 or next free). Fix the real installer contract against the Linux repo, secure key file input, verified release artifact, private jump host with pinned keys, worker durability and the admin workflow. Run tests, document results and continue through all feasible steps. VM131 game-node3 192.168.100.20 is reachable over the node3 private VPN jump; no public SSH, VM130 untouched, no public IP/MAC change, no production panel deployment, main panel checkout read only. Record exact commands for any step that needs Leroy.

## Problem

The first implementation guessed the installer command line, assumed a `.sha256` asset for the installer script, could not pass the agent key without a command line, had no jump host, and a lock lease shorter than the installer step. Migration 0017 collided with the resource work.

## Root Cause

The installer script was not read when the feature was first written. The real script takes `--panel`, `--key`, `--path`, `--zip` and the password from `GSE_AGENT_PASSWORD` or a /dev/tty prompt, and the release workflow publishes a `.sha256` only for the ZIP. A key given with `--key` is visible in the process list. DEPLOY_LOCK_SECONDS (300) was shorter than the installer step (600), so cron `--resume` could start a second installer.

## Repositories Inspected

- gse-panel-agent-deploy (this worktree), `working` branch (git diff only)
- gse-agent-linux: gse-agent-linux-install.sh, .github/workflows/release.yml
- gse-panel (main checkout): docs/features/automatic-agent-install.md read only

## Files Read

AGENTS.md (workspace and repo), docs/features/automatic-agent-install.md, docs/AGENT_AUTO_INSTALL.md, docs/TODO.md, docs/WORK_STATUS.md, agent_enroll.php, modules/update/release_source.php (diff), includes/ssh_deploy.php, includes/agent_deploy_job.php, modules/server/deploy_server.php, modules/server/deploy_job.php, scripts/agent_deploy_worker.php, sql/migrations/0019_agent_deploy_job.sql, tests/agent_deploy_test.php, scripts/build-schema.sh, gse-agent-linux install script and release workflow.

## Files Changed

Panel: includes/ssh_deploy.php, includes/agent_deploy_job.php, scripts/agent_deploy_worker.php, modules/server/deploy_server.php, sql/migrations/0019_agent_deploy_job.sql (renamed from 0017, jump columns added), tests/agent_deploy_test.php, docs/AGENT_AUTO_INSTALL.md, docs/TODO.md, docs/features/automatic-agent-install.md, CHANGELOG.md, this record.
gse-agent-linux (uncommitted there): gse-agent-linux-install.sh (`--key-file`, `--password-file`).
Left behind: /tmp/gse-jumpdebug.php (a throwaway debug script with no secrets; deleting it needed approval).

## Architecture Decisions

- Verified artifact is the release ZIP: verify its .sha256, take the installer out of that ZIP, run it with `--zip`. No GitHub access is needed on the target and the target installs exactly the verified bytes.
- Secrets go to the installer by 0600 files (`--key-file`, `--password-file`), never argv. The installer is changed to support this; the panel refuses an installer that lacks the options instead of falling back to `--key`.
- Agent user password is generated per job and kept only in the credential file.
- Jump host as ProxyCommand to our own ssh with the same strict options (ProxyJump does not pass -o/-i to the jump hop). Jump key is scanned and confirmed; the target key is pasted, because it cannot be read before logging in.
- Liveness by MySQL GET_LOCK (freed when the worker dies); the lease stays as a fallback and is now longer than the slowest step.

## Validation Performed

- `php tests/agent_deploy_test.php`: all pass (new: real option names, ZIP verify/tamper/old installer/not a ZIP, four uploads, jump host validation and real ssh through a refused jump, expiry, attempts cap, claim rules, agent password handling).
- `php tests/resource_model_test.php`: pass after the merge.
- `php modules/update/tests/migration_runner_test.php`: pass.
- `php -l` on all changed PHP files; `bash -n` on the installer.
- NOT done: any real SSH/SFTP session, installer execution, MySQL migration run, schema regeneration, browser check, VM131 contact (network commands and the installer were refused in this session).

## Git Commits

Repository | Commit | Hash
--- | --- | ---
gse-panel-agent-deploy | wip: checkpoint SSH agent auto-install before integrating working | 79d9c45c
gse-panel-agent-deploy | chore: renumber agent deploy migration to 0019 | 3fadde8c
gse-panel-agent-deploy | merge: working (resource placement 2.34.0) into agent auto-install | b04bcafa
gse-panel-agent-deploy | the installer-contract work of this record | see git log (final commit of this session)
gse-agent-linux | not committed (git -C was refused); see Commands for Leroy | none

## Commands for Leroy

Run in this order. None of them touches public SSH, VM130, public IP/MAC or the production panel.

1. Commit the installer change (Linux repo):
   `git -C /home/dev/projects/gse-agent-linux add gse-agent-linux-install.sh && git -C /home/dev/projects/gse-agent-linux commit -m "feat: installer reads the agent key and password from files (--key-file, --password-file)"`
   Then publish a testing release (Actions > Release, branch testing) so the ZIP contains the new installer.
2. Check the migration on a scratch MySQL 8 (not production): create database `gse_schema_build_agent_deploy`, replace `DB_PREFIX` with the test prefix and run `sql/migrations/0019_agent_deploy_job.sql` twice (second run must be a no-op), then `scripts/build-schema.sh` to add the table to install/gse_panel.sql.
3. From the isolated dev panel host (on the node3 VPN), read both host keys and compare with the machines: jump host `ssh-keyscan -T 10 -t ed25519 <jump-vpn-address>`; target `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on VM131 (console), and `cat /etc/ssh/ssh_host_ed25519_key.pub` for the form.
4. Check that VM131 can reach the panel's https address (the installer calls agent_enroll.php): on VM131 `curl -sS -o /dev/null -w '%{http_code}\n' https://<dev-panel>/agent_enroll.php` (405 is expected for GET).
5. Check that VM131 has no `gameserver` user and sudo works without a password for the SSH user: `id gameserver; sudo -n true`.
6. In the dev panel: Remote Agents > automatic install, private SSH address 192.168.100.20, management address the same, jump host and keys as above, public game IP left empty until the MAC/IP question is answered.
7. Cron on the dev panel host: `* * * * * php /path/to/scripts/agent_deploy_worker.php --resume`.

## Remaining Work

- Everything under "Commands for Leroy", then the first real job and its log.
- Regenerate install/gse_panel.sql.
- Owner decision: which VM the MAC 02:00:00:58:bf:12 belongs to before any public IP/MAC change.
- Windows install over SSH (goal, not claimed).

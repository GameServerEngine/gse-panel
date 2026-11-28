# Automatic agent installation

Status: active; selected by owner after Resource Intelligence testing releases. Isolated checkout /home/dev/projects/gse-panel-agent-deploy, feature/panel-ssh-agent-install, baseline 357f25ae.

## Scope
Admin-driven SSH/SFTP deployment using existing installer and enrollment, safe credential handling, verified host keys, background job, retries and resource/port integration. Linux pilot Washington DC VM131. No production changes or public SSH.

## Checkpoint
2026-11-28 Claude Sonnet medium command-20261128192714-05652f3c completed exit 0. Fifteen files changed; reported PHP syntax and fake SSH/DB tests passed. No real install, browser or migration validation; incorrect installer arguments guessed, no ProxyJump, checksum asset availability unknown, migration 0017 collides with resource work. No commit or deployment. See isolated checkout docs/AGENT_AUTO_INSTALL.md and docs/codex-history/2026/2026-11-28-1200-agent-auto-install-ssh.md. Do not edit feature until selected. Next: correct installer flags against real script, renumber migration after resource merge, validate real private connectivity and test. MAC supplied with ambiguous VM number; no public IP change authorized by this checkpoint.

## 2026-11-28 resumption
Owner selected the next feature. Resource Intelligence testing releases published; production rollout not confirmed. VM131 game-node3 is running on the private network; VM130 Fileserver remains untouched. Previous isolated changes remain uncommitted. Next: verify real installer interface and artifact integrity, migration 0019, secure private SSH reachability, isolated panel enrollment and actual installation. Public IP/virtual MAC assignment remains unverified.

## 2026-11-28 21:12 UTC checkpoint (Claude Sonnet 5.5, branch feature/panel-ssh-agent-install)
State: implemented and unit-tested; **not run on a real machine**; not deployed. Main panel checkout /home/dev/projects/gse-panel read only (its copy of this file was not edited; this copy is the worktree's).

Done (tested = `php tests/agent_deploy_test.php`, `tests/resource_model_test.php`, `modules/update/tests/migration_runner_test.php` all pass):
- Checkpoint commit 79d9c45c of the 15 earlier files after tests passed; then migration renumbered 0017 -> 0019 (working holds 0017 and 0018); `working` (2.34.0, dc1ab9d1) merged, one conflict in docs/TODO.md resolved (both sides kept). Merge commit b04bcafa.
- Real installer contract read from /home/dev/projects/gse-agent-linux/gse-agent-linux-install.sh: options are `--panel --key --path --zip`, password via `GSE_AGENT_PASSWORD` or a /dev/tty prompt. The earlier guess (`--panel-url`, `--agent-key-file`) was wrong. Release workflow publishes a `.sha256` for the ZIP only, not for the installer script.
- Panel now: downloads the release ZIP + its .sha256, verifies, extracts the installer from that ZIP, uploads installer + ZIP + key file + password file, runs `--panel --key-file --password-file --zip`. A release whose installer lacks the new options is refused.
- Installer (Linux repo, **uncommitted there**): added `--key-file` and `--password-file` (owner root or sudo user, mode 077-free, first line). `bash -n` passes. The installer was not executed (not allowed in this session).
- Private jump host: ProxyCommand with our own strict ssh, both host keys pinned; target key pasted by the admin, jump key scanned and confirmed. Tested against a refused local port only.
- Worker durability: MySQL GET_LOCK per job (liveness), lease 1000 s (was 300 s, shorter than the installer step), 5-attempt cap, `--resume` fails expired jobs and deletes their credential and files.
- Admin workflow: recent jobs list on the start page; job page as before.

Not done / blocked:
- No network from this session (ssh-keyscan, ip and the installer were refused), so VM131 192.168.100.20 was not contacted. No MySQL server (only the client), so migration 0019 and `scripts/build-schema.sh` were not run.
- Privileged/owner steps are written as exact commands in docs/codex-history/2026/2026-11-28-2115-agent-auto-install-integration.md (section "Commands for Leroy").
- Linux agent release must be republished with the installer change before a real job can pass fetch_installer.
- No browser check of the pages. No production panel deployment. Public IP/MAC untouched; VM130 untouched.

Next exact action: Leroy commits the installer change in gse-agent-linux and publishes a testing release; then run the "Commands for Leroy" list for VM131 on an isolated dev panel.

## 2026-11-28 22:05 UTC checkpoint (Leroy session, Claude Opus 5.5)
Done:
- Linux agent: installer commit 26715a8 pushed to working, merged into testing (1156f1b), release workflow run: **testing-1.10.0** published (ZIP sha256 verified, installer inside the ZIP has `--key-file`/`--password-file`); working-latest rebuilt.
- Fresh-install schema (fa85e4ef): install/gse_panel.sql now contains every numbered migration through 0019 and its schema_migrations rows. Builder runs migrations through the update runner; 0010/0011 recorded as upgrade-only; 0005 used hardcoded `gsp_modules` (fixed to DB_PREFIXmodules); MySQL 8 collations stripped. Verified on MySQL 8: import 132 tables, update applies 0, 0019 re-run no-op. All four PHP test suites pass.
- `working` (2.34.0) already fully contained in this branch; branch pushed to GitHub.
- Isolated dev panel: /var/www/html/GSE/PanelDeploy (git clone of this branch), database gse_panel_agentdeploy on gse-mysql8, fresh install through install_run (39 modules, admin created). Credentials: /etc/leroy/secrets/gse-agentdeploy-dev.env. URL https://dev.isaserver.net/GSE/PanelDeploy (VPN only: resolve dev.isaserver.net to 10.255.0.3).
- VM131 facts: Ubuntu 24.04.5, 192.168.100.20 on node3 vmbr1 (node3 is now WG 10.255.0.7, not .170), cloud-init user leroy with Leroy's key and passwordless sudo, no gameserver user, outbound internet via node3 NAT. SSH host key ed25519 AAAAC3NzaC1lZDI1NTE5AAAAII2lTKMIwQz4+KMTxxzSA7eIjkbKCSPT0gNc9kdm8NLK (scanned by node3 over its own bridge; no guest agent for an out-of-band check).

Blocked (needs owner decision):
- Devops has no route to 192.168.100.0/24 and VM131 has none to 10.255.0.0/24, so after install the panel cannot reach the agent and the agent cannot reach the panel. Proposed: enroll VM131 as WireGuard system peer `game-node3` 10.255.0.171 (`wg-mesh add frank game-node3 --group system --ip 10.255.0.171`). Adding the hub peer was refused by the session's safety check; not attempted another way.
- Panel deploy credential: the job uses one credential for jump and target. Proposed: a dedicated deploy key, a restricted `gsejump` account on node3 (`restrict,port-forwarding,permitopen="192.168.100.20:22"`), key removed from VM131 after the job.
- Scripted login to the dev panel with curl did not authenticate (form likely needs another field); browser check still open.
- install_run from CLI prints a PHP warning trace (addUser reads $_SESSION) that includes option values (passwords). Fix before documenting CLI installs.

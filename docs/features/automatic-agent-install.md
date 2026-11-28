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

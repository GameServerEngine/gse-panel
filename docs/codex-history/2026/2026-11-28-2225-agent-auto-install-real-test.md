# Task

Complete the GSE automatic agent installation: push and release the Linux installer change, finish the fresh-install schema
for migration 0019, run a real install from the panel on Washington DC VM131 (game-node3), fix what fails, release and deploy
to production, update the docs. Engine: Claude Opus 5.5 through Leroy. 2026-11-28 21:54-22:25 UTC.

## User Request

Push 26715a8, merge working into testing and publish the agent release; complete the 0019 fresh-install schema; continue
feature/panel-ssh-agent-install (3a055257); integrate working; deploy to a dev panel; install from the panel on VM131 over the
private VPN; verify SSH/SFTP, download, checksum, credentials, registration, service, communication and port allocation; fix and
repeat; release and deploy to production; update README, TODO, WORK_STATUS and history. Do not touch VM130 or public IP/MAC.
Owner approved a WireGuard IP for VM131 and said no jump account is needed; asked to update hosts.

## Problem / Root Causes Found

- Fresh installs: install/gse_panel.sql never contained the sql/migrations tables (builder ignored sql/migrations).
- 0005 checked TABLE_NAME = 'gsp_modules' (hardcoded old prefix) and failed on unprefixed databases.
- modules/server/navigation.xml: `key="edit"file=` (missing space, introduced on the feature branch) made every Remote Agents page fail.
- release_pick_asset_with_checksum took the first match in GitHub's list order (testing-1.9.0 listed before testing-1.10.0).
- install_default_settings had port_block_size 10 and the builder seeded it after 0015, so fresh installs used blocks of 10.
- VM131 had no route to or from the panel host (node3 private bridge only).

## Changes

Linux agent: 26715a8 pushed to working; merged into testing (1156f1b); Release run -> testing-1.10.0 (913a27a), working-latest rebuilt.
Panel (feature branch): fa85e4ef schema builder runs every migration (0010/0011 recorded as upgrade-only), 0005 fixed, MySQL 8
collations stripped; 8d19bea navigation.xml; 2928139 release picker by highest version + clearer error + test; 5adcb50 port_block_size
100 defaults and builder order; docs.
Infrastructure: wg-mesh frank/game-node3 (system) 10.255.0.171 on the hub; wireguard-tools and wg-quick@wg0 on VM131;
/etc/leroy/hosts.yaml: node3 WG IP corrected to 10.255.0.7, new game-node3 entry (backup hosts.yaml.bak-20261128-game-node3).
Dev panel: /var/www/html/GSE/PanelDeploy (git clone of the branch), database gse_panel_agentdeploy (gse-mysql8), secrets in
/etc/leroy/secrets/gse-agentdeploy-dev.env. VM131 /etc/hosts maps dev.isaserver.net to 10.255.0.3 while it is attached to the dev panel.

## Validation Performed

- MySQL 8 scratch: fresh import 132 tables, update runner applied 0 / skipped 17, 0019 re-run no-op; install_run fresh install OK.
- PHP suites: agent_deploy, resource_model, migration_runner, update_safety, release_source, port_allocator, port_blocks_validation pass.
- Real job 1: failed at fetch_installer (old release picked) -> fixed. Real job 2: all steps passed (see docs/AGENT_AUTO_INSTALL.md).
- Hand checks: service active/enabled, agent on 10.255.0.171:12679 only, generated gameserver password, no secrets left on target
  or panel, status_chk 1, poller samples, reservations 12679/21/22, allocator block 2000-2099 at block size 100.
- One-job deploy key removed from VM131 and shredded on devops; login with it now refused.

## Remaining Work

- VM131 is enrolled with the dev panel; enroll it with production when its public IP/MAC is decided (VM130 untouched).
- resource_json is empty in VM131 status samples (Resource Intelligence telemetry; separate feature).
- install_run from the CLI prints a PHP warning trace with option values (DatabaseMySQL::addUser reads $_SESSION).
- port_blocks.php still falls back to 10 for an invalid block size (its own test expects that).
- Jump-host mode not exercised on a real machine.

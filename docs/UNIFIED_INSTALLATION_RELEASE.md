# Unified installation: release, rollback and production checklist

Status 2026-12-03 (Claude): documents only. Nothing is released or deployed. Spec: `docs/plans/unified-game-installation-spec.md`; feature record: `docs/features/unified-game-installation.md`; migration report: `docs/audits/unified-install-migration-report-2026-12-03.md`.

## 1. Compatibility between releases
- The XML schema stays backward compatible: `rsync_source` and `rsync_protect` are optional; every old XML still validates; an XML without them behaves as before.
- New panel + old agent: an rsync game is refused with `agent_lacks_rsync_install` (the panel reads `agent_version`; it needs `rsync_install_v2` = 1 and `install_contract` = 1). SteamCMD games make no extra call and are unaffected. There is never a fallback to SteamCMD or scripts.
- Old panel + new agent: the new RPCs are simply unused; legacy RPCs are kept during the compatibility period.
- Migrated rsync XML on a panel without this code: the old panel ignores the new tags and would run its old path, so activate the XML only after the panel is deployed.

## 2. Deployment order (spec phase 8; needs explicit production authorization, which does not exist yet)
1. Back up (section 3).
2. Deploy the Linux and Windows agents. On each agent verify `agent_version` reports `rsync_install_v2` 1 and `install_contract` 1.
3. Deploy the panel code and schema (no database migration is part of this work).
4. Activate migrated XML in tested batches, one batch at a time, each followed by a real install on a test home and a check of the installation log: batch 1 Linux (urban_terror_4, factorio, etlegacy, quakeworld), then Batch 2 (unreal_tournament, teamspeak3), then Windows platforms only after their pilot.
5. Do not update existing game servers automatically. Existing installed games keep running; an update is the customer's or administrator's choice.
6. After the XML is live run `php tools/audit_install_hooks.php` on the live database and handle each reported hook one row at a time.

## 3. Backups before any step (spec 30)
- Original XML: `tar czf xml-backup-DATE.tgz modules/config_games/server_configs/` (or the git tag of the previous release).
- Database hook overrides: `mysqldump --single-transaction <db> <prefix>config_mods <prefix>game_mods > hooks-backup-DATE.sql`.
- Previous panel release, previous Linux agent and previous Windows agent packages (keep the release artifacts).

## 4. Rollback
- The legacy RPC stays during the compatibility period. Do not remove legacy support before the new path passed real installation tests.
- One game: revert that game's XML to the previous version (or edit it so `<installer>` is the old value / remove `rsync_source`). The panel then uses its old path. Do not point the game at an invalid SteamCMD definition: there is no automatic fallback.
- Stop enabling further rsync XML as soon as one real install fails; record the failed installation (agent installation log and `installation_status`), keep the other batches off.
- Whole feature: redeploy the previous panel release (schema unchanged) and the previous agents; restore XML from the backup; restore hook rows from `hooks-backup-DATE.sql` if any were changed.
- Customer data: rollback never deletes game payloads or saved data. An rsync install runs without `--delete` and protected paths are excluded; rollback is XML/code only. Repair an affected isolated installation with an update after the fix.
- Disable rsync for one game quickly: in Game Settings (XML editor) remove or rename the game's `<installer>rsync</installer>` and `<rsync_source>` (the editor refuses an rsync installer without a valid source, so remove the installer first); or restore that XML file from backup.

## 5. REQUIRED before production (open)
- [ ] Windows pilot on game3 as the gameserver service account (no password): icacls / take ownership, junction refusal (fsutil), `taskkill /T` on cancel, Cygwin rsync flags, Urban Terror and Teeworlds on Windows through the panel. Blocked: the VM powers itself off (suspected evaluation licence), needs console access.
- [ ] Panel-driven pilot (Update button, billing, reseller, API) on game4 with a real panel database. The Linux pilot so far ran the tester and the agent installer directly, not through the panel UI.
- [ ] SteamCMD regression with a real Steam account or an anonymous-installable game (the pilot got SKIPPED_NEEDS_LOGIN).
- [ ] Pilot of factorio, etlegacy, quakeworld, unreal_tournament and teamspeak3 (including the old-subfolder data carry-over) on real hosts; Factorio first-start save question.
- [ ] License review (Urban Terror, Factorio, ET: Legacy pak0, Unreal Tournament 99 data, TeamSpeak hosting licence).
- [ ] File-server updater race strategy (section 6) decided and implemented.
- [ ] Agent parity check (`tools/agent_parity_check.py` still 171 > 165, baseline failure), and the other baseline test failures listed in the feature record.
- [ ] `php tools/audit_install_hooks.php` on a copy of the live database; hook migration per the procedure in the feature record.
- [ ] Publish `reference/games.json` with `modules/billing/scripts/build_game_reference.php`.
- [ ] Owner approval to push, tag and deploy.

## 6. File-server updater race (spec 26): options and recommendation
Risk: the repository updater (`repo-update.py`, `sources.json`, `repo-sync.sh`, `repo-sync.timer`; not inspected in this work, no access to the server's scripts) can replace a package while an agent is transferring it, giving a mixed-version game.
Options:
1. **Immutable versions**: publish each version under a new folder and move a pointer (symlink or `current` name) only after the folder is complete; the panel keeps pointing at `games/<key>/<os>/` which resolves to a complete tree. Needs updater change, no agent change; an install already running keeps reading the old tree if rsync opened it before the switch (rsync resolves the symlink once per run).
2. **Publication lock**: the updater skips (or waits for) a game while agents hold a transfer, e.g. through rsyncd connection checks. Fragile, needs coordination and a hung agent blocks updates.
3. **Generation check in the agent**: write a generation marker in each package folder (written last by the updater), read it before and after the transfer, and fail the install as `inconsistent_source` and retry when it changed. Needs a small agent change and a marker file in the repository.
Recommendation: option 1 (atomic publication by switching a pointer after a complete sync), plus option 3 as a safety net later. It changes only the updater, keeps the rsync source path stable, needs no hidden metadata for customers and no public write access. Not implemented: the file server must not be touched from this branch.

## 7. Test commands (this repository)
`php modules/config_games/tests/validate_server_configs.php`, `php tests/game_installation_test.php`, `php tests/catalog_installation_test.php`, `php modules/config_games/tests/installation_editor_test.php`, every `tests/*_test.php`, `modules/billing/tests/*.php`, `python3 -I tools/lgsm_xml/test_audit_install.py`, `python3 -I tools/lgsm_xml/test_install_guard.py`. Known failures that are not from this work: `modules/gamemanager/tests/get_server_log_endpoint_test.php`, `start_port_test.php`, `includes/tests/game_path_helpers_test.php`, `lifecycle_contract_helpers_test.php`, `tools/agent_parity_check.py` (171 > 165), and `tools/lgsm_xml/test_audit_catalog.py` (145 != 148: LinuxGSM games l4d, l4d2 and vh have no Linux definition in the catalog; the expected numbers are deliberately not loosened).

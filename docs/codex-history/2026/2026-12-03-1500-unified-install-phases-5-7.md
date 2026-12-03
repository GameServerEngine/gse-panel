# Task
Unified installation phases 5, 6, 7 (catalog migration, compatibility cleanup, release documents), Claude, 2026-12-03.

## User Request
Implement phases 5-7 of the GSE unified SteamCMD + rsync installation project in the panel worktree: catalog audit tooling, generator safety, Batch 1 and 2 migration, cleanup, release documents; no deploy/push/release; only read-only `rsync --list-only` against the file server. Follow-up: sync the game tester 1.4.0 copy, record the game4 pilot honestly (Windows not piloted), fix the Urban Terror pre_start `rm`.

## Problem
229 XML files had unverified installers (SteamCMD without valid IDs, script downloads, rsync without a source) and the generators could undo any fix.

## Root Cause
rsync existed only as an unvalidated tag; no audit tied XML to the repository contents; generators rewrote definitions blindly.

## Repositories Inspected
Panel (this worktree); agents read-only (game tester source); file server listing (read only); /tmp/LinuxGSM checkout.

## Files Read
AGENTS.md files, docs/TODO.md, WORK_STATUS, feature record, spec sections 21-24, 26, 29-32, includes/game_installation.php, tools/lgsm_xml/*, the migrated XML, pilot handoff.

## Files Changed
tools/lgsm_xml/{audit_install,install_guard,generate,install_steps,update_existing,add_linux_blocks}.py and tests; docs/audits/unified-install-*; tests/catalog_installation_test.php, tests/fixtures/{repository,installation}; six game XML plus urban_terror_4 fix; modules/billing/tools/game-tester; dead mirror leftovers (update blacklist, lang, themes); CHANGELOG, TODO, WORK_STATUS, feature record, docs/UNIFIED_INSTALLATION_RELEASE.md.

## Architecture Decisions
Audit reads effective per-platform config like the panel and trusts only listing-verified executables. Guard compares effective platform values before any refresh writes. Migrated XML sets root installer rsync with per-platform source and protect. TeamSpeak layout flattened with a one-time data carry-over (untested). Murmur left unchanged. Legacy script path kept.

## Validation Performed
92 required scripts pass; 18 gamemanager/includes scripts pass except the 4 known failures; agent_parity_check 171 > 165 unchanged; test_audit_catalog 145 != 148 pre-existing. Python audit 18 and guard 24 tests pass. Linux pilot by Leroy on game4; Windows not tested.

## Git Commits
Repository: panel. See `git log feature/unified-game-installation` from 6a48294d (5a), bc431d81 (5b), 793e4732 (5c), 174cdc19 (5d), d4152371 (guard fix), the game tester sync, 810b9caf (rm -f), e3c66c98 (phase 6) and the Phase 7 documents commit.

## Remaining Work
Windows pilot, panel-driven pilot, Steam regression, license review, updater race decision, batches 3-6 (proposed only), murmur packages, push and deploy approval.

# Task

## User Request
Complete game artwork/canonical paths and LinuxGSM catalog audits, investigate production Luanti, preserve separate configuration import and sale settings, add persistent XML/database synchronization notifications and safe reconciliation, and preserve concurrent Claude allocation work. Resume on the rebased feature branch; no deployment or testing push.

## Problem
Catalog/storefront images came from different directories. XML delivery was not tracked against successful database import. Missing/modified/deleted definitions could go unnoticed. Destructive reset, unescaped SQL and ignored mod errors endangered reliable imports; default-Linux import omitted Windows-specific profiles in three definitions.

## Root Cause
Manual import and commercial setup are separate but had no persistent synchronization signal. Image consumers drifted. The importer assumed the default OS's mod list represented every OS.

## Repositories Inspected
Panel feature worktree and read-only shared working checkout, based on `4528c7e51668c9fb857893f198e573f4b2acead9`. Existing agent-related documentation was read during initial orientation; no agent repository was changed.

## Files Read
Parent/project instructions (initial phase), CLAUDE.md, TODO, WORK_STATUS, BRANCHING, README, importer/parser/schema, database methods, catalog/storefront/order/docs, allocation integration, notifications, poller, updater/migrations, vhost templates and LinuxGSM tools. Missing documented infrastructure/architecture entry points and blocked access are recorded in the feature checkpoints.

## Files Changed
See the focused feature commit and [full report](../../audits/game-catalog-2026-11-30.md). Main areas: canonical artwork/helpers/audits, existing importer and mod filtering, synchronization metadata/status UI, notification lifecycle, poller/post-update hooks, migration/fresh schema, routing templates, tests and project docs. All original canonical image bytes retained; 53 bundled module duplicates removed.

## Architecture Decisions
One artwork folder, existing importer/database IDs, existing notification tables/transports, panel-level five-minute poller checks without cron, successful-import-only hashes and identity snapshots, transactional per-file writes, safe retained source/retirement and separate explicit reactivation. No offer/pricing creation or allocation redesign.

## Validation Performed
25 suites pass, zero final failures. 71 synchronization, 28 artwork, four OS-provisioning and four Python audit checks. All 40 changed PHP files lint. All 236 XMLs pass schema/static startup checks. Dated LinuxGSM website reference: 148 identifiers, 152 matching Linux XMLs. Current artwork: 147/236; 89 unresolved. See validation JSON and complete report for commands, expected artwork failure and external access limitations.

## Git Commits
Panel: focused feature commit is the commit containing this record (hash reported in final response). Shared working remains 4528c7e5. No merge, release, testing push or deployment.

## Remaining Work
Verify real MySQL migration/fresh-install/rollback and upgrade custom-artwork protection, browser workflows, both live canonical routes, current read-only production catalog and exact Luanti omission, upstream install-method changes, actual game installations/runtime, three small artwork defaults and permitted missing artwork/provenance. No production-stage count was guessed from older observations.

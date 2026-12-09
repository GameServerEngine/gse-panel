# Game catalog completeness, artwork and configuration synchronization

## Request and scope
Owner: Codex. User request: consolidate game artwork in images/games, audit every XML and current LinuxGSM game through production import/catalog/offer/storefront stages, investigate Luanti, preserve the existing importer and commercial controls, and add persistent synchronization detection and administrative notifications with safe reconciliation and no cron. Full acceptance criteria are the 44 tests in the user task; no allocation redesign, production mutation or deployment is authorized.

Branch/worktree: feature/game-catalog-sync, /home/dev/projects/gse-panel-catalog-sync. Integration target: working. Original baseline: 6e4342fb295a08aaf6306d64d368699ce5669634. Current rebased base: 4528c7e51668c9fb857893f198e573f4b2acead9.

## Dependencies and next steps
1. Read instructions and inspect host processes and production read-only access.
2. Capture reusable artwork and LinuxGSM audits; preserve aliases and custom assets.
3. Implement manifest only after successful imports, periodic comparison and safe retirement.
4. Reuse notification lifecycle and improve existing administrative configuration page.
5. Integrate catalog image corrections after Claude has finished overlapping files.
6. Run focused automated tests and migration/schema checks; document limitations.
7. Per the latest resume instruction, commit validated changes on this feature branch and report what can later merge into working; no merge, testing push, release or deployment.

## Checkpoints
### 2026-11-30 09:37 UTC — Codex — investigation
Read parent/project AGENTS.md, CLAUDE.md, TODO, WORK_STATUS, README and BRANCHING. docs/WORKLOG.md and six named architecture entry points do not exist. Original working checkout has uncommitted Claude changes in install/gse_panel.sql, billing admin_catalog/allocation_admin/allocation_view/provision_body, notifications/my_notifications and status_history/poller; new allocation_alerts, AllocationAlertTest and migration 0022. No changes to that checkout. Created isolated worktree with git worktree add -b feature/game-catalog-sync. Remote Leroy snapshot confirms working head and dirty state. Local sandbox process view only shows Codex; host process investigation pending. Confirmed catalog selector directory differs from storefront. Current LinuxGSM website advertises 148 game servers. Public storefront inaccessible through web tool; direct host read-only audit pending. Nothing implemented, committed, released or deployed yet.

### 2026-11-30 12:15 UTC — Codex — implementation and first validation
User confirms Claude finished. Worktree rebased externally onto 4528c7e51668c9fb857893f198e573f4b2acead9; three investigation docs restored, both TODO entries retained. New instruction: no deployment, no push to testing; commit on feature branch only. Local shell only; PHP tests sequential with timeout 120; no self-executing test harness.

Local network is restricted: curl linuxgsm.com DNS failure; ssh core DNS failure; local MySQL socket denied. No production counts or Luanti production cause verified. No credentials read or displayed. Earlier live LinuxGSM page retrieval (09:36 UTC) independently listed 148 identifiers; reusable live fetch audit being prepared, must distinguish that snapshot from fresh network verification.

Implemented (not committed/deployed): shared canonical artwork path/URL helpers, legacy aliases, decoding audit, safe deployment consolidation, selector/card/order changes, vhost /images/games alias. 52 billing files identical to canonical; one billing-only image copied; no conflicts. Removed 53 bundled billing images in this worktree. Reviewed existing theme icon contact sheet; reused 15 named game/service icons, rejected generic gear and VMware-marked VirtualBox icon. Existing third-party provenance remains unverified; no new external artwork fetched.

Implemented synchronization: 0024 manifest/state schema, InnoDB configuration tables for transaction safety, deterministic content/identity comparisons, successful-import-only metadata with archived source, non-destructive existing importer correction, bulk admin status and POST CSRF, five-minute panel-level poller check, one yellow notice lifecycle using existing notification/ntfy/mail infrastructure. Existing allocation code preserved, configuration availability checked before existing OS/resource decisions. Removed XML needs explicit retirement/dependency review; customer records and commercial data are retained.

Validation: timeout 120 php modules/config_games/tests/ConfigurationSyncTest.php — 33 checks pass using unchanged addGameCfg code with an in-memory SQLite prepared-statement adapter; no child processes. Initial OS-variant test fixture failed schema ordering, corrected fixture to match schema and reran successfully. All 236 XMLs pass new validation; Luanti read_server_config(linux) returns executable luantiserver. Further artwork/catalog/retirement/UI/migration checks and documentation remain. MySQL migration and live/browser routing checks are still blocked.

### 2026-11-30 13:16 UTC — Codex — final independent implementation and validation
Current base remains 4528c7e5. Completed only in the isolated feature worktree. Final default artwork coverage is 147/236, 89 missing, zero invalid, 82 legacy matches; 179 canonical files, 22 local additions, 53 redundant module files removed, no canonical originals overwritten. Shared PaperMC/Spigot Java artwork is explicit; no Bedrock/proxy substitution. Three 120x45 defaults and all unverified legacy publisher grants remain documented. DNS blocked new acquisitions and current production probes.

Late OS audit found default-Linux import omitted Windows mod profiles in dayz_arma2co, harsh and ut3. Corrected the existing importer view to include all OS mods, filtered new home/provisioning assignments by agent OS and made schema/provisioning paths independent of cwd. Fresh-install helper reuses the same bulk importer without truncation. Allocation arithmetic/policy files unchanged; provision_body has only two selected-agent argument additions. Source XML files unchanged.

Final validation artifact: 25 suites passed, zero failures; 70 synchronization checks, 28 image checks, four provisioning OS checks and four LinuxGSM Python tests. All 39 changed PHP files lint clean; XML/schema and startup-placeholder checks pass for all 236. Tests were sequential under timeout 120; no new self-rerunning harness. Development test failures (OS-order fixture, retired-state comparison, and a redundant fresh-helper test colliding with a mail stub) were corrected/removed before this passing run. Real MySQL, browser, transports, production state and installation/runtime validation remain unverified. Strict artwork gate intentionally reports the 89 unresolved configurations.

Review paths: docs/GAME_CONFIGURATION_MANAGEMENT.md and docs/audits/game-catalog-2026-11-30.md. Next safe action: review diff, commit only owned feature files on feature/game-catalog-sync, then provide commit ID. Do not merge, push to testing or deploy. Original objective remains open for production/Luanti verification, MySQL/upgrade/routing checks and permitted artwork acquisition.

### 2026-11-30T13:25:09Z — Codex — final review checkpoint
Homepage game banners now bypass billing subpath prefixes through the shared image URL helper. The existing editor validator also rejects DTDs before saving and disables XML network loading. A direct editor validation test passes. Final targeted counts: 71 synchronization/import checks, 28 image checks, four provisioning OS checks and four Python audit tests; 25 suites pass, zero failures. All 40 changed PHP files lint clean. Working checkout and allocation decision/policy files remain unchanged. No new app changes planned; next action is the focused branch commit after staging review.

### 2026-12-04 10:26 UTC — ChatGPT/Leroy — catalog artwork on working
Added 20 canonical JPEGs (four user-approved generated banners transferred with matching SHA-256, 15 Steam promotional headers, and one original BrainBread developer screenshot with title overlay). All source URLs and hashes recorded in images/game_image_sources.json; third-party redistribution permission is unverified. Existing XML basename resolver maps all 20; no XML or database edits required for automatic matching. GameImagesTest: 32 checks pass. Audit: all 20 new mappings valid, 53 of 73 active configuration images valid, 20 still missing, zero invalid images. Production display not tested. Next: push working to GitHub; no production deployment.

### 2026-12-04 — ChatGPT/Leroy — second catalog artwork batch
Added ten canonical JPEGs: two existing DayZ mod assets, four Steam publisher headers and four original stylized procedural illustrations for legacy Half-Life mods. Provenance and hashes recorded in images/game_image_sources.json; third-party redistribution permission remains unverified. Existing resolver maps all ten without XML edits. Audit: 63/73 valid, 10 missing, zero invalid; GameImagesTest: 32 checks passed. No production deployment.

### 2026-12-04 — ChatGPT/Leroy — final catalog artwork batch
Added ten matching Steam publisher headers, 460 x 215 JPEG, with source URLs and hashes in images/game_image_sources.json. Strict audit: 73/73 valid, zero missing, zero invalid. GameImagesTest: 32 checks passed. Existing resolver maps the XML basenames without configuration changes. Redistribution permissions remain unverified; no production deployment.

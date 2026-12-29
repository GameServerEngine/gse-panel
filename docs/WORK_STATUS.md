Done (2026-12-29, Claude, branch `working`): [server control buttons](features/stop-always-available.md) (2.55.2): text buttons replace the control images in every theme. Committed locally, not pushed or deployed. Next action: look at the Game Monitor list and a single server in each theme in a browser (not done here).

Done (2026-12-21, Claude, branch `working`): [stop always available](features/stop-always-available.md). Committed locally, not pushed or deployed. Next action: deploy files listed in docs/STOP_ALWAYS_AVAILABLE.md, check a FAILED server in a browser. docs/TODO.md could not be updated (owned by leroy, read-only to dev): add rows for this work and for the pre-existing failing tests.

Done, not committed or deployed (2026-12-10, Claude, branch `working`): [launch options per server](features/launch-options-per-server.md) (2.55.0) with the DayZ DZSALModServer mod. Not tested on a real agent or in a browser.

Done (2026-12-10, Claude, branch `working`): [FTP login in gamefiles and no real paths for non-admins](features/ftp-gamefiles-and-path-privacy.md) (2.54.4). Not committed, pushed or deployed. Next action: deploy, re-create existing game server FTP logins, check on a real agent.

Done (2026-12-10, Claude, branch `working`): 2.54.3 config text replace fixes (tagValueByName no longer eats trailing XML comments; custom fields only applied when the server has saved some). Not committed, pushed or deployed. Next action: deploy, then repair the corrupted live 7DTD serverconfig.xml.

Done (2026-12-10, Claude, branch `working`): 2.54.2 custom fields null fix on start, and the "Start with" list shows the real command. Committed, pushed and deployed 2026-12-10. Next action: start server 957 from the start page.

Done (2026-12-09, Claude, branch `working`): [Game XML editor schema templates, automatic order, live validation](features/config-games-schema-editor.md) (2.50.0). Local commit, not pushed or deployed. Next action: check ?m=config_games&home_cfg_id=13 in a real browser, including the live check (type=cleared AJAX).

Done (2026-12-09, Claude, branch `working`): storefront site name now honours the saved show_name on billing_bootstrap.php-only pages (shared DB config resolver, no cached failed lookups). Local commit, not pushed or deployed. Next action: check order.gameserverengine.com/tos.php after deploy; my_servers report not reproduced (check sw.js caching).

Done (2026-12-09, Claude, branch `working`): [Game/Mod Config page redesign](features/config-games-page-redesign.md). Local commit, not pushed or deployed. Next action: look at ?m=config_games&home_cfg_id=13 in a browser (dark/light, narrow).

Done (2026-12-09, Claude, branch `working`): [configuration_files per OS only](features/config-files-per-os-only.md). Local commit, not pushed or deployed. Open: starbound.xml.inactive and unturned.xml.inactive (leroy-owned, read-only) still need migrating.

Done (2026-12-09, Claude, branch `working`): [ordered content auto-install and config files](features/order-content-auto-install.md). Local commit, not pushed or deployed. Next action: live order of Arma 3 + A3Wasteland on the test panel; install the cron-content line.

Done (2026-12-08, Claude, branch `working`): order page fixes (no unavailable reason, section headers, buttons on one line) and server limits 5/10/VIP/admin ([storefront abuse protection](features/storefront-abuse-protection.md)); migration 0039 / billing db_version 34. Local commit only, not pushed or deployed. Next action: run migration and the MySQL test on a test DB (TODO).

Done (2026-12-08, Claude, branch `working`): owner decisions applied locally, not pushed: Server Content update reuses the Install agent call (rsync add-ons), website export offers Published/Draft, Steam IDs set to LinuxGSM (starbound, killingfloor windows, unturned windows); TODO rows updated.
Done (2026-12-08, Claude, branch `working`): owner decisions applied locally, not pushed or deployed: migration 0038 drops machines/machine_samples/process_samples; public storefront pages 404 off the `storefront_host` (site_config.php); PayPal webhook 404 unless setting `paypal_webhook_enabled` = 1. Next action: deploy, set storefront_host on live, check order.gameserverengine.com (see docs/TODO.md).

Deployed (2026-12-07, Claude through Leroy, branch `working`): [per-agent resource stats, baselines and ranges](features/resource-stats-toggle-baseline.md) on core; agents updated in git (Linux bd6ff58/81d6bd9, Windows e168b54) but not rolled out yet. Next action: owner go-ahead to update agents.

Done (2026-12-07, Claude through Leroy, branch `working`): [rent games that passed the tester](features/rent-passed-games-2026-12-07.md). 22 Linux games live on core after re-testing the four untested XML edits on game6 (bfvietnam needed a pre_start log link); quake2/3/4/quakeworld and openttd made inactive with offers off. Only the game XMLs were deployed; backup /var/backups/gse-panel/pre-games-20261207. Next action: fix the root-owned server_configs folder on core (TODO).

# Active work status

Done (2026-12-07): [security hardening](features/security-hardening-2026-12-07.md) live on core (bcrypt passwords with MD5 wrapped, cross-site form refusal, Apache hardening and fail2ban fixed, check.php admin-only, testuser dropped). Stats agent update (gse-agent-linux 81d6bd9, gse-agent-windows e168b54) rolled out to game3, game4, game5, game6; backups agent_core.pl.bak-20261207-prestats on each; daily baselines arriving.
Done (2026-12-07, branch `working`): [storefront abuse protection](features/storefront-abuse-protection.md). Order limits, one-time coupons per account, rate limits, Turnstile (off until keys are saved) and email verification (off until mail works). Migration 0035 / billing db_version 32.

Selected feature (2026-12-07, Codex, branch `working`): [resource stats toggle and baseline](features/resource-stats-toggle-baseline.md). Panel implementation and local validation complete; no push or deployment. Protected Leroy Battlefield XML edits remain untouched. Next: commit task files locally and hand off to Leroy for deployment/browser/MySQL replay.

Planned feature (2026-12-06, Frank, branch `working`): [Panel-managed content acquisition](features/panel-content-acquisition.md). Owner requests storage-selectable downloading as part of the Panel, not a standalone script. TODO recorded; no implementation or deployment. Next: schedule architecture review and implementation.

Selected feature (2026-12-06, Claude, branch `working`): GameQ 5.4.0 replaces the old protocol/GameQ in place with a GseGameQ adapter (setFilter/requestData kept; Homefront and Starbound local). Implemented and tested offline against a fake Steam server; dev only, not deployed to core. Next action: measure on real game servers, then switch games to GameQ ids one family at a time; see docs/plans/QUERY_LIBRARY_UPDATE_INVESTIGATION.md.

Selected feature (2026-12-05, Codex, branch `working`): [game knowledge acquisition and storefront documentation](features/game-knowledge-acquisition.md). Added XML/facts coverage tooling, safe resumable research state, source manifest/prompt, read-only stdio MCP adapter, shared evidence renderer, legacy direct-route rewrite, noindex controls, and Ask AI schema2 source metadata. Measured 227 fact families from 73 XML files: 191 complete by evidence rules, 36 partial/missing, 600 source records. No release or deployment. Next: permitted source acquisition and normalized pilot imports; MCP framework corpus remains unavailable and reports empty accurately.

2026-12-05 Codex follow-up: shared schema-1/schema-2 reader compatibility, fail-closed public renderer, source citation sanitizer, expanded read-only MCP tool declarations, billing route wiring, legacy direct-path rewrite and Ask AI schema2 source citations implemented. Permissions verified 0660 leroy:dev; no chmod/chown, deployment, game-configs edits, or test-host installs. Next action: owner review and permitted game-configs research/import; add framework corpus when available.

Updated: 2026-12-05 UTC. Schema 2 reader/public publish-bar/MCP adapter work is locally implemented; route integration is blocked by owner-read-only storefront files. No production release.

Selected feature (2026-12-05, Claude, branch `working`): [storefront menu, Support with Discord, sales copy and icons](features/storefront-support-discord-icons.md) (2.48.1, no db change). Reconciled after a cut-off session, verified against the CHANGELOG, 68 of 68 billing PHP tests pass, php -l clean; committed (e1298820) and pushed through Leroy; deployed to core on 2026-12-05 UTC (backup /var/backups/gse-panel/pre-2.48.1-20261206) and checked over HTTP on order.gameserverengine.com. Not browser-checked. Next action: browser check in dark and light themes, then the unused status snapshot cleanup (both in TODO).

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist faster local knowledge answers](features/assistant-local-investigator.md) (top-3 trimmed notes, answer time budget, notes fallback, single-source caveat). Unit-tested offline; not deployed. Next action: on core run `php tools/assistant_kb_index.php` (the chunk text changed), then re-measure a knowledge answer with the real dave:1.5b.

Selected feature (2026-12-05, Claude, branch `working`): AI Assist review fixes (Haiku-first escalation, investigator deadline, stricter health and log rules, redaction, column widths); see docs/TODO.md. Unit-tested offline; not deployed. Next action: migration 8 on a MySQL copy.

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist Local AI admin](features/assistant-local-ai-admin.md) (2.48.0, no db change). Implemented and unit-tested offline with a fake Ollama; not deployed. Next action: on core check the real pull, /api/create and /api/delete calls and view the page in a browser.

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist local investigator](features/assistant-local-investigator.md), extended with admin Brain/Effort controls, tier mapping and an OpenAI-compatible provider (2.48.0, assistant db_version 8; plan docs/plans/AI_LOCAL_FIRST.md "Admin brain/effort controls"). Unit-tested offline; not deployed. Next action: migration 8 on a MySQL copy, a real OpenAI call, browser check of the radios in dark and light themes.

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist local investigator](features/assistant-local-investigator.md). Implemented and unit-tested offline (2.48.0, assistant db_version 7); not deployed. Next action: run migration 7 on a MySQL copy, set assistant_local_mode to shadow on core and compare the [shadow] audit rows with the cloud answers.

Selected feature (2026-12-05, Claude, branch `working`): [server state from the agent only](features/server-state-from-agent.md). Implemented and unit-tested offline (2.47.1); not deployed. Next action: open the expanded server box in a browser against a real agent with game_query_enabled off and on.

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist local AI installer and knowledge search](features/assistant-local-ai-retrieval.md). Implemented and unit-tested offline (2.47.0, assistant db_version 6); not deployed, installer not run on a real host. Next action: run `sudo bash tools/install_local_ai.sh` on a test host, migration 6 on a MySQL copy, `php tools/assistant_kb_index.php`, tune `assistant_kb_min_score`.

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist local triage](features/assistant-local-triage.md). Implemented and unit-tested offline (2.46.0, assistant db_version 5); not deployed. Next action: run migration 5 on a MySQL copy, call the real Ollama (dave:1.5b / dave:3b) from the panel host, check the admin page.

Selected feature (2026-12-05, Claude, branch `working`): [AI Assist model tiers](features/assistant-model-tiers.md). Implemented and unit-tested offline (2.45.0, db_version 4); not deployed. Next action: run migration 4 on a MySQL copy, check the Think harder box in a browser, update tests/eval/replay_server52.php.

Selected feature (2026-12-04, Claude, branch `working`): [game knowledge for AI Assist](features/game-knowledge.md). Panel side implemented and tested offline (library, sync, game_facts tool, admin button, snapshot tool); not deployed; placeholder snapshot until the game-configs facts exist. Next action: run `tools/knowledge_snapshot.php` against the finished game-configs checkout.

Selected feature (2026-12-04, Claude, branch `working`): [Ask AI deep diagnosis of a failed start](features/assistant-diagnose-home.md). Panel side implemented and tested offline (unit tests and 8 scenarios); not deployed. Blocked on file permissions: includes/lib_remote.php, VERSION and tests/eval/ (patch in docs/patches). Next action: owner applies the patch, confirms diagnose_home field names with the agent job, runs the live eval on core.

Selected feature (2026-12-05, Claude, branch `working`): [assistant quick answer, deeper check, history](features/assistant-quick-deep.md). Implemented, unit-tested and committed locally; the chat UI was seen in headless Chromium with a fake backend only. Not deployed. Next action: dev-panel check with MySQL and a real key; regenerate install/gse_panel.sql (read-only here).

Codex storefront hero and featured-game work (2026-12-04, branch `working`): [storefront hero and global featured-game recency](features/storefront-hero-featured-recency.md) implemented locally; not deployed or pushed. PHP lint and homepage/settings tests pass. Browser/mobile and live cross-session checks remain open. Next action: review and commit scoped files.

Selected feature (2026-12-03, Claude, branch `feature/unified-game-installation`, worktree gse-panel-unified-install): [unified game installation (SteamCMD + rsync)](features/unified-game-installation.md). Phases 1-3, 5 (audit tool, generator guard, Batch 1 and 2 migrated: urban_terror_4, factorio, etlegacy, quakeworld, unreal_tournament, teamspeak3; murmur not), 6 (dead mirror cleanup) and 7 (documents) committed locally; game tester 1.4.0 synced. Linux pilot on game4 passed (urban_terror_4); Windows NOT PILOTED (game3 VM powers itself off), so Windows platforms are blocked for production. Not pushed or deployed. Next action: owner pushes; Windows pilot on game3 (console access), panel-driven pilot, Steam regression, license review, updater race decision (docs/UNIFIED_INSTALLATION_RELEASE.md).

Selected feature (2026-12-02, Codex, branch `working`): [independent storefront agent locations](features/storefront-agent-locations.md). Implemented locally, not committed or deployed. Next action: review the remaining storefront compatibility tests and run the full billing test directory.

Selected feature (2026-12-04, branch `working`): [storefront location capacity lock](features/storefront-location-capacity-lock.md). Per-location Max Players lock and per-game RAM (empty + per player, optional ceiling; Arma 2 / OA 1536 MB capped at 2048 MB) are committed; not deployed. Next action: deploy (migration 0032 and billing db_version 28 run on deploy) and check DayZ and Arma 2 OA locations on the live order page.

Selected feature (2026-12-01, Claude, branch `working`): fresh schema build fix [features/fresh-schema-build-fix.md](features/fresh-schema-build-fix.md). Billing install step 8 now adds server_homes.billing_enabled and last_invoice_id before its index steps; the schema build exits 0 on the dev scratch database and the drift check passes. Open: one pass-1 guard line for billing_status (owner decision), and the map-images test setup (docs/TODO.md). Not pushed.

Previously selected feature: resource allocation simplification (2026-12-01, Claude, branch `working`): [features/resource-allocation-simplification.md](features/resource-allocation-simplification.md). Only RAM and disk decide, allowances are global plus per agent, one review table on Billing > Game Catalog, OS from the game XML, Resource Planner removed (migration 0028, administration db_version 3). Code and SQLite-stand-in tests done and committed on `working`; MySQL, migration 0028 and browser checks not run. Round 2 (2026-12-01): hidden fallback row no longer read, games with no saved numbers listed as "guess" rows, last CPU refusals removed from the approved-profile gate. Next action: run the update on a MySQL copy and the MySQL tests (docs/TODO.md).

Refund and performance policies (2026-12-01, Claude, branch `working`, part A): [features/refund-performance-policies.md](features/refund-performance-policies.md). Presets, order snapshot, one-refund-per-payment ledger, automatic PayPal refund (off by default), outage compensation and generated storefront text are built and committed with SQLite-stand-in tests; MySQL, browser and PayPal sandbox are not run (part B). Next action: run migration 0029 on a MySQL copy, then the browser check and one sandbox refund (docs/TODO.md).

Previously selected feature: storefront website (Billing > Website).

| Feature | Status | Checkout | Next action |
|---|---|---|---|
| [Storefront website: Billing > Website, settings storage, placeholders, media, cinematic homepage](features/storefront-website.md) | Phases s1, s3 (media), s4 (cinematic homepage), s5 (product integration) and plan phase 6 (publishing, SEO, preview, revisions, import/export, setup) done on `working` (Claude); MySQL storage test and browser checks pending; not pushed | working | Run WebsiteStorageMysqlTest.php on a test database; browser check of preview, SEO and setup on the demo copy; phase s2 tabs; plan: docs/plans/STOREFRONT_WEBSITE.md |
| [ntfy redesign: optional, panel-only publishing, customer read tokens, admin levels](features/ntfy-redesign.md) | Code and tests done on `working` (Claude); live switch-over not done | working | Owner/Claude: follow the live steps in docs/NTFY.md on core |
| [Agent parity: events, lifecycle audit, old stats database, old code](features/agent-parity.md) | In progress (Claude) | working in all three repos, not pushed | Open old-code items in docs/TODO.md (diag RPCs, Windows lock_additional_files, addons rsync_progress, agent RPCs without a caller); the sweep is committed on `working` |
| [Resource Intelligence and placement](features/resource-intelligence.md) | Panel 2.34.0 deployed; limited pilot availability correction implemented; real calibration pending | working/testing | Agent updates, calibration, profile approval and live order validation |
| [Automatic agent deployment](features/automatic-agent-install.md) | Simplified to one form 2026-11-29 (no jump host, no confirm page, root or sudo password, --reinstall); production 2.34.1 had the first version | working/testing | Install game4 (VM131, 15.204.131.197) from the production panel with the new form after the release |
| [Game catalog, artwork and configuration synchronization](features/game-catalog-sync.md) | Implemented and locally tested (Codex); production/artwork validation open | feature/game-catalog-sync, gse-panel-catalog-sync | Review feature commit; verify MySQL/production/routes and acquire permitted remaining artwork |

Resource allocation (spec docs/plans/RESOURCE_ALLOCATION_SPEC.md), phases 1-2 done on `working` 2026-11-30 (Claude): one decision, effective requirements, scoped allowances. Next: phase 3 Game Catalog screens. Notes: docs/plans/RESOURCE_ALLOCATION_PROGRESS.md.


Storefront s4 (cinematic homepage), 2026-12-01 (Claude): homepage layout, section manager, `js/homepage_motion.js`, network-first `sw.js`, nine `shot_*` slots and two test files built and passing. Pending: the Playwright browser check on the demo copy after commit. Details: WORKLOG and features/storefront-website.md.

Codex selected feature: game catalog and configuration synchronization in the isolated worktree, rebased on `4528c7e5`. No merge into working, release, testing push or deployment is authorized/performed. Details: [audit results](audits/game-catalog-2026-11-30.md).

Commercial Intelligence phase 1 (inventory), 2026-12-01 (Claude, branch working): docs/plans/COMMERCIAL_INTELLIGENCE_PROGRESS.md and two audit scripts in tools/. No behaviour change. Next: phase 2.

Commercial Intelligence phase 2 (profiles, CPU normalization), 2026-12-01 (Claude, branch working): bundled dataset `modules/billing/includes/data/game_resource_profiles.php`, `game_profiles.php`, CPU functions in `includes/resource_model.php`, tests GameProfilesTest.php and tests/resource_cpu_test.php. No agent change needed. Local commits only. Next: phase 3.

Commercial Intelligence phase 3 (capacity calculation, simplified planner), 2026-12-01 (Claude, branch working): includes/capacity_calc.php, Resource Planner capacity form, tools/export_public_resources.php, shared fixtures; website capacity calculator committed in gameserverengine.com. See docs/CAPACITY_CALCULATION.md. Next: phase 4 (costs, margins).

Commercial Intelligence phase 4 (costs, margins), 2026-12-01 (Claude, branch working): modules/billing/includes/cost_model.php, cost_store.php, cost_view.php, migration 0026, Remote Agents Costs form, Game Catalog financial settings, planner connected. Local commits only. Next: phase 5.

Storefront review follow-up, 2026-12-01 (Codex, branch working): configured region filter/order geography validation and concise custom-development copy implemented; existing manual billing cancellation/refund path retained because safe policy snapshot/automatic gateway lifecycle is not present. No production deployment. Next: browser/mobile/reduced-motion checks, isolated MySQL validation, and design or explicitly retain manual promise handling.

Storefront imagery: 27 bundled defaults populated by ChatGPT/Leroy; no changes to active commercial intelligence work. Real sanitized screenshots pending.

Storefront navigation (2026-12-01 09:07 UTC): source fix tested on working; production rollout and existing navigation settings review pending. No AI worker launched.

Game artwork (2026-12-04 10:26 UTC, working): 20 requested banners added, all 20 exact config mappings verified; 32 game-image checks passed. Source manifest updated. See [catalog feature](features/game-catalog-sync.md). No production deployment; live display and third-party redistribution rights remain unverified.

Agent-state review fixes (2026-12-05, working): dashboard widget state from agent, 10 s agent status cache, dsi starting state, notifications default. See [server state from agent](features/server-state-from-agent.md). Not pushed or deployed.

Selected feature (2026-12-06, Claude, branch `working`): [AI Assist Brain/Effort layout](features/assistant-local-investigator.md). Brain and Effort sit side by side, Effort offers Medium and High, yellow warning on Smartest and High. No db change, no version bump.

Selected feature (2026-12-06, Claude, branch `working`): [GameDig query tool](features/gamedig-query-tool.md). Bundled GameDig, PHP provider, CLI and type table; monitors not switched yet. No db change, no version bump.

Selected feature (2026-12-08, Codex, branch `working`): [native agent execution](features/native-agent-execution.md). Container execution backend removal in progress; no commit or deployment. Next action: finish validation and handoff.

Done (2026-12-08, Claude, branch `working`): Users list role dropdown + equal action buttons, Administration sidebar sorted A-Z (see CHANGELOG, docs/TODO.md). Not pushed or deployed.

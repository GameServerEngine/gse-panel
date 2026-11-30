# Resource allocation progress notes (shared between jobs)

## Phases 1 and 2 (2026-11-30, branch working)

### Map of every place that decides "can this game go on this agent" (Phase 1)
All of these now end in ONE decision, `placement_allocation_decide()` (pure, placement_estimate.php):
- `placement_store.php`: `placement_decision()` is the DB entry (offer enabled / host / install / location / OS / slots / tier, then the estimate path or the strict approved-profile path). `placement_evaluate()` is a thin wrapper returning `['reason']`. Callers: add_to_cart.php, configuration_quote.php (`storefront_quote`, `storefront_available_variant`), storefront_locations.php (`storefront_offer_is_orderable`), `placement_invoice` / `placement_reserve_invoices` (create_order, paypal/stripe checkout, capture_order, checkout_free, provision_body.php x2, stripe_billing, BillingLifecycleService).
- `placement_estimate.php`: decision logic, effective requirements, scoped limits, DB loaders (`placement_load_sample/limits/demand/held`), `placement_estimate()` (decide + hold insert).
- `storefront_locations.php`: `storefront_agent_unavailable_reason(s)` (locations bar in admin_catalog.php `cat_render_locations_bar`) now calls the same decision with a zero demand (machine-only view). `storefront_load_headroom()` now reads the `__global__` billing_config row (was "first row"). `storefront_build_location_groups` already makes a city available when at least one offer passes.
- `catalog_os.php` + `catalog_admin.php` (lines ~274, 510, 578): OS rule. `catalog_agent_os()` returns 'unknown' (not 'any') for empty/any/unrecognised; unknown never matches. NOTE: remote_servers.server_os is an enum linux/windows/any; a stored 'any' is now refused.
- `catalog_admin.php` `catalog_admin_headroom/save_headroom` and `status_history/chart.php`: now use the `__global__` row. `status_history/includes/chart_lib.php` only parses the row it is given.
- `placement_capacity.php agent_fits_requirements()` and `resource_model.php resource_decision()`: the strict approved-profile gate. Still used when a host is calibrated AND the game has an approved profile; it now receives the scoped limits. `agent_fits_requirements` is still only used by its test (candidate for removal in a later phase).
- `billing_service_requirements` (min cores/RAM/disk, edited on the Game Catalog page) is NOT used by placement. Fold into placement_requirements in phase 3.

### Built
- `placement_allocation_decide($sample,$demand,$held,$limits,$now)` returns: allowed, reason_codes, reasons, reason, failures[], totals, current, reserved, committed (zeros: phase 6), requested (ram, disk, staging, cpu), projected_pct, limits, limit_sources, requirement_source(s), sampled_at, confidence (fresh/stale/incomplete/none).
- Reason codes: host_no_data, host_stale_data, host_not_answering, ram_unknown, cpu_unknown, disk_unknown, ram_limit, cpu_limit, disk_limit, disk_physical, plus from placement_decision: disabled, os_unknown, os_mismatch, order_mismatch, slot_range, platform_mismatch, reservation_mismatch/unreadable/failed, approved_profile_refused, resource_data_unavailable.
- `placement_effective_demand($gameKey,$slots,$manualRow,$generalRow,$measured)`: family guess -> general fallback (unknown family, nonzero: 2048 MB + 32/slot, 1 CPU + 0.03/slot, 10 GB, 2.5 GB staging) -> manual fields (mode 'manual') -> measured (mode 'measured', hook `$measured` in `placement_load_demand`, phase 5 fills it). Staging default for a family is a quarter of the install (min 1 GB). Disk check = install + staging must fit physically; the allowance applies to used + reserved + install.
- `placement_resolve_limits($global,$game,$agent,$gameOnAgent)`: per resource, null = Inherit; disk capped at 100.
- Tables (install/gse_panel.sql + sql/migrations/0021_allocation_limits_requirements.sql): `placement_limits(remote_server_id, home_cfg_id, cpu_pct, ram_pct, disk_pct, updated_at)` where 0 means "all" (agent row = (agent,0), game row = (0,game), game-on-agent = (agent,game)); `placement_requirements(home_cfg_id, mode, ram_base_mb, ram_slot_mb, cpu_base, cpu_slot, disk_gb, staging_gb, updated_at)`, row 0 = general fallback.
- One freshness rule: `PLACEMENT_SAMPLE_FRESH_SECONDS` = 1800 (was 600 in placement, 1800 in storefront).
- Tests: PlacementEstimateTest (spec tests 1-8, 24, 25, 29, 30, 38, 39 pure logic), StorefrontLocationTest, CatalogOsTest; fixtures placement_mysql.inc got billing_config.game_key.

### Decisions / deviations
- Per-game allowance lives in `placement_limits` (0, game), NOT in billing_config: billing_config per-game rows already exist for pricing and their headroom columns are NOT NULL (default 70/70/85), so they cannot express Inherit without a risky data change. Global stays in billing_config `__global__` (existing values kept).
- Missing data now refuses (supersedes the 2026-11-29 "allow unless proven otherwise" for host data). Game3 (Windows, disk 0/0) is therefore refused with `disk_unknown` until the Windows agent reports disk.
- placement_hold only stores install disk (not staging), so staging is not counted against other reservations.

### Left / gotchas
- No UI yet (phase 3): no screen writes placement_limits / placement_requirements; no save function exists. Writers must validate 1..100 for percents; disk is capped in the resolver anyway.
- `committed` (existing customer commitments) is always zero until phase 6; the machine's own readings already include running servers.
- placement_alert, notifications, measured approval (phase 4/5) not started. `placement_refusal()` can append more codes to a decision.
- Real-MySQL tests (PlacementEstimateMysqlTest, PlacementConcurrencyTest) were updated for the new reason texts but NOT run (no MySQL; no live servers).
- tests/check_schema_drift.php already fails before this job (86 module tables not in the dump); not touched.

## Phase 3 (2026-11-30): Game Catalog allocation screens

- Files: includes/allocation_admin.php (form readers, save, preview via allocation_pairs with proposed changes, dashboard summary/filters), includes/allocation_view.php (alloc_render_dashboard, alloc_render_global_and_agents, alloc_render_game), tests/AllocationAdminTest.php. admin_catalog.php: actions save_global, save_allocation, reset_requirements, preview_allocation; old headroom form removed.
- List page = A dashboard + B global + C agents. Game edit page = D requirements + game allowance + E per-agent rules with current vs proposed (Preview re-renders server side, nothing saved).
- placement_estimate.php gained placement_load_limit_rows / placement_load_requirement_rows (loaders reused by the UI).
- Times in US Central (allocation_central_time). Min-size fields (billing_service_requirements) kept but labelled resource planner only.
- Left: MEASURED mode is a placeholder (phase 5); review status is derived (restricted = pending) until phase 4 stores accepted restrictions; notification links should target ?agent=ID#allocation on the game page.
- Run tests with php directly: php modules/billing/tests/AllocationAdminTest.php (phpunit is not used).

## Phase 4 (2026-11-30): proactive restrictions and notices

- Files: includes/allocation_alerts.php (classify, notices, allocation_alert_evaluate/process_pairs, allocation_recheck (catches errors, returns null), allocation_alert_accept, allocation_paid_order_failed, allocation_add_review_state), migration 0022 + install dump (placement_alerts and history), tests/AllocationAlertTest.php (run directly with php; extension_loaded guard).
- Hooks: poller.php sh_check_restrictions after each stored report; admin_catalog.php re-checks after saves; provision_body.php calls allocation_paid_order_failed at both failure spots.
- Left: no re-check on reservation create/release/expiry or provision/remove (next poll catches them); no max-supportable-slots check, only minimum order size.

## Agent reporting fixes (2026-11-30, spec section 17; repos gse-agent-windows and gse-agent-linux)

- Windows disk 0/0: `status_sample` now runs `df -kP <game folder>` and parses it with `status_parse_df` (old code matched a line starting with the drive letter, which Cygwin does not always print).
- Wrong process measured: `status_running_homes` also adds every process whose program file is inside the home folder (plus its children), via `status_pids_under_dir`. Windows process snapshot got a 7th field (ExecutablePath, returned as 6th value `%path`); Linux uses `status_read_proc_exe` (/proc/<pid>/exe). Only added while the server state has a pid.
- Game key: `usage.<id>` JSON now has `home_id` and `game_key` (`status_game_key` reads the startups/ file; Linux container homes fall back to the `game_key` control file). Non-game `container_usage.<n>` lines unchanged. The panel poller does not read these new keys yet.
- Tests: windows `tests/status_telemetry_windows_test.pl` (extended), linux `tests/status_game_process_test.pl`. GameManager.pm untouched, still identical.
- Gotchas: untested on a real Windows host; a game whose exe lives outside its home (shared payload dir) is still found only through the state pid/port. A non-game program run from inside the home folder would be counted.

## Phase 5 (2026-11-30): measured requirements (panel side)

- Files: modules/billing/includes/allocation_measured.php (pure: measured_summarize/merge/review/recommend/needs_review; DB: measured_roll_up_hour, measured_review_game, measured_save_build, measured_approve), migration 0023 + dump, tests/AllocationMeasuredTest.php (run directly with php, no DB).
- Data: game_sample had no player count and raw rows live only raw_hours (6 h), and resource_json is never written by the poller (so resource_profiles() in includes/resource_model.php gets no input and was NOT reused). Added game_sample.players (poller reads status_cache via gu_players_by_home + resource_players). gu_rollup_hours_pending calls measured_roll_up_hour for each finished hour: one row per game + build + platform + day in game_measurement_day (counts, max players, peak, P95, install size; merged P95 = larger of the parts), kept 90 days.
- Build: nothing reports a game build, so the admin types "Installed game build" on the game page (placement_measured.current_build). Samples are filed under the build set at that time ('' = unknown, never reliable). A different current_build than approved_build flags the profile "needs review"; the approved numbers stay in use until re-approved.
- Reliable = build set, OS known (remote_servers.server_os linux/windows), 30+ samples with players, 1+ instance, newest sample under 7 days, not mostly unknown. Recommendation keeps per-slot numbers as they are now and sets base = P95 at the busiest tested occupancy minus slot x players; disk = measured install size.
- Approve: cat_save_measured (admin_catalog.php) re-reviews on the server, stores placement_measured numbers, sets placement_requirements.mode = measured (manual numbers kept); cat_handle_post then calls allocation_recheck. Demand loaders: placement_load_measured_row (orders), allocation_all_measured_rows (dashboard/preview).
- Left / gotchas: measurements from windows and linux are merged (larger wins), the approval applies to every agent; storage per OS is not separated. Nothing fills billing_service_requirements. Real MySQL paths (roll-up SQL, approve SQL, migration, dump block) are untested: no MySQL here. Data only starts to collect after a build is set and the poller has the migration.


## Phase 6 (2026-11-30): customer commitments and host choice

- Method documented in docs/plans/RESOURCE_ALLOCATION_ACCOUNTING.md. Code in placement_estimate.php: `placement_customer_commitments` (pure), `placement_load_commitments` (SQL: server_homes + game_mods slots + newest game_sample), decision gets optional 6th arg `$committed` and returns `committed` and `pressure`.
- `placement_hold_finish` (placement_store.php) is called at the end of every provisioning loop pass and in its catch (provision_body.php): holds made with PHP_INT_MAX now end one report window later. Before this they never expired.
- Host choice: `storefront_place_offer($offers, $pressure)` (lowest pressure, then lowest offer id); `storefront_quote` passes pressure from `placement_decision`.
- Test: tests/AllocationCommitmentsTest.php (php directly, no DB).
- Left / gotchas: SQL in placement_load_commitments is untested on MySQL. A stopped server is "no RUNNING sample in 30 min", so a host that reports homes late looks stopped (cautious). add_to_cart posts a fixed offer id; if that machine fills before checkout the customer is refused and the next page load picks another (no silent switch because prices can differ per offer). Only billing-enabled, unsuspended homes count as customer servers.

## Phase 7 (2026-11-30): final check and documentation

All billing, status_history, notifications and assistant tests run once: all pass (PlacementConcurrencyTest and PlacementEstimateMysqlTest skip: no MySQL). Docs: docs/RESOURCE_ALLOCATION.md.

### Acceptance tests -> proof
1-8 PlacementEstimateTest (T1..T8); 9-12 AllocationAlertTest; 13-15 AllocationAdminTest (lower requirement passes; game-on-agent preview; "previewing changes nothing saved"); 16 AllocationAdminTest preview plus admin_catalog calls allocation_recheck after save (recheck covered by AllocationAlertTest; the save handler itself not run); 17-23 AllocationAlertTest; 24,25 PlacementEstimateTest; 26 AllocationMeasuredTest (prints only OK); 27 AllocationCommitmentsTest; 28 AllocationCommitmentsTest (logic) + PlacementFlowTest (SQLite); the real lock test PlacementConcurrencyTest SKIPPED, so UNTESTED on MySQL; 29,30,39 PlacementEstimateTest, CatalogOsTest; 31 AllocationCommitmentsTest + StorefrontLocationTest (one decision function, by code); 32-35,37 AllocationAlertTest; 36 UNTESTED (migrations are additive, existing __global__ row kept; no MySQL); 38 PlacementEstimateTest + AllocationAdminTest; 40 by code check: the only writer of billing_config headroom is the Game Catalog (allocation_admin.php -> catalog_admin_save_headroom); old form removed, min-size fields labelled planner only.

### Report
- Changes: phases 1-6 above and CHANGELOG Unreleased. Files: placement_estimate.php, placement_store.php, storefront_locations.php, catalog_os.php, catalog_admin.php, allocation_admin.php, allocation_view.php, allocation_alerts.php, allocation_measured.php, poller.php, admin_catalog.php, provision_body.php; agents (windows, linux) status telemetry; docs.
- Database: new tables placement_limits, placement_requirements (0021), placement_alerts + history (0022), game_measurement_day, placement_measured, game_sample.players (0023). Existing billing_config rows unchanged.
- Remaining issues: "Remaining limitations" in docs/RESOURCE_ALLOCATION.md. check_schema_drift was already failing before this work.
- Agent dependencies: Windows disk fix needed for game3 (else disk_unknown refuses it); home_id/game_key from both agents not yet read by the panel.
- Deviations: per-game allowance in placement_limits not billing_config; missing host data now refuses (supersedes the 2026-11-29 rule); measured approval applies to all agents; build typed by hand.
- Deployment readiness: code complete, unit tests pass; NOT ready to deploy until migrations 0021-0023, roll-up/approve/commitment SQL and the concurrency test run on a disposable MySQL, and the Windows agent is updated and tried on game3.

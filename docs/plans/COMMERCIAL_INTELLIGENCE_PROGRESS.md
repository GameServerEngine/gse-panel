# Commercial Intelligence progress notes (shared between jobs)

Spec: docs/plans/COMMERCIAL_INTELLIGENCE_SPEC.md. Builds on docs/RESOURCE_ALLOCATION.md and docs/plans/RESOURCE_ALLOCATION_PROGRESS.md (do not rebuild those).

## Phase 1: inventory (2026-12-01, branch working). No application behaviour changed.

Scripts (offline, deterministic, no DB, no network): `php tools/audit_game_identity.php` and `php tools/audit_resource_coverage.php`, both with an optional first argument = website assets folder (default `../gameserverengine.com/website/assets`). Shared helpers: `tools/audit_resource_lib.php`.

### 1. Where game resource data lives today

| # | Source | What it holds | Status |
|---|---|---|---|
| 1 | `modules/billing/includes/placement_estimate.php` `placement_guess_families()` + `placement_game_family()` + `placement_general_fallback()` + `placement_effective_demand()` | 17 family guesses (RAM base/per slot, disk, CPU base/per slot) chosen by regex on the game key; unknown family -> general fallback (2048 MB + 32/slot, 1 CPU + 0.03/slot, 10 GB, 2.5 GB staging) | **Canonical for placement today** (what orders are accepted against) |
| 2 | Tables `placement_requirements` (per game, mode, manual numbers; row home_cfg_id 0 = general fallback), `placement_measured` (approved measured numbers), `game_measurement_day`, `game_sample` | Administrator overrides and approved measurements. Edited in Game Catalog game page (allocation_admin.php / allocation_view.php / allocation_measured.php) | **Canonical for overrides and measured**; not readable offline, so the audits do not include them |
| 3 | Website `website/assets/game-requirements-data.js` (`GSE_HW_ROWS`, 233 rows: cpu level 1-3, ramBase, ramPlayer, disk level, diskGB, typical slots, note) | Hand-written bundled game-specific estimate, one row per game key | **Duplicate and conflicting** with 1 (different numbers, different data shape, no link) |
| 4 | `modules/administration/resource_calc.php` `resource_profiles()` | 9 games + generic: kbps, install GB, mods GB, players. Used only by Resource Planner bandwidth/storage calculators | Third copy; only 9 games, disk numbers differ from 1 and 3 |
| 5 | `includes/resource_model.php` (`resource_profiles(iterable,$now)`, `resource_decision`, `resource_normalize`, `resource_disk_need`) + `tools/resource_profile.php` (stdin JSONL game_sample rows) | Schema 2 measured-profile builder + strict calibrated gate. Needs `game_sample.resource_json`, which the poller never writes, so it receives no data | Dormant. Used by `placement_capacity.php` (`agent_fits_requirements`) and `status_history/poller.php` line 247 |
| 6 | `billing_service_requirements` (min cores/RAM/disk per game) | Editable on game page, labelled "resource planner only" | Not used by placement; fold into 2 in phase 2 |
| 7 | Website `hardware-results.json` (benchmark profiles l1..l5 with tick_hz, typical/max players, per-run scenarios) and `hardware-cpu-data.js` (`GSE_CPUS`: name, cores, threads, PassMark single-thread) | Generic workload tiers and CPU ratings for the public "build a server" estimate | Separate public dataset; no link to 1-3. `hardware-results.json` is exported from verified benchmark runs |
| 8 | `docs/benchmarks/game4-2026-11-29.json`, `tools/host_benchmark.sh`, `placement_host.calibration_json`, `placement_profile.profile_json` | Host benchmark/calibration evidence and per-offer release profile | Evidence, feeds the calibrated gate only |

Name collision (real bug, not fixed in phase 1): `resource_profiles()` and `resource_number()` are declared in BOTH `includes/resource_model.php` and `modules/administration/resource_calc.php` with different signatures and no `function_exists` guard. Loading both in one request is a fatal redeclare. Today they are not loaded together (poller / billing vs administration module). Fix in phase 2 by renaming (the calc one is the Resource Planner's own).

Precedence in code today: manual (placement_requirements) > measured (approved) > family guess > general fallback. The spec adds "researched game-specific" and "bundled game-specific estimate" between measured and family; the website rows (3) are the only game-specific bundled data and the panel does not read them.

### Audit results (run 2026-12-01)

`audit_resource_coverage`: 236 game XMLs (239 files in server_configs; 3 non-XML), 0 broken XML.
- Every game has an effective profile (the panel always falls back), but only 91 get a family guess; 145 use the general fallback.
- 233 have a website row; all 233 website keys exist as XMLs (0 orphans). 91 have both a family and a website row. 9 have a calc profile.
- No game-specific source at all (panel fallback only): `testing_app`, `vbox`, `windev_proof_listener` (test/utility entries, fine).
- Family counts: source 17, quake3 15, survival 10, cod 9, goldsrc 9, light_misc 8, minecraft 5, ark 3, dayz 3, voice 3, arma2 2, csgo 2, one each garrysmod, cs2, arma3, rust, modpack.
- Measured/approved rows cannot be counted offline. Panel and website numbers for the same game differ (e.g. citadelfwf below, arkascended: panel family ark 8 GB base, website 12 GB).

`audit_game_identity` (see script output for full lists, A-D):
- **citadelfwf "Citadel: Forged with Fire"** (steam 489650, Unreal Engine survival game): website row says "Citadel / FWF (Source mod)", category Source Engine, 256 MB + 8/player, 4 GB. The panel puts it in `light_misc` (1024 MB, 4 GB) by an explicit prefix `citadelfwf` in the regex. Both are wrong in identity: it is neither a Source mod nor a light game. Needs researched profile.
- **harsh "Operation Harsh Doorstop"** (steam 950900, Unreal Engine 4 shooter, Win64 exe): website row "Harsh (mod)", Classic FPS, 128 MB + 8/player, 2 GB (the legacy-mod profile). Panel: no family, so the general fallback (2 GB). Website data is clearly the wrong game; panel is safe but generic.
- Prefix matches that give a wrong family (check A, 39 hits). Real mistakes: `ets2` (Euro Truck Simulator 2) -> quake3 via prefix `et`; `mcvietnam` (Military Conflict: Vietnam) -> minecraft via `mc`; `bfvietnam` -> light_misc via `bfv`; `codenamecure` -> cod via `cod`; `ets2`/`etlegacy` share `et`. Probably wrong but plausible: `insurgencysandstorm` -> source (UE4 game, much heavier), `tf2classified`, `dayz_arma2co`/`dayz_epoch_mod` -> dayz (standalone profile) though they are Arma 2 mods (the arma2 rule lists `dayzmod`/`dayzepoch`, which do not match the real keys `dayz_arma2co`/`dayz_epoch_mod`, so the key prefix `dayz` wins), `valheim_mods`, `minecraft_bedrock`, `papermc`/`spigotmc` (fine), `csgo128`.
- Website name vs XML name (check B, 14 hits): citadelfwf, harsh (above), `insurgencymic`, `ootow` ("Out of the Ordinary / War mod" vs "Outlaws of the Old West"), `ror` ("Rise of the Reds / RTS mod" vs "Rigs of Rods"), `gearbox` (Half-Life Opposing Force), `ivmp`, `sanandreasmp`, `halo_ce`, `feedthebeast`, `valheim_mods` ("modded"), `empyriongs`, `quake3`, `sinusbot`. The `ootow`, `ror`, `harsh` and `citadelfwf` rows describe a different game than the XML.
- Duplicate XMLs for one game (check C): `left4dead`/`left_4_dead`, `left4dead2`/`left_4_dead2`, `nexuiz`/`nexuiz_32`/`nexuiz_64`, `dayz_epoch_mod`/`epochmod`, `valheim`/`valheim_mods`, `unreal_tournament`/`ut4`. Each key gets its own profile row today; decide whether one canonical identity is shared (phase 2).
- Fix direction: replace key-prefix regexes with an explicit exact-key identity table (game key -> family, source, confidence), keep regex only as a labelled last-resort guess.

### 2. Existing telemetry and gaps (spec sections 8 and 9)

Existing:
- `agent_resource_snapshots` (one row per agent: cpu/ram/disk percent, load, `raw_payload`, collected_at, status). Written by `billing/includes/status_collect.php`; used by placement (`placement_load_sample`).
- `status_history` module (`poller.php`, `includes/status_history_lib.php`): `status_sample` -> `status_hour` -> `status_day` per machine (cpu/ram/disk percent, net rates, load, uptime, mem/disk bytes, `top_procs`). Rollup functions `sh_rollup_samples/hours`.
- Per game: `game_sample` rows from agent `usage.<home_id>` JSON (`includes/game_usage_lib.php`: home_id, label, game_key, process, state, players, cpu_pct, cpu_cores, ram_b, disk_b, main_thread_cores, cpu_gru, main_thread_gru), rolled to game hour/day buckets (avg and max cpu, ram, disk). Container lines `container_usage.<n>` are parsed separately (`gu_parse_container`). Agents send `home_id` and `game_key` since the 2026-11-30 agent fixes, but `gu_build_rows` still takes the game key from the panel's own server list (home id -> game_key); the agent-reported key is not used yet.
- `game_measurement_day` + `placement_measured` (allocation_measured.php): hourly roll-up with players, review, approve, admin-typed build.
- `agent_hardware_inventory` (includes/agent_inventory.php, protocol docs/agent-hardware-inventory-protocol.md): read-only CPU/RAM/disk inventory, fingerprint, refresh-if-due state. No benchmark in it.
- Benchmarks: `tools/host_benchmark.sh`, `placement_host.calibration_json` (owner-approved runs; "bootstrap" purpose), `docs/benchmarks/`, `hardware-results.json` on the website.

Gaps against section 8 (measured intelligence):
- No game build/version reported; build is typed by hand (`placement_measured.current_build`).
- No population classification (idle / low / typical / busy / startup / update / save); only a players count and 30-sample rule.
- No disk read/write or per-game network usage; only disk size.
- No sidecar/bot aggregation: bots and sidecars appear as their own homes or processes; double counting not prevented (native vs container is handled by separate line types only).
- Percentiles: roll-ups keep avg and max only; spec wants percentiles for reservations.
- Windows telemetry untested on a real host; measurements from Linux and Windows are merged (larger wins), storage per OS not separated.
- `game_sample.resource_json` never written (dormant schema 2 model, source 5 above).

Gaps against section 9 (CPU normalization):
- Measured game CPU is stored as raw cores and a `cpu_gru` value, but no normalized unit is tied to a host benchmark identity in the sample rows. `cpu_gru` / `main_thread_gru` exist in game_sample (see docs/hardware-neutral-game-usage.md); host benchmark is held only in `placement_host.calibration_json` and website `GSE_CPUS`.
- No single-thread rating stored per agent in a queryable column; no virtualization type / contention fields in a table; missing benchmark does lower trust in the strict gate but not in the planner or website.

### 3. Existing pricing, catalog and reuse points

- `modules/billing/includes/catalog_pricing.php`: pure `catalog_calculate_price($offer,$period,$qty,$params,$tiers)` with modes `per_slot` (per_slot_price_*), `tiers` (small/medium/large/full from `billing_service_tiers`; `catalog_default_tier_slots` = 25/50/75/100%) and `base_plus_extra` (base_slots, base_price_*, extra_price_per_slot_*). Periods daily/monthly/year via `catalog_valid_periods`/`catalog_period_price_column`. Prices live on `billing_services` (one row per game x agent offer: home_cfg_id, mod_cfg_id, remote_server_id, slot_min/max, pricing_mode, price_daily/monthly/year, per_slot_price_monthly, base_slots, base_price_monthly, extra_price_per_slot_monthly, enabled, out_of_stock). Single-price defaults: `catalog_period_prices` in catalog_games.php. Order discounts: `billing_config.discount_3m/6m/12m_pct`. `billing_config` also: per-game rows (game_key, enabled, rate_type, price_per_player), headroom_cpu/ram/disk_pct, payment keys. **No machine cost, margin or pricing group storage exists** (phase 4/5 add it; next migration 0026).
- `modules/billing/includes/competitor_prices.php`: reads gameservercheck.com (network; do not call), `competitor_summary()` returns rows, lowest PC per-slot price in USD (EUR x 1.08) and `suggested`. **`competitor_suggest_price()` (line ~128) implements the "10% below the cheapest competitor" rule** (`lowest * 0.9`, rounded to $0.05, never equal). Phase 5 must remove this rule: competitor data becomes comparison only. Only caller: `admin_catalog.php` line ~1065 (`cat_render_price_search`, game edit page price search). Test file(s) for it under modules/billing/tests must be updated with the change.
- Game Catalog page: `modules/billing/admin_catalog.php` (1155 lines; handlers `cat_handle_post`, `cat_save_game`, `cat_save_grid`, `cat_save_global`, `cat_save_allocation`, `cat_save_measured`, `cat_accept_restriction`; renderers `cat_render_list` (import, locations bar, grid of games x agents/locations, allocation dashboard A/B/C), `cat_render_edit` (details, price fields, tiers, requirement fields, agent table, allocation D/E, measured, `cat_render_price_search`)). Data/logic in `includes/catalog_admin.php` (`catalog_admin_game_list`, `_offers`, `_tiers`, `_save_game`, `_publish_offer`, `_apply_grid`, `_import_*`, headroom), `catalog_games.php` (pure helpers, settings reading, grouping), `catalog_storefront.php`, `services_catalog.php`.
- Game-agent associations: `billing_services` rows (one per game x agent) plus `billing_service_agents`; grid and location picker in admin_catalog.php (`cat_render_location_picker`, `catalog_admin_grid_data/apply_grid`); `catalog_new_agent_ids`, `catalog_saved_agent_ids`.
- OS compatibility: `catalog_os.php` (`catalog_game_os_list` reads the XML `<os>` tags, `catalog_agent_os` (unknown for anything but linux/windows), `catalog_os_matches`, `catalog_offer_os_reason`, `catalog_os_missing_reason`); mismatch list `cat_render_os_mismatches`. Reuse for phase 5 "OS cleanup".
- Notifications: `allocation_alerts.php` (`allocation_send_notice` -> `notification` + `notification_recipients` tables, ntfy push via `modules/notifications/ntfy_helpers.php`), history table `placement_alert_history` via `allocation_alert_history`. Reuse for financial warnings (phase 6); do not add another notification system.
- History/audit: `placement_alert_history`, status_history buckets, `diag_audit`. There is no price-change history; phase 5 needs one small table for Assign Prices undo/audit.
- Placement decision: `placement_decision()` / `placement_allocation_decide()` (see RESOURCE_ALLOCATION_PROGRESS.md). Phase 6 plugs improved requirements into `placement_effective_demand()`, not a second engine.

### 4. Resource planner and website calculators

- Panel `modules/administration/resource_planner.php` (+ `resource_calc.php`, `resource_planner.css`): measured usage table (7 days), Bandwidth Calculator and Storage Calculator on the 9-game profile set (source 4). Read-only GET forms. No RAM/CPU capacity, no cost, no margin, no per-agent comparison, no purchase analysis (spec 26 wants all of these).
- Website `game-requirements.html` + `game-requirements-calc.js` (`hardwareFor`: sums RAM from ramBase + ramPlayer x players, cores from cpu level, disk, upload kbps, picks next RAM size) + `game-requirements-chart.js`; data = source 3.
- Website `hardware-capacity.html` + `hardware-capacity.js` (38 KB: reads `hardware-results.json`, per-run scenarios, `maxServers`, `costAt`, build-a-server estimate using `GSE_CPUS`). Advanced benchmark tool, to be retained.
- No shared calculation code or fixtures between panel PHP and website JS; no cost/price/margin on either site yet. The two website data files have no generator: edited by hand.

### 5. Duplication and gaps (summary)

1. Three resource datasets (family guesses in PHP, website rows in JS, calc profiles) with no common source; website is the only game-specific one and the panel ignores it.
2. Identity matching by key prefix produces wrong profiles (ets2, mcvietnam, bfvietnam, codenamecure, citadelfwf, harsh).
3. `resource_profiles`/`resource_number` function-name collision; dormant `resource_model.php` model never fed.
4. `billing_service_requirements` unused by placement.
5. No machine costs, margins, pricing groups, price audit trail; 10%-below-cheapest rule still in `competitor_suggest_price`.
6. No confidence / source / date / sample count / approval fields on estimated profiles (only measured ones have review).
7. Telemetry gaps in section 2; CPU not normalised across hosts.
8. Resource Planner has no capacity or financial view; website calculators lack cost, price and margin.
9. Duplicate game XMLs (left4dead, nexuiz, epoch, valheim_mods) each carry their own profile.
10. Pre-existing: `tests/check_schema_drift.php` fails (86 module tables not in the dump); unrelated.

### 6. Phase plan (files each phase will touch). Next free migration: **0026** (0021-0025 used; migrations in sql/migrations, tables also added to install/gse_panel.sql, generated by tools/build_gse_panel_schema.php; no gse_/gsp_/ogp_ prefixes).

- **Phase 2** (profiles, measurements, CPU normalization, approval rules): new `includes/game_profiles.php` (pure: exact-key identity table, precedence, confidence) + a canonical bundled dataset file (e.g. `includes/data/game_resource_profiles.php`, one row per game key with source/date/confidence); edit `placement_estimate.php` (`placement_game_family`, `placement_effective_demand` read the dataset), rename the colliding functions in `resource_calc.php`, `allocation_measured.php`, `game_usage_lib.php` / agent files only if telemetry fields are added (population class, percentiles). Migration 0026: profile evidence columns/table (source, confidence, researched_at, approved_by) and per-host benchmark columns if needed. Tests: `modules/billing/tests/` pure fixtures; extend `tools/audit_*` to fail on remaining mismatches.
- **Phase 3** (shared capacity calc, simplified calculators): new pure `includes/capacity_calc.php` (+ shared JSON fixtures `tests/fixtures/capacity_cases.json`); `resource_planner.php`/`resource_calc.php`/`resource_planner.css`; a generator script `tools/export_public_resources.php` writing website `game-requirements-data.js` from the canonical dataset (public fields only); website `game-requirements-calc.js`, `hardware-capacity.js`, html.
- **Phase 4** (costs, margins): migration 0026/0027 tables for machine costs (per agent) and settings (default margin 67%); new `modules/billing/includes/cost_model.php` (pure); Remote Agents edit page for cost fields (agents stay authoritative); settings in `billing_config` or a new settings table. Private data stays out of storefront/website export.
- **Phase 5** (pricing groups, Assign Prices): `catalog_pricing.php` (unchanged formulas; add group defaults), new `price_groups.php`, `admin_catalog.php`/`catalog_admin.php` (Assign Prices review with checkboxes, bulk agent association via `catalog_admin_apply_grid`, OS cleanup via `catalog_os.php`), `competitor_prices.php` (remove `competitor_suggest_price` 10% rule; competitor data shown as comparison), price history table migration.
- **Phase 6** (placement + financial warnings): `placement_estimate.php`, `placement_store.php`, `allocation_alerts.php` (add financial warning kinds on the existing notice path).
- **Phase 7** (market intelligence, difficulty): new includes + Game Catalog per-game analysis section; research input only (the xlsx is not production data).
- **Phase 8**: docs, CHANGELOG, tests, release notes (no VERSION change without owner).

### 7. Identity-mapping findings (to act on in phase 2)

See audit output above. Required ones: citadelfwf (website: Source mod, panel: light_misc; actually a UE survival game) and harsh (website: legacy Classic FPS mod; panel: general fallback; actually a UE4 shooter, Win64 only in the XML). Also wrong prefix matches (ets2, mcvietnam, bfvietnam, codenamecure, insurgencysandstorm, dayz mods) and website rows describing a different game (ootow, ror). Never inherit by similar name; map by exact game key with a recorded source.

### Tests run in phase 1
Both audit scripts run clean (exit 0) and produce the same output twice. No application code changed, so no application tests were needed.

## Phase 2: profiles, CPU normalization, measurements (2026-12-01, branch working, local commits)

Built:
- `modules/billing/includes/data/game_resource_profiles.php`: THE versioned dataset (`version` 1). `families` (17 old + `ue_shooter`; fields ram_base_mb, ram_slot_mb, disk_gb, cpu_base, cpu_slot, main_thread, difficulty, optional disk_bytes), `general` fallback, `default_evidence`, `games` = one row per game XML key (236, exact key). Row: family (or `general`), optional number overrides, note, identity, evidence (class estimated/researched/measured/approved, source, date, confidence, samples, approval).
- `modules/billing/includes/game_profiles.php`: `game_profiles_dataset()` (arg only for tests), `game_profile_find()` (exact key, platform suffix stripped only if the full key is not listed), `game_profile_family_name()`, `game_profile_evidence()`.
- `placement_estimate.php` edited in place: old regex `placement_game_family` removed; `placement_game_family` (null = general), `placement_guess_families` (now the dataset families, assoc), `placement_general_fallback`, `placement_requirement_fields`, `placement_family_requirement`, NEW `placement_base_requirement()` (family/general + game row layer), `placement_effective_demand()` now also returns `level` (manual, measured, researched, bundled, family, general) and `evidence`. Sources strings new: `bundled:<key>`, `researched:<key>` (old `guess:<family>`, `general`, `manual`, `measured`, `mixed` unchanged). `allocation_view.php` and `allocation_measured.php` use `placement_base_requirement`.
- CPU (section 9) in `includes/resource_model.php`: reference core = 600 sysbench events/s (one thread); `resource_cpu_host_rating($benchmarkJson, $steal)` (reads tools/host_benchmark.sh JSON: single, all-thread, threads, virtualization; contention assumed 0 bare metal, 0.15 VM, 0.25 container unless steal measured), `resource_cpu_estimate()` (main-thread vs parallel split using dataset `main_thread`, contention, tick factor), `resource_cpu_servers_that_fit()` (0 when no benchmark), `resource_cpu_measured_to_reference()`.
- `gu_population_state()` in `modules/status_history/includes/game_usage_lib.php` (idle/low/typical/busy/startup/stopped/unknown).
- Renamed `resource_profiles`/`resource_number` in `modules/administration/resource_calc.php` to `planner_profiles`/`planner_number` (fixes the redeclare clash).
- `tools/audit_resource_lib.php` now reads the dataset (exact); audit A section is empty, D shows citadelfwf=survival, harsh=ue_shooter.

Decisions:
- Website rows (`game-requirements-data.js`) were NOT imported: they conflict with the panel numbers and could lower requirements (oversell risk), and the website repo is a separate project. Phase 3 should generate the website file FROM the dataset.
- No numbers were researched (no network). citadelfwf (survival family) and harsh/insurgencysandstorm (ue_shooter) are identity-corrected but labelled estimated, confidence low. Nothing is marked researched yet.
- No migration 0026: nothing needed a table yet. A per-agent benchmark rating table is still open (phase 3/4 needs it; the functions take the benchmark JSON). Next free migration stays 0026.
- Agents: no change. Both Linux (`status_home_lines`) and Windows (`agent_core.pl` ~3597) already send home_id, game_key, backend and build in `usage.<id>`. Slots, sidecar-to-home relation and update/save labels need a design (left). The panel still takes the game key from its own server list (`gu_build_rows`), not the agent's.
- Approved overrides are untouched: the dataset is read-only code; manual and measured modes still win per field.

Tests (all pass): `modules/billing/tests/GameProfilesTest.php` (every XML has a row, no orphans, exact identity cases, precedence manual > measured > researched > bundled > family > general), `PlacementEstimateTest.php`, `tests/resource_cpu_test.php`, `tests/resource_model_test.php`, `tests/game_usage_test.php`, both audit scripts run. Pre-existing failure: `modules/administration/tests/resource_calc_test.php` "page: both calculators..." (fails before my change too).

Left / blockers: researched numbers; per-agent benchmark storage; population labels not stored (game_sample has no slots column); agent slot/sidecar telemetry; the 6 duplicate-XML pairs still each have their own row (same family).
Next: phase 3 (shared capacity calc using `placement_effective_demand` + `resource_cpu_*`; website export from the dataset).

### Left / next (phase 1 note)
- Phase 2: build the exact-key identity table and dataset first (fixes the cases above), then evidence fields. Before editing the website data repo, check its git status (it is a separate concurrent project).

## Phase 3: shared capacity calculation and simplified calculators (2026-12-01, branch working, local commits in both repos)

Built (panel):
- `includes/capacity_calc.php` (pure, no DB): `capacity_settings`, `capacity_requirement`, `capacity_cpu_rating`, `capacity_compatibility`, `capacity_resource_counts`, `capacity_pick_limit`, `capacity_state`, `capacity_money`, `capacity_theoretical` (THEORETICAL), `capacity_mixed`, `capacity_current_additional` (CURRENT ADDITIONAL: loops `placement_allocation_decide`, no second engine), `capacity_profile_from_demand` (administrator/measured numbers from `placement_effective_demand`), `capacity_machine_from_agent` (inventory > status sample; benchmark optional). CPU reuses `resource_cpu_estimate` / `resource_cpu_servers_that_fit`. Rules and tolerance: `docs/CAPACITY_CALCULATION.md`.
- `modules/administration/resource_planner_capacity.php` (+ `resource_planner.php` now calls `planner_capacity_section`; old measured/bandwidth/storage tools moved under the collapsed Advanced block): basic form (spec 11 BASIC OUTPUT), Advanced: one game across agents, all games on one machine, mixed-game planning. Hooks for phase 4/5: `planner_cap_agent_cost($agentId)` (returns null -> "cost not configured") and `planner_cap_agent_benchmark($agentId)` (null). Panel headroom = `storefront_load_headroom` (the placement allowances).
- `tools/export_public_resources.php [out] [--check]`: deterministic generator of the website dataset from the dataset + game XMLs (public fields only).
- Shared fixtures `tests/fixtures/capacity_cases.json` (22 cases, expected values generated from PHP then hand-checked: limiting resource, partial, insufficient, incompatible, money, tick factor, custom headroom).
- Website (gameserverengine.com, commit 4b7edc3): `capacity-calculator.html`, `assets/capacity-calc.js` (same rules in JS), `capacity-calculator.js` (UI), `capacity-data.js` (GENERATED, 236 games), subnav link on the hardware pages, `scripts/capacity-calc-test.mjs` (`npm run test:capacity`), `scripts/fixtures/capacity_cases.json` (copy; test fails if it differs from the panel's). Existing game-requirements and hardware-capacity tools are untouched. The website has no CHANGELOG.md; a TODO row was added instead.

Decisions:
- Usable = total x headroom% - OS overhead (once). Staging disk reserved once. Missing RAM/CPU/disk -> partial (upper bound), none -> insufficient; disk I/O, network and ports count only when both sides have a number. Dataset has no network, I/O or port numbers yet: defaults 60 kbit/s per player and 2 ports; I/O not counted.
- CPU speed of a typed machine is a ratio (1.0 = Xeon E-2236 core = 600 sysbench events/s); website CPU picker uses PassMark/2650. Without a benchmark an agent's CPU is unknown -> every agent shows `partial` until per-agent benchmarks are stored.
- PHP and JS agree exactly on all 22 fixtures (tolerance documented: instances 0, money 0.01, percent 0.1).
- Website basic calculator is generic only; mixed-game/compare views are panel-only (Advanced). The older game-requirements calculator stays for multi-game sizing.
- Fixed the pre-existing failing `modules/administration/tests/resource_calc_test.php` (its fake DB lacked methods).

Tests (all pass): `php tests/capacity_calc_test.php` (fixtures + rules + mixed + placement engine + machine mapping), `php tests/capacity_planner_test.php`, `php modules/administration/tests/resource_calc_test.php`, `php tools/export_public_resources.php --check`, website `node scripts/capacity-calc-test.mjs` and `npm run validate`. The full planner page with a real database and agents was NOT run (no MySQL): `planner_cap_*` loaders are lint-checked only.

Left / blockers: per-agent benchmark storage (needs a table, migration 0026 still free); real agent page run on a live panel; website visual check in a browser not done; dataset has no I/O, network or port numbers; "current additional" ignores pending order holds (passes empty held) and is only shown on the basic form and across-agents table.
Next: phase 4 (costs): fill `planner_cap_agent_cost`, then pricing phases use `capacity_money`.

## Phase 4: costs, margins, financial settings (2026-12-01, branch working, local commits)

Built:
- `modules/billing/includes/cost_model.php` (pure, `cost_model_*`): defaults (margin 67, occupancy 75, USD), `cost_model_resolve`/`resolve_all`/`effective_values` (layers most specific first: game-agent, game, pricing group, global, then built-in default; returns value + source text), `cost_model_agent_total` (null unless machine or hardware cost known), `cost_model_cost_per_instance`, `cost_model_price` (rejects denominator <= 0, rounded to 9 places so 70+30 is rejected), markup/margin converters, `cost_model_margins` (infrastructure-only vs with fees and extras), `cost_model_summary`.
- `modules/billing/includes/cost_store.php` (DB + form parsing; administrators only): `agent_costs` table (one row per agent, NULL = unknown), `billing_config.fin_*` columns (`__global__` row = defaults, a game's own row = overrides, NULL inherits), `cost_store_layers($db,$prefix,$gameKey,$extraLayers)`. `cost_view.php`: global and per-game form (Game Catalog list and game page, actions save_financial_global/game in `admin_catalog.php`) showing saved value, effective value and source; agent Costs form with total on `modules/server/edit_server.php`.
- Migration `sql/migrations/0026_commercial_costs.sql`, `install/gse_panel.sql` (agent_costs table, fin_* columns), `modules/billing/module.php` db_version 22 (idempotent create + `billing_add_column_if_missing`).
- `includes/capacity_calc.php`: `capacity_money` now delegates to cost_model (price rounds to nearest cent, not up; new keys status, message, infrastructure_margin_pct; margin_pct is after fees and extras). Planner: `planner_cap_money_input($mysqli,$agentId,$gameKey)` = form field, else agent costs / agent occupancy override, else effective settings; messages "Cost Not Configured" / "Incompatible or insufficient capacity"; two margin lines.
- Website `capacity-calc.js` money rounding changed to nearest cent and the shared fixture money case updated in both repos (43.29, 363.64, 243.64).

Decisions: settings live on `billing_config` (existing mechanism, same as headroom) so no settings table; pricing-group and game-agent layers are NOT stored yet (resolver accepts them through `$extraLayers`; phase 5 adds the group table). Machine cost and allocated hardware cost are both added when both are entered (form text says to use hardware cost only for owned hardware). "Across agents" and "all games" planner tables still pass no money (cost shown only on the basic form).

Tests (pass): `php modules/billing/tests/CostModelTest.php` (spec examples 1/5/10/50, 66.67, ~202.02, 3.33, resolver, parsing, privacy scan of every renter/storefront/export PHP file plus the generated public export), `tests/capacity_calc_test.php`, `tests/capacity_planner_test.php`, `AllocationAdminTest`, `CatalogAdminGridTest`, `tools/export_public_resources.php --check`, website `node scripts/capacity-calc-test.mjs`. Not run: MySQL saves/loads, the live forms in a browser.

Next: phase 5 (pricing groups table feeding the group layer, Assign Prices using `cost_model_summary`).

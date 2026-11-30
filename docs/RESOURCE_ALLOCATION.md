# Resource allocation

One decision answers "can this game be installed on this agent (machine)?" for the storefront, cart, checkout, provisioning and the Game Catalog: `placement_allocation_decide()` in `modules/billing/includes/placement_estimate.php`. All settings are edited in one place, the Game Catalog (Resource allocation sections). Spec: `docs/plans/RESOURCE_ALLOCATION_SPEC.md`. Accounting method: `docs/plans/RESOURCE_ALLOCATION_ACCOUNTING.md`.

## Decision formula

For each resource (RAM, CPU, disk):

    projected = reported use now + reserved orders + customer commitments + the new game
    allowed   = projected as % of the machine total <= the allowance that applies

Disk has an extra physical rule: install size + staging space must fit in the free space, whatever the allowance says. It cannot be overridden.

Before the numbers, these must pass: offer enabled, machine and location exist, operating system matches (unknown never matches), slot count in range. Then the agent report must be usable: no report (`host_no_data`), older than 30 minutes (`host_stale_data`), agent not answering (`host_not_answering`), or missing RAM / CPU / disk figures (`ram_unknown`, `cpu_unknown`, `disk_unknown`) all refuse. A disk of 0 of 0 is "unknown", never "unlimited". Failing numbers give `ram_limit`, `cpu_limit`, `disk_limit` or `disk_physical`. All failures are listed, not just the first.

General availability uses the minimum order size; a larger order gets its own evaluation. A city is available when at least one compatible machine passes. When several pass, the lowest pressure (highest projected percent divided by its allowance) is chosen, ties to the lowest offer id.

## Configuration precedence

Allowances (CPU, RAM, disk percent), most specific first, each resource on its own:

1. game on agent
2. agent
3. game
4. global (`billing_config` `__global__` row; CPU 70, RAM 85, disk 85 at the time of writing)

An empty value means Inherit. Disk is capped at 100. Tables: `placement_limits` (0 means "all": agent row = (agent, 0), game row = (0, game)). Values are validated on the server (1 to 100).

Requirements: measured (approved) > manual fields > family default > general fallback. Empty manual fields inherit.

## Default requirements

Each known game family (Source, Minecraft, Rust, ARK, DayZ, Arma, and so on) has a built-in guess for RAM, CPU, disk and staging, growing with player slots. A game with no known family uses the general fallback, which is never zero: 2048 MB + 32 MB per slot, 1 CPU + 0.03 per slot, 10 GB disk, 2.5 GB staging. The fallback is editable (table `placement_requirements`, row 0). Staging defaults to a quarter of the install (at least 1 GB). Mode per game: default, manual or measured; the Game Catalog shows which one is in use.

## Measured requirement approval

The poller stores player counts with each sample and rolls each hour up into `game_measurement_day` (kept 90 days). The administrator types the installed game build on the game page (nothing reports it). A measurement is reliable only with a build set, a known OS, 30+ samples with players, one or more instances and a newest sample under 7 days old. The Game Catalog shows figures and a recommendation; the administrator presses Approve measured, which stores the numbers in `placement_measured` and sets the mode to measured. The server re-reviews on approve. Measurements never replace approved numbers silently. If the current build differs from the approved build the profile is flagged "needs review" and the approved numbers stay in use until re-approved.

## Accepting restrictions

After every agent report the poller re-checks that agent (`allocation_recheck`). A game that is refused for a resource reason becomes a restriction in `placement_alerts`, once per game, agent and reason. The administrator can adjust requirements or allowances from the notice's Game Catalog link, or press Accept Restriction (reviewer, time and note are saved). Accepting clears the active notice but does not allow installs: the decision still refuses. Accepted restrictions stay visible as accepted and are not warned about again while only usage fluctuates. They reopen with a new notice if another resource also fails or the allocation policy changes. They close by themselves when capacity returns.

## Notification lifecycle

- Detected: one Yellow administrator notice (panel notice always; ntfy push only if enabled). Repeated polls add nothing.
- Read: reading never accepts.
- Accepted: active notice cleared, history kept, row shown as accepted.
- Resolved (capacity back, game no longer sold): active notice cleared, history kept.
- Returns after resolving: a new notice.
- Paid order that cannot be provisioned: one Red notice.
- Bad or stale agent data: one host-level warning instead of one per game.
- If checking or delivery fails, the error is caught and status polling continues.

Times shown to administrators are US Central.

## Commitment accounting

Reported use is the truth and is counted once. Added on top: unexpired reservations (paid or in checkout, not yet installed), stopped billed customer servers (full requirement, needed on start), and running customer servers' growth room (requirement for their slots minus current use, never below 0). Installed disk is never added again. A server with a live reservation is not also counted as a commitment. After provisioning a hold is shortened to one report window so the new server is seen by the next report without a gap or double count. Reservations are made under a host row lock, with the decision run again at checkout, so simultaneous orders cannot both take the last space.

## Remaining limitations

- Real MySQL paths (roll-up, approve, commitments SQL, migrations 0021 to 0023, concurrency) were not run: no MySQL in the build environment. `PlacementEstimateMysqlTest` and `PlacementConcurrencyTest` skip without it.
- Windows agent fixes (disk, process matching, `game_key`) are untested on a real Windows host. game3 is refused (`disk_unknown`) until the agent reports disk. The panel does not read the new `home_id` / `game_key` fields yet.
- Nothing reports the game build; it is typed by hand. Windows and Linux measurements are merged (larger wins) and one approval applies to every agent.
- Re-checks happen after poller reports and admin saves, not on reservation create, release or expiry, provision or remove (the next poll catches them). Only the minimum order size is checked, not the maximum supportable slots.
- A stopped server is "no RUNNING sample in 30 minutes", so a late-reporting host looks stopped (cautious).
- The cart keeps the offer it was shown; if that machine fills before checkout the order is refused and the next page load picks another machine.
- `agent_fits_requirements` (old strict gate) is still used for calibrated hosts with an approved profile, and `billing_service_requirements` is shown only as a resource planner note.

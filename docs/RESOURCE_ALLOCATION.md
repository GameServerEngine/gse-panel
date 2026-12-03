# Resource allocation

One decision answers "can this game be installed on this agent (machine)?" for the storefront, cart, checkout, provisioning and the Game Catalog: `placement_allocation_decide()` in `modules/billing/includes/placement_estimate.php`. All settings are edited in one place, the Game Catalog (Billing > Game Catalog): the review table and the Allowances box. Spec: `docs/plans/RESOURCE_ALLOCATION_SPEC.md`. Accounting method: `docs/plans/RESOURCE_ALLOCATION_ACCOUNTING.md`.

## Decision formula

Only RAM and disk decide. For each of them:

    projected = reported use now + reserved orders + customer commitments + the new game
    allowed   = projected as % of the machine total <= the allowance that applies

Disk has an extra physical rule: install size + staging space must fit in the free space, whatever the allowance says. It cannot be overridden.

The CPU is read and shown (`current.cpu_pct`, "CPU seen: 41%") but it is never checked: a busy or unknown CPU does not change the answer.

Before the numbers, these must pass: offer enabled, machine and location exist, operating system matches (unknown never matches), slot count in range. Then the agent report must be usable: no report (`host_no_data`), older than 30 minutes (`host_stale_data`), agent not answering (`host_not_answering`), or missing RAM / disk figures (`ram_unknown`, `disk_unknown`) all refuse. A disk of 0 of 0 is "unknown", never "unlimited". Failing numbers give `ram_limit`, `disk_limit` or `disk_physical`. All failures are listed, not just the first.

General availability uses the minimum order size; a larger order gets its own evaluation. A city is available when at least one compatible machine passes. When several pass, the lowest pressure (highest projected percent divided by its allowance) is chosen, ties to the lowest offer id.

## Allowances

RAM percent and disk percent, per resource:

1. the agent's own number (table `placement_limits`, one row per agent; empty = inherit)
2. the global default (`billing_config` `__global__` row, `headroom_ram_pct` and `headroom_disk_pct`; 70 and 85 unless changed)

Disk is capped at 100. Values are validated on the server (1 to 100). There is no per-game, per-game-on-agent or CPU allowance.

## Requirements

Most trusted first, field by field: the administrator's saved numbers (mode manual) > researched or bundled numbers of the exact game > family guess > general fallback. Empty fields inherit. A game with no known family uses the general fallback, which is never zero: 2048 MB + 32 MB per slot, 10 GB disk, 2.5 GB staging (the bundled `general` numbers in `data/game_resource_profiles.php`; no saved setting exists and an old `placement_requirements` row 0 is never read).

The review table has one RAM box and one disk box per game. The RAM box is what the smallest order needs, so saving it sets the base RAM to the box minus the per-player part (the per-player part stays; it shrinks when the box is smaller than it). Saving sets the mode to manual.

Measured usage: the poller rolls each hour of `game_sample` up into `game_measurement_day` (90 days). The review table shows the RAM seen in the last 30 days (largest daily P95 of samples with players) as a hint. Nothing replaces a requirement automatically.

## The review table and accepting

After every agent report the poller re-checks that agent (`allocation_recheck`). A game that does not fit a server it is ticked on becomes a pending restriction in `placement_alert` (once per game and agent) and one Yellow notice is sent. The Game Catalog lists those games, one row each (`allocation_review.php`). It also lists every game that is ticked on at least one server but has no saved numbers, prefilled with its guess and marked "guess"; accepting saves the numbers as the game's own (manual) and removes the row. Games sold nowhere are not listed.

Accepting a row (check mark, or "Accept selected") does this in order, all rows or none:

1. saves the RAM and disk boxes as the game's requirement;
2. saves the ticked servers (same data as the game page's "Available on": `catalog_admin_set_servers`; an existing offer keeps its price, a new one gets the game's price settings; a server whose OS the game's XML does not support is refused);
3. checks availability again (`allocation_recheck`): games that now fit are resolved;
4. accepts the restrictions that remain (`allocation_alert_accept_game`): the notice is closed, the status page warning goes away, the row leaves the table.

Accepting never makes an install possible: a ticked server that does not fit stays Unavailable. An accepted restriction stays accepted (no new notice) while the game still does not fit. It closes when the game fits, and if it stops fitting again later it opens as a new pending restriction and the row is back.

## Notification lifecycle

- Detected: one Yellow administrator notice (panel notice always; ntfy push only if enabled). Repeated polls add nothing.
- Read: reading never accepts.
- Accepted: active notice cleared, history kept (`placement_alert_history`).
- Resolved (game fits again, no longer sold there): active notice cleared, history kept.
- Returns after resolving: a new notice.
- Paid order that cannot be provisioned: one Red notice.
- Bad or stale agent data: one host-level warning instead of one per game (it is not in the review table; it links to that agent's resource history).
- If checking or delivery fails, the error is caught and status polling continues.

## Commitment accounting

Reported use is the truth and is counted once. Added on top: unexpired reservations (paid or in checkout, not yet installed), stopped billed customer servers (full RAM, needed on start), and running customer servers' growth room (RAM for their slots minus current use, never below 0). Installed disk is never added again. A server with a live reservation is not also counted as a commitment. After provisioning a hold is shortened to one report window so the new server is seen by the next report without a gap or double count. Reservations are made under a host row lock, with the decision run again at checkout, so simultaneous orders cannot both take the last space.

## Order page

The offers the order page gets are already filtered to servers whose OS the game's XML supports (`catalog_load_offers_for_game`). Locations with no such server are not listed (`storefront_visible_location_groups`). A listed location whose servers lack RAM or disk shows "Unavailable" in red.

## Remaining limitations

- Real MySQL paths (the roll-up, commitments SQL, migrations 0021 to 0028, the review save, concurrency) were not run in the build environment: no MySQL. `PlacementEstimateMysqlTest` and `PlacementConcurrencyTest` skip without it. `AllocationReviewTest` runs the review flow on an SQLite stand-in.
- Windows agent fixes (disk, process matching, `game_key`) are untested on a real Windows host. game3 is refused (`disk_unknown`) until the agent reports disk.
- Re-checks happen after poller reports and admin saves, not on reservation create, release or expiry, provision or remove (the next poll catches them). Only the minimum order size is checked, not the maximum supportable slots.
- A stopped server is "no RUNNING sample in 30 minutes", so a late-reporting host looks stopped (cautious).
- The cart keeps the offer it was shown; if that machine fills before checkout the order is refused and the next page load picks another machine.
- The strict approved-profile gate (`resource_decision`, calibrated hosts with an approved profile) also ignores CPU now; it checks RAM, disk and storage.

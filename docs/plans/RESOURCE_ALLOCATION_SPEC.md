PROJECT: GameServer Engine (GSE)
TASK: Resource allocation, simplified
BRANCH: working
(Owner request, 2026-12-01. This file is the reference for resource allocation. It replaces the 2026-11-30 specification, which had five allowance and requirement layers, a dashboard with counters, a restriction list with filters and an "approve measured requirements" flow. How it works today: `docs/RESOURCE_ALLOCATION.md`.)

============================================================
1. WHAT DECIDES
============================================================

Only RAM and disk decide whether a game can be sold on a server.

- CPU is still collected and stored from the agent reports. It never makes a game unavailable or restricted, and no path (store, order, provisioning, alerts, the calibrated approved-profile gate) refuses or warns on it. The CPU database columns stay unused on purpose. It appears only as a grey note ("CPU seen: 41%") and on the resource history chart (no limit line).
- Unknown host data never passes: no report, an old report, a server that is not answering, or a missing RAM or disk figure refuses the game. A disk of 0 of 0 is unknown, not unlimited.
- Disk is a hard limit: install size plus staging space must physically fit, whatever the allowance says.
- One decision (`placement_allocation_decide`) is used by the storefront, order, cart, checkout, provisioning and the Game Catalog.

============================================================
2. ALLOWANCES
============================================================

The most of a server's RAM and disk that may be in use after an install.

- One global default (RAM %, disk %).
- One RAM % and one disk % per server (agent). Empty means "use the global number".
- Nothing per game, nothing per game on a server, nothing for CPU.

============================================================
3. GAME REQUIREMENTS
============================================================

What a game needs is its RAM (GB) and disk (GB): the administrator's saved numbers, else the bundled numbers of the exact game, else its game family, else the general fallback. Nothing is ever zero. The general fallback is only the bundled `general` numbers in `data/game_resource_profiles.php`: no saved setting exists and the old `placement_requirements` row 0 is never read.

Measured usage (from `game_sample`) is collected and shown only as a hint next to the RAM box ("seen: 2.1 GB"). It never changes a requirement by itself, and there is no approval step.

============================================================
4. THE REVIEW TABLE (Billing > Game Catalog)
============================================================

One table replaces the restriction list, its filters and the counter rows.

    [select all] | Game | RAM (GB) | Disk (GB) | Servers | check mark

- A game is in the table while it does not fit a server it is ticked on (a pending restriction, found by the status poller after each agent report or by an administrator's save).
- A game is also in the table while it is ticked on at least one server (sold somewhere) and has no saved numbers. Its row starts from the family or general-fallback numbers and carries a small "guess" label. Accepting saves the numbers as the game's own (mode manual), which removes the row. A game sold nowhere is not listed.
- RAM and disk start from the current value (default estimate or saved number). Whatever is in the boxes when the row is accepted is saved as the game's requirement.
- Servers: one tick box for each server whose OS the game's XML supports. They are the same data as the game page's "Available on" list. Ticking a server means "allowed to sell here if it fits"; it never overrides RAM or disk. A ticked server that does not fit stays Unavailable (red) on the order page until there is room or the numbers change.
- The check mark saves one row; "Accept selected" saves every ticked row.
- Accepting a row clears it from the table and clears the dashboard warning and the notice. The row comes back only when the game fitted and new agent data later makes it not fit a ticked server again.
- The warning on a server's status page ("Games restricted by resources: N") links to this table.

============================================================
5. OPERATING SYSTEM
============================================================

A game may only be sold on a server whose OS the game's XML supports (unknown OS never matches).

- Game page, "Available on": servers with an unsupported OS are greyed and cannot be ticked. The review table does not list them.
- The order page never lists a location that has no server with a matching OS. A location whose matching server lacks RAM or disk is listed as "Unavailable" in red.
- Saving refuses a mismatched server on the server side, whatever the form says.

============================================================
6. NOTIFICATIONS
============================================================

A game that stops fitting a ticked server gives one Yellow administrator notice (in the panel; ntfy only if enabled). Repeated polls add nothing. Bad or stale agent data gives one host-level notice instead of one per game. A paid order that cannot be provisioned gives one Red notice. Reading a notice does not accept anything. Failures in checking or delivery never stop status polling.

============================================================
7. NOT DONE / LEFT FOR LATER
============================================================

- Only the minimum order size decides general availability; the largest supportable order is not shown.
- Re-checks run after poller reports and administrator saves, not on every reservation event.
- Leftover database columns that nothing reads any more (`billing_config.headroom_cpu_pct`, `placement_requirements.cpu_*`, `placement_alert.signature`, `game_measurement_day.build`, table `billing_service_requirements`) are listed in `docs/TODO.md`.

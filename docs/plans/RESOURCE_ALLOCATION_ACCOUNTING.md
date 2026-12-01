# Resource allocation accounting method (spec section 16)

One rule: the agent report is the truth for what is in use right now. Everything else is added once, in its own bucket.

For a new order the decision (`placement_allocation_decide`, modules/billing/includes/placement_estimate.php) projects:

    projected = reported use now + reserved orders + customer commitments + the new game

| Bucket | What it is | Where it comes from | RAM | Disk |
|---|---|---|---|---|
| Reported use | Everything physically running or installed | newest status_sample | already in the report | already in the report |
| Reserved | Orders paid or in checkout whose server is not installed yet | placement_hold rows that have not expired | yes | yes |
| Commitment: stopped server | A billed customer server that is not running | server_homes (billing enabled, not suspended) with no RUNNING game_sample in the last 30 minutes | its full RAM requirement (needed again on start) | 0 (installed files are in the report) |
| Commitment: running server | A running customer server that may fill its slots | newest RUNNING game_sample (ram_b) | requirement for its slot count minus what it uses now, never below 0 | 0 |

Rules that prevent double counting:
- Running use is never added again; only the growth room above it.
- Disk of installed servers is never added; the report has it.
- A server whose order still has a live reservation is skipped as a commitment (the reservation counts it).
- The requirement for a server is the same one a new order gets (`placement_effective_demand`: the administrator's saved numbers or the defaults).

Reservation lifecycle:
1. Order or checkout: `placement_reserve_invoices` stores a hold (15 to 60 minutes) under the host row lock.
2. Provisioning: the hold is renewed without an end date so capacity cannot be lost while installing.
3. When provisioning ends (success, failure or exception) `placement_hold_finish` shortens the hold to one report window (30 minutes). The next agent report shows the new server, and the hold then expires on its own. During that window the server is counted by the hold only, so there is no gap and no double count.
4. Unpaid orders expire by themselves; expired holds are ignored by every query.

Host choice (spec section 15): the customer picks a location. Inside it every enabled, compatible offer (machine) is judged by the same decision. `pressure` = the higher of projected RAM and disk divided by that resource's allowance (CPU is not part of it); the offer with the lowest pressure is shown (`storefront_place_offer`), ties go to the lowest offer id. The location is available if at least one machine passes. A customer is never moved to another location. The chosen machine is reserved at checkout under the existing host lock, where the decision runs again.

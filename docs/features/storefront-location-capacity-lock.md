# Storefront location capacity lock

## Request and scope
Owner: Codex. Calculate each storefront location's real maximum before rendering the order page and lock the player slider to the selected location (each location shows its "Max Players N"). RAM is modelled per game: empty-server RAM plus RAM per player, with an optional ceiling. The one-number flat mode exists as a switch but is OFF by default.

## RAM per game
RAM a game server needs = `min(ram_max_mb, ram_base_mb + ram_slot_mb * players)`; `ram_max_mb` is optional (empty = no ceiling).
- `ram_base_mb` is the RAM with no players, `ram_slot_mb` the extra RAM per player, `ram_max_mb` the hard ceiling whatever the player count.
- Where the numbers live, most trusted first: administrator override (table `placement_requirements`, edited in Game Catalog > Allocation review, columns RAM and "Max RAM (MB)"; a blank Max RAM inherits the dataset, a value must be a whole number at least the base RAM), then the bundled dataset `includes/data/game_resource_profiles.php` (one row per game key or per family; documented in its header).
- Owner's known numbers: Arma 2 and Arma 2 OA 1536 MB empty with a 2048 MB ceiling (30 MB per player); DayZ standalone 6144 MB empty plus 40 MB per player (8704 MB at 64 players), no ceiling. Every other game keeps the numbers its family had.
- Database: column `placement_requirements.ram_max_mb` (billing module db_version 28, migration `sql/migrations/0032_placement_ram_max.sql`, idempotent).

## RAM mode switch
`placement_ram_mode()` in `includes/placement_estimate.php` returns `per_slot` (default). `flat` is available (`placement_flat_ram_mb()` = 8192) but unused: every game would then need the same RAM whatever it is, which the owner does not want. `placement_effective_demand()` takes an optional trailing `?string $ramMode` to pick a mode per call. Manual administrator rows win in either mode. The result also carries `ram_max_mb`.

## Tier semantics
Tier offers are tested only at their discrete configured tier slot counts. The maximum is the largest allowed tier that passes placement. Requested pricing is clamped to that maximum and uses the largest tier not exceeding the requested slot count.

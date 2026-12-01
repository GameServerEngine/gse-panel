# Capacity calculation (Commercial Intelligence phase 3)

One set of rules answers "how many servers of this game fit on this machine". It runs in the panel
(`includes/capacity_calc.php`) and on the website (`website/assets/capacity-calc.js` in gameserverengine.com).

## Two results

- **Theoretical single-game capacity** (`capacity_theoretical`): how many fit if the machine runs only this game. A plain calculation.
- **Current additional capacity** (`capacity_current_additional`): how many more fit now, keeping existing workloads and customer
  commitments. It calls the existing placement engine (`placement_allocation_decide`) one more server at a time until it refuses.
  There is no second decision engine. Only agents have this result; a typed custom machine has none.

## Rules

1. Compatibility first: operating system, CPU architecture, minimum single-thread speed, runtime. A failure gives `incompatible` and no number.
2. One count per resource, each rounded down: RAM, CPU, disk, disk I/O, network, ports. The smallest wins; its resource is the limiting resource.
3. Usable amount = machine total x headroom% - operating system overhead. Taken once. Defaults: headroom RAM 90, CPU 80, disk 90, network 80;
   overhead 1024 MB RAM, 20 GB disk, 5% CPU. The panel replaces the three headroom values with the global allowances the placement engine uses.
4. Disk also reserves one staging area (install or update space) once, not per server.
5. CPU uses `resource_cpu_estimate` / `resource_cpu_servers_that_fit` (reference cores, main thread, contention, tick factor). A game whose main thread
   is more than one thread of the machine gives 0.
6. Missing data is never "unlimited". RAM, CPU and disk are required: some missing gives `partial` (an upper limit from the known ones),
   all missing gives `insufficient`. Disk I/O, network and ports count only when the machine and the profile both give a number.
   A required minimum single-thread speed that cannot be checked also gives `partial`.
7. Confidence states: `verified` (verified machine with a benchmark and a manual, measured or researched profile), `estimated`, `partial`, `insufficient`, `incompatible`.

## Money

Cost per occupied server = monthly cost / (servers x occupancy). Suggested price = that cost / (1 - target margin), rounded up to the cent.
Margin = (revenue - cost) / revenue. Without a cost every money value is "cost not configured". Phase 4 fills the agent cost through
`planner_cap_agent_cost()` in `modules/administration/resource_planner_capacity.php`.

## Data

The game numbers come from the bundled dataset (`modules/billing/includes/data/game_resource_profiles.php`). The website dataset
`website/assets/capacity-data.js` is generated: `php tools/export_public_resources.php` (deterministic, public fields only, `--check` to verify).
The panel also uses administrator overrides and approved measurements through `placement_load_demand`; those never reach the export.

## Shared fixtures and tolerance

`tests/fixtures/capacity_cases.json` (inputs and expected outputs) is run by `tests/capacity_calc_test.php` (PHP) and by the website
`scripts/capacity-calc-test.mjs` (node, `npm run test:capacity`). The website keeps a copy in `scripts/fixtures/`; the node test fails when the copy differs.
Documented tolerance (in the fixture file): instances 0 (exact), money 0.01, percent 0.1. Both implementations round the same way
(half up on the same decimals), so today they agree exactly; the tolerance only allows for floating point rounding differences in future cases.

## Panel screen

Administration > Resource Planner. Basic form on top (game, players, server size, machine, costs, occupancy, margin, price).
Choosing an agent fills in its hardware (inventory, then the latest status sample), its benchmark (hook `planner_cap_agent_benchmark`, none stored yet,
so CPU speed is unknown and the answer is partial) and the allowances. Under Advanced (collapsed): one game across all agents, all games on one
machine, mixed-game planning, measured usage, Bandwidth and Storage calculators.

PROJECT: GameServer Engine
TASK: Unified Resource Intelligence, Capacity Planning,
      Pricing and Commercial Game Catalog Management

REPOSITORIES:
/home/dev/projects/gse-panel
/home/dev/projects/gse-agent-linux
/home/dev/projects/gse-agent-windows
/home/dev/projects/gameserverengine.com

BRANCH: working
IMPLEMENTATION: Claude Sonnet, medium reasoning
REVIEW: Haiku for routine checks; Sonnet/Codex for complex
        logic, security and integration reviews.

============================================================
1. OBJECTIVE
============================================================

Create a unified system that answers:

- What resources does each game server require?
- How many instances fit on a specific machine?
- How many additional instances can that machine accept?
- What does each instance cost the hosting provider?
- What should the provider consider charging?
- How large is the potential hosting market?
- How difficult is the game to install and maintain?

GSE supports the games.
Each hosting provider makes its own business decisions.

Never remove game configurations merely because they are
commercially unattractive on our own infrastructure.

Consolidate existing functionality rather than creating
independent, competing resource or pricing systems.

============================================================
2. APPROVED BUSINESS POLICIES
============================================================

- Default target gross margin: 67%.
- Gross margin MUST be administrator-configurable.
- Commercial occupancy is configurable; initial planning
  default is 75%.
- Below-cost selling generates warnings but remains allowed.
- Competitor pricing is informational, not authoritative.
- New agents inherit games currently enabled for sale.
- Commercially disabled games remain disabled.
- Per-slot pricing is the default pricing method.
- Calculate defaults for every existing pricing method.
- Ask the administrator before overwriting existing values.
- Generic game prices are based on resource groups, not
  exclusively on our own hardware.
- Actual agent operating costs are calculated separately.
- Technical resource restrictions remain mandatory.
- Financial warnings do not automatically prohibit sales.
- Existing customer subscriptions and invoices are preserved.

============================================================
3. UNIVERSAL BULK SELECTION AND OVERWRITE POLICY
============================================================

Apply this policy consistently throughout the new
functionality.

Whenever administrators are offered a bulk action or asked
whether existing values should be overwritten, provide:

- Individual row checkboxes.
- Select All.
- Select None.
- Select All Filtered Results.
- Selection count.
- Clear indication of the operation's scope.
- Preview before applying consequential changes.

If a table is paginated, distinguish:

- Select all on this page.
- Select all matching the current filters.
- Select all records.

Never silently expand a selection beyond what the
administrator requested.

For operations that would overwrite existing values,
show a review table containing:

Checkbox.
Game or affected record.
Field being changed.
Existing value.
Proposed value.
Reason for change.
Existing override status.

Allow the administrator to approve or exclude individual
changes.

Where appropriate, provide parent checkboxes to select
all changes for a particular game or agent.

Example:

[ ] Select All

[x] Urban Terror
    [x] Per-slot price
    [x] Base price
    [ ] Small/Medium/Large pricing

[ ] Minecraft
    [ ] Resource requirements
    [ ] Pricing group
    [ ] Existing custom prices

[x] DayZ
    [x] Missing resource requirements
    [ ] Manually approved RAM requirement

Default to preserving existing manually customized values.

The administrator may explicitly select those values for
replacement.

Apply the policy to:

- Assign Prices.
- Resource profile updates.
- Game group reassignment.
- Agent assignments.
- Unsupported OS cleanup.
- Commercial enable/disable.
- Measured requirement approval.
- Competitor-derived suggestions.
- Other bulk configuration changes introduced by this task.

Bulk previews must clearly show which records WILL change,
which will remain unchanged and which are blocked.

Validate all selected changes again on the server before
applying them.

Technical safety restrictions cannot be bypassed through
checkbox selection.

============================================================
4. AI DEVELOPMENT EFFICIENCY
============================================================

Minimize unnecessary AI token consumption.

Before implementation:

- Read applicable AGENTS.md and repository instructions.
- Check current Git status and active development.
- Read the relevant existing architecture documentation.
- Inspect only the files necessary for the current phase.
- Reuse existing functions, tables, tests and interfaces.

Do not repeatedly scan the entire repository.

Do not repeatedly reread unchanged files.

Use targeted searches and limited output:

git grep
git log with relevant filters
git diff --stat
git diff for affected files
Specific function and file ranges

Avoid returning entire large source files when a small
section answers the question.

Maintain one concise implementation progress document:

docs/plans/COMMERCIAL_INTELLIGENCE_PROGRESS.md

Record:

Current phase.
Completed changes.
Important file references.
Architectural decisions.
Test results.
Remaining blockers.
Next actions.

Use this document for subsequent AI sessions rather than
reconstructing the entire investigation.

Use:

Haiku:
Routine searches, inventories, documentation checks,
simple edits and straightforward test-result summaries.

Sonnet medium:
Implementation and integration.

Higher reasoning:
Only when needed for complicated resource calculations,
security, concurrency, data integrity or difficult bugs.

Prefer deterministic scripts for:

Game XML inventory.
Data transformations.
Resource data validation.
Coverage audits.
Price calculation verification.
Regression checks.
Generating website datasets.

Do not use AI to manually perform calculations or data
transformations that a simple script can perform.

Run focused tests during development and broader regression
tests at phase completion.

Do not reduce security or testing quality merely to save
tokens.

Keep progress reports concise.

============================================================
5. EXISTING IMPLEMENTATION TO REUSE
============================================================

PANEL:

modules/administration/resource_planner.php
modules/administration/resource_planner.css

modules/billing/admin_catalog.php
modules/billing/includes/catalog_admin.php
modules/billing/includes/catalog_pricing.php
modules/billing/includes/competitor_prices.php
modules/billing/includes/allocation_admin.php
modules/billing/includes/allocation_view.php
modules/billing/includes/allocation_alerts.php
modules/billing/includes/placement_capacity.php
modules/billing/includes/placement_estimate.php
modules/billing/includes/placement_store.php
modules/billing/includes/storefront_locations.php

includes/resource_model.php
modules/status_history/
tools/resource_profile.php

docs/RESOURCE_ALLOCATION.md
docs/plans/RESOURCE_ALLOCATION_SPEC.md
docs/plans/RESOURCE_ALLOCATION_ACCOUNTING.md

WEBSITE:

website/hardware-capacity.html
website/game-requirements.html

website/assets/hardware-capacity.js
website/assets/game-requirements-calc.js
website/assets/game-requirements-chart.js
website/assets/game-requirements-data.js
website/assets/hardware-results.json
website/assets/hardware-cpu-data.js

GAME CONFIGURATIONS:

modules/config_games/server_configs/

RESEARCH INPUT:

GSE_Dedicated_Server_Opportunity_Index.xlsx

Inspect current implementations before changing them.
Some files may have changed since the original investigation.

Preserve concurrent development involving:

- Website customization.
- Docker execution.
- Game catalog synchronization.
- Agent installation and management.
- Resource allocation.

Use isolated worktrees where necessary.

============================================================
6. ARCHITECTURE
============================================================

Maintain four distinct but connected layers.

GAME INTELLIGENCE:
Resources and operational requirements of each game.

HARDWARE INTELLIGENCE:
Machine capabilities, benchmarks and operating costs.

COMMERCIAL INTELLIGENCE:
Hosting economics, pricing and market opportunity.

LIVE ALLOCATION:
Whether a specific customer order can be accepted now.

Game Catalog remains the authoritative administrative
location for:

Game resource requirements.
Commercial settings.
Pricing groups.
Game-agent associations.
Availability restrictions.

Remote Agents remains authoritative for:

Machine configuration.
Hardware information.
Benchmarks.
Machine operating costs.

Resource Planner provides calculations and comparisons,
not another competing configuration system.

============================================================
7. AUTHORITATIVE GAME RESOURCE PROFILES
============================================================

Every imported game must have an effective resource profile.

Record, where applicable:

IDENTITY:
Game key, build, OS, execution backend and game family.

MEMORY:
Idle RAM, typical RAM, peak RAM, player-related growth
and minimum approved allocation.

CPU:
Normalized idle and active workload, reference benchmark
units, single-thread performance requirement and
parallel-processing characteristics.

STORAGE:
Installation size, persistent data, mods, world growth,
update staging space and disk I/O requirements.

NETWORK:
Typical and peak bandwidth estimates.

CONFIGURATION:
Supported slots, typical rental sizes and dependencies.

OPERATIONS:
Installation, configuration and maintenance difficulty.

EVIDENCE:
Source, date, confidence, sample count and approval status.

Distinguish these data classifications:

Estimated.
Researched.
Measured.
Administrator-approved.

Use existing resource profiles and website estimates as
starting data.

Research missing requirements using dedicated-server
documentation, official sources, hosting communities and
actual GSE observations.

Never use client gaming PC specifications as dedicated
server requirements.

Where reliable data is unavailable, use a clearly identified
conservative family estimate.

Match exact game identities.

Known mapping problems requiring investigation:

- Citadel: Forged with Fire must not inherit requirements
  from a similarly named Source modification.
- Operation Harsh Doorstop must not inherit requirements
  from an unrelated legacy game.
- Similar game names, mods and variants require separate
  identity verification.

The previous opportunity workbook is research input,
not an authoritative production configuration.

Preserve approved administrator overrides.

Recommended effective requirement precedence:

1. Explicit administrator override.
2. Approved measured profile.
3. Researched game-specific profile.
4. Bundled game-specific estimate.
5. Game-family estimate.
6. Conservative general fallback.

Never automatically overwrite an approved requirement.

============================================================
8. MEASURED RESOURCE INTELLIGENCE
============================================================

Extend existing Linux and Windows agent telemetry.

Collect or verify:

Game home identity.
Game key.
Game version where obtainable.
OS and execution backend.
Host benchmark identity.
Configured slots.
Actual connected players.
CPU usage.
RAM usage.
Persistent disk consumption.
Disk read/write activity.
Network usage where available.
Associated bot and sidecar consumption.
Sample timestamp.

Distinguish:

Idle.
Low population.
Typical population.
Busy population.
Startup.
Updates.
World saves.

Aggregate complete customer workloads without counting
the same native/container processes twice.

Track child processes and associated applications.

Use averages for economic planning.

Use approved conservative requirements and higher
percentiles for live resource reservations.

Do not conclude that a server requires less memory simply
because its current player population is low.

Account for:

Mods.
Plugins.
World size.
Map size.
Loaded objects.
Database activity.
Game versions.
Operating system differences.

Reuse existing measured-profile approval and status
history mechanisms.

Correct unreliable process matching and incomplete
Windows telemetry where necessary.

============================================================
9. CPU NORMALIZATION
============================================================

CPU percentages are not comparable between different
machines without normalization.

Use existing hardware benchmark infrastructure.

Retain:

Single-thread performance.
Multi-thread performance.
CPU model.
Available cores and logical processors.
Virtualization type.
Measured contention where available.

Normalize measured game workload against host benchmark
performance.

Convert normalized workload into estimated CPU consumption
on the selected machine.

Account for:

Single-thread bottlenecks.
Shared VPS contention.
Hyperthreading limitations.
Available scheduling capacity.
Game tick rate.

Do not use GHz or vCPU count alone as proof that a machine
can adequately run a particular game.

Missing benchmarks must lower confidence and must not
produce misleading unlimited capacity.

============================================================
10. HOST OPERATING COSTS
============================================================

Add private financial settings to Remote Agents.

Fields:

Monthly machine or VM cost.
Allocated underlying hardware cost where applicable.
Licensing cost.
Backup cost.
Other monthly operating expenses.
Currency.
Optional agent-specific commercial occupancy override.

Display total monthly operating cost.

Avoid double-counting underlying physical infrastructure.

Owned hardware may use an administrator-entered monthly
allocation covering depreciation, electricity and other
appropriate expenses.

Unknown cost must remain unknown, not zero.

Do not expose private financial data to renters.

============================================================
11. SIMPLIFIED RESOURCE PLANNER
============================================================

Provide the same basic calculator in:

GSE Panel.
GameServerEngine.com.

Primary question:

How many instances of this game can this machine host,
and what would each instance cost?

BASIC INPUTS:

Game.
Expected connected players.
Configured server size.
Machine or custom hardware.
RAM.
CPU.
Usable disk space.
Monthly machine cost.
Commercial occupancy.
Target gross margin.
Proposed selling price.

PANEL:

Selecting an agent should automatically populate its
known hardware, benchmark, costs and resource allowances.

PUBLIC WEBSITE:

Use generic resource profiles, publicly available
benchmarks and manually entered hardware/costs.

Never expose private GSE infrastructure data.

BASIC OUTPUT:

Estimated game instance capacity.
Limiting resource.
Per-instance resource requirements.
Estimated monthly cost per occupied instance.
Suggested monthly selling price.
Expected revenue.
Estimated gross contribution.
Estimated gross margin.
Data confidence.

Keep the primary interface simple.

Place detailed benchmark analysis, mixed workloads,
bandwidth and storage calculations under Advanced.

Retain useful existing benchmark data.

============================================================
12. CAPACITY CALCULATIONS
============================================================

Evaluate hard compatibility requirements first:

Operating system.
CPU architecture.
Minimum CPU performance.
Required runtime.
Mandatory dependencies.
Required storage characteristics.

Then determine individual resource capacities:

RAM capacity.
CPU capacity.
Disk space capacity.
Disk I/O capacity.
Network capacity.
Port capacity where applicable.

The estimated maximum is the lowest applicable capacity,
rounded down.

Example:

RAM: 28 instances.
CPU: 22 instances.
Disk: 40 instances.
Disk I/O: 35 instances.

Maximum: 22 instances.
Limiting resource: CPU.

Deduct operating system, agent and other system overhead.

Apply appropriate headroom.

Do not subtract reserves twice.

Do not ignore missing required data.

Distinguish:

Verified inputs.
Estimated inputs.
Partial capacity estimate.
Insufficient information.
Incompatible hardware.

Provide two separate results:

THEORETICAL SINGLE-GAME CAPACITY:

How many instances fit if the machine is dedicated
exclusively to that game?

CURRENT ADDITIONAL CAPACITY:

How many more instances fit while preserving existing
workloads and customer commitments?

Use the existing placement engine for current additional
capacity.

Do not create another provisioning decision engine.

============================================================
13. HOSTING COST AND GROSS MARGIN
============================================================

Commercial occupancy means the percentage of rentable
server instances that are actually sold.

It is independent of in-game player population.

Estimated infrastructure cost:

monthly_machine_cost /
(theoretical_capacity * commercial_occupancy)

Example:

Machine cost: $50/month.
Capacity: 20 instances.
Commercial occupancy: 75%.
Expected occupied instances: 15.
Infrastructure cost: $3.33 per occupied instance.

When capacity is zero, report incompatible or insufficient
capacity.

When cost is unknown, report Cost Not Configured.

Add provider-configurable financial settings under
Billing > Game Catalog, using existing configuration
mechanisms.

GLOBAL DEFAULTS:

Target gross margin: 67%.
Commercial occupancy: 75%.
Currency.
Payment processing percentage.
Fixed transaction fee.
Optional support allowance.
Optional per-customer backup or licensing expense.

Gross margin must be editable by the administrator.

Allow more specific overrides where useful:

Pricing group.
Individual game.
Game-agent offer where supported.

An unset override inherits the global setting.

Display effective values and their source.

Basic selling-price calculation:

price = cost / (1 - target_margin)

With configured percentage payment fees:

price = (cost + applicable_fixed_fees) /
        (1 - target_margin - payment_fee_rate)

Use consistent per-billing-period cost and fee assumptions.

Reject invalid combinations that make the denominator
zero or negative.

Do not confuse gross margin with markup.

Examples at 67% margin, excluding additional fees:

$1 cost  -> $3.03 selling price.
$5 cost  -> $15.15 selling price.
$10 cost -> $30.30 selling price.
$50 cost -> $151.52 selling price.

Display the distinction between:

Infrastructure-only margin.
Estimated margin including configured additional costs.

Do not describe gross contribution as net profit.

============================================================
14. GENERIC DEFAULT PRICING GROUPS
============================================================

Create administrator-configurable resource groups.

Suggested initial groups:

Classic.
Lightweight.
Standard.
Advanced.
Heavy.
Intensive.

Classify games by resource demand, not age or popularity.

Consider:

Baseline RAM.
Typical and busy RAM.
Normalized CPU workload.
Disk space.
Disk I/O sensitivity.
Single-thread requirements.
Persistent world growth.

Administrators can:

Create and rename groups.
Change resource thresholds.
Change default prices.
Change target margin overrides.
Manually assign games to groups.
Restore inherited defaults.

Each group contains pricing defaults for all supported
pricing methods.

Generic default prices must remain independent of our
particular hosting infrastructure.

Agent-specific economics determine whether those prices
are financially sensible for an individual provider.

Do not introduce hardcoded prices presented as definitive
market prices.

============================================================
15. ASSIGN PRICES
============================================================

Add a prominent Game Catalog action:

Assign Prices

Use selected games, filtered games or all games according
to the universal selection policy in section 3.

Workflow:

1. Load effective game resource requirements.
2. Determine pricing groups.
3. Generate generic resource-based prices.
4. Populate all supported pricing methods.
5. Calculate agent-specific estimated costs and margins.
6. Include comparable competitor pricing where available.
7. Present proposed changes.
8. Allow individual checkbox selection.
9. Apply only confirmed changes.

Offer overwrite modes:

Populate missing prices only.
Update inherited/default prices.
Include existing manually customized prices.

Even when including custom prices, the administrator
must be able to uncheck individual affected games or
specific proposed changes.

Preview columns:

Checkbox.
Game.
Pricing group.
Existing value.
Proposed value.
Value source.
Estimated hosting cost.
Estimated margin.
Competitor range.
Warnings.

Preserve existing pricing methods unless the administrator
explicitly changes them.

Do not alter existing subscriptions, agreements, orders or
invoices.

============================================================
16. SUPPORTED PRICING METHODS
============================================================

Reuse the existing catalog pricing engine.

PER SLOT:

Monthly price per configured slot.
Default active pricing method.

BASE PLUS EXTRA:

Base monthly charge.
Included slots.
Additional charge per extra slot.

TIERS:

Small.
Medium.
Large.
Full.

Populate defaults for all methods.

Preserve the selected active method for existing products.

Validate supported minimum and maximum slot counts.

Consider fixed resource consumption when calculating
per-slot prices.

A game requiring 6 GB when empty cannot automatically be
priced economically at $1 per slot with a one-slot minimum.

Evaluate:

Minimum order size.
Typical order size.
Maximum order size.
Resource growth.
Discounted revenue.
Effective billing-period revenue.

Warn about configurations whose revenue does not cover
estimated costs.

Do not duplicate checkout pricing calculations.

============================================================
17. COMPETITOR PRICING
============================================================

Retain existing competitor research functionality.

Remove the automatic policy of pricing approximately
10% below the cheapest competitor.

Competitor information should include:

Provider.
Game and platform.
Rental configuration.
Slot count.
RAM where known.
Location where available.
Price.
Currency.
Billing period.
Source.
Date collected.

Compare equivalent products where possible.

Use dated exchange rates or configurable conversion data.

Do not compare incompatible products as equivalents.

Keep separate:

Lowest comparable competitor price.
Typical market price.
Generic suggested price.
Actual estimated hosting cost.
Target-margin selling price.
Published selling price.

If competitors sell below what we can justify charging,
show that information.

The administrator decides whether to compete, increase
prices, find cheaper hardware or disable the offering.

Never automatically lower prices below estimated cost to
match competitors.

============================================================
18. FINANCIAL WARNINGS
============================================================

Below-cost policy: WARN BUT ALLOW SALES.

Warn when:

Price falls below estimated cost.
Margin falls below the configured target.
Machine operating costs increase.
Approved resource requirements increase.
Discounts make a rental financially unattractive.
Minimum-size orders do not cover baseline costs.
Required financial information is missing.

Separate:

Below target margin.
Below estimated cost.
Unknown cost.

Reuse existing notifications and history.

Deduplicate repeated warnings.

Allow administrators to acknowledge or accept warnings.

Acknowledging a warning clears its active notification
while preserving history.

A material change can trigger a new warning.

Financial acceptance never overrides technical restrictions.

============================================================
19. GAME AND AGENT ASSOCIATIONS
============================================================

Distinguish:

Game supported by GSE.
Game imported into the database.
Game enabled for commercial sale.
Game associated with an agent.
Game technically compatible.
Game currently available for installation.

When a new agent registers:

1. Identify commercially enabled games.
2. Create candidate associations.
3. Inherit applicable default pricing.
4. Evaluate OS compatibility.
5. Evaluate hardware compatibility.
6. Evaluate current resource availability.
7. Evaluate financial suitability when costs are known.

Preserve explicit administrator exclusions.

Do not reactivate commercially disabled games.

Do not make unpriced games available for purchase.

Respect the agent's installation-enabled setting.

When a new game XML is successfully imported:

Create or locate its resource profile.
Assign an estimated pricing group.
Generate proposed default prices.
Present it for administrative commercial review.

Once enabled commercially, associate it according to the
provider's agent-assignment policy.

Preserve existing XML synchronization mechanisms.

============================================================
20. GAME CATALOG BULK ACTIONS
============================================================

Provide:

Assign All Agents.
Remove Unsupported OS.
Evaluate Resources.
Assign Prices.
Check Competitors.
Enable Sale.
Disable Sale.
Save Changes.

Apply the universal checkbox and preview requirements.

REMOVE UNSUPPORTED OS:

Compare each imported game's supported operating systems
against actual agent operating systems.

Present incompatible associations for selection and review.

Allow Select All and individual exclusions.

Remove or disable incompatible commercial associations
selected by the administrator.

Operating system incompatibility must prevent new orders
even if the administrator leaves an association in place.

Unknown OS remains unavailable pending verification.

Never delete:

Game XMLs.
Imported game definitions.
Existing customer installations.
Customer files.
Orders.
Invoices.

============================================================
21. INDIVIDUAL GAME COMMERCIAL ANALYSIS
============================================================

Expand the existing Game Catalog game-detail page.

Display:

GAME PROFILE:

Supported platforms.
Effective resource requirements.
Resource growth.
Confidence and source.
Administrative overrides.

PRICING:

Pricing group.
All pricing methods.
Active method.
Effective target margin.
Competitor prices.
Published prices.

HOST ECONOMICS:

One row per associated agent:

Agent.
Location.
Compatibility.
Theoretical single-game capacity.
Current additional capacity.
Estimated cost per occupied instance.
Published price.
Estimated margin.
Limiting resource.
Availability.
Financial warnings.

MARKET:

Dedicated server counts.
Online and occupied server counts where available.
Player population.
Steam averages and peaks where applicable.
Source dates.

OPERATIONS:

Installation difficulty.
Configuration difficulty.
Maintenance difficulty.
Dependencies.
Known issues.
Administrator notes.

Use sortable tables and clear explanations.

Keep advanced information collapsible.

============================================================
22. ORDERING AND PLACEMENT
============================================================

Retain the existing shared allocation decision used by
storefront, checkout and provisioning.

For the requested game and rental configuration, check:

Commercial enablement.
Agent association.
Installation enabled.
OS compatibility.
Mandatory runtime and hardware requirements.
Fresh telemetry.
Approved resource requirements.
Existing workloads.
Customer commitments.
Pending order reservations.
Available physical disk space.
Configured resource allowances.

Within the selected geographical location, rank eligible
agents by remaining normalized resource headroom after
the proposed order.

Prefer the machine with the most suitable remaining
capacity, not simply the largest total RAM or CPU count.

Reuse the existing projected-pressure ranking where
appropriate.

Financial suitability may be displayed and used as a
secondary tie-breaker, but must not automatically block
sales.

Respect customer-selected geography.

Do not silently provision in another location.

Revalidate resource availability and reservations during
order configuration, cart, checkout and provisioning.

Do not expose internal operating costs or private machine
information to renters.

============================================================
23. MARKET INTELLIGENCE
============================================================

Research all supported games where possible.

Primary market metric:

Number of dedicated game servers.

Secondary metrics:

Responsive online servers.
Occupied servers.
Online players.
Average players per visible server.
Steam 30-day average.
Steam 30-day peak.

Potential sources:

Official master servers.
Community master servers.
GameTracker.
BattleMetrics.
Other established server directories.
SteamCharts.
Game-specific community statistics.

Useful research source:

https://github.com/dgibbs64/Master-Server-List

Previous research:

Urban Terror had approximately 275 master-listed servers
in the November 30, 2026 snapshot.

Do not confuse registered server counts with verified
online servers or paying customers.

Deduplicate overlapping sources where possible.

Retain source, date, coverage and confidence.

Unknown values must not become zero.

Distinguish Steam client applications from dedicated-server
installation App IDs.

Do not assign parent-game player counts to a mod as if
those counts directly measure the mod.

Use deterministic collection scripts where practical.

Respect source access policies and reasonable refresh
intervals.

Do not require repeated AI research for unchanged data.

============================================================
24. COMMERCIAL OPPORTUNITY AND RESOURCE STABILITY
============================================================

Provide separate sortable evaluation dimensions:

Market opportunity.
Infrastructure efficiency.
Resource stability.
Maintenance burden.
Financial viability.

Optionally provide a weighted opportunity index.

Example:

Dedicated server count / weighted resource cost.

Document its assumptions, weights and units.

Do not use a single index as an automatic retirement
decision.

A lightly populated legacy game can be commercially
attractive because of inexpensive, predictable resource
requirements.

A popular modern game may have greater revenue potential
but significantly higher workload variation.

Display the difference between:

Idle workload.
Typical workload.
Busy workload.
Reserved workload.
Estimated operating cost.

Our own hosting business wants to identify opportunities
such as inexpensive Urban Terror, Quake, Counter-Strike,
Unreal Tournament and other classic game hosting.

This is a provider strategy, not a mandatory GSE policy.

============================================================
25. INSTALLATION AND MAINTENANCE DIFFICULTY
============================================================

Maintain separate ratings for:

Installation.
Configuration.
Ongoing maintenance.

Suggested scale:

1 = Fully automated.
2 = Straightforward.
3 = Moderate.
4 = Difficult.
5 = Significant manual intervention.

Unknown remains Unknown.

Investigate:

SteamCMD reliability.
Authenticated downloads.
Required purchases/accounts.
Licensing keys.
Third-party registration.
Manual file acquisition.
Legacy dependencies.
Runtime versions.
External databases.
Community master-server replacements.
Mods and Workshop.
Multiple coordinated processes.
Companion applications.
Special networking.
Configuration complexity.
Update reliability.
Available documentation.

Record reasons and evidence for each rating.

Do not assume old games are difficult or new games are
easy.

Where practical, collect actual operational statistics:

Installation duration and result.
Update duration and result.
Startup failures.
Unexpected exits.
Manual intervention.
Administrator support time.

Distinguish automated elapsed time from human labor.

Allow optional setup fees and maintenance allowances
through existing billing functionality.

============================================================
26. WEBSITE AND PANEL DATA CONSOLIDATION
============================================================

Use one canonical versioned bundled resource dataset.

Generate the public website dataset from that source.

Do not independently maintain conflicting resource
estimates in PHP and JavaScript.

The Panel may additionally use:

Private measurements.
Approved profiles.
Private agent benchmarks.
Operating costs.
Administrator overrides.

Public exports must contain only appropriate generic
information.

Maintain shared calculation rules and test fixtures.

Given equivalent inputs, the Panel and website should
produce equivalent results within documented rounding
tolerances.

Update the public calculators to prioritize:

Simple game selection.
Hardware selection.
Estimated capacity.
Limiting resource.
Cost.
Selling price.
Expected margin.

Retain existing advanced benchmark tools.

The Panel Resource Planner should additionally support:

Comparing a game across all agents.
Comparing games on one agent.
Custom-machine purchasing analysis.
Mixed-game planning.

============================================================
27. EXAMPLE BUSINESS SCENARIOS
============================================================

CLASSIC GAME HOSTING:

A lightweight game may use only a few hundred MB of RAM
and minimal CPU and disk resources.

Many instances may fit on inexpensive hardware.

Even a small worldwide community can be valuable if
support requirements are low.

The system should identify this opportunity.

RESOURCE-INTENSIVE GAME:

Assume a $50/month VM can host only one instance of
a resource-intensive game.

At full commercial occupancy:

Standalone infrastructure cost = $50.

At 75% commercial occupancy:

Standalone infrastructure cost = $66.67.

At 67% target margin:

Suggested price is approximately $202.02.

These are illustrative assumptions, not measured Citadel
requirements.

If the market cannot support that price, the provider can:

Accept a lower margin.
Use different hardware.
Combine compatible workloads where safe.
Charge a premium.
Disable the game commercially.

Where sufficient data exists, distinguish conservative
single-game capacity cost from estimated proportional
mixed-workload cost.

Never remove the underlying GSE game support.

============================================================
28. IMPLEMENTATION PHASES
============================================================

PHASE 1:
Inventory existing resource data, telemetry, pricing and
allocation mechanisms. Identify duplication and gaps.

PHASE 2:
Consolidate game profiles, improve measurements, normalize
CPU and establish confidence/approval rules.

PHASE 3:
Implement shared capacity calculations and simplified
Panel/public website calculators.

PHASE 4:
Add machine operating costs, configurable margins,
commercial occupancy and cost calculations.

PHASE 5:
Implement resource pricing groups, Assign Prices,
checkbox-based bulk review, agent assignment and OS cleanup.

PHASE 6:
Integrate improved requirements with existing placement
decisions and financial warnings.

PHASE 7:
Add market intelligence and maintenance difficulty.

PHASE 8:
Validate, document and prepare coordinated releases.

Use concise progress documentation between phases.

Avoid rebuilding or reimplementing completed functionality.

============================================================
29. ACCEPTANCE TESTS
============================================================

RESOURCE DATA:

- Every imported game has an effective resource profile.
- Missing data uses identified conservative estimates.
- Exact game identities are preserved.
- Measured and estimated data remain distinguishable.
- Manual approvals are not silently overwritten.
- Game and sidecar usage is not double-counted.
- Different workloads and hardware are handled correctly.

CAPACITY:

- RAM, CPU, disk and other applicable bottlenecks work.
- Minimum single-thread performance is evaluated.
- Missing required data does not produce unlimited capacity.
- Theoretical and current additional capacity differ correctly.
- Existing workloads and reservations remain accounted for.
- Stopped customer commitments remain protected.

FINANCIAL:

- Initial default gross margin is 67%.
- Administrator can configure gross margin.
- Group/game overrides inherit correctly.
- Commercial occupancy is independently configurable.
- Unknown operating costs remain unknown.
- Margin, markup and payment fees calculate correctly.
- All pricing methods receive appropriate defaults.
- Minimum orders and discounts are evaluated.
- Competitor prices do not determine cost-based pricing.

BULK OPERATIONS:

- Individual row selection works.
- Select All works.
- Select None works.
- Filtered selection works.
- Pagination scope is clear.
- Individual field changes can be excluded.
- Existing overrides are protected by default.
- Only explicitly selected changes are applied.
- Preview matches actual changes.
- Stale or invalid changes are safely rejected.

CATALOG AND ORDERING:

- New agents inherit commercially enabled games.
- Disabled games remain disabled.
- Manual exclusions remain intact.
- Unsupported OS cleanup works.
- Automatic OS enforcement remains mandatory.
- Unpriced products cannot be purchased.
- Live resource restrictions remain enforced.
- Larger requested server sizes affect availability.
- Agent ranking considers remaining resource headroom.
- Customer geography is preserved.
- Existing subscriptions and invoices remain unchanged.

WARNINGS:

- Below-cost sales generate warnings but remain allowed.
- Below-target-margin warnings reflect effective settings.
- Notifications are deduplicated.
- Accepted warnings remain in history.
- Material changes can trigger new warnings.
- Financial approval cannot bypass technical restrictions.

MARKET AND MAINTENANCE:

- Server counts include source, date and confidence.
- Missing counts are not treated as zero.
- Duplicate variants do not inflate market counts.
- Difficulty ratings include reasons.
- Manual labor is distinguished from automated elapsed time.

CALCULATORS:

- Basic interface is straightforward.
- Limiting resource is clearly identified.
- Website and Panel calculations agree.
- Private costs are never published.
- Advanced benchmark functionality remains available.

REGRESSIONS:

- Existing native and Docker resource reporting works.
- Existing game configurations remain supported.
- Existing pricing modes remain compatible.
- Existing billing and checkout remain operational.
- Existing website customization remains intact.
- Existing XML synchronization remains intact.

============================================================
30. SECURITY AND DEVELOPMENT RULES
============================================================

Follow repository instructions.

Use working as final integration branch.

Preserve concurrent work.

Keep code simple and readable.

Reuse existing functions, tables and configuration systems.

Do not introduce GSE, GSP or OGP prefixes into new function
or database table names.

Preserve existing compatibility identifiers.

Use established schema migrations.

Update install/gse_panel.sql when required.

Do not introduce cron jobs.

Reuse existing polling and supervision mechanisms.

Enforce:

Administrative authorization.
CSRF protection.
Input validation.
Safe numeric limits.
Transactional updates.
Concurrency protection.
Private financial data protection.

Bulk actions must never delete existing customer homes.

Bulk prices must never rewrite historical invoices.

Validate external data before use.

Do not deploy without authorization.

============================================================
31. DOCUMENTATION AND FINAL REPORT
============================================================

Update relevant:

CHANGELOG.md
docs/TODO.md
docs/WORKLOG.md
docs/RESOURCE_ALLOCATION.md
docs/plans/COMMERCIAL_INTELLIGENCE_PROGRESS.md

Provide a concise administrator guide explaining:

Resource profiles.
Measured versus estimated data.
Hardware capacity.
Agent operating costs.
Commercial occupancy.
Configurable gross margin.
Pricing groups.
Assign Prices.
Bulk selection and overwrite review.
Competitor comparisons.
OS cleanup.
Financial warnings.
Market opportunity.
Maintenance difficulty.

Final report:

Existing functionality reused.
Changes completed.
Files and schema changes.
Resource data coverage.
Known missing information.
Tests passed and failed.
Remaining blockers.
Deployment readiness.

Avoid lengthy repeated implementation summaries.

============================================================
32. DEFINITION OF DONE
============================================================

A provider installs GameServer Engine.

Registers hosting agents.
Enters machine operating costs.
Runs available benchmarks.
Chooses games to sell.
Configures target gross margin and pricing groups.
Assigns default prices.
Selects exactly which changes to apply.
Reviews technical and financial warnings.
Publishes its commercial offerings.

GSE understands game resource requirements and machine
capabilities.

GSE calculates estimated hosting density and costs.

GSE recommends prices without removing commercial control
from the administrator.

The platform supports both inexpensive legacy hosting and
premium resource-intensive games.

The public website and Panel provide understandable,
consistent capacity-planning tools.

Existing functionality remains intact.

The platform supports the games.
The hosting provider makes the business decisions.

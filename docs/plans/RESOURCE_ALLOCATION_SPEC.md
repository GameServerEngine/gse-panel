PROJECT: GameServer Engine (GSE)
TASK: Consolidate and implement proactive game resource allocation management
BRANCH: working
IMPLEMENTATION: Claude Sonnet, medium reasoning
VALIDATION: Claude Haiku or Sonnet as appropriate
(Owner specification, received 2026-11-30. This file is the reference for the resource allocation work.)

============================================================
1. OBJECTIVE
============================================================

Create a centralized, proactive resource allocation system that determines which games can be installed on which remote agents.

The primary objectives are:

- Prevent selling games that a remote agent cannot adequately support.
- Identify resource restrictions BEFORE a customer attempts to order.
- Automatically notify administrators when a game becomes unavailable because of resources.
- Allow administrators to review, adjust or accept restrictions.
- Manage all resource requirements and allocation permissions from ONE administrative page.
- Eliminate conflicting resource settings and calculations across the panel.
- Learn from actual game resource consumption without automatically trusting unreliable measurements.
- Preserve administrative control over all allocation decisions.

The system should help administrators maximize the utilization of their hosting infrastructure without overloading it.

============================================================
2. EXISTING CODE AND INVESTIGATION
============================================================

Repository: GameServerEngine/gse-panel
Development checkout: /home/dev/projects/gse-panel

Review the existing implementation before making changes:

modules/billing/admin_catalog.php
modules/billing/admin_locations.php
modules/billing/includes/catalog_admin.php
modules/billing/includes/placement_store.php
modules/billing/includes/placement_estimate.php
modules/billing/includes/placement_capacity.php
modules/billing/includes/storefront_locations.php
modules/billing/includes/configuration_quote.php
modules/billing/includes/catalog_storefront.php
modules/billing/serverlist.php
modules/billing/order.php
modules/status_history/poller.php
includes/resource_model.php
includes/agent_event_log.php
modules/notifications/ntfy_helpers.php
modules/notifications/ntfy_admin.php

Existing database tables include: billing_config, catalog_offer, placement_hold, placement_host, placement_profile, status_sample, game_sample, agent_resource_snapshots, notification, notification_recipients.

Previous read-only investigation identified:

- Estimated placement currently loads global resource allowances.
- Strict placement also loads global resource allowances.
- storefront_load_headroom() selects the first configuration row rather than explicitly resolving the appropriate configuration.
- The storefront and placement engine have conflicting behavior regarding missing or stale resource measurements.
- Unknown game families can currently have zero estimated resource requirements.
- The Windows agent does not correctly report disk capacity.
- Some Windows game process measurements appear unreliable.
- Some container measurements do not contain a game identifier.
- The Game Catalog location summary can report an entire location unavailable when only one host has an issue.
- Existing resource_model.php functionality already calculates peak usage, P95 usage, occupancy and measurement confidence.
- The status history poller already collects agent resource information through an existing background service.

Verify these findings against the current working tree.

There were existing uncommitted changes associated with catalog availability and OS compatibility. Preserve those changes and coordinate with any ongoing jobs. (Note 2026-11-30: those changes are now committed and released in panel 2.35.5: storefront uses status_sample, OS rule via includes/catalog_os.php, snapshots refreshed by each status report.)

Do not unnecessarily replace existing functionality that can be corrected or extended.

Additional finding 2026-11-30: catalog_agent_os() returns 'any' for an agent whose server_os is empty or unknown, which then matches every game. Unknown must not pass (see section 17).

============================================================
3. ONE CENTRAL ADMINISTRATIVE PAGE
============================================================

The Billing -> Game Catalog page shall be the SINGLE authoritative administrative location for managing resource allocation.

All resource allocation settings must be accessible from this page.

Do not require administrators to navigate to Remote Agents, Locations, Notifications administration or another configuration page to resolve a game resource restriction.

Other pages may display resource information, graphs, allocation status and links back to the Game Catalog. They must not maintain independent or conflicting allocation settings.

Organize the Game Catalog into the following sections:

A. Resource allocation dashboard
B. Global resource defaults
C. Remote agent resource allowances
D. Individual game resource requirements
E. Individual game-on-agent allocation rules

These can be collapsible sections or expandable rows on the existing page. Keep the interface simple and consistent with the existing panel.

============================================================
4. RESOURCE ALLOCATION DASHBOARD
============================================================

At the top of the Game Catalog, provide an administrative summary containing:

- Games available for installation.
- Games restricted by resources.
- Restrictions requiring administrative review.
- Restrictions already reviewed and accepted.
- Remote agents with insufficient or unreliable resource information.
- Games using default resource estimates.
- Games using administrator-defined requirements.
- Games using approved measured requirements.

Provide a table of resource restrictions with: Game, Location, Remote agent, Restriction reason, Required resources, Available resources, Projected utilization, Configured allocation limit, Administrative review status, Review action.

Allow filtering by: Game, Remote agent, Location, Resource type, Pending review, Accepted restriction, Available.

Pending reviews should appear prominently.

Selecting Review should expand or open the relevant game and remote agent allocation section within the Game Catalog.

============================================================
5. DEFAULT GAME RESOURCE REQUIREMENTS
============================================================

Not all games have the same resource requirements.

Implement configurable default resource requirements for games that do not yet have reliable resource measurements.

Use the existing game-family estimates where available. Also provide a configurable fallback for games that do not match any existing game family.

A game without measurement data must not automatically be assigned zero resource requirements.

Resource requirements should include:
- Base RAM requirement.
- Additional RAM per player slot.
- Base CPU requirement.
- Additional CPU requirement per player slot.
- Installed disk space.
- Installation and update staging space where applicable.

Reuse existing game-family estimation functionality. Do not create another independent estimation engine.

The administrator must be able to see and manage the default values from the Game Catalog.

Clearly identify when a game is using: General fallback defaults; Game-family defaults; Administrator-defined requirements; Approved measured requirements.

Do not make all games unavailable simply because they have not been measured. Use reasonable, nonzero defaults that can subsequently be reviewed and adjusted.

============================================================
6. INDIVIDUAL GAME RESOURCE REQUIREMENTS
============================================================

Each game must have an editable resource requirements section.

Display: Current effective RAM requirement; Current effective CPU requirement; Current effective disk requirement; Per-player resource requirements; Source of each requirement; Available measured resource information; Measurement confidence; Number of samples; Number of measured game instances; Player occupancy during measurements; Peak consumption; P95 consumption; Date of latest measurements.

Provide the following requirement modes:
1. DEFAULT: Use the applicable game-family or general fallback defaults.
2. MANUAL: Use administrator-defined resource requirements.
3. MEASURED: Use measured resource requirements explicitly reviewed and approved by an administrator.

Allow individual fields to inherit defaults or use overrides where practical.

Provide actions: Save requirements; Reset to defaults; Review measured requirements; Approve measured requirements.

Changing an individual game's requirements must immediately recalculate its availability on every applicable remote agent.

Do not automatically replace configured requirements with raw measured values. Measurements may be inaccurate, may represent an idle server, or may not reflect full player occupancy.

Use existing resource_model.php functionality wherever possible.

============================================================
7. RESOURCE ALLOWANCE SETTINGS
============================================================

Resource requirements and resource allowances are different things.

RESOURCE REQUIREMENTS: What a game is expected to consume.
RESOURCE ALLOWANCES: How much of a remote agent's resources the administrator permits the allocation engine to use.

Support the following allowance scopes:

A. GLOBAL: Default maximum projected utilization for all agents and games. Initial existing defaults: CPU 70%, RAM 70%, Disk 85%. Preserve existing configured values during migration.
B. PER GAME: Override allocation allowances for a particular game across eligible agents.
C. PER REMOTE AGENT: Override allocation allowances for all games on a particular remote agent.
D. PER GAME ON A PARTICULAR REMOTE AGENT: Override allocation allowances for a particular game on a specific remote agent. Example: DayZ on game3 may use an 85% RAM allowance while all other games on game3 retain their existing limits.

All four scopes must be managed from the Game Catalog.

Use the following precedence independently for each resource:
1. Game-on-agent override.
2. Remote agent override.
3. Game override.
4. Global default.

Provide an Inherit option for each override. Clearly display where each effective allowance originates. Use sliders with numerical percentage displays where appropriate. The administrator must be able to preview the effect of a change before saving it.

Disk space is a hard physical requirement. No allowance or administrator override may authorize installation when the required physical disk space, including applicable staging requirements, is unavailable.

CPU and RAM allowances represent configurable allocation policy, not unlimited physical capacity.

============================================================
8. SINGLE RESOURCE ALLOCATION ENGINE
============================================================

There must be ONE authoritative allocation decision.

The following components must all use the same decision logic: Game Catalog; Resource allocation dashboard; Storefront game list; Storefront location selection; Order processing; Invoice reservations; Provisioning; Administrative notifications.

Do not maintain multiple implementations that independently determine whether a game can be installed. Correct the original placement code instead of adding another competing resource allocation layer.

The allocation decision must consider: Game enabled status; Offer enabled status; Remote agent enabled status; Remote agent installation permissions; Location enabled status; Operating system compatibility; Requested player slots; Latest valid agent resource measurements; Existing resource utilization; Outstanding order reservations; Existing customer resource commitments; Effective game resource requirements; Effective resource allowances; Physical disk requirements; Measurement validity and freshness.

Return structured decision information internally. Include: Allowed or refused; Stable machine-readable reason codes; Human-readable reasons; All applicable resource failures; Total host resources; Current utilization; Reserved resources; Committed resources; Requested additional resources; Projected utilization; Effective resource limits; Source of resource requirements; Source of resource limits; Measurement timestamp; Measurement confidence.

Retain compatibility with existing callers where practical.

All resource refusals must be explainable. Do not silently refuse a game without showing the administrator why.

============================================================
9. PROACTIVE RESOURCE RESTRICTION DETECTION
============================================================

This is a PRIMARY REQUIREMENT.

An administrator must know that a game cannot be installed BEFORE a customer attempts to order it. Do not depend on storefront visits or customer order attempts to detect restrictions.

Use the existing status history poller: modules/status_history/poller.php

After the panel receives and stores an agent resource report, evaluate the enabled game offers associated with that remote agent. Evaluate each offer using the same placement engine used during ordering. Use the minimum supported order size to determine whether a game is generally available.

Where practical, also calculate the maximum number of player slots currently supportable. A game might support a 10-player order but not a 100-player order. Display this distinction rather than unnecessarily marking the entire game unavailable.

Also trigger immediate reevaluation when: An administrator changes resource requirements; An administrator changes allocation allowances; An administrator approves measured requirements; An administrator enables or disables an offer; An administrator changes installation permissions; A reservation is created, released or expires; A game server is provisioned or removed.

Use the next existing poll cycle as a fallback for events without an existing immediate hook.

Do not introduce cron jobs.

Avoid unnecessary repeated database queries or evaluation of unrelated remote agents.

A failure in the allocation notification process must not terminate the status poller.

============================================================
10. ADMINISTRATIVE REVIEW WORKFLOW
============================================================

When a previously available game becomes restricted because of resources, automatically create a Yellow administrative notification. Newly discovered resource restrictions must also generate an initial review notification.

The notification must contain: Game name; Remote agent name; Location; Resource restriction reason; Current resource utilization; New game resource requirement; Outstanding reservations; Projected utilization; Configured resource allowance; Direct link to the affected Game Catalog allocation section.

The notification must lead directly to the affected game and remote agent. The administrator must be able to complete the entire review from that screen.

Provide the following actions:
A. ADJUST GAME REQUIREMENTS: Change the game's estimated resource consumption.
B. ADJUST GAME ALLOWANCE: Change the resource allowance for that game.
C. ADJUST AGENT ALLOWANCE: Change the resource allowance for the remote agent.
D. ADJUST GAME-ON-AGENT ALLOWANCE: Change the resource allowance only for that game on that remote agent.
E. ACCEPT RESTRICTION: The administrator confirms that preventing installation is correct under the current circumstances.
F. RESET TO INHERITED SETTINGS: Remove an override and return to the applicable inherited settings.

Show the expected result of changes before saving. Record the administrator responsible, the changes made and the review timestamp.

============================================================
11. ACCEPTING A RESOURCE RESTRICTION
============================================================

Accepting a restriction is NOT the same as making the game available. The administrator may determine that the allocation engine is correct and that the game should remain unavailable.

Example: DayZ cannot be installed on game3 because insufficient RAM is available. The administrator reviews the information and agrees that no additional DayZ servers should be installed and selects Accept Restriction.

The result must be:
- DayZ remains unavailable on game3.
- The resource restriction remains enforced.
- The restriction is marked Reviewed / Accepted.
- The active notification is cleared.
- The original notification remains in notification history.
- The review remains visible in the Game Catalog.
- The administrator is not repeatedly notified about the same accepted restriction.

Provide an optional administrative note explaining why the restriction was accepted.

Accepting a restriction must never: Bypass resource validation; Enable prohibited installations; Delete notification history; Prevent future automatic availability when resources become sufficient; Permanently silence unrelated or materially changed restrictions.

If the resource condition clears, automatically remove the restriction. If it subsequently returns, generate a new notification. If the restriction changes materially, such as an additional resource failing or the affected allocation policy changing, reopen administrative review. Do not reopen accepted restrictions merely because normal resource utilization fluctuates while the same restriction remains in effect.

============================================================
12. RESTRICTION AND NOTIFICATION LIFECYCLE
============================================================

Use clear administrative states: AVAILABLE, PENDING REVIEW, ACCEPTED RESTRICTION. Separately retain historical resolution information.

Example lifecycle:
AVAILABLE -> Resource restriction detected -> PENDING REVIEW -> Yellow notification generated
Administrator adjusts allocation settings: PENDING REVIEW -> Settings changed -> Immediate reevaluation -> AVAILABLE, if all checks pass -> Active notification cleared -> Historical notification retained
Administrator accepts restriction: PENDING REVIEW -> ACCEPTED RESTRICTION -> Installation remains prohibited -> Active notification cleared -> Historical notification retained
Resources later become available: ACCEPTED RESTRICTION -> AVAILABLE -> Restriction automatically resolved
Resources subsequently become insufficient: AVAILABLE -> PENDING REVIEW -> New Yellow notification generated

If an administrator adjusts settings but the restriction remains: Show the new evaluation results; Keep the restriction pending review until it is explicitly accepted or resolved; Do not silently clear unresolved restrictions.

An administrator may mark a notification as read without accepting the underlying resource restriction. Reading, accepting and resolving are separate actions.

============================================================
13. NOTIFICATION DELIVERY
============================================================

Reuse the existing notifications module. Use: In-panel notifications; Existing ntfy integration; Existing email integration where configured. Notifications must function with ntfy disabled.

Severity:
BLUE: Informational events, including restored capacity where enabled.
YELLOW: Resource restriction requiring administrative review.
RED: A critical allocation failure, such as a paid order that cannot be provisioned.

Prevent duplicate notifications. Use a persistent restriction identity based on: Game, Remote agent, Stable restriction reason. Do not deduplicate using changing human-readable messages or numerical utilization values.

Maintain one active review for the same unresolved restriction. Multiple affected resources may be grouped into a single administrative notification where practical.

Do not send a notification on every poll or every storefront visit. Accepted restrictions must not generate periodic reminder notifications unless explicitly configured by an administrator.

When a restriction is accepted or resolved: Remove it from the current active notification list; Preserve it in historical notifications; Record how and when it was closed.

Reuse or extend the existing notification lifecycle rather than creating another notification subsystem.

============================================================
14. GAME ALLOCATION PREVIEW
============================================================

Within each game's allocation section, display every relevant remote agent.

Example:
GAME: DayZ   REMOTE AGENT: game3   LOCATION: Kansas City
RAM:
Total RAM:                   20.00 GB
Current RAM usage:            9.80 GB
Outstanding reservations:     0.00 GB
Example new game requirement: 6.51 GB
Projected RAM usage:         16.31 GB
Projected utilization:       81.55%
Current allowance:           70.00%
Result: RAM allowance exceeded.

The 6.51 GB figure is an example observed requirement, not necessarily the currently approved production requirement. The actual calculation must use the effective configured requirement for the requested player slots.

Display CPU and disk calculations in the same manner. Provide adjustable allowance sliders and resource requirement fields. Allow the administrator to preview the result of changing the RAM allowance from 70% to 85%. The example RAM calculation should then pass. However, the overall allocation must remain unavailable if CPU, disk, telemetry validity or another mandatory condition fails.

Clearly display: Current result; Proposed result; Remaining allocation capacity; Resource causing the restriction; Current requirement source; Current allowance source; Administrative review status.

Provide a link to existing detailed resource history charts if further investigation is needed.

============================================================
15. AUTOMATIC GAME HOST SELECTION
============================================================

When multiple eligible remote agents exist within the customer's selected location, evaluate all compatible agents. Do not mark an entire location unavailable simply because one remote agent cannot accommodate the game. The location remains available if at least one enabled, compatible agent passes all allocation checks.

Among qualifying agents, choose an appropriate host based on projected utilization and the effective allocation allowances. Use a simple deterministic selection method. Prefer the agent with the lowest projected pressure on its most constrained resource, with a stable tie-breaking rule.

Preserve the customer's selected location. Do not silently allocate a customer to another geographical location.

Reserve resources before finalizing the order. Reevaluate under the existing transactional host locking mechanism to prevent simultaneous orders from consuming the same available capacity.

============================================================
16. EXISTING CUSTOMER RESOURCE COMMITMENTS
============================================================

Do not determine available capacity solely from instantaneous host usage. A stopped customer game server may still require resources when restarted. Outstanding reservations and existing customer game servers must be considered.

Review how existing customer resource commitments are represented. Avoid double-counting resources already reflected in the agent's reported utilization. For example:
- Running game consumption may already be included in host RAM usage.
- Stopped servers may require additional RAM and CPU capacity when restarted.
- Installed games already consume disk space reflected in host disk usage.
- Uninstalled reserved orders require additional disk space.
- Running games may require additional capacity as player occupancy increases.

Implement or document a consistent accounting method that distinguishes current physical utilization from additional outstanding commitments. Do not simply add all historical or configured game requirements to current host usage.

Verify reservation expiry and lifecycle behavior. Prevent reservation gaps between order processing, provisioning and the next agent status report.

============================================================
17. RESOURCE MEASUREMENT VALIDITY
============================================================

All remote agent resource information must come from the agent itself. Never query Proxmox or another hypervisor to determine hosting capacity.

Investigate and correct the known reporting problems:
1. Windows agent missing disk capacity.
2. Windows agent measuring launcher or wrapper processes instead of actual game processes.
3. Container measurements missing game identifiers.

Coordinate changes with existing agent development jobs. Do not automatically approve unreliable measurements.

Distinguish: Unknown game resource requirements; Missing host measurements; Stale host measurements; Invalid host measurements; Actual resource exhaustion.

An unknown game requirement should use configurable fallback estimates. An unknown host resource capacity must not be treated as unlimited capacity. In particular, unknown physical disk capacity must not silently pass a new game installation check.

Use host-level telemetry warnings to avoid generating hundreds of duplicate game notifications when an agent has a reporting problem. Once valid information becomes available, automatically reevaluate the affected offers.

============================================================
18. MEASURED RESOURCE REQUIREMENTS
============================================================

Reuse existing game_sample and resource_model.php functionality.

Develop a review process that compares: Current estimates; Actual peak resource usage; P95 resource usage; Player occupancy; Installed disk usage; Number of samples; Measurement age; Game build; Operating system; Measurement method; Confidence.

Recommend resource requirements based on sufficiently reliable data. Allow administrators to approve measured requirements from the Game Catalog.

Do not automatically lower game requirements based on: Idle game servers; A single measurement; Incorrect process identification; Unknown player occupancy; Unidentified game builds; Incompatible operating systems; Incomplete measurements.

Where sample retention is insufficient for meaningful review, reuse existing historical aggregation or improve it without unnecessarily retaining unlimited raw data.

A new game build may require reevaluation of an approved measurement profile.

============================================================
19. DATABASE DESIGN
============================================================

Reuse existing database tables wherever practical.

Suggested structure:
billing_config: Global defaults and per-game resource allowances.
placement_limits: Remote agent and game-on-agent resource allowance overrides.
placement_requirements: Manual game resource requirements and requirement source configuration.
placement_profile: Existing approved measured resource profiles.
placement_alert: Persistent resource restriction and administrative review state.
placement_hold: Existing order reservation tracking.

The placement_alert structure should support: Game identifier; Remote agent identifier; Stable reason code; Current restriction state; Structured allocation decision details; First detected timestamp; Last evaluated timestamp; Notification identifier; Reviewed by; Reviewed timestamp; Administrative review note; Resolution timestamp.

Enforce uniqueness for the current restriction identity. Preserve prior restriction and notification history when a restriction is reopened. Track configuration changes sufficiently to explain administrative allocation decisions.

These table names are proposed, not mandatory. Examine the current schema before introducing new tables. Reuse existing structures if they can cleanly satisfy the requirements.

Core database schema changes must be included in install/gse_panel.sql. Also implement the supported database update path. Do not introduce independent core-module installation queries. Preserve existing configuration values and approved profiles during migration.

============================================================
20. CODE QUALITY AND PROJECT RULES
============================================================

The code must remain readable by beginner programmers. Fix original code rather than layering additional workarounds over it. Avoid unnecessary abstraction and dependencies. Use descriptive function and variable names. Do not introduce GSE, GSP or OGP prefixes in new table, function, constant or variable names. Use existing authentication, administrative authorization and CSRF protections. Validate all configuration values server-side. Use prepared statements where appropriate. Keep the user-facing interface simple.

Maintain separation between: Allocation calculations; Configuration persistence; Administrative presentation; Notification delivery.

There must be one authoritative allocation policy, not multiple competing resource checks.

Document timestamps in US Central time when presenting administrative dates.

============================================================
21. IMPLEMENTATION ORDER
============================================================

Use small, focused implementation jobs.

PHASE 1: Review current code, schema, existing jobs and working tree. Identify every independent resource allocation check and configuration source.
PHASE 2: Unify allocation calculations. Implement effective game requirements and scoped resource allowances. Correct conflicting storefront availability logic.
PHASE 3: Consolidate all allocation management into the Game Catalog. Implement allocation dashboard, defaults, game requirements, remote agent allowances and game-on-agent overrides.
PHASE 4: Implement proactive restriction detection using the existing status poller. Implement administrative review, acceptance and resolution. Integrate existing notifications.
PHASE 5: Integrate measured resource requirements and administrative approval. Coordinate required agent reporting corrections.
PHASE 6: Review existing customer commitments, reservation accounting and automatic host selection.
PHASE 7: Perform comprehensive testing and documentation.

Do not overwrite unrelated work currently in progress.

============================================================
22. REQUIRED ACCEPTANCE TESTS
============================================================

1. A game without measured data uses configurable defaults.
2. An unidentified game family uses nonzero fallback requirements.
3. An individual game requirement override takes precedence over defaults.
4. A global resource allowance applies when no override exists.
5. A game allowance override applies correctly.
6. A remote agent allowance override applies correctly.
7. A game-on-agent allowance overrides all less-specific allowances.
8. Individual resource fields correctly inherit settings.
9. A resource restriction is detected without any customer visiting the storefront.
10. The restriction generates an administrative Yellow notification.
11. Repeated status polls do not generate duplicate notifications.
12. The notification opens the correct game and remote agent within the Game Catalog.
13. The administrator can adjust requirements from that screen.
14. The administrator can adjust all applicable allocation allowances from that screen.
15. Changes are previewed before saving.
16. Saving changes immediately recalculates availability.
17. A resolved restriction clears the active notification.
18. Accepting a restriction clears the active notification without enabling installation.
19. Accepted restrictions remain visible in the Game Catalog.
20. Historical notifications are preserved.
21. Accepted restrictions do not repeatedly generate warnings.
22. A restriction that clears and subsequently returns generates a new warning.
23. A materially changed restriction reopens administrative review.
24. Insufficient physical disk space cannot be overridden.
25. Missing disk information is not interpreted as unlimited disk space.
26. Unreliable game measurements cannot silently replace approved requirements.
27. Existing customer commitments are considered without double-counting usage.
28. Simultaneous orders cannot overallocate the same host resources.
29. Operating system compatibility is enforced.
30. A location remains available when at least one compatible host qualifies.
31. Storefront, ordering, provisioning and Game Catalog decisions agree.
32. Administrative notifications work when ntfy is disabled.
33. A paid order that cannot be provisioned generates a Red notification.
34. An accepted restriction automatically clears when capacity becomes available.
35. Existing status polling continues normally if notification delivery fails.
36. Existing database configuration survives the update.
37. Reading a notification does not automatically accept the restriction.
38. Changing a game-specific allowance does not affect unrelated games.
39. The minimum supported order size determines general availability, while larger orders receive their own resource evaluation.
40. No administrative resource setting exists on another page that conflicts with the Game Catalog.

============================================================
23. DOCUMENTATION AND GIT
============================================================

Update CHANGELOG.md, docs/TODO.md and relevant billing and resource allocation documentation.

Each corrected issue must have a plain-language changelog entry containing: Issue title; Cause; Correction.

Document: Allocation decision formula; Configuration precedence; Default requirements; Measured requirement approval; Administrative restriction acceptance; Notification lifecycle; Resource commitment accounting; Remaining limitations.

Work on the working branch only. Preserve unrelated changes. Use the established testing and release procedures. Do not independently deploy to production without authorization.

============================================================
24. DEFINITION OF DONE
============================================================

An administrator should be able to open the Game Catalog and immediately determine: Which games can be installed; Which games cannot be installed; Which remote agents are affected; Why an installation is prohibited; What resource requirements are being used; Whether those requirements are estimated, manual or measured; What allocation allowances are being applied; How much capacity remains; Which restrictions require administrative review; Which restrictions have already been reviewed and accepted.

The administrator must be able to adjust or accept the restriction without leaving that administrative screen.

The system must identify restrictions proactively. Customers should not be the mechanism by which administrators discover resource allocation problems.

All storefront and order processing decisions must reflect the same authoritative resource allocation system.

At completion, provide a report of: Changes implemented; Files modified; Database changes; Tests performed and results; Remaining issues; Agent-side dependencies; Any deviations from these requirements; Deployment readiness.

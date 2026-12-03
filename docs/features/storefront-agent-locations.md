# Independent storefront agent locations

## Request and scope
Owner: Codex. Make each remote agent its own Game Catalog location and grid column, preserve city/region gates, and clear only enabled OS-mismatched offers. No live panel, live database, deploy, commit or push is authorized.

Branch/worktree: `working`, `/home/dev/projects/gse-panel`. Baseline: the existing working tree at task start.

## Acceptance criteria
1. Agents in one city have separate toggles, status rows and grid columns.
2. City and region switches remain higher-level placement gates.
3. The new agent storefront flag defaults on and is schema-guarded before migration.
4. Disabled wrong-OS offers do not appear as mismatches; enabled mismatches can be disabled without deleting rows.
5. Focused tests and PHP lint pass; no live mutation occurs.

## Checkpoints
### 2026-12-02 UTC — Codex — implementation
Read repository instructions, TODO, WORK_STATUS, catalog admin, placement, storefront location/catalog, order, server list, migration conventions and bulk action tests. Confirmed `install_enabled` means accepting installs and `remote_servers.enabled` is host availability, so neither was reused. Added `storefront_enabled`, per-agent grid/bar handling, placement/storefront propagation, mismatch filtering and bulk-disable action, migration, changelog and focused regression assertions. No deployment, live database access, commit or push.

## Remaining work
Run the complete `modules/billing/tests` suite and review any order-page fixture failures caused by the new per-agent location shape. Then hand off the uncommitted working tree for review.

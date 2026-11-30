# Active work status

Updated: 2026-11-29 UTC. See project TODO and permanent engineering history for additional detail.

Selected feature: ntfy redesign.

| Feature | Status | Checkout | Next action |
|---|---|---|---|
| [ntfy redesign: optional, panel-only publishing, customer read tokens, admin levels](features/ntfy-redesign.md) | Code and tests done on `working` (Claude); live switch-over not done | working | Owner/Claude: follow the live steps in docs/NTFY.md on core |
| [Agent parity: events, lifecycle audit, old stats database, old code](features/agent-parity.md) | In progress (Claude) | working in all three repos, not pushed | Open old-code items in docs/TODO.md (diag RPCs, Windows lock_additional_files, addons rsync_progress, agent RPCs without a caller); the sweep is committed on `working` |
| [Resource Intelligence and placement](features/resource-intelligence.md) | Panel 2.34.0 deployed; limited pilot availability correction implemented; real calibration pending | working/testing | Agent updates, calibration, profile approval and live order validation |
| [Automatic agent deployment](features/automatic-agent-install.md) | Simplified to one form 2026-11-29 (no jump host, no confirm page, root or sudo password, --reinstall); production 2.34.1 had the first version | working/testing | Install game4 (VM131, 15.204.131.197) from the production panel with the new form after the release |

Resource allocation (spec docs/plans/RESOURCE_ALLOCATION_SPEC.md), phases 1-2 done on `working` 2026-11-30 (Claude): one decision, effective requirements, scoped allowances. Next: phase 3 Game Catalog screens. Notes: docs/plans/RESOURCE_ALLOCATION_PROGRESS.md.

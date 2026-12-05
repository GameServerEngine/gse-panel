# Game knowledge acquisition and storefront documentation

- Owner/actor: Codex. Branch: `working`. Baseline: `73412f13fd2778db038922dc15e35a35b3e8edc4`.
- Scope: measured XML/facts coverage, resumable source research, and a private read-only knowledge interface. No release or deployment.
- Dependency: live catalog offers require an installed database. The checked-in report measures XML, facts and source evidence; it does not pretend database offer state is available offline.

## Log

- 2026-12-05 UTC, Codex: inspected existing facts, XML parser, reference inventory, storefront docs route and Ask AI retrieval. Added coverage/research tooling, source manifest/prompt, MCP adapter and an evidence notice was planned for public game details. No network fetch was performed; external corpus acquisition remains incomplete.
- Next: run the CLI against a permitted raw-artifact directory, pin revisions/licenses, import normalized pilot summaries for Urban Terror/Arma2OA/GoldSrc/Source, then re-run coverage and browser tests.
- 2026-12-05 UTC, Codex follow-up: extended the reader to accept schema 1 as legacy/unverified and schema 2 with source-record resolution; tightened the public publish bar so ports require explicit reviewed completeness and resolved evidence; added bounded read-only MCP tool definitions for game/source/framework lookups. The shared storefront renderer exists but `modules/billing/docs.php` and its parser are owner-read-only (`leroy:dev`, 0640), so direct-route replacement remains blocked. No game-configs files, installs, deployment, or external corpus acquisition were performed.
- 2026-12-05 UTC, Codex resume: permissions were restored to group-writable (`0660`). Integrated the shared renderer into billing game and legacy view routes, added an early Apache rewrite for direct legacy game pages, emitted `X-Robots-Tag` and robots meta for unpublished facts, removed inclusion of legacy guide PHP, and wired schema-2 source version/checked metadata into Ask AI. Fixture tests and the real MCP initialize/tools/list/tools/call handshake pass. Framework lookup remains empty because the parallel corpus job is not complete.

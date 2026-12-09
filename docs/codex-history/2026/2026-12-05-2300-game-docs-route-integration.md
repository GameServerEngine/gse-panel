# Task

## User Request

Resume gp-16 from the saved prompt and complete the billing and legacy game documentation integration, fail-closed public publishing, Ask AI schema-2 wiring, MCP validation, tests, and commit without changing game-configs or deploying.

## Problem

Billing `docs.php` rendered generic XML-derived values and included legacy per-game PHP guides. Direct `/docs/<game>/index.php` paths bypassed the shared evidence policy.

## Root Cause

The route had no shared game-knowledge renderer or publish-bar gate, and `.htaccess` passed existing documentation files through before any route mapping.

## Repositories Inspected

- Panel: `/home/dev/projects/gse-panel`
- Game-configs was not modified or inspected for changes.

## Files Read

Saved prompt, workspace AGENTS instructions, TODO/WORK_STATUS, feature record, `docs.php`, game knowledge reader, parser, assistant catalog/tools, MCP adapter, billing `.htaccess`, and existing game knowledge tests.

## Files Changed

- `modules/billing/includes/game_knowledge_renderer.php`
- `modules/billing/docs.php`
- `modules/billing/.htaccess`
- `modules/assistant/assistant_tools.php`
- tracking and this history record

## Architecture Decisions

Schema 1 remains readable but unpublished. Schema 2 requires the existing evidence publish bar, including explicit reviewed port completeness, resolved sources, and a confirmed known-issue fix. The public renderer emits only escaped, source-backed fields and never includes legacy guide PHP. Framework MCP lookup reports the actual empty corpus state.

## Validation Performed

- PHP lint for changed PHP files.
- `php tests/game_knowledge_test.php` passed.
- `php modules/assistant/tests/assistant_game_facts_test.php` passed.
- Game reference parser and coverage tests passed.
- Real MCP stdio JSON-RPC initialize, tools/list, and list_game_frameworks calls passed.
- Renderer fixture output confirmed unpublished content has no generic guide or GSE placeholder text.
- Permissions verified `0660 leroy:dev` for `docs.php` and `game_reference_parser.php`.

## Git Commits

Repository

Commit

Hash

09d9bfb7

## Remaining Work

Owner review, permitted game-configs research/import, and a substantive framework corpus. No production deployment was performed.

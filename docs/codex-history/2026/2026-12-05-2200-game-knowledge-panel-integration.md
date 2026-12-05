# Task

## User Request

Follow-up to commit d8aa3e87: integrate schema-2 game knowledge into the panel with a backward-compatible reader, strict public publish bar, shared storefront renderer, AI/MCP lookups, fixtures/tests, and no production release. Do not modify game-configs.

## Problem

The existing reader and coverage report treated schema-1 facts and non-empty port arrays as stronger evidence than they are. Public storefront route integration also requires owner-writable legacy files.

## Root Cause

Schema-2 source IDs/completeness and framework corpus lookups were not represented in the panel adapter, while the route files are mode 640 and owned by leroy.

## Repositories Inspected

Panel `/home/dev/projects/gse-panel`; game-configs was not modified or used as a writable target.

## Files Read

`AGENTS.md`, `../AGENTS.md`, `docs/TODO.md`, `docs/WORK_STATUS.md`, `docs/features/game-knowledge-acquisition.md`, `includes/game_knowledge.php`, `modules/billing/docs.php`, `modules/billing/includes/game_reference_parser.php`, `modules/billing/includes/game_knowledge_public.php`, `tests/game_knowledge_test.php`, `tools/gse_knowledge_mcp.py`, `tools/knowledge_snapshot.php`.

## Files Changed

`includes/game_knowledge.php`, `tools/gse_knowledge_mcp.py`, `tools/knowledge_snapshot.php`, `tests/game_knowledge_test.php`, `docs/TODO.md`, `docs/WORK_STATUS.md`, `docs/features/game-knowledge-acquisition.md`, this record.

## Architecture Decisions

Schema 1 remains readable and is marked legacy/unverified. Schema 2 is public only with install, executable, launch example, main config, key settings, explicit reviewed port completeness, resolved source evidence at one_source or better, and a confirmed issue fix. MCP remains stdio/read-only/bounded with no arbitrary file access. Detailed developer corpus remains AI-only by default. Storefront route integration is not bypassed while owner-read-only.

## Validation Performed

`php -l includes/game_knowledge.php`, `php -l tools/knowledge_snapshot.php`, `php tests/game_knowledge_test.php`, `python3 -m py_compile tools/game_knowledge_research.py tools/gse_knowledge_mcp.py`, `python3 tools/game_knowledge_research.py coverage`, controlled MCP initialize/tools/list/tools/call checks, and `git diff --check` passed. Coverage now reports 0 complete and 227 partial/missing because schema 1 is not counted. No network acquisition, test-host install, deployment, or production release.

## Git Commits

Repository: Panel

Commit: pending final commit on `working`

## Remaining Work

Owner must make `modules/billing/docs.php` and `modules/billing/includes/game_reference_parser.php` writable for shared-renderer integration, then add route noindex/X-Robots-Tag and legacy direct-entry tests. game-configs run `leroy-20261205213814-386a6296` must publish canonical schema-2 pilot facts before snapshot/research claims are refreshed.

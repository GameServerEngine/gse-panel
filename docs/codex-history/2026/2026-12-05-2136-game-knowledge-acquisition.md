# Task

## User Request

Implement GSE game documentation and AI knowledge acquisition system on working branch only; cover every hosted game and OS/version variant with source-backed facts, resumable research, public customer-safe documentation and a private read-only Ask AI interface. Do not release or deploy.

## Problem

Existing storefront pages are legacy generated content and the existing game facts snapshot is incomplete for several categories and source ecosystems. The offline checkout has no installed catalog database for offer-state reconciliation.

## Root Cause

Coverage and acquisition progress were not measured against the XML inventory, and no safe source manifest/checkpoint workflow existed.

## Repositories Inspected

Panel repository `/home/dev/projects/gse-panel`. No agent repository changes were required because this implementation is panel-only and read-only.

## Files Read

`AGENTS.md`, `../AGENTS.md`, `docs/TODO.md`, `docs/WORK_STATUS.md`, `docs/features/game-knowledge.md`, `includes/game_knowledge.php`, `modules/assistant/assistant_retrieval.php`, `modules/assistant/assistant_tools.php`, `modules/billing/docs.php`, `modules/billing/includes/game_reference_parser.php`, XML configs, bundled facts and legacy generation docs.

## Files Changed

`tools/game_knowledge_research.py`, `tools/gse_knowledge_mcp.py`, `knowledge/research/sources.json`, `knowledge/research/RESEARCH_PROMPT.md`, generated `knowledge/coverage.json`, `knowledge/research/urban_terror_4.json`, `docs/features/game-knowledge-acquisition.md`, this history record.

## Architecture Decisions

XML is the canonical panel inventory input; facts remain the shared structured knowledge store. Unknown or weak evidence is not counted complete. Raw acquisition is opt-in, HTTPS-only, host allow-listed, size-bounded and content-addressed outside the webroot. MCP is stdio-only and exposes read-only tools with no shell/network/write/RCON access.

## Validation Performed

`python3 tools/game_knowledge_research.py coverage` and `validate` passed. Result: 73 XML files, 227 fact families, 191 complete, 36 partial/missing, 600 source records, no XML parse errors, 0 placeholders. `python3 -m py_compile tools/game_knowledge_research.py tools/gse_knowledge_mcp.py` passed. No external network acquisition was attempted; corpus remains incomplete.

## Git Commits

Repository: Panel

Commit: uncommitted on `working`; commit intentionally pending final review.

## Remaining Work

Owner-writable edit of `modules/billing/docs.php` is required to render the evidence-aware subset publicly; current file is `leroy:dev` mode `640`. Acquire and pin pilot sources (Urban Terror, Arma2OA/DayZ, GoldSrc, Source, BEC, B3, SpunkyBot, SourceMod, AMXX and applicable ecosystems), import normalized summaries, add installed-DB catalog/offer reconciliation, and run browser/index integration tests. No release or deployment performed.

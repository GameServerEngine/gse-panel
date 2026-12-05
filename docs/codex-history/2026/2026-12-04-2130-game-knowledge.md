# Task

## User Request
Ship a game knowledge base with the panel, keep it updated, and let AI Assist (Dave) use it (AIK-3 panel side, AIK-7 partial).

## Problem
Dave had no documented game facts and answered game questions from model memory.

## Root Cause
The panel had no store or tool for game knowledge.

## Repositories Inspected
gse-panel; game-configs (listing only).

## Files Read
AGENTS.md, docs/TODO.md, docs/plans/AI_KNOWLEDGE_TODO.md, modules/assistant/*, includes/helpers.php, modules/update/update_safety.php, modules/administration/panel_update.php, tools/post_update_cli.php.

## Files Changed
includes/game_knowledge.php, includes/helpers.php, modules/assistant/{assistant_catalog,assistant_tools,assistant_jobs,assistant_lib,admin}.php, tools/knowledge_snapshot.php, knowledge/games/*, tests, docs, VERSION, includes/panel_version.php, CHANGELOG.md.

## Architecture Decisions
Live copy in uploads/game_knowledge/ (update-protected); bundled snapshot in knowledge/games/; sync inside runPostUpdateOperations; no cron.

## Validation Performed
tests/game_knowledge_test.php, modules/assistant/tests/assistant_*_test.php, update tests: all pass. No network, no deploy.

## Git Commits
See git log on `working` (message "Add game knowledge library, sync and game_facts tool for AI Assist").

## Remaining Work
Real snapshot from game-configs (AIK-3b); gse_manual and howto_search (AIK-7).

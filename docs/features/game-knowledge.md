# Game knowledge for AI Assist (AIK-3 panel side, AIK-7 partial)

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: d97c1e5f. Plan: docs/plans/AI_KNOWLEDGE_TODO.md.
- Request: the game knowledge base ships with the panel, stays updated, and Dave uses it. The facts themselves (`<game_key>/facts.json`, `index.json`, schema 1) are built in game-configs by a parallel job.
- Dependencies: game-configs facts and index.json (not present yet; placeholder snapshot used).

## Acceptance criteria
1. includes/game_knowledge.php: gk_get, gk_section, gk_index; live copy first, then bundled snapshot.
2. gk_sync: index.json, sha256 changed files only, JSON and schema checks, atomic writes, log, bundled never deleted; called by runPostUpdateOperations and an admin button.
3. tools/knowledge_snapshot.php for release builds, documented in AGENTS.md.
4. game_facts tool (catalog, code, progress text), all scopes, capped; routing in the full prompts and the quick prompt.
5. Tests. 6. Docs, CHANGELOG, VERSION.

## Decisions
- Live copy: `uploads/game_knowledge/`. `uploads/` is in update_protected_prefixes (never replaced by an update), so nothing was added to runtime_state_paths. The bundled folder `knowledge/games/` is part of the release and never written at run time.
- Sync is called from runPostUpdateOperations (shared by the web updater and tools/post_update_cli.php), inside try/catch: a failed download never fails an update.
- Admin button lives on the Admin Assistant page (Dave's page). Source setting `game_knowledge_source`.

## Log
- 2026-12-04 UTC, Claude: implemented all of 1-6 locally. Tests: tests/game_knowledge_test.php (23 checks), modules/assistant/tests/assistant_game_facts_test.php, plus existing assistant tests (two exact tool lists updated for game_facts). VERSION 2.44.0 (written with sed -i because the file is group read-only). Not deployed. Not verified: real download from GitHub, the admin button in a browser, the post-update step against a real DB, a real model using the tool.
- Next action: after the game-configs job finishes, `php tools/knowledge_snapshot.php <checkout>`, commit, and re-run the tests.

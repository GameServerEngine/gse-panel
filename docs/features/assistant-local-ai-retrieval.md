# AI Assist local AI installer and knowledge search (AIP-4)

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: 0fe1f52d. Version 2.47.0, AI Assist db_version 6.
- Original request: local AI ships with the panel (installer script for Ollama, dave:1.5b, nomic-embed-text, optional dave:3b), plus retrieval over game facts, product facts and docs/kb pages; notes for the cloud model, a kb_search tool, escalation when nothing matches, admin status and rebuild button, tests, docs.
- Plan and decisions: docs/plans/AI_PROVIDERS_AND_LOCAL_TRIAGE.md (section AIP-4).

## Log
- 2026-12-05 UTC, Claude: implemented. Offline tests pass (assistant_retrieval_test new; retrieval, diagnose, features, game_facts, jobs, lib, model_tiers, triage, user_scope, eval scenarios). `php -l` on every changed PHP file, `bash -n` on the installer.
- NOT verified: the installer on a real host (Ollama install, pulls, systemd drop-in, preload), a real embedding call, migration 6 on MySQL, the admin page in a browser, indexing time and the 0.55 score threshold with real data.
- Decision to confirm: the triage has no local knowledge answer today, so "escalate when the best score is below the minimum" was built as: search ran, nothing at or above the minimum, route `howto` becomes `escalate` (how-to hint dropped). Local knowledge answers are AIP-4b in docs/TODO.md.
- Used refs are not logged (assistant_log has no suitable field): AIP-4d.

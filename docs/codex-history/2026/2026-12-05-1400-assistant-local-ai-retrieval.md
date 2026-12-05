# Task

AI Assist local AI installer and knowledge search (AIP-4), 2.47.0.

## User Request

AIP-4: local AI ships with the panel (tools/install_local_ai.sh), plus retrieval (embedding search) over game facts, product facts and docs/kb; Reference notes and a kb_search tool for the cloud model; escalation when nothing matches; admin status and rebuild button; tests; docs; version 2.47.0, AI Assist db_version 6. Do not push or deploy.

## Problem

The local model was a hand-built box and the cloud model had no search over our own documentation.

## Root Cause

No installer for the local AI, and no retrieval layer.

## Repositories Inspected

gse-panel (branch `working`).

## Files Read

AGENTS.md, docs/plans/AI_PROVIDERS_AND_LOCAL_TRIAGE.md, modules/assistant (triage, settings, module, request, ask, jobs, lib, tools, catalog, admin, usage), includes/game_knowledge.php, includes/helpers.php (runPostUpdateOperations), tools/post_update_cli.php, install/gse_panel.sql, existing assistant tests.

## Files Changed

New: tools/install_local_ai.sh, tools/assistant_kb_index.php, modules/assistant/assistant_retrieval.php, modules/assistant/ollama/Modelfile.dave-1.5b and Modelfile.dave-3b, docs/kb/README.md, modules/assistant/tests/assistant_retrieval_test.php, docs/features/assistant-local-ai-retrieval.md.
Changed: modules/assistant (module.php, assistant_settings.php, assistant_triage.php, assistant_lib.php, assistant_tools.php, assistant_catalog.php, assistant_jobs.php, ask.php, admin.php), includes/helpers.php, install/gse_panel.sql, VERSION, includes/panel_version.php, CHANGELOG.md, docs/TODO.md, docs/WORK_STATUS.md, docs/plans/AI_PROVIDERS_AND_LOCAL_TRIAGE.md, and four older assistant tests (tool list, db_version, install schema).

## Architecture Decisions

- Embeddings by Ollama /api/embed (nomic-embed-text), stored as normalised float32 blobs in MySQL and compared in PHP.
- Chunks from docs/kb/admin/ are source kb_admin and only returned to the admin chat.
- Local AI off or down: empty results, no error; 3 s connect timeout for embeds.
- "Escalate" built as: the search ran and found nothing above the minimum, so a how-to route becomes escalate (hint dropped); local knowledge answers are a later item.

## Validation Performed

php -l on every changed PHP file, bash -n on the installer, all modules/assistant/tests/*_test.php and eval_scenarios/run.php pass offline. Not run: the installer on a real host, MySQL migration 6, a real Ollama embed, the admin page in a browser.

## Git Commits

Repository: gse-panel. Commit: see `git log` (message "assistant: local AI installer and knowledge search (AIP-4), 2.47.0"). Hash: recorded in the final report.

## Remaining Work

docs/TODO.md rows AIP-4 live check, AIP-4b, AIP-4c, AIP-4d.

# Ask AI local investigator, rules engine and evidence-package escalation (2.48.0)

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: 22e83f13. Plan: docs/plans/AI_LOCAL_FIRST.md.
- Request: Ask AI answers ecosystem questions and server diagnoses locally; when it cannot, it says it is escalating and gives the cloud model a pre-gathered evidence package. The decision is code, not the small model's flag.

## Where things are
- `modules/assistant/assistant_local.php`: `assistant_local_investigate()`, gathering, rules engine, knowledge path, package, `assistant_local_decide()`, production wiring `assistant_local_deps()`.
- `modules/assistant/rules/*.json`: permissions, resources, lifecycle (14 rules).
- `ask.php` (flow), `deep.php` + `assistant_jobs.php` (package to the job, fewer steps), `assistant_lib.php` (package in the first user message), `assistant_usage.php` (escalation_reason, answered_by rules/local_llm), `module.php` db_version 7, `install/gse_panel.sql`, settings `assistant_local_mode` and `assistant_kb_answer_score`, admin page line.
- Also fixed: `assistant_redact` missed config-style secrets on lines marked `[STALE]` (found by the package test).
- Tests: `modules/assistant/tests/assistant_local_test.php`; eval: `modules/assistant/tests/eval_scenarios/run.php`.

## Log
- 2026-12-05 UTC, Claude: implemented and tested offline. All assistant tests pass; eval offline resolves 12 of 16 scenario x scope runs locally, 4 escalate. Not deployed.
- 2026-12-05 UTC, Claude: faster knowledge answers (live core measure was 11-17 s with 5 full notes). Top 3 notes above the threshold, 600 chars each; num_ctx 2048, num_predict 220; time budget `assistant_local_answer_timeout` (8 s); timeout/failure/rejection answers with the notes ("From our game notes:", `answered_by` kb_notes) instead of escalating; single-source caveat for `[one_source]`/`[unverified]` facts (tag added in `assistant_kb_item_line`, needs a knowledge reindex). Tests pass offline; latency not re-measured.
- NOT verified: Ollama knowledge answer with the real model, migration 7 on MySQL, browser flow of escalation line then deeper check, kb score tuning.
- Next action: run migration 7 on a MySQL copy, try shadow mode on core for a week, then check the `[shadow]` audit rows against the cloud answers.

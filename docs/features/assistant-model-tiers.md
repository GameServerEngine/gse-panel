# AI Assist model tiers

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: 068d3e39.
- Original request: owner decision 2026-12-05: Haiku 5.5 medium by default for every first request; Sonnet 5.5 medium for one request when the quick answer needs a deeper look or a run ends without an answer; admin-only "Think harder" (Sonnet, high effort) per request; settings assistant_model/effort, assistant_upgrade_model/effort, assistant_high_effort; admin and quick settings removed; model and effort recorded; migration; tests; docs.

## Acceptance criteria
Default tier everywhere; upgrade by marker and on no-answer (once, tokens summed); high for admins only, server-side, reset after send; settings and removed settings; db_version 4 migration idempotent; log and jobs record model and effort, shown in Recent activity; tests, schema dump, docs, CHANGELOG, TODO, VERSION 2.45.0.

## Log
- 2026-12-05 UTC, Claude: implemented. Tests: assistant_model_tiers_test (new), assistant_features, assistant_lib, assistant_jobs, assistant_user_scope, assistant_diagnose, assistant_game_facts, eval_scenarios offline: pass. check_schema_drift: only the older billing_featured_recency miss remains. NOT verified: migration on real MySQL, the Think harder box in a browser, a real API call. tests/eval/ is read-only for this user, so replay_server52.php still calls the removed assistant_model_for_scope.

# AI Assist local triage (AIP-2)

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: cb22f061.
- Original request: owner decision 2026-12-05: small fast local models (Ollama, dave:1.5b, dave:3b, VPN only) are the first stop; off-topic refused locally, simple status answered from panel data, everything else to the cloud default tier with a route hint; Think harder skips it; settings, reachable and 7-day share on the admin page; route and answered_by in the log (migration); tests; docs.

## Acceptance criteria
Routes and method as the reference test; 3B fallback on bad JSON, escalate or an unmatched server name; unmatched names never trusted; total timeout 8 s then cloud; local refusal; status template without a model call; hints for the other routes (also in the deeper check); customers only see their own servers; db_version 5 migration idempotent; install/gse_panel.sql, docs, CHANGELOG, TODO, VERSION 2.46.0.

## Log
- 2026-12-05 UTC, Claude: implemented. Tests (all in modules/assistant/tests, offline): assistant_triage_test (new), assistant_jobs (extended), model_tiers, features, lib, user_scope, diagnose, game_facts, eval_scenarios: pass. NOT verified: a call to the real Ollama at 10.255.0.103, migration 5 on real MySQL, the admin page in a browser, the session hint hand-off between ask.php and deep.php in a real request. Not deployed.

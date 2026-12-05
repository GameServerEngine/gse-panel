# Assistant: quick answer, deeper check, history, dashboard for everyone

- Owner/actor: Claude (Sonnet 5.5). Branch: `working`. Baseline commit: 2c1803bd.
- Original request: improve the Ask AI ("Dave") module: fast first answer then a background deeper stage, investigations that finish (diagnose_server, all_servers_status, result caps and stubs, partial summary), new chat UI, per-person on-screen history, Dashboard AI for non-admins, tests. No deploy, no production access.

## Acceptance criteria
A1-A4 two stages with settings; B1-B5 tools, caps, summary, prompt; C1-C3 UI; D1-D3 history; E1-E3 user scope; F tests; G commits and push to `github working`.

## Log
- 2026-12-05 UTC, Claude: implemented all of A-F locally. Tests run: assistant_lib (62 checks), assistant_features, assistant_user_scope, assistant_jobs, cron/assistant_task_test, module_menu_refresh_test: pass. `node --check` on the chat script passes. Chat UI loaded in headless Chromium with a fake `fetch` (customer button flow, admin automatic flow, dark and light page): renders and flows as designed. NOT verified: real panel themes, a real worker spawn under the production web server, MySQL (the new SQL ran only against fakes), a real API call (assistant_live_check.php needs a key), textarea auto-grow with typed text.
- Not done: CHANGELOG.md and `install/gse_panel.sql` are read-only for this user (owner leroy, mode 640), so `assistant_jobs` is missing from the fresh-install dump (check_schema_drift reports it, next to an older `billing_featured_recency` miss). Module db_version 3 and `assistant_ensure_tables` create the table on upgrade and first use. Next action: regenerate the dump with scripts/build-schema.sh.
- 2026-12-04 UTC, Claude: CHANGELOG entry written; `assistant_jobs` added to install/gse_panel.sql by hand (no scratch DB login for scripts/build-schema.sh), module row db_version set to 3; check_schema_drift passes for assistant_jobs. Follow-up work: features/assistant-diagnose-home.md.

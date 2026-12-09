# Ask AI: local first, escalate with evidence

Status (2026-12-05, Claude, branch `working`): phase 1 built (2.48.0, AI Assist db_version 7), tested offline, not deployed.

## Goal
Ask AI answers ecosystem questions and diagnoses servers locally and fast. When it cannot, it says so in one short line ("Escalating to the brainworks...") and hands the cloud model a pre-gathered evidence package, so the cloud run is cheaper and better.

## Phase 0 audit (what existed vs the owner's handoff plan)
| Handoff item | State before 2.48.0 |
| --- | --- |
| Local triage router | Done (2.46.0): Ollama `/api/chat`, enum route, off-topic refusal, fixed status sentence, hint to the cloud model |
| Knowledge base and retrieval | Done (2.47.0): `assistant_retrieval.php`, chunks of game facts, `product_facts.txt` and `docs/kb`, embeddings in MySQL, admin-only source `kb_admin` |
| Server diagnosis with agent evidence | Done (2.43/2.44): `diagnose_home` contract 1, findings, stale-log rule, customer redaction, Start gate |
| Tools with per-user scope checks | Done: `assistant_open_home` guards every server tool |
| Model tiers, usage log with route and answered_by | Done (2.45/2.46) |
| Deterministic local investigator, rules, escalation package | **New in 2.48.0** |
| Verified-resolution database | Not built (phase 2) |
| Admin-only infrastructure diagnostics gateway | Not built (phase 3) |
| Provider abstraction | Not built (phase 4), see `AI_PROVIDERS_AND_LOCAL_TRIAGE.md` |

## Decisions and why
1. **The answer-or-escalate decision is code, never the model's flag.** Measured on core (CPU, 4 vCPU): `qwen2.5:1.5b` and `qwen3:1.7b` write correct grounded answers in 5-7 s, but their own answered/escalate flag was right only 3 times in 6 (they over-escalate); `llama3.2:3b` once answered an unexplained crash. So: rules and a score threshold decide; the model only phrases a knowledge answer from snippets.
2. **MySQL brute-force cosine is enough, no Qdrant yet.** The index is 1-10k chunks of a few hundred floats; a scan is milliseconds in PHP and needs no new service, backup or install step. Revisit past ~50k chunks or when search latency shows up in `assistant_log`.
3. **No separate `gse-ai` repository.** Knowledge ships with the panel (`docs/kb`, `product_facts.txt`) and the game-configs repo (game facts), is indexed by the post-update, and is versioned with the code that reads it.
4. **Rules are data** (`modules/assistant/rules/*.json`): `rule_id`, `codes`, `matching_conditions`, `required_evidence`, `severity`, `customer_text`, `admin_text`, `fix`, `verification`, `source`. A rule answers only when ALL its required evidence was read and all its `{placeholders}` resolve. A diagnostic that could not be read is recorded as unavailable, never as passed. A log older than the last start is never current evidence (`log_fresh`).
5. **Symptoms do not close a question.** `start_failed` and `stale_log` say what happened, not why; alone they escalate (`symptom_without_cause`). A red finding with no rule also escalates.
6. **Customers never see admin text.** Customer templates use only customer-safe placeholders (no process names, pids, evidence lines, account names); `kb_admin` hits are dropped for customers twice (search and investigator); the package for a customer carries no other account's process data. Server choice is checked against the chat's own server list again in the investigator, and every read goes through `assistant_open_home`.
7. **Escalation is cheaper for the cloud.** The package (about 6 KB cap, redacted) is put in front of the cloud model's first user message; the deeper check's tool-step budget drops to 4 when a package is present.

## How it flows (phase 1)
`ask.php`: triage, then `assistant_local_investigate`. `answer` (answered_by `rules` or `local_llm`, logged) returns at once. `escalate` returns the escalation line immediately with `deep` and `auto_deep`, stores the package in the session; `deep.php` copies it to `assistant_jobs.package`; `assistant_job_run` sends it with the question and logs `escalation_reason` on the quick-stage row. Setting `assistant_local_mode`: `on` (default), `shadow` (computed and written as an audit row `[shadow] ...`, the cloud still answers) or `off` (old flow, investigator not called). `assistant_kb_answer_score` (default 0.70) is the knowledge threshold.

Eval: `php modules/assistant/tests/eval_scenarios/run.php` prints how many of the 8 scenarios resolve locally and how many escalate (offline run: 12 of 16 scenario x scope runs local; `bad_config_line` and `missing_mod` escalate because the cause is only in the log text).

## Admin brain/effort controls
Admin chat only: two radio groups under the question box. **Brain**: Smart, Smarter, Smartest. **Effort**: Minimal, Average, Die Trying. Warning icon ("Costs much more - use rarely") next to Smartest and Die Trying. Default Smart + Average; it applies to that ONE request and the page resets the radios when it sends. The local engine still runs first; the choice is what it hands off to when it escalates (and what the quick call uses). Customers see nothing: Smart + Average, with the automatic one-step upgrade to Smarter when the run ends without an answer; every first cloud request (the deeper check too) runs on Smart + Average unless an admin chose; Smarter is only the automatic one-step upgrade. The investigator reads under one shared deadline (`assistant_local_deadline`, default 4 s); in shadow mode it runs only after the cloud answer was sent.
- **Server trust.** `assistant_choice_clean($is_admin, $scope_type, $brain, $effort)` checks the posted `brain` / `effort` against the allowed lists; non-admins, other scopes and bad values give Smart + Average. Nothing is stored between requests; `deep.php` and the job re-check it.
- **Mapping (AI Assist settings).** Per tier a provider (`anthropic` or `openai`) and a model (`assistant_tier_<smart|smarter|smartest>_provider|_model`); per effort level a value (`assistant_effort_<minimal|average|dietrying>`); `assistant_openai_base_url` and `assistant_openai_key_file`. db_version 8 seeds them from the old settings (Smart = assistant_model, Smarter = assistant_upgrade_model, Smartest = claude-opus-5-5, Minimal = low, Average = assistant_effort, Die Trying = assistant_high_effort). The old keys stay in the table and in `assistant_config` as fallbacks (hidden in the form); remove them in a later release together with `assistant_upgrade_effort`, which is already unused. `assistant_model_for()` and `assistant_run_tiered()` keep their meaning (default = Smart + Average, upgrade = Smarter + Average).
- **Providers.** `anthropic` is the unchanged `assistant_api_post` path. `openai` (`assistant_openai.php`) is OpenAI-compatible Chat Completions: the tool loop keeps its Anthropic-style messages and the provider function translates request and reply (tool calls both ways, `reasoning_effort` only for o-series and gpt-5 models, `max_completion_tokens` on api.openai.com and `max_tokens` elsewhere). The key is read from the key file by name (`OPENAI_API_KEY=`), like the Anthropic key. This covers ChatGPT and any compatible server.
- **Fallback.** A tier whose provider has no key or endpoint is skipped for the next configured tier (higher first, then lower); `assistant_log.provider_note` says what was skipped.
- **Log.** `assistant_log` records tier, effort_level, provider, model, effort and the note; `assistant_jobs` keeps the admin's tier and effort level.
- **Not used for customers: Claude/Codex CLI subscriptions.** Subscription terms do not allow serving customer answers from a personal login. The owner-only "Hand to Leroy" path is the place for CLI-driven work later.
- **Not verified.** Migration 8 on MySQL, a real OpenAI call, and the radios in a browser (the output is checked by a render test only).

## Local AI admin (model catalog, install, update, roles)

The AI Assist admin page has a "Local AI" section so a customer installation can manage its local models without a shell: catalog (`modules/assistant/ollama/catalog.json`), install/update/remove/test, role selects (router = `assistant_local_fast_model`, answer = `assistant_local_model`, embed = `assistant_embed_model`), licence tick, background pull with percentage, and `tools/install_local_ai.sh --upgrade` for the engine. Details and customer steps: docs/features/assistant-local-ai-admin.md. Measured on the 4-vCPU panel VM: 1.5B/1.7B grounded answers 5-7 s (a measurement, not a promise).

## Later phases
- **Phase 2, verified resolutions.** Store fixes that a human confirmed (question shape, evidence codes, what worked) and offer them as rules or kb chunks. Needs an admin "this fixed it" control and review before anything becomes a rule.
- **Phase 3, admin-only infrastructure diagnostics gateway.** Read-only checks over the existing agent RPC and SSH (the way Leroy does it) for panel, database and agent hosts. Admin chat only, never customers; every call audited.
- **Phase 4, provider abstraction.** One interface for the local model and the cloud model so the local model, its URL and the cloud vendor are settings, not code.
- Shadow-mode review: compare `[shadow]` audit rows with the cloud answers for a week before leaving mode `on` as the default on a busy panel.
- Log-text rules (bad config line, missing mod) once there are verified resolutions to base them on.

## Not verified
Real Ollama call for the knowledge answer (the fake model is tested), migration 7 on MySQL, the chat in a browser with an escalation followed by the deeper check, and `assistant_kb_answer_score` tuning against the real index.

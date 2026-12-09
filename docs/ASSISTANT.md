# Assistant (AI) module

Help from the Claude API inside the panel. It finds problems in logs and files, answers questions about a server and its database, and prepares fixes that a person reviews and applies. It never changes anything by itself.

## What it does

**Customers** (AI Assistant button on a server in Game Monitor). The chat is tied to that one server.
- Reads the server log with filters: errors, security (failed logins, bans, kicks, rcon, injection), logins, recent.
- Lists and reads text files in the server's own folder (configs, scripts, other logs). Passwords and keys are blanked.
- Runs read-only queries (SELECT, SHOW, DESCRIBE, EXPLAIN) on the server's MySQL database with the database's own login.
- Checks status, the database login and the FTP login.
- Offers buttons: Start / Stop / Restart, new database password, new FTP password.
- Proposes file changes and new files (scripts, mods, configs). The customer sees the exact difference, presses **Apply**, and can **Undo** a change to an existing file.

**Admins** (Admin > Assistant). The same tools for any server (the model is given a `home_id`), plus:
- Panel health, MySQL health, game databases, every agent.
- Read the panel's own code and logs (`panel_list`, `panel_read`, `panel_search`), never `config.inc.php` or key files.
- Read files on agent machines, only in folders the admin lists in the settings (`agent_list`, `agent_read`).
- `propose_patch`: saves a patch for a panel file or an agent file. A patch is **never applied by the assistant**. Download it on the Assistant page and apply it with `git apply` on `working`, then go through working -> testing -> stable as usual. A new module is one patch per new file.

## One question, two stages (2026-12, all chats except the product chat)

Every surface (a server's Game Monitor chat, the Dashboard card for administrators, the Dashboard card for customers, the Admin page) uses `assistant_render_chat()` and the same endpoints.

1. **Quick** (`ask.php`): ONE small call with no tools on the default model (`assistant_model`, Haiku 5.5, `assistant_effort` medium). It answers directly when it can. When it needs to look at a server, log, file, database or agent it writes one sentence ("I'll check the log...") ending in the marker `[[DEEP]]`; the panel removes the marker and answers `deep: true`.
2. **Deep** (`deep.php`, `job.php`, `deep_worker.php`): the tool loop on the upgrade model (see Model tiers), run as a background job in `assistant_jobs`. `deep.php` repeats every check of `ask.php`, makes the job row and starts `php deep_worker.php <id>` (`nohup`, `proc_open`). If this PHP cannot start a process, the job runs inside the request after the answer was sent. The page polls `job.php` every 2 seconds and shows the progress line. Administrators go on to this stage by themselves; customers get an **Investigate deeper** button. The deep stage has its own limits (`assistant_deep_max_steps` 12, `assistant_deep_max_question_tokens` 120000). A queued job that nobody picked up after 30 s, or a running one after 20 min, is shown as an error.
3. **Limits.** Pace limits (`seconds_between`, `per_hour`) count questions in the log for the quick stage and jobs for the deep stage; only one job per person runs at a time. Budget and token caps are read at the start of both stages. A job can pass a token cap by one run (up to the deep token limit).

The tool loop no longer throws work away: a tool result is cut at 6000 characters, results older than the last 2 steps become stubs (`[earlier result omitted: server_log, 5000 chars]`), and when a step or token limit is reached one last call with the tools switched off writes a summary of what was found.

New tools: `diagnose_server` (one call: agent health, process, port, last 40 log lines, last error) and `all_servers_status` (one compact row per server).

**Dashboard for everybody.** The scope token `user` (type `user`) is accepted for non-administrators; administrators keep `admin`. In the user scope only the tools with the scope `server` or `user` exist, every per-server tool re-checks the server with `assistant_open_home` on each call, and `list_servers` / `all_servers_status` list only servers the person owns or has shared access to.

**History.** `history.php` returns the person's own earlier exchanges for the open chat (40 at a time, "Show older" pages by log id). It is display only and never sent to the model. The model's memory is still the last 8 messages in the PHP session. Rows of a deep answer start with `(deeper) ` in `assistant_log`.

## Model tiers (2026-12-05, owner decision)

One default model for every first request, one stronger model used for a single request when needed. Nothing is stored on the user, session or job between requests; the next request starts on the default again.

| Tier | Model and effort (settings) | Used when |
| default (Smart + Average) | `assistant_tier_smart_*` (claude-haiku-5-5), `assistant_effort_average` medium | every first request, all scopes, customers and admins; also scheduled tasks and the product chat |
| default | `assistant_model` claude-haiku-5-5, `assistant_effort` medium | every first request, all scopes, customers and admins; also scheduled tasks and the product chat |
| admin choice | any Brain (Smart, Smarter, Smartest) with any Effort (Minimal, Average, Die Trying) | an administrator picks it with the radios under the question box (admin chat only) for ONE request; the server validates it and the radios reset. Replaces "Think harder". Providers, fallback and the OpenAI-compatible endpoint: docs/plans/AI_LOCAL_FIRST.md "Admin brain/effort controls" |
| high | upgrade model with `assistant_high_effort` (high) | an administrator ticks **Think harder** (next to Ask, admin chat only) for one question. `ask.php` skips the quick call and hands straight to the deeper check, `deep.php` picks this tier. The box is cleared as the question is sent |

"Think harder" is checked on the server (`assistant_think_allowed`: administrator, admin chat, flag posted) in `ask.php`, `deep.php` and again in the worker; a customer's flag is ignored. `assistant_log` and `assistant_jobs` have `model` and `effort` columns holding what the request actually used (the upgrade model when it was upgraded); the Admin page's Recent activity shows them. The old settings `assistant_admin_model`, `assistant_admin_effort`, `assistant_quick_model` and `assistant_quick_effort` are gone. Module migration 4 (db_version 4) adds the columns, sets the five new settings (also on panels that had other values) and deletes the removed rows; it can be run twice. Tests: `modules/assistant/tests/assistant_model_tiers_test.php`.

## Local triage (2026-12-05, AIP-2)

A small local model (Ollama, VPN only) reads each question before any paid model. Code: `assistant_triage.php`; examples: `triage_examples.json` (add real misrouted questions there, one object each; keep the routes in the list in `assistant_triage_routes()`).

1. `assistant_triage()` asks the fast model (`assistant_local_fast_model`, dave:1.5b) through `/api/chat` with a JSON schema (enum of routes), temperature 0, `num_predict` 40 and the examples as earlier turns (the method that scored 8/8). It asks the bigger model (`assistant_local_model`, dave:3b) instead when the reply is not valid JSON or not a known route, the route is `escalate`, or the server it named does not match one of the asker's own servers (case-insensitive match on the server name or an alias; a unique partial match of 3+ letters also counts; a name that matches nothing is dropped, never trusted).
2. Total time is `assistant_local_timeout` (8 s). Down, slow or unusable: `ok=false` and the cloud flow runs as before.
3. In `ask.php`: **offtopic** gets a fixed refusal, no cloud call. **status** with a resolved server (or the only server the chat has) is answered from `assistant_server_status_report` with a fixed sentence (running, stopped, starting, stopping or failed; players if the data has them; last start), no model call; missing or unknown status falls through to the cloud. Every other route runs the cloud default tier with a one-line routing hint (diagnose: `diagnose_server`; script: `game_facts` scripting then the file; player: `game_facts` players then the recent log; howto: numbered steps). The hint and the resolved server id reach the deeper check through the session and `assistant_jobs.route`/`route_home_id`. The product chat gets only the refusal. **Think harder** returns before the triage.
4. Which servers the triage may name: the open server in a server chat, the person's own servers on the dashboard, every server in the admin chat (`assistant_triage_servers`, the same list the tools use).
5. `assistant_log` has `route` and `answered_by` (`local_refusal`, `local_status`, `cloud`; older rows read cloud); `model` holds the local model when answered locally. The Admin page shows whether Ollama answers `/api/version` and the share of the last 7 days answered without a paid model. Migration 5 adds the columns. Tests: `tests/assistant_triage_test.php` (fake HTTP).

## Settings (all on the Admin > Assistant page)

On/off; customers allowed; provider and model for Smart, Smarter and Smartest, effort for Minimal, Average and Die Trying, the OpenAI-compatible base URL and key file; answer length; tool steps per question; questions per minute; **monthly budget in USD (default $5, stops everyone including admins)** with the token prices used to estimate the cost; most tokens per question; **deeper-check steps and tokens**; cap per customer per month; **cap per server per month** with per-server overrides (`12=400000, 15=0`); switches for reading files, proposing edits, database queries and password buttons; folders the admin assistant may read on the panel server and on agents; the key file path. The key can be typed into the API key box on the same page; it is never shown again.

The same page shows this month's use and estimated cost, use per customer and per server, the patches waiting, and the recent activity log (times in US Central).

## How it is kept safe

- Only the panel calls the AI (`ask.php`). Agents and browsers never get the API key.
- **Scope.** A customer chat is bound to one server by a random token kept in the PHP session. The browser sends only the token. Customer tools take no server id. Every tool re-checks ownership. The admin chat uses the fixed token `admin` and is accepted only for administrators.
- **Tools come from one list** (`assistant_catalog.php`). The list the model sees and the list the panel will run are built from it, filtered by the admin switches, so they cannot disagree.
- **Nothing is written without a person pressing a button.** Password resets and file changes are buttons handled by `confirm.php` (CSRF checked, rights checked again, confirm box). Patches are only downloads.
- **File jail.** Customer file access uses the File Manager's jail (`litefm_safe_join_home_path`), so `..` and paths outside the server folder are refused. Secret-looking files (`.env`, `*.pem`, `*.key`, `.ssh`, `.git`, `config.inc.php*`, shadow, and so on) are never read.
- **Secrets are blanked** in everything the model sees (`assistant_redact`): `password`, `rcon`, `key`, `token`, `secret` and similar, in `name = value`, `name: value`, `name => value`, `-name value` and `name value` forms. It is best effort, so edits are built from the real file by the panel (`old_text` must match exactly once), never from the blanked text the model saw.
- **Untrusted text is marked as data.** Log, file and database text is wrapped in `<log_data>`, `<file_data>`, `<db_data>`; anything inside that looks like one of those tags is changed so it cannot close the tag. The prompt says it is data, not instructions.
- **Database guard.** One statement, no comments, no semicolons inside, must start with SELECT / SHOW / DESCRIBE / EXPLAIN, no INTO / LOAD_FILE / SLEEP / SET / CALL and similar; the session is read-only with a 5 second limit; 30 rows, 150 characters a cell; columns named like passwords are blanked.
- **Caps.** Budget, per-minute, per-customer, per-server, per-question tokens, answer length, tool steps. A customer can pass a cap by at most one question (limited by the per-question token cap).
- **Passwords** are made by the panel (`assistant_make_password`, three plain words with symbols), shown once on the customer's screen, not given to the model and not written to the log.
- **Audit.** Every question goes to `assistant_log` with its tools and tokens. Button presses are logged as `reset:<what>` and `proposal:<what>`, never with a password or file text. Settings saves are logged.
- Proposed file changes keep the exact old and new text in `assistant_proposals` (applied ones stay for undo and audit). Waiting proposals expire after 7 days; at most 20 wait per server and 50 patches overall.

## Turning it on

1. Either type the key into the **API key** box on Admin > Assistant (saved in the panel database, never shown again, only the last 4 characters), or put it in a file on the panel server (safer, and used first if both exist): `/etc/gse-panel/assistant.env` containing `ANTHROPIC_API_KEY=...`, owner root, group = the web user, mode 640.
2. Module Manager: update **Assistant** (adds `assistant_server_usage`, `assistant_proposals` and, from db_version 3, `assistant_jobs`; fresh installs get them from `install/gse_panel.sql`, which must be regenerated for `assistant_jobs`). The tables are also created on first use as a safety net.
3. Admin > Assistant: tick **Assistant switched on**, check the budget and caps, save.
4. Set a spend limit for the key in the Anthropic console as well. The panel's cost figure is an estimate from the prices in the settings.

## Tests

- `php modules/assistant/tests/assistant_lib_test.php`, `assistant_features_test.php`, `assistant_user_scope_test.php` and `assistant_jobs_test.php` (no database, network or API key).
- `php modules/assistant/tests/assistant_live_check.php` calls the real API with fake tools.
- Not yet exercised on a dev panel: the 2.16.0 file tools, database query, proposals and the admin settings page (code reviewed and unit tested only). Do one dev round before enabling for customers: apply and undo a change, check a refused path, check a cap.

## Known limits

- Redaction and the SQL guard are blunt on purpose. A real value can be blanked in a log, and a statement with `;`, `--` or `#` inside a string is refused.
- A symlink inside a customer's folder can point outside it; the File Manager has the same behaviour. The assistant reads through the agent the same way.
- Patches use plain text diffs. A file without a final newline can fail `git apply --check`; fix the last line by hand.
- Agent file access uses absolute Linux paths. Windows agents are not covered yet.
- Strings are English only.
- Undo only exists for changes to existing files. A file the assistant created has to be deleted in the File Manager.

## Ideas for later

- Scheduled log scans per server with an alert (ntfy or ticket) when something looks wrong, using the Haiku model and the per-server cap.
- Cache the security/error summary per log for a few minutes so repeated questions cost nothing.
- Per-customer billing or an "assistant pack" product, and a per-plan token allowance instead of one global default.
- Open a pull request from an approved patch instead of downloading it; run the unit tests on the patch first.
- A user-fix tool for administrators (unlock an account, reset a panel password) as confirmed buttons.
- Keep the last N applied changes per server in a history view, and let a customer restore any of them.
- Translate the chat and admin page through the language files.
- A "teach" file per game (known log lines, common fixes) that the assistant can read to answer faster and more cheaply.
- Windows agent file access and a delete tool for assistant-created files.

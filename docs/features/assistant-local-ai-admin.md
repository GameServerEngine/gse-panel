# Local AI for your installation

Feature record for the AI Assist admin "Local AI" section (2.48.0, no assistant db change). Branch `working`, not deployed.

## What ships in the panel release

All of these are tracked files and nothing in the release or update path excludes them (only `_reference` is export-ignore):

- `tools/install_local_ai.sh` (engine installer; `--upgrade` updates Ollama and re-creates the dave models)
- `modules/assistant/ollama/catalog.json`, `Modelfile.dave-1.5b`, `Modelfile.dave-3b`
- `modules/assistant/rules/*.json` (rules engine) and `modules/assistant/triage_examples.json`
- `knowledge/games/` (game knowledge snapshot; refresh with `php tools/knowledge_snapshot.php` before a release)
- `docs/kb/` (documentation the knowledge index reads)

## Steps for a customer installation

1. On the AI host (the panel host, or a separate box): `sudo bash tools/install_local_ai.sh` (needs 3 GB free RAM, 6 GB disk, AVX2). Add `--listen ADDR` for a separate box.
2. In the panel: Admin > AI Assist > Settings, set the local model address (`http://127.0.0.1:11434` when on the same host).
3. Admin > AI Assist > Local AI: check that Ollama is reachable, pick the router, answer and search models, press Save roles.
4. Install more models from the catalog list (tick the licence box for models that are not plain commercial use). Progress shows as a percentage.
5. After the search model changes, press Rebuild knowledge index.
6. Engine update later: `sudo bash tools/install_local_ai.sh --upgrade`. Model update: the Update button (re-pulls, then re-creates `dave:*` from the packaged Modelfiles).

## How it works

- `assistant_models.php`: catalog check, strict tag regex, state (/api/version, /api/tags, /api/ps), host RAM/disk (only for a loopback address), roles (`assistant_local_fast_model` = router, `assistant_local_model` = answer, `assistant_embed_model` = embed), remove refusal, test, pull progress parsing, job file.
- `model_worker.php` (CLI, started like `deep_worker.php`) streams `/api/pull` and writes progress to a job file under `uploads/tmp`. `models_job.php` (admin, POST + token) serves it to the page, which polls every 2 s. One job at a time.
- `assistant_models_ui.php`: the section and the form actions (`model_install`, `model_update`, `model_remove`, `model_test`, `model_save_roles`), all behind the admin check and the page CSRF token, all audited.
- Names: a catalog name, or "custom" with a plain `name:tag` (no spaces or shell characters). Names go to Ollama only as JSON; the worker is started with escapeshellarg arguments and checks the name again.
- Remove is refused for a model in a role and for the base model of an assigned `dave:*` model.
- Timings in the catalog notes (grounded answers 5-7 s with the 1.5B and 1.7B models on our 4-vCPU panel VM) are measurements, not a promise.

## Verified

`php modules/assistant/tests/assistant_models_test.php` (fake Ollama), the existing assistant tests, `php -l`, `bash -n`. Not run against a real Ollama: the pull stream, the `/api/create` body (from, parameters, system) and `DELETE /api/delete` still need a check on core. Browser check of the page is open.

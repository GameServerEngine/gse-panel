# AI Assist: provider choice and a local triage model (plan, 2026-12-05)

Owner goal: run AI Assist mostly on a local LLM that triages each question and only passes the hard ones on,
the way Leroy hands work to the Claude CLI or Codex. Add a provider toggle (Anthropic, OpenAI and others).

## Rules
- Answers to CUSTOMERS use API keys only (pay-per-use). Subscription logins (Claude or ChatGPT plans) are never
  used to answer customers: Anthropic does not permit routing requests through Free/Pro/Max credentials on behalf
  of your users (code.claude.com legal-and-compliance). Treat other providers' consumer plans the same way.
- ADMIN work may be handed to Leroy (Claude CLI / Codex on the owner's own subscription), because that is the
  owner's own work, not a service to customers.
- Every tier keeps the existing per-request rule: the next question starts again at the bottom tier.

## Measured 2026-12-05 (nix6 = VM 112, 8 cores, 15 GB, CPU only, Ollama)
Routing 6 sample questions (status, how-to, crash, script error, player kick, off-topic):
- qwen2.5:7b  6/6 correct, about 2 s each once loaded (12.5 s for the first call, model load).
- qwen2.5:3b  4/6 (FTP how-to sent to script; malformed JSON once).
- qwen2.5:1.5b 2/6. Not usable for routing.
Second test, same day: fixed route list enforced with an Ollama JSON schema (enum) plus 6 worked examples,
8 questions that differ from the examples:
- qwen2.5:1.5b 8/8 correct, about 0.7 s each once loaded (2.9 s first call).
- qwen2.5:3b   8/8 correct, about 1.2 s each (5.7 s first call). Took the map name "livonia" as a server name.
=> Owner decision: the local model is a small FAST interface (1.5B, 3B when needed) that knows the internal
   system, not a free-form router. Always: schema-enforced output, worked examples, keep_alive so it stays
   loaded. Server names from the model are only accepted when they match the asker's own servers (panel check).
   The examples become a maintained file and grow from real logged questions (later: fine-tune dave:1.5b).

## Tiers
0. Local triage (Ollama, dave:1.5b, 3b when needed, on nix6 over the VPN): returns {route, server}. Off-topic is refused locally.
   Simple status questions are answered from the tool result with a fixed template (no model cost).
   If the local model is down or slow (timeout about 8 s), skip straight to tier 1.
1. Cloud default: the configured cheap model (Claude Haiku medium today; or the chosen provider's equivalent).
2. Cloud upgrade, one request: Sonnet medium (or equivalent), as built in 2.45.0.
3. Admin only: "Think harder" (upgrade model, high effort), or "Hand to Leroy": creates a Leroy job (Claude CLI
   or Codex) for real repair/code work and links the job in the chat.

## Providers
- One adapter layer, two wire formats: Anthropic Messages API, and OpenAI-compatible Chat Completions (covers
  OpenAI, Google Gemini's OpenAI endpoint, OpenRouter, Mistral, DeepSeek, Groq, and local Ollama/vLLM/LM Studio).
  Tool calls are translated in the adapter; the tools themselves stay the same.
- Settings per tier: provider, model, effort; one API key per provider (stored like assistant_api_key).
- Failover: if the tier's provider fails (credit, auth, outage), try the next configured provider for that
  request, record the real error, show admins the reason, and send a red ntfy alert. Customers see the
  generic message. (2026-12-05 outage: Anthropic credit ran out and every answer failed for hours.)

## Phases
P1 Provider adapter (Anthropic + OpenAI-compatible) with tool-call translation, settings, failover, real error
   logging and admin alert. Tests with recorded responses for both formats.
P2 Local triage on nix6: routing call, timeout fallback, local refusal, templated status answers. Eval with the
   scenario suite plus routing scenarios; measure share of questions that never reach a paid model.
P3 Admin "Hand to Leroy" action (Leroy job API), with the job link and result shown in the chat.
P4 Optional: let the local 7B answer how-to questions from docs/GSE_HOWTO.md once that exists (AIK-6).

## AIP-4: local AI ships with the panel, and retrieval over our knowledge (2.47.0)
Install: `sudo bash tools/install_local_ai.sh [--with-3b] [--listen ADDR]` on the panel host (or a separate AI box).
It checks x86_64 + AVX2, 3 GB free RAM and 6 GB disk, installs Ollama only when missing, writes a systemd drop-in
(`OLLAMA_HOST=127.0.0.1:11434`, `OLLAMA_KEEP_ALIVE=-1`, `OLLAMA_MAX_LOADED_MODELS=3`, preload after start), pulls
`qwen2.5:1.5b` and `nomic-embed-text`, builds `dave:1.5b` from `modules/assistant/ollama/Modelfile.dave-1.5b`, tests chat and embed,
and prints the settings. `--with-3b` adds `dave:3b` (Qwen Research licence, non-commercial, about 2.2 GB RAM).
`--uninstall` removes the drop-in and the preload script, not the models.

Retrieval (`modules/assistant/assistant_retrieval.php`):
- Sources: each game's facts (overview, ports, start parameters, config files, query info, known issues, player problems, logs, admin),
  `product_facts.txt` by blank-line blocks, and markdown under `docs/kb/` by `##` heading (about 1200 characters per chunk).
  Pages under `docs/kb/admin/` have source `kb_admin` and are only returned to the admin chat.
- Table `assistant_kb_chunks` (migration 6) holds the text, a sha1 hash and the embedding (float32 little-endian, scaled to length 1).
  `assistant_kb_index()` embeds only chunks whose hash or model changed (batches of 32) and deletes chunks whose source is gone.
  It runs after `gk_sync` in the post-update, from `php tools/assistant_kb_index.php [--force]` and from the admin button.
- `assistant_kb_search()`: embed the question (3 s connect, 8 s total), cosine against all rows in PHP, top 5 at or above `assistant_kb_min_score` (default 0.55).
- Use: the hits are a "Reference notes" block in the cloud model's instructions (quick answer, deeper check, product chat),
  and a `kb_search` tool exists in every scope.
- "Knows it does not know": the triage answers only off-topic and status questions itself today, so there is no local
  knowledge answer to escalate yet. What was built: when the search ran and found nothing at or above the minimum score,
  a `howto` route becomes `escalate` and its how-to hint is dropped, so the cloud model does not answer from memory on the
  strength of that hint. Local knowledge answers are AIP-4b.
- Local AI off or down: no index means no call; a failed embed costs at most 3 s (connect timeout); the result is empty and everything runs as before.
- Not done: logging the refs used (no log field), the docs/kb pages themselves, live tuning of the 0.55 threshold.

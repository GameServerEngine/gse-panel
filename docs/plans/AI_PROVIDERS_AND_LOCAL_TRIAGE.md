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

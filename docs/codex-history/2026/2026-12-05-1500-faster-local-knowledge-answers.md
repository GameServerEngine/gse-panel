# Task

Faster local knowledge answers for AI Assist.

## User Request

Measured live on core with the real index and dave:1.5b: local knowledge answers take 11-17 s because the prompt carries 5 full notes; one answer omitted that the facts were single-source. Send only the top 3 hits above the answer threshold, trimmed to ~600 chars at a line boundary, with Ollama options num_ctx 2048, num_predict 220, temperature 0.1, keep_alive -1, think false. Add a hard time budget (`assistant_local_answer_timeout`, 8 s); on timeout or failed validation answer with the notes themselves instead of escalating when the notes scored above the threshold; add a single-source caveat line for one_source/unverified facts; add tests.

## Problem

Long prompt (5 notes of up to 900 chars) made the 1.5b model slow; a slow or rejected answer escalated to the cloud even with good notes; the verified marker was dropped when facts were chunked, so no answer could mention it.

## Root Cause

The prompt size and the escalate-on-any-failure rule in `assistant_local_knowledge`; `assistant_kb_item_line` removed `verified`.

## Repositories Inspected

gse-panel (this repository).

## Files Read

modules/assistant/assistant_local.php, assistant_retrieval.php, assistant_settings.php, assistant_usage.php, tests/assistant_local_test.php, docs/TODO.md, docs/WORK_STATUS.md.

## Files Changed

modules/assistant/assistant_local.php, assistant_retrieval.php, assistant_settings.php, assistant_usage.php, tests/assistant_local_test.php, docs/TODO.md, docs/WORK_STATUS.md, docs/features/assistant-local-investigator.md, this record.

## Architecture Decisions

- Escalation now only happens for no notes or notes below the threshold; the notes answer is `answered_by` = `kb_notes` (counted as local).
- The weak-verification marker is carried in the chunk text as `[one_source]` / `[unverified]` (no schema change); it is stripped from the notes answer and replaced by one caveat line.
- The budget is passed to the `llm` dep as a 4th argument (the HTTP timeout).

## Validation Performed

php -l on changed files; all 12 assistant test files pass (assistant_local_test.php has new checks for notes fallback, caveat, top-3 trimming, budget setting).

## Git Commits

Repository: gse-panel. Commit: "assistant: faster local knowledge answers (top-3 trimmed notes, time budget, notes fallback, unverified caveat)". Hash: see git log.

## Remaining Work

Reindex the knowledge base on core (chunk text changed); re-measure latency with the real model; consider tuning `assistant_local_answer_timeout`.

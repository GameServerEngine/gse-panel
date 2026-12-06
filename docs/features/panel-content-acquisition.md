# Panel-managed content acquisition

Status: planned; owner: Frank; branch: working. Documentation only. No runtime changes or deployment.

## Owner request
Make content acquisition part of the GSE Panel, not a standalone downloader. Administrators select a storage destination and download files through the Panel.

## Scope and acceptance criteria
- Admin-only Content Acquisition interface integrated with Server Content. Select an authorized storage target (local directory or configured remote storage/agent, including the existing files server); validate path, capacity, connectivity and credentials without exposing secrets.
- Discover games, maps, mods, plugins, framework runtimes, SDKs and development documentation from permitted source APIs, repositories, direct downloads and supported Steam Workshop methods. Allow source, game, framework, platform, version, popularity, count and size filters; manual URL import where authorized.
- Panel owns durable jobs, scheduling, queue, retry/backoff, cancellation, resume, deduplication, checksums, source revisions, download limits, progress, logs and error reporting. Execution can use existing authorized workers/agents; no independently managed standalone script or separate control plane. Resume after process/server restart; no duplicate jobs.
- Stage untrusted downloads privately; validate archive paths, licenses, provenance, dependencies, game/version compatibility and server/client requirements. No automatic execution or customer installation. Keep source and docs with packages, retain version history and rollback. Keep secrets and customer data out of public artifacts.
- Reuse existing rsync repository conventions, updater and Server Content product definitions; avoid overwriting existing packages or racing the current updater. Review both agent repositories before implementation. Allow approved content to be promoted to the selected repository and separately installed per game, with base-framework dependencies.
- Index developer documentation and source-backed API examples for Ask AI (including plugin creation/modification, builds and Workshop packaging). Separate read-only knowledge retrieval from controlled build/test/install/publish actions.
- Import the existing acquisition manifests and verified downloads instead of downloading everything again. Show actual acquired counts, bytes, verified files, deferred items and failures rather than relying on exit status.

## Ordered implementation (future)
1. Review current Server Content, repository updater and agent transfer APIs; define storage destinations and source adapters.
2. Implement admin storage selection, durable queue and resumable downloads with verification and audit logs.
3. Integrate source-specific discovery and private staging; import existing inventory.
4. Add compatibility, licensing, promotion and independent product definitions; index developer docs for Ask AI.
5. Test interrupted/resumed jobs, bounded concurrency, checksum failures, unsafe archives, storage limits and permission isolation on authorized test systems before rollout.

## Checkpoint
2026-12-06-0814 UTC: ChatGPT via Leroy recorded owner request and acceptance criteria only. Baseline 5d5f128e79d947c2a744f67d7f610f9109f48c6e. No implementation, downloads or production changes. Next: owner schedules implementation.

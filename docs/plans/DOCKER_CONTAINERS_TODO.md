# Docker game containers: TODO plan

Status: planned, not started. Written 2026-12-01 from a review of the panel, both agents and the
owner's container brief. Work on `working`, small jobs (Sonnet medium for code, Haiku medium for
checks), shared notes in `docs/plans/DOCKER_CONTAINERS_PROGRESS.md`. Do not deploy without approval.

## What already exists (verified 2026-12-01)

- Panel: `includes/execution_backend.php` (gse_execution_runtime, gse_container_request,
  gse_runtime_images, admin render), `container_game_*_result` wrappers in `includes/lib_remote.php`,
  tables `runtime_images` (2 rows live) and `home_execution_runtime` (0 live homes use it).
- Linux agent: container_game_start/stop/status/command/logs/remove, desired-state recovery, FIFO
  console, `/game` and `/run/gse` mounts, non-root UID, `--cap-drop ALL`, `no-new-privileges`,
  `--init`, pids/memory/cpu limits, read-only root + tmpfs, container usage sampling.
- Windows agent: basic container RPCs (capabilities/create/inspect/start/stop/delete) only; no game
  lifecycle; its Runtime.pm still builds Linux-only Docker arguments.
- Minecraft in Docker was tested on Linux. No customer game runs in a container today.

## Gaps found in the review

1. Logs, console, status and some stops bypass the dispatcher: 16 `get_log` calls, 3
   `remote_server_status`, 4 `remote_stop_server` (log.php, get_server_log.php, view_server_log.php,
   update_server.php, update_actions.php, cron-reseller.php, ...).
2. Readiness is TCP-only (agent_core.pl ~2017), so UDP games never read as ready.
3. Agent user has `NOPASSWD:ALL` sudo and the panel `sudo_exec` RPC runs root commands (agent T-025).
4. No disk quota for bind-mounted game files (agent T-026). Hosts are ext4.
5. Container networking blocks reaching other games on the host public IP (agent T-027).
6. Companion bot launcher builds a Windows batch file and only uses the first bot.
7. Docker is installed on core (panel host). Core must never run customer code.

## Decisions (owner, 2026-12-01)

- Hyper-V isolation: NOT needed. Process isolation (shares the Windows kernel, image build must
  match host build 20348 / ltsc2022) covers reviewed Steam games such as DayZ and Arma. Hyper-V
  would add nested virtualization in Proxmox and extra RAM per container on game3 (no RAM can be
  added). Revisit only if customers may upload native-code mods (DLLs) for Windows games; until
  then such uploads stay native and reviewed.
- LinuxGSM: use its MIT-licensed game data (dependencies, ports, start parameters) to fill XML
  metadata and to build our own base images. Do not run LinuxGSM images as the manager (their
  entrypoint, hourly update checks, monitor and /data layout fight GSE control).
- Mode A (container entrypoint = agent-written launch.sh) is the default. A small supervisor is added
  only when a bot must share the container.

## Open decisions (owner)

- [ ] Disk quota method: per-home quota-backed loop image, dedicated XFS volume for container homes,
      or "monitor and stop" only (custom JARs wait until a hard quota exists).
- [ ] Linux container test host (suggest game4). Not core.
- [ ] game3 Windows licence: it runs Server 2022 Standard **Evaluation**; containers need the
      Containers feature + Docker Engine (one reboot, needs approval).

## Phases (each = 1-3 small jobs)

### Phase 0 - security first
- [ ] Replace `sudo_exec` and `NOPASSWD:ALL` with a fixed allow-list of agent helper commands.
- [ ] Route every log/console/status/stop call through the dispatcher (`*_result` wrappers).

### Phase 1 - Linux MVP on the test host
- [ ] Game-appropriate readiness: TCP, UDP via existing LGSL/GameQ query, or process policy per game.
- [ ] Optional container metadata in game XML (supported/preferred/required, image profile, stop
      command, timeout, readiness) imported by the existing configuration sync.
- [ ] Runtime image admin page on `runtime_images` (name, repo, tag, pinned digest, OS, arch, java
      version, enabled). Customers never enter image names.
- [ ] Base images: steamcmd + i386 libs, Java 8/17/21. Pin digests.
- [ ] Customer paths always relative (`/`); agent enforces the payload root (realpath, no symlink or
      hard-link escape, safe archive extraction).
- [ ] Container limits come from the resource allocation (one source of truth), not hand-set values.
- [ ] Never fall back to native for a game marked container-required.

### Phase 2 - installs, updates, console
- [ ] Install and update run inside the container (SteamCMD/rsync/archive), states INSTALLING,
      INSTALLED, INSTALL_FAILED, UPDATE_IN_PROGRESS.
- [ ] Console and logs through container_game_command/logs, bounded log sizes.
- [ ] Admin game monitor shows backend, image + digest, container and game health.

### Phase 3 - quotas and custom Minecraft JARs (after the quota decision)
- [ ] Hard storage quota per home; logs and tmpfs bounded.
- [ ] Custom JAR selection limited to the home; container mandatory; harmless isolation tests.

### Phase 4 - companion bots
- [ ] Bots run in the same container under a small supervisor; start/stop policies from the existing
      manifest; separate Game/Bot status. Sidecar containers only if a bot needs another runtime.

### Phase 5 - Windows containers (after the licence decision)
- [ ] Install Containers feature + Docker Engine on a test Windows VM first, then game3 with approval.
- [ ] Windows-specific Runtime.pm argument builder (no --cap-drop/--ipc/--tmpfs/UID; process isolation;
      `C:\game` mount).
- [ ] Windows container_game_* RPCs with the same contract as Linux; one DayZ test.

### Phase 6 - networking and migration
- [ ] Per-home private networks; explicit allowed links (bot to RCON, DayZ to MySQL, proxy to backend).
- [ ] Admin native-to-container migration with backup and rollback (never native for required games).

### Phase 7 - release gates
- [ ] Security acceptance tests (owner brief section 46) pass on the test host.
- [ ] Functional tests (brief section 47) for Minecraft, CS 1.6, GMod, CS2, Rust.
- [ ] Measured native vs Docker comparison (1/5/10 servers) before Docker becomes the default.

## Deferred
Hyper-V isolation, host-to-host container migration, LinuxGSM as an install provider, sidecar
networks for shared services.

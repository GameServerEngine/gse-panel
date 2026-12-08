# GSE game storage: copy-on-write templates — implementation TODO

Status: planned; no production changes authorized by this document.
Owner: Frank / implementation TBD. Date: 2026-12-07.

## Objective

Make repeated installations of the same game/version fast and space-efficient so smaller NVMe drives become viable. Keep the existing GSE installation paths, SteamCMD/rsync methods, Windows Desktop Experience, Linux and Windows agent parity, FTP, configuration editing and customer isolation. This is a core agent/panel optimization, not a separate hosting product.

## Baseline and target storage

Read-only inspections on 2026-12-07:
- GAME3 (Kansas City, Windows Server 2022 Standard Evaluation, Proxmox VM 111 on node1): 512 GiB NTFS virtual disk backed by NVMe ZFS pool gamedata; guest had about 212 GiB free and pool about 222 GiB allocatable at inspection. Target: separate thin-provisioned ReFS game volume; NTFS OS stays intact. Server 49 is Arma 2 DayZ Mod (~18.28 decimal GB logical files, 1,084 files); server 52 is DayZ Standalone.
- GAME4 (Washington DC, Linux VM): 500 GiB virtual disk, ext4 root. Target: separate Btrfs game disk; verify host capacity, kernel/tools and discard.
- GAME5 (Dallas KVM VPS): 150 GiB virtual disk, ext4 root; ~56 GiB free; kernel 6.8, Btrfs and loop devices/tools available.
- GAME6 (NYC KVM VPS): 150 GiB virtual disk, ext4 root; ~114 GiB free; kernel 6.8, Btrfs and loop devices/tools available.
- VPS preferred: native game partition or added disk; existing ext4 root shrink requires offline rescue access, verified backup and downtime. File-backed Btrfs is a test/fallback, not preferred production layout. No mounting or clone tests performed on VPS yet. Recheck all figures before work.

## Phase 1 — Pilot storage and safety

- [ ] Inventory actual game paths, volume/partition layouts, OS space requirements, physical pool headroom, quotas, permissions, current game usage and backup coverage.
- [ ] Confirm supported ReFS formatting on GAME3 and Server 2022 block-clone APIs; do not assume ordinary copy/robocopy/Cygwin cp uses block cloning.
- [ ] Provision isolated ~40–50 GiB test disks on GAME4 (Btrfs) and GAME3 (ReFS) only after checking free physical capacity and thin provisioning; never format an existing game or OS disk.
- [ ] Test GAME6 file-backed Btrfs with bounded, preferably preallocated image and reserved root headroom; test GAME5 only after space review. Verify mount persistence and failure behavior. Benchmark versus a native volume.
- [ ] Prefer native Btrfs partitions/disks for Linux and ReFS data volumes for Windows; OS remains ext4/NTFS. Keep GUI/RDP and interactive game diagnostics on Windows. Do not attempt NTFS-to-ReFS in-place conversion.
- [ ] Test mount failure handling: agent must refuse provisioning rather than write to the root filesystem or empty underlying mount directory.
- [ ] Confirm physical discard/TRIM, quotas, free-space reporting, snapshot behavior, performance and crash recovery end-to-end; avoid unsafe overcommit.

## Phase 2 — Agent installation and templates (Windows and Linux)

- [ ] Add capability probe for actual source/destination volumes, not just OS or Proxmox backing filesystem. Prefer Btrfs/XFS reflink, supported ReFS block clone, or native ZFS dataset clone where exposed; fallback to standard local copy, then existing remote source.
- [ ] Preserve XML-driven installation methods (SteamCMD, rsync, archives), pre-install/transfer/verify/post-install flow and supplemental content. Separate template-safe steps from per-customer steps; audit XML scripts for secrets, user-specific paths, configs and mutable content.
- [ ] On first order, install a clean base into staging on the game volume; verify file manifest/build; publish atomically; clone first customer's files and run per-instance configuration. No need to preinstall all games.
- [ ] Key templates by game, OS, architecture, branch/build/version, content profile and installer identity. Keep protected templates inaccessible to customer FTP and game processes; never use a live customer installation as a template.
- [ ] Linux: implement tested cp -a --reflink=always (or native equivalent); handle ownership, ACLs and symlinks. Windows: implement and validate FSCTL_DUPLICATE_EXTENTS_TO_FILE or supported equivalent with required alignment, file sizes and safe fallback for unsupported ranges/files. Never use hardlinks for writable customer data.
- [ ] Ensure atomic staging, per-template locking for concurrent orders, interruption recovery, manifest validation, rollback, accurate failure logs and no orphaned partial clones. Verify source/destination same supported volume.
- [ ] Preserve customer configs, mods, saves, credentials, ports, startup scripts and FTP paths. Customer writes, deletes and replacements must never alter other clones or the master.
- [ ] Version templates on updates; existing customers stay on their version until updated through normal workflow. Test large replacements, SteamCMD validation, mod installs, rollback and safe template garbage collection.
- [ ] Support template cache limits, pinning, prefetch on demand, last-used time, eviction and active reference/dependency tracking. Keep native ZFS snapshot dependencies in mind.

## Phase 3 — Panel and resource accounting

- [ ] Extend both agent capability/telemetry contracts: filesystem, clone support/probe result, template/build availability, logical usage, actual volume free/allocated space, shared/exclusive usage when reliably measurable, snapshot overhead and installation times.
- [ ] Distinguish customer logical quota from physical pool consumption. Do not sum apparent directory sizes as physical usage; avoid counting shared blocks per customer. Report uncertainty where exact exclusive attribution is unavailable.
- [ ] Update capacity/pricing/placement logic: first install needs full template size plus headroom; warm install reserves projected unique growth, update/replacement space and metadata. Physical storage floor remains a hard constraint; retain CPU/RAM/I/O/port/location/OS gates.
- [ ] Prefer compatible agents with warm templates only after required placement constraints are met. Keep conventional agents fully supported and avoid making clone-only capacity promises.
- [ ] Add admin controls per agent, template inventory, cache policies, storage health and savings, failure logs and measured install performance; use existing resource management and agent UI, not a parallel control plane.
- [ ] Add versioned protocol, backward compatibility, tests and documentation in panel and both agent repositories before rollout.

## Phase 4 — Backups and migration

- [ ] Retain Proxmox Backup Server for VM disaster recovery and Restic for portable per-game/VPS backups. Verify actual schedules, coverage, mount traversal, repository capacity and retention.
- [ ] Back up clean versioned templates and all customer data, configs, mods, saves and databases. Use game quiescence/save hooks and consistent SQL exports; validate ReFS/VSS and Btrfs snapshot use. Local snapshots are not off-site backup.
- [ ] Test full logical Restic backup/restore and VM recovery including new disks; Restic dedup can reduce repository storage but normal restore may not recreate shared extents. Budget restore space; template-aware restore is a later optimization with deleted-file tracking and exact build verification.
- [ ] Migrate existing games in controlled batches: verified backups, copy/test, maintenance stop and final sync, preserve ACLs/ownership and paths, verify FTP/config editing/game launch, then retire old copy only after signoff. For existing duplicates, establish a clean matching master and only re-share verified identical data while preserving all unique customer files.
- [ ] Retain rollback path; do not repartition mounted ext4 or delete the old data before validation. For VPS native repartitioning require rescue access and explicit maintenance approval. No production migration before pilot acceptance.

## Phase 5 — Benchmarks and acceptance

- [ ] Start with a small game, then a clean DayZ Mod (server 49 class) and DayZ Standalone (server 52 class) or comparable Linux-supported games; do not alter running customer servers to benchmark.
- [ ] Compare cold install, ordinary cached copy, clone of 1/5/10 instances, patch/update, deletion, restart, concurrent provisioning, backup and restore.
- [ ] Record elapsed time, logical and physical bytes (guest volume and host pool where available), CPU/RAM, read/write throughput, IOPS/latency, game tick performance and root/pool headroom. Measure after filesystem flush and account for compression, snapshots and metadata.
- [ ] Prove mutation isolation by editing, deleting and replacing files, adding mods, and comparing master/other clone hashes. Test permissions and no customer access to template directories.
- [ ] Verify fallback on ext4/NTFS and unsupported ReFS operations, full-disk handling, interrupted installs, version changes and recovery. No silent slow copy reported as clone.
- [ ] Acceptance: correct game starts and diagnostics, isolated files, measured storage savings, faster warm installs than normal local copy, no unacceptable game I/O regression, backup/restore verified and no unsafe overcommit. Establish numeric performance thresholds from baseline before rollout.
- [ ] Roll out GAME4/GAME3 first, then GAME6/GAME5 after pilot; document deployment and rollback, commit implementation per repo and seek approval before production changes.

## Potential results (illustrative, not guaranteed)

Assume a 20 GB clean base and 1 GB unique data per customer, same build and volume; ordinary storage has no extra master. Clone storage includes one retained master.

| Customers | Ordinary GB | Cloned GB | Reduction |
|---:|---:|---:|---:|
| 1 | 21 | 21 | 0% |
| 5 | 105 | 25 | 76.2% |
| 10 | 210 | 30 | 85.7% |
| 20 | 420 | 40 | 90.5% |
| 50 | 1050 | 70 | 93.3% |

Server 49's measured 18.28 GB logical footprint suggests similar potential for repeated DayZ Mod installs, but a fresh clean template must be measured separately. A unique game yields little or no savings; benefit depends on repeated games on the same volume. Large updates, mods, different versions, snapshots, quotas, metadata and actual allocation reduce savings. Warm clone provisioning could take seconds plus validation and customer configuration; cold install still downloads. NVMe can improve I/O latency, but cloning does not reduce the game's intrinsic RAM/CPU requirements or guarantee higher hosting density. Validate costs/capacity with real measurements.

## Scope

Planning only. Do not deploy, format disks, change partitions, migrate games, or alter backup schedules without separate implementation approval.

# Game switch and customer backups (2026-12-07)

## Customer backups (Backup/Restore)

Each game server has its own restic repository on the backup server (rest-server on node0,
`/backup/restic-gse` on the 1.8 TB backup disk, next to the Proxmox Backup Server datastore). The agent of the game's machine runs restic as a job; the panel never
puts the repository password in an argument.

- **First backup (baseline).** When "Initial backup at install" is on (Backup/Restore Admin,
  on by default), `cron/cron-backups.php` makes one backup of every installed game server
  that has none for its current game. One backup runs per machine at a time, and it only
  starts when it fits on the backup server with 150 GB left over for the Proxmox VM backups that share the disk (`restic-home-admin space`).
- **Changes only.** restic stores each piece of data once per repository, so every later
  backup uploads only what changed since the last one.
- **Customer backups.** Up to 5 per server (`RESTIC_CUSTOMER_LIMIT`); the oldest is removed
  when a sixth is made. Baseline and game-change backups do not count.
- **Restore.** The server is stopped, then its folder becomes exactly what the backup holds
  (`restic restore <id>:<folder> --target <folder> --delete`): changed files come back, files
  added since are removed. Only backups of the game the server runs now can be restored.
- **Linux and Windows.** Both agents run the same allowlisted restic commands
  (`restic_job_argv_ok`). Linux jobs keep their state in `<agent folder>/restic-jobs` and run
  restic through `sudo -n` when the agent user may (game folders belong to per-server users
  `gamehome<id>`, and a restore as root puts each file's owner back).
- **Agent restarts.** On Linux a running backup is part of the agent service, so restarting
  the agent stops it; the job is then recorded as failed and the worker starts the baseline
  again after 6 hours. Restart agents when no backup is running.
- **Jobs.** Every backup and restore has a row in `restic_jobs`. A job that outlives the web
  request is recorded by the next page view or by the worker.

## Changing the game (Edit game server > Change game type)

For the server's owner and for admins (`?m=user_games&p=switch&home_id=N`).

1. **Choose.** Customers see the games offered at the server's location; admins also see every
   game that runs on the machine's OS. The page shows the new price, the new end of the paid
   time and the disk check before anything happens. Confirm by typing CHANGE.
2. **Checks.** Enough free disk for the new game while the old one is still on the disk
   (admin disk requirement, else the largest measured install of that game, else 20 GB, plus
   20% and 5 GB); no open renewal invoice; at least a day of paid time left after the change;
   room on the backup server; customers once per 24 hours (admins unlimited).
3. **Backup.** The server stops and the old game is backed up (kind `switch`). It is kept until
   the customer changes back to that game or the server is deleted.
4. **Swap.** The old folder is moved aside (`switch-old-<id>`) and an empty folder takes its
   place. The panel sets the new game, its default mod with the chosen slots, and clears the
   saved start settings. Ports stay the same.
5. **Install.** A fresh install of the new game, or, when the customer changes back to a game
   they left before, a restore of the backup saved then (the customer can choose).
6. **Finish.** The paid time is converted by value: days left x old daily price / new daily
   price (a dearer game gives fewer days, a cheaper one more). The order, its locked price and
   the term end follow the new game. Only then the old folder is deleted.

If the backup fails, nothing changes. If the install or restore fails, the old folder comes back
and the panel rows are put back as they were; billing is untouched. The worker and the switch
page both move a switch forward; a database lock keeps them apart.

## Pieces

- Panel: `modules/user_games/game_switch.php` (switch), `game_switch_lib.php` (rules, tested),
  `switch_game.php` (page), `modules/backup-restore/function.php` (jobs, restore, prune),
  `restic_lib.php` (argv, tested), `cron/cron-backups.php` (worker),
  `modules/gamemanager/home_maintenance.php` (stop before file work).
- Tables: `restic_jobs`, `restic_snapshots.home_cfg_id`, `restic_homes.repo_inited`
  (backup-restore db_version 2), `game_switches` (user_games db_version 4).
- Agents: `home_switch_slot` RPC (space, park, unpark, discard, status); restic allowlist with
  the `switch` kind and the in-place restore.
- Backup server: `restic-home-admin space`, allowed by `restic-home-admin-ssh`.

The old admin-only "Change game type" (changed the game in the panel without a backup, install
or billing change) is removed.

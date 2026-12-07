# Status history

Default module. Admins can change the poll interval and keep times. Reporting is enabled per remote agent from Remote servers.

## Parts

- `poller.php`: long-running CLI loop, started by `install/gse-status-poller.service`. It asks one
  agent per interval, round robin, so each server is refreshed every (servers x interval) seconds.
  Pages never call agents for this data.
- `includes/status_history_lib.php`: the pure arithmetic (percentages, rates, parsing, rollups).
  No database access, so it can be tested alone.
- Tables (migration `sql/migrations/0009_status_history.sql`):
  - `status_sample`: one row per poll, kept for the raw window (default 6 hours).
  - `status_hour`: one row per server per clock hour, kept for the hourly window (default 7 days).
  - `status_day`: one row per server per local day, kept for the daily window (default 365 days).
- `server_baseline`: one daily agent hardware/storage baseline, keyed by agent and measured time.
- `includes/game_usage_lib.php`: the same for game usage (parsing the `home.` and `container.`
  lines, building rows, hourly and daily rollups). Tests: `tests/game_usage_test.php`.
- Game usage tables (migration `sql/migrations/0013_game_usage.sql`), same keep times as above:
  - `game_sample`: one row per game server or container per poll.
  - `game_hour`, `game_day`: one row per game server or container per hour or local day. CPU is in
    cores in use, and averages and peaks count only the samples where the server was RUNNING, so
    they show what a game uses while it runs. Disk is the largest folder size seen.
  - A series is one game server (`home_id`, with the `game_key` of its game) or one container the
    panel does not manage (`home_id` 0, `label` = container name, `process` = its main process).
  - The Game Catalog review table shows the RAM seen per game as a hint (from the daily summaries
    of these samples, see `modules/billing/includes/allocation_measured.php`).

## Settings (panel settings table)

| key | default | range |
| --- | --- | --- |
| `status_history_interval_seconds` | 30 | 10 to 3600 |
| `status_history_raw_hours` | 25 | 1 to 48 |
| `status_history_hourly_days` | 14 | 1 to 90 |
| `status_history_daily_days` | 365 | 30 to 3650 |

## Agent call: `status_sample`

Encrypted like `mon_stats`. The reply starts with `1;` and then one `key=value` per line:

- `cores`, `uptime` (seconds), `load1`
- `cpu_total`, `cpu_idle`: cumulative jiffies from `/proc/stat` (CPU percent is the change between samples)
- `net_rx`, `net_tx`: cumulative bytes over all non-loopback interfaces (rates are the change between samples)
- `mem_total`, `mem_used`: bytes (`mem_used` = total minus available)
- `disk_total`, `disk_used`: bytes for the root filesystem
- `proc_cpu.1` to `proc_cpu.5` and `proc_ram.1` to `proc_ram.5`: `pid|name|value`
  (value is CPU percent for `proc_cpu` and bytes of RAM for `proc_ram`)
- `home.<id>`: `state|cpu|ram|disk|disk_at`, one per game server with a status file. CPU is percent
  of the machine, RAM in bytes, both for the game and bot process trees (and the server's own
  container). `disk` is the folder size in bytes, measured by the agent in the background at most
  once an hour, and `disk_at` when; both are empty until the first measurement.
- `container.<n>` (Linux): `name|image|cpu|ram|process`, one per Docker container that is not a game
  server's own container.
- `baseline`: JSON emitted at most once per day with CPU model/score and disk write/fsync results. A
  baseline with `error` is retained when the test volume could not be written.

The poller calls only agents whose `remote_servers.stats_enabled` is 1. The Remote servers page has
per-agent and all-on/all-off controls. The old `status_history_enabled` setting is migrated into those
switches and removed.

## Ranges and game page

Charts query the database on demand: 30m, 1h, 6h, and 24h use raw samples; 5d and 10d use hourly
rollups; 30d, 3mo (90 days), and 6mo (182 days) use daily rollups. The default is 24h. The `game`
page selects a game key and shows running-only RAM and CPU averages/peaks and largest disk across
agents, with per-home charts and last-seen data.

Until an agent implements `status_sample`, its server shows UNKNOWN (`unknown_agent`), not DOWN.

## Status codes

- `ok`: UP
- `down`: no answer from the agent (DOWN)
- `unknown_agent`: the agent refused or does not know `status_sample`
- `unknown_key`: the encryption key does not match
- `unknown_reply`: the reply could not be read

## Install

Panel installs and updates run the migration. Then install the poller unit:
copy `install/gse-status-poller.service` to `/etc/systemd/system/`, check the paths, then
`systemctl enable --now gse-status-poller`.

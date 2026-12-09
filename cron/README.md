# Panel cron scripts

Every scheduled PHP script for the panel lives in this folder. To find a job, look here.
To add one, copy the header from an existing script (see "Adding a script" below).

Run any script by hand from the panel root with the CLI, for example:

    php /var/www/html/GSE/Panel/cron/cron-shop.php

Each script refuses browser requests (it returns 404 unless it runs under the CLI), so
these files cannot be triggered from a web page.

## Scripts and suggested schedule

| Script | Job | Suggested cron line | Status |
|---|---|---|---|
| `cron-shop.php` | Billing lifecycle: renewal invoices, auto-renew charges, suspension at the due date, deletion. Timings come from Billing > Settings. Add `--dry-run` to see what it would do without changing anything. Does nothing while Billing > Payment gateways > Automatic billing is off (the default). | `0 3 * * *` with `flock -n /tmp/gse-cron-shop.lock` | Installed by `scripts/install-panel.sh` in `/etc/cron.d/gse-panel` |
| `cron-backups.php` | Records finished backup and restore jobs, moves game changes (Change game type) forward, and makes the first backup of each installed game server. | `* * * * *` with `flock -n /tmp/gse-cron-backups.lock` | Installed by `scripts/install-panel.sh` in `/etc/cron.d/gse-panel` |
| `cron-content.php` | Installs the Server Content a customer ordered with a game (add-ons, missions, Server Bots) once the game install has finished: one step per server per run, requirements first, a failed item is tried 3 times then logged and given up. | `* * * * *` with `flock -n /tmp/gse-cron-content.lock` | Installed by `scripts/install-panel.sh` in `/etc/cron.d/gse-panel` |
| `cron-purge.php` | Removes customer restic backup repos of deleted game servers after 7 days. | `30 3 * * *` | Installed by `scripts/install-panel.sh` in `/etc/cron.d/gse-panel` |
| `cron-reseller.php` | Removes expired reseller game homes. | `0 4 * * *` | Work in progress, not scheduled. |

Replace `/var/www/html/GSE/Panel` with your panel path. Add the lines with `crontab -e`
as the web server user (for example `www-data` or `apache`). Logs go to `/var/log/gse-*.log`.

## Adding a script

1. Put the file in this folder. Name it after its job, in lowercase with dashes.
2. Start it with a header that says what it does, how to run it by hand, the suggested
   cron line, and whether it is safe to re-run.
3. Add the CLI guard right after the header (the one in `cron-purge.php`):
   `if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }`
4. Use paths relative to the panel root after `chdir('..')`, since the file lives one folder down.
5. Add a row to the table above.

# Automatic agent install over SSH/SFTP (Linux)

Administration > Remote Agents > "Add a Linux server automatically over SSH" (`?m=server&p=deploy`).
The manual form on the Remote Agents page is unchanged and still works.

**Status: implemented, unit-tested, and run once against a real machine (VM131, see below).** Windows is not supported.

## What an admin does

One form, one submit. Enter the server name, the machine's **IP or host name** (used for SSH and for the panel to reach the
agent), the SSH port, the **SSH user** (root, or a user with sudo), a **password or a private key** (no passphrase), the optional
**public game IP**, and the panel's https address, then press "Install the agent". Any address works (public, VPN or private).

The panel reads the machine's SSH host key on that first connection, pins it for the rest of the job and shows its SHA256
fingerprint on the result page and in the job log. There is no separate confirm step: the first connection is trusted. On a network
you do not trust, compare the fingerprint with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the machine.

The job page shows progress and refreshes while the job runs. The start page lists the last 10 jobs.

The pages are admin-only (navigation `access="admin"` plus an `isAdmin` check) and every POST needs the session CSRF token
(`includes/diagnostics/csrf.php`).

The install does **not** touch SSH settings, the firewall or the SSH user: a new server needs public SSH (and usually root)
access while it is set up. Locking SSH down is a separate, later step that is not part of this job.

## The installer contract (checked against gse-agent-linux)

`gse-agent-linux-install.sh --panel URL --key-file FILE --password-file FILE --zip FILE --reinstall`

| Option | Used for |
| --- | --- |
| `--panel URL` | the panel address the installer enrolls against (`agent_enroll.php`) |
| `--key-file FILE` | the agent key, first line of the file. **New** (the installer only had `--key KEY`, visible in `ps`). |
| `--password-file FILE` | the agent user's password, first line. **New.** Replaces typing it at the prompt. |
| `--zip FILE` | install this release ZIP and do not download one (the panel already verified it) |
| `--reinstall` | take over a machine that already has an agent or the agent user (see below). The panel always passes it. |

The installer refuses a secret file that is not owned by root or the sudo user, or is readable by others.
The `.sha256` asset exists **only for the release ZIP**, not for `gse-agent-linux-install.sh`, so the panel
verifies the ZIP and takes the installer out of the same ZIP.

The password is generated per job (24 letters/digits) and kept only in the 0600 credential file. It becomes the agent
user's password and the agent's `sudo_password`. If the agent user (default `gameserver`) already exists, the installer
sets its password to the generated one (it runs as root) instead of failing. If an agent is already installed in the
folder, `--reinstall` saves its `Cfg/Config.pm` as `Config.pm.bak-<date>`, stops its service, reuses that service and
re-points the agent to this panel (new key, panel URLs, server number). Without `--reinstall` the installer still refuses
an existing agent. The agent always listens on `0.0.0.0` (like every other agent).

## The job (`includes/agent_deploy_job.php`, `scripts/agent_deploy_worker.php`)

The web request only validates, creates a row in `agent_deploy_job` (migration `0019`) and a credential file, and
starts the worker. Steps, in order; finished steps are recorded in `steps_done` and skipped on a rerun:

| Step | What it does |
| --- | --- |
| ssh_probe | Logs in and runs `true`. The host key must equal the pinned one. |
| sudo_check | Root needs nothing. Otherwise `sudo -n true`; if that fails and a password was given, `sudo -S` with the login password on stdin (never on a command line). The result (root, nopasswd or password) is reused by run_installer. A user with neither is refused. |
| os_check | Ubuntu or Debian, x86_64 only. |
| register | Finds a server row with the same management address and agent port, or adds one with a new 16-character key. `install_enabled` is set to 0. |
| fetch_installer | Downloads the agent release ZIP and its `.sha256` from the release the update settings select, checks the hash, takes the installer out of the ZIP and refuses an installer without `--key-file`/`--password-file`. |
| upload | SFTP into `/tmp/gse-agent-deploy` (0700): installer (0700), `agent.zip`, `agent.key` and `agent.pass` (0600). |
| run_installer | `[sudo -n \| sudo -S -p ''] bash installer --panel <url> --key-file ... --password-file ... --zip ... --reinstall` (up to 900 s; nothing in front of `bash` for root). |
| verify_agent | The panel calls the agent RPC (`status_chk`) for up to 60 s. |
| reserve_ports | Adds active `static_port_reservations` for the agent port, FTP and SSH so the block allocator skips them. |
| finish | Turns sales on only if the admin ticked the box **and** the agent was verified. |

The remote work folder (which held the key files and the ZIP) is removed, the local work folder is emptied and the
credential is deleted when the job ends, success or failure.

### Safety rules

- No arbitrary commands: `ssh_deploy_remote_steps()` is a fixed list; unknown names throw.
- `ssh`/`sftp` are started with an argument list (no shell). Host, user, port and paths are validated.
- `StrictHostKeyChecking=yes` against a known_hosts file holding only the pinned key. The key is read once, when the job
  is created (trusted on that first connection) and pinned for every later connection of the job.
- Password: `SSH_ASKPASS` script reading a 0600 file; never on a command line. Key: 0600 file. Both live in a 0700
  per-job folder under `GSE_DEPLOY_DIR` (default `/var/lib/gse-panel/deploy`) and are overwritten and deleted at the end.
  They are not stored in the database.
- Logs pass through `ssh_deploy_redact()` (password, agent key, agent user password, private-key blocks).
- Bounds: 30 minutes per job, 900 s for the installer, 900 s for the ZIP upload, 30 s for checks, output capped at 256 KB,
  ZIP download capped at 500 MB. A step is tried twice only for network-looking errors.

### Durability

- One worker per job: the worker takes a MySQL `GET_LOCK('gse_deploy_job_<id>')` for as long as its database
  connection lives. If the worker is killed, MySQL frees the lock and the next `--resume` takes the job over at once.
  A live worker is never taken over.
- Without that lock (not the normal path) the lease is `locked_until`, set to 1000 s at each step, longer than the
  slowest step. Before this change it was 300 s, shorter than the installer step: a cron `--resume` could have started a
  second installer. Fixed.
- A job whose worker dies repeatedly is not retried for ever: at most 5 attempts.
- `--resume` first fails every job past its deadline that has no worker and deletes its credential and files, so a
  killed worker cannot leave a password on disk.
- Cron line: `* * * * * php /path/to/scripts/agent_deploy_worker.php --resume`. Without it a job whose worker was killed waits.
- Idempotent: a rerun finds the server by management address + port and reuses its row and key.

### Network and ports

- SSH goes to the address entered on the form, any address. The panel does not open any port.
- The agent port 12679 is reached on the same address (the form has no separate management address). The agent listens on all addresses.
- The machine must reach the **panel's https address** (the installer calls `agent_enroll.php` from it). Check that before a pilot.
- The public game IP is saved as the server's `display_public_ip`. If the management address is private, `use_nat` is set so the
  existing game-IP rules (`includes/game_ip.php`) accept private bind addresses. **Check the IPs the agent reports after install.**
- Game ports still come from the existing allocator: blocks of 100 in 2000-24000, skipping reserved ports.
- The installer opens the agent and FTP ports in `ufw` if ufw is active. Other firewall rules are not changed by this job.
  Opening game ports on the public IP is a separate step.

## Real test: Washington DC VM131 (game-node3), 2026-11-28

Run from the isolated dev panel (fresh install of this branch) against VM131, over the VPN (WireGuard 10.255.0.171).
Job 2 passed every step in about 5 minutes: ssh_probe, sudo_check, os_check, register, fetch_installer (testing-1.10.0,
sha256 verified), upload, run_installer, verify_agent, reserve_ports, finish. Checked by hand afterwards:

- agent_core service active and enabled; the agent (1.10.0) listens only on 10.255.0.171:12679; pure-ftpd on 21.
- The gameserver user has the generated password; no key or password file is left on the machine or in the panel's work folder.
- Panel to agent: `status_chk` = 1; the status poller records samples for the server. Agent to panel: enrollment and the ready call.
- Ports: agent 12679, FTP 21 and SSH 22 reserved for the server; the allocator gives the first game block 2000-2099.

Found and fixed by the real run: the Remote Agents navigation.xml was invalid (missing space); the agent release picker took
GitHub's list order (testing-1.9.0) instead of the highest version (testing-1.10.0); fresh installs had port_block_size 10
instead of 100.

Before a run:
- The machine needs a private address the panel reaches and from which it reaches the panel's https address (our hosts: a
  wg-mesh system peer). Without that the job installs the agent but the panel cannot talk to it.
- Cron line on the panel host: `* * * * * php /path/to/scripts/agent_deploy_worker.php --resume`.
- The game IP the installer reports is the machine's own address (here 192.168.100.20, behind node3 NAT). Set the public game IP
  when it is assigned.

Open: Windows (not supported). The one-form flow, root and sudo-with-password logins and `--reinstall` have unit tests but have not been run on a real machine yet (first target: game4, 15.204.131.197).

## Tests

`php tests/agent_deploy_test.php`

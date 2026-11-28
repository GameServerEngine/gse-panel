# Automatic agent install over SSH/SFTP (Linux pilot)

Administration > Remote Agents > "Add a Linux server automatically over SSH" (`?m=server&p=deploy`).
The manual form on the Remote Agents page is unchanged and still works.

**Status: implemented and unit-tested. Not yet run against a real machine.** Windows is not supported.

## What an admin does

1. Enter the server name, the **private** SSH address/port/user, the management address (panel to agent;
   empty = the SSH address), the **public game IP** and the panel's https address. Pick password or key login.
2. The panel reads the machine's SSH host key and shows its SHA256 fingerprint. The admin compares it with
   `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` on the machine. Confirming pins that key for the job.
3. The admin types the password (or pastes a private key without a passphrase) and starts the job.
4. The job page shows progress. It refreshes while the job runs.

The pages are admin-only (navigation `access="admin"` plus an `isAdmin` check) and every POST needs the session
CSRF token (`includes/diagnostics/csrf.php`) plus a one-time token for the pending form.

## The job (`includes/agent_deploy_job.php`, `scripts/agent_deploy_worker.php`)

The web request only validates, creates a row in `agent_deploy_job` (migration `0017`) and a credential file, and
starts the worker. Steps, in order; finished steps are recorded in `steps_done` and skipped on a rerun:

| Step | What it does |
| --- | --- |
| ssh_probe | Logs in and runs `true`. Host key must equal the pinned one. |
| sudo_check | `sudo -n true`. A user that needs a sudo password is refused. |
| os_check | Ubuntu or Debian, x86_64 only. |
| register | Finds a server row with the same management address and agent port, or adds one with a new 16-character key. `install_enabled` is set to 0. |
| fetch_installer | Downloads `gse-agent-linux-install.sh` and its `.sha256` from the release the update settings select; stops if the hash differs. |
| upload | SFTP: installer (0700) and `agent.key` (0600) into `/tmp/gse-agent-deploy` (0700). |
| run_installer | `sudo -n bash installer --panel-url <url> --agent-key-file <file>`. |
| verify_agent | The panel calls the agent RPC (`status_chk`) for up to 60 s. |
| reserve_ports | Adds active `static_port_reservations` for the agent port, FTP and SSH so the block allocator skips them. |
| finish | Turns sales on only if the admin ticked the box **and** the agent was verified. |

The remote work folder (which held the key file) is removed and the credential deleted when the job ends,
success or failure.

### Safety rules

- No arbitrary commands: `ssh_deploy_remote_steps()` is a fixed list; unknown names throw.
- `ssh`/`sftp` are started with an argument list (no shell). Host, user, port and paths are validated.
- `StrictHostKeyChecking=yes` against a known_hosts file holding only the pinned key. No trust on first use.
- Password: `SSH_ASKPASS` script reading a 0600 file; never on a command line. Key: 0600 file. Both live in a 0700
  per-job folder under `GSE_DEPLOY_DIR` (default `/var/lib/gse-panel/deploy`) and are overwritten and deleted at the end.
  They are not stored in the database.
- Logs pass through `ssh_deploy_redact()` (password, agent key, private-key blocks).
- Bounds: 20 minutes per job, 600 s for the installer, 120 s per upload, 30 s for checks, output capped at 256 KB.
  A step is tried twice only for network-looking errors (timeouts, refused or reset connections).
- Durable: the worker claims the job with a token, and a lock that is not renewed for 5 minutes lets another worker
  take over. Add a cron line `* * * * * php /path/to/scripts/agent_deploy_worker.php --resume` to pick up jobs whose worker was killed.
- Idempotent: a rerun finds the server by management address + port and reuses its row and key.

### Network and ports

- SSH is only ever to the private address. The panel does not open any port.
- The agent port 12679 is reached on the **management** address. The form refuses a management address equal to the public game IP.
- The public game IP is saved as the server's `display_public_ip`. If the management address is private, `use_nat` is set so the
  existing game-IP rules (`includes/game_ip.php`) accept private bind addresses. **Check the IPs the agent reports after install.**
- Game ports still come from the existing allocator: blocks of 100 in 2000-24000, skipping reserved ports.
- Firewall rules on the machine are not changed by this job. Opening game ports on the public IP is a separate step.

## Assumptions and gaps (read before using)

- **Installer arguments are an assumption.** The installer script is not in this repository. The job calls it as
  `--panel-url <https url> --agent-key-file <path>` and expects the release to have `gse-agent-linux-install.sh` plus a
  `.sha256` asset. Compare with the real `gse-agent-linux-install.sh` and change `ssh_deploy_remote_steps('run_installer')` if it differs.
  The agent key is not given on a command line; if the installer only accepts a key as an argument or prompt, that needs a decision.
- No SSH jump host (`ProxyJump`) support: the panel host must reach the private address directly (for example over the VPN).
- A real SSH/SFTP session has not been run. Tests cover the logic with fakes plus real `ssh` against a closed port.
- `install/gse_panel.sql` does not contain the new table yet (it comes from migration 0017).
- Windows: not supported, not claimed.
- The installer's own `step=done` call to `agent_enroll.php` is not changed.

## Tests

`php tests/agent_deploy_test.php`

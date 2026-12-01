# FastDL file server

Goal: serve FastDL files from one static web host instead of a web daemon on every agent.
Each agent pushes a home's files with rsync (RPC `fastdl_sync`); the panel only stores settings and shows the URL.

## 1. Static vhost on the website host

- Create `fastdl.<domain>` with a plain static vhost. No PHP, no CGI, no directory listing.
- Document root: `/var/www/fastdl/`. Files land in `/var/www/fastdl/<home_id>/`.
- Serve over HTTPS. Players download from `https://fastdl.<domain>/<home_id>/...`.

## 2. Restricted rsync user

- Create a dedicated user, for example `fastdl`, with no password and no shell login other than rsync.
- Give it write access to `/var/www/fastdl/` only.
- In `~fastdl/.ssh/authorized_keys`, add one line per agent, each forced to `rrsync`:

      restrict,command="rrsync /var/www/fastdl" ssh-ed25519 AAAA... agent-name

  `rrsync` (shipped with rsync) refuses any path outside `/var/www/fastdl`.
- The public key of each agent is `<agent dir>/fastdl/id_ed25519.pub`. Copy it into the line above. Never copy the private key.

## 3. Panel settings

Fast Download admin, Advanced Settings for the remote server:

- Delivery: `File server`
- File server public URL: `https://fastdl.<domain>`
- File server rsync target: `fastdl@<host>:/` (rrsync already root-limits to `/var/www/fastdl`, so use the path as rrsync sees it; with the line above that is `fastdl@<host>:/`)

Delivery stays on `Agent web daemon (current)` until this is saved, so nothing changes by default.

## 4. Migration from the daemon

1. Set up the vhost and rsync user, add the agent keys.
2. Save the panel settings for one remote server.
3. On a test server open Fast Download, press **Sync FastDL**, and open the shown URL.
4. Press **Add to server.cfg** (adds `sv_downloadurl "<url>"` and `sv_allowdownload 1` only if missing), restart the game server.
5. Repeat per server, then stop the agent's FastDL daemon on that remote server.
6. To go back, set Delivery to `Agent web daemon (current)`.

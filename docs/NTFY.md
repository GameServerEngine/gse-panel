# ntfy push notifications

ntfy is **optional**. Without it every notification still shows in the panel (and goes by email where the panel emails today). ntfy only adds phone and browser alerts. If ntfy is off, not installed, or down, the panel notice is made first and nothing waits for ntfy.

## The design in short

- **Only the panel creates notifications.** It publishes to an internal address (`http://127.0.0.1:2586`, or a VPN address in `10.255.0.0/24`) with one **publish-only token** that can write to the `gse-*` topics and read nothing.
- **Agents do not publish to ntfy and hold no ntfy tokens.** Agents send events to the panel as they always did (`agent_event_receiver.php`); the panel decides who is told. Why: an agent runs on a customer-facing game host. A token there could be stolen and used to post fake alerts to everybody. The panel is the one place that knows who owns which server.
- **Customers can read their own notifications from anywhere.** Each panel user gets an ntfy account with **read-only** access to their own topic (`gse-u<id>-<20 hex>`). The Notifications page shows their links. Reading goes through the public read address, which Apache limits to GET/HEAD.
- **Admins** have three level topics: `gse-admin-blue` (information), `gse-admin-yellow` (warnings), `gse-admin-red` (problems). Each has its own read token, so an admin can subscribe to one, two or all three.
- ntfy refuses everything by default (`auth-default-access: deny-all`).

## Which event goes where

One table, `ntfy_event_levels()` in `modules/notifications/ntfy_helpers.php`.

| Level | Events | Owner topic | Admin topic |
|---|---|---|---|
| blue | start, stop, scheduled restart, task ok | yes | no |
| yellow | unresponsive, restart attempted, resource over-use, task failed once | yes | `gse-admin-yellow` |
| red | crash, automatic restart failed, crash loop, agent offline, backup failed, payment/billing failure | yes | `gse-admin-red` |

An unknown event counts as blue. Yellow and red are "issues": they go to the owner's own topic **and** the admin topic of their level. Priorities: blue = low, yellow = default, red = high.

Wired today: agent server events and tickets/billing notices. `backup_failed`, `resource_overuse`, `agent_offline` and payment failures are in the table but no code sends them yet (see `docs/TODO.md`).

## Settings (Administration > Notifications)

| Setting | Meaning |
|---|---|
| Enable ntfy | Off = panel notices only, no HTTP at all. |
| Internal publish address | Where the panel posts. Stored as `ntfy_base_url`. Must be localhost or a `10.255.0.0/24` VPN address, otherwise the page shows a warning (the token would cross an open network). |
| Public read address | What customers are given, e.g. `https://ntfy.gameserverengine.com` (`ntfy_public_url`). |
| Publish token | Pasted from the installer (`ntfy_publish_token`). Only the last 4 characters are ever shown. Leave the field empty to keep the saved one. |
| Check connection | Publishes a test message to `gse-admin-blue` with the publish token and says what happened (accepted, wrong token, nothing answering). |
| Create / Rotate token | One button per level (Blue, Yellow, Red). Shows the subscribe link and app login of that level. Rotating kills the old token. |

## How accounts are made (and why a helper)

The panel makes read-only accounts with a small helper on the ntfy host: `/usr/local/sbin/gse-ntfy-admin` (source `scripts/gse-ntfy-admin.sh`), run through `sudo` by the web user. It only accepts names starting with `gse-`, and a reader gets exactly one topic.

Why not ntfy's HTTP API: the open-source ntfy server has no HTTP call that creates users or access rules; user, access and token management is the `ntfy user`, `ntfy access` and `ntfy token` commands. The helper is a thin wrapper around them, works on every ntfy v2 release, and the panel and ntfy share one host. (I could not check the newest ntfy release from the build machine; if a future ntfy gets an admin user API, `ntfy_run_helper()` in `ntfy_accounts.php` is the one place to change.)

Per user, the panel keeps a row in `ntfy_user_tokens` (user id, token, password). Deleting a panel user removes the ntfy account and the row. The password is stored because the ntfy phone app signs in with a user name and password, not a token.

## How customers subscribe

The Notifications page has a button **Create my access**. After that it shows:

- **Web link**: `<public address>/<topic>/sse?auth=...`. `auth` is the text `Bearer <token>` written in URL-safe base64 without `=`; ntfy accepts it on subscribe addresses. Open it in a browser to watch alerts live, or use it in a script.
- **App**: in the ntfy app, add a subscription, choose "Use another server", enter the server address and topic, then sign in with the user name and password shown.
- **Make a new token** replaces both; the old ones stop working.

## How admins subscribe

On the admin page press **Create token** for each level you want. Use the stream link, or add the topic (`gse-admin-red` etc.) in the ntfy app with the user and password shown in that row.

## Install (`scripts/install-ntfy.sh`)

Needs the `ntfy` package already installed on the host. Run as root, can be run again:

    sudo bash scripts/install-ntfy.sh --public-url https://ntfy.gameserverengine.com

It writes `/etc/ntfy/server.yml` (auth file, deny-all, `base-url` = public address, listening on `127.0.0.1:2586`), creates the publish user (write-only on `gse-*`) and `gse-api-admin`, installs the helper and its sudo rule, writes an Apache example (`/etc/apache2/sites-available/ntfy-public.conf.example`, from `install/vhost-templates/ntfy-public.conf.tpl`), and prints the publish token. Re-running makes a new publish token.

ntfy has only one HTTP listen address, so it listens on `127.0.0.1` (the panel is on the same host and Apache proxies from there). To listen on the VPN address instead, add `--listen 10.255.0.X:2586` and use that as the publish address.

The Apache example allows GET, HEAD and OPTIONS (including websocket and SSE), and refuses PUT/POST/DELETE and the GET forms that publish (`/publish`, `/send`, `/trigger`). ntfy would refuse unauthorised writes anyway.

iOS note: for instant iOS pushes ntfy needs `upstream-base-url: "https://ntfy.sh"` in `server.yml`. Not set by the installer; add it if iPhone users need it.

## Switching the live core server over

1. Back up the config: `sudo cp -a /etc/ntfy/server.yml /etc/ntfy/server.yml.pre-gse` (the installer also keeps a `.bak-*` copy of a config it did not write).
2. DNS: create an A record `ntfy.gameserverengine.com` pointing at the core server's public IP. Get a certificate (for example `certbot --apache -d ntfy.gameserverengine.com`).
3. Update the panel files on core (the normal panel update). Run the panel module update so the `ntfy_user_tokens` table exists (Notifications module version 2).
4. Run `sudo bash scripts/install-ntfy.sh --public-url https://ntfy.gameserverengine.com` from the panel folder. Note the printed publish token. ntfy restarts; the old open topics stop working and existing phone subscriptions must be recreated.
5. Enable the Apache site: edit the certificate paths in the example, then `a2enmod ssl proxy proxy_http proxy_wstunnel rewrite headers`, `a2ensite ntfy-public`, `apache2ctl configtest`, `systemctl reload apache2`. Open port 443 if it is not open. The firewall rule for `2586` from the VPN can be removed (ntfy is on localhost now).
6. In the panel (Administration > Notifications): tick Enable, internal publish address `http://127.0.0.1:2586`, public read address `https://ntfy.gameserverengine.com`, paste the publish token, Save.
7. Press **Check connection**: it must say the test was accepted.
8. Press **Create token** for Blue, Yellow and Red; subscribe an admin phone to the levels you want; check that the Blue test message arrives.
9. Open My notifications as a customer, press **Create my access**, subscribe, and check that a ticket reply reaches the phone.
10. From outside the VPN check the public address refuses writes: `curl -i -d test https://ntfy.gameserverengine.com/gse-admin-blue` must not return 200.

Turn it off at any time by unticking Enable: notices keep working in the panel.

## Persistent game-configuration warning

The configuration synchronization check uses the existing Yellow administrative notifications and ntfy transports. One active issue is updated as files/database representations change; email is independent of ntfy. Reading/marking read does not resolve this issue. Successful import or explicit safe retirement resolves it, preserves the notice and resolution time in history, and permits a later new discrepancy to create a new notification. No cron job is added. Workflow and schema: [Game configuration management](GAME_CONFIGURATION_MANAGEMENT.md).

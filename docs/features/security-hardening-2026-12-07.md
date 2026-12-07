# Security hardening (2026-12-07)

What protects every GSE panel install, and what changed on GSE's own servers. The Security check page
(Settings > Security check) shows the state of each item on any install.

## Passwords (includes/password.php)
- New and changed passwords use `password_hash()` (bcrypt). MD5 is never written again: panel and store sign-up,
  admin user edit, store account page, store reset, panel lost-password, installer admin account.
- Existing MD5 values are wrapped in place by user_admin db_version 8 (`md5wrap:` + bcrypt of the MD5), so no plain
  MD5 is stored. The next sign-in (panel, store or API) replaces it with a plain modern hash. Nobody resets anything;
  people signed in at deploy time sign in once more.
- The panel lost-password link no longer carries the stored hash: it carries an HMAC of the account and its current
  hash with a panel secret (`panel_secret` setting), so it stops working once the password changes.
- Sign-in renews the session id (session fixation).
- Tests: `php tests/password_hashing_test.php`.

## Forms from other websites (includes/request_guard.php)
- Runs before every page: Apache `php_value auto_prepend_file` in the panel and store site configs (installer
  templates have it), and from includes/functions.php and the store bootstrap for older site configs.
- Session cookies: HttpOnly, SameSite=Lax, Secure over HTTPS (re-sent with these flags when a page started its
  session first).
- POST/PUT/PATCH/DELETE whose Origin (or Referer) is another site gets 403. Requests without either header
  (payment webhooks, agents, API, scripts) pass. Subdomains of the same domain count as one site.
- Not covered: actions done by plain GET links (TODO).
- Tests: `php tests/request_guard_test.php`.

## Web server (install/apache/, installer step harden_apache, default on)
- `zz-gse-hardening.conf`: ServerTokens Prod, ServerSignature Off, TraceEnable Off, Timeout 120, request read
  timeouts (slowloris), X-Content-Type-Options, Referrer-Policy. Site configs add X-Frame-Options SAMEORIGIN and HSTS.
- `evasive.conf`: mod_evasive, 30 requests/s for one page or 200/s in total from one address gives 403 for 60 s.
  Private networks are exempt on new installs; core exempts the VPN and 173.208.136.8-15.
- fail2ban (`30-gse.local`): gse-evasive bans flagged addresses for 1 hour; apache-botsearch/noscript ban scanners;
  the standard Apache jails read the Apache files. Debian's default backend (systemd journal) made every Apache jail
  on core watch nothing since 2026-11-11; fixed with backend = auto.
- `expose_php = Off`.
- `scripts/install-panel.sh` runs this by default (also with `--prereqs-only`); `--no-harden-apache` skips it.
  It only adds GSE's own files.

## Other
- check.php: command line always; in the browser only before install or for a signed-in administrator.
- Removed: modules/config_games/server_configs/database.sh (unused; had a MySQL password in it),
  modules/billing/tools/check_db_user.php (printed password hashes), the unused users_pass_hash code,
  `is_valid_login()`.
- Core: MySQL account testuser@% dropped. Leroy's live database settings use the VPN address 10.255.0.2.
- Verified on core: forms from another origin 403, same origin 200, Stripe webhook still reached; flood test
  (threshold lowered to 5 for the test) gave 403 and a firewall ban, then unbanned and restored to 30.

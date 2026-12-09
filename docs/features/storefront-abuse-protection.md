# Storefront abuse protection

Stops one person or a bot from filling the game machines with servers, farming coupons, mass-creating accounts or
guessing passwords. Settings: Billing > Order protection (`admin_config.php?s=config_protection`).

## Order limits (`modules/billing/includes/order_guard.php`)
`billing_order_guard($db, $prefix, $userId, $newServers, $payingInvoices)` is the one place these rules live.

| Rule | Default | Setting |
|---|---|---|
| Servers a new account may own (has not owned a server for 24 hours) | 5 | `billing_limit_servers_new` |
| Servers an account may own after 24 hours of owning a server | 10 | `billing_limit_servers_established`, `billing_limit_established_hours` (24) |
| VIP (no limit): owned a server for 30 days | becomes VIP automatically | `billing_vip_days` (30) |
| Admin | no limit | `users.users_role = 'admin'` |
| Unpaid new servers in the cart (invoices from the last 24 hours) | 2 | `billing_limit_unpaid` |
| Per-account override | none | `users.billing_server_limit` (admin page) |

**VIP** (2026-12-08): stored as `users.users_role = 'vip'`. Rules: `modules/billing/includes/vip.php` (pure functions
`billing_limit_for_account`, `billing_vip_is_due`; `billing_promote_vip` writes the role). "Owned since" is the earliest
`billing_orders.paid_ts` of the user (set when the order is paid, never changed; every paid order counts, also cancelled
or expired ones; unpaid orders have no `paid_ts`). Promotion runs on login (panel `index.php`, storefront `login.php`) and
inside `billing_order_guard` (adding to the cart and paying); no cron. A VIP is never demoted automatically; an admin sets
or removes VIP in User admin (role list). Everywhere else VIP acts as `user`: `panel_session_role()` in
`includes/user_roles.php` turns `vip` into `user` when the role is put in the session, and the Notifications user lists
accept both. A hand-set per-account limit still applies to a normal user (not to admin or VIP).
Migration `0039_server_limits_vip` / billing db_version 34 drops the old `billing_limit_established_days` setting and a saved
new-account limit of 3 (the old default).

"Running" means `billing_orders` with status `Active`, plus servers cancelled at once (`immediate`, not rejected)
in the last 24 hours, so buy, cancel for a refund, buy again cannot churn installs. Renewals (`home_id` > 0) and
service invoices are never limited.

Called with `$newServers > 0` from `add_to_cart.php` (unpaid and total limits), and with `0` plus the invoices
being paid from `api/create_order.php`, `api/paypal_checkout.php`, `api/stripe_checkout.php` and
`checkout_free.php` (total limit), all before money is taken. Capture and webhooks do not re-check: refusing
there would take payment without delivering. Refusals show on the cart page (`$_SESSION['billing_cart_notice']`).

## Coupons (`includes/coupon_helper.php`)
A coupon with usage type "One time" (the default) is used once per account; "Permanent" coupons may be used
again (renewals). `billing_coupon_redemptions` (primary key coupon + account) records each use;
`billing_coupon_record_use()` is the only place a use is counted (capture, free checkout, PayPal webhook).

## Accounts and sign-in
- Sign-up (`register.php`): 3 accounts per address per hour, username 3-32 safe characters, valid email,
  password at least 8 characters, Turnstile.
- Storefront sign-in (`login.php`): after 5 wrong passwords for one name from one address, 15 minutes wait. Turnstile.
- Password reset (`forgot_password.php`): 5 per address and 3 per name or email per hour. Turnstile. The page
  never says whether the account exists and never shows the link.
- Panel sign-in (`index.php`) keeps its own IP ban after repeated failures.
- Client error log (`api/log_error.php`): 30 per address per hour, 2 KB each, file rotated at 5 MB.

Rate limits use `billing_rate_limit` (bucket, SHA-256 of the key, fixed window); old windows are removed now and then.
Addresses come from `REMOTE_ADDR` only (no proxy in front of the panel; revisit if Cloudflare is added).

## Email verification (off by default)
`billing_email_verification = 1` makes new accounts confirm their email before ordering. The link
(`verify_email.php?token=`) holds a random token; only its SHA-256 is stored, it expires after 48 hours and works
once. Signed-in customers can ask for a new link (3 per hour). Existing accounts count as confirmed. Turning the
setting off lets waiting accounts order again. Leave it off until outgoing mail works (core has no mail server).

## Cloudflare Turnstile (off until keys are saved)
Free bot check, works without moving the site behind Cloudflare. Create a widget for the storefront domain at
dash.cloudflare.com > Turnstile and paste the site and secret keys on the admin page. With no keys every form
passes as before. The secret is never shown again; leave the field empty to keep it.

## Storage
Migration `sql/migrations/0035_storefront_abuse_protection.sql` and billing module step 32 (both safe to rerun):
`users.users_email_verified` (default 1), `users_email_verify_token`, `users_email_verify_expires`,
`users.billing_server_limit`, tables `billing_coupon_redemptions` and `billing_rate_limit`. Settings live in the
panel `settings` table.

## Tests
`modules/billing/tests/StorefrontAbuseMysqlTest.php` (real MySQL, 85 checks: migration twice, step 32 twice,
limits, cancel churn, overrides, coupons, verification tokens, rate limiter, Turnstile):

    GSE_PLACEMENT_TEST_SOCKET=/run/mysqld/mysqld.sock GSE_PLACEMENT_TEST_DB=gse_storefront_test_abuse \
      php modules/billing/tests/StorefrontAbuseMysqlTest.php

## Every install: mail and security check
- Settings has a **Send test email** button. Port 465 always uses SSL and 587 TLS (the save corrects a wrong choice).
  The first successful test turns on email confirmation for new store accounts; an admin can turn it off afterwards.
  Mail, Steam and reCAPTCHA secrets are no longer printed into the page (empty field keeps the saved value), and the
  settings form needs a session token (POST only).
- **Settings > Security check** (`home.php?m=settings&p=security`, `includes/security_check.php`) lists, with a fix
  for each: outgoing email, email confirmation, Turnstile, order limits, panel sign-in lockout, HTTPS, PHP errors
  shown, test/info pages in the panel folder, public phpMyAdmin/Adminer, and MySQL accounts open to any host.
- Fresh installs start with the panel sign-in lockout on (5 wrong passwords, 30 minutes) and the web installer's
  last page sends the admin to the Security check.
- Test: `php tests/panel_security_test.php`.

# Refund and performance policies

Storefront module (`modules/billing`). Code: `includes/policies.php` (rules, snapshot, wording, no database),
`includes/policy_store.php` (settings), `includes/cancellation_flow.php` (cancellation requests),
`classes/RefundProcessor.php` (one refund per payment), `includes/compensation.php` (outage compensation),
`tools/run_policies.php` (daily job). Schema: migration `0029_refund_performance_policies.sql` and billing module
`db_version` 24 (the same changes).

## What an administrator sets (Billing > Settings > Refund and performance policies)

| Setting | Values |
|---|---|
| Refund policy | No refunds, 7-day guarantee, 14-day guarantee, 30-day guarantee, Prorated refund, Manual administrator review |
| Full-refund days (prorated) | default 30 (`billing_config.refund_full_days`) |
| Pay refunds automatically | off by default |
| Performance policy | No guarantee, Manual review, Automatic compensation where measurable |
| Target | machine available at least this % of a day (default 99) |

The defaults are **prorated, 30 days, automatic payment off, no performance promise**. That is exactly how cancellation
worked before: a full refund in the first 30 days, then the unused part of the term, always approved by an administrator.
Nothing changes until an administrator picks something else.

## Presets

Refunds:

- **No refunds**: nothing is refunded. A cancellation still ends the service.
- **7/14/30-day guarantee**: the whole payment is refunded when the customer cancels within N days of the first payment, nothing after. A renewal does not restart the window.
- **Prorated refund**: everything in the first N days of the term, then the unused part of the term, by the day.
- **Manual administrator review**: an administrator decides the amount (the form is filled with the prorated amount as a suggestion).

Performance:

- **No guarantee**: nothing is promised, nothing is compensated.
- **Manual review**: a day below the target is queued under Billing > Cancellations ("Outages waiting for a decision"); the administrator adds the time or dismisses it.
- **Automatic compensation where measurable**: a day below the target adds the measured downtime to the service time. Never money.

## The snapshot (what the customer agreed to)

When an item is added to the cart, `add_to_cart.php` stores the current settings as JSON in `billing_invoices.policy_snapshot`.
When the invoice is paid, the lifecycle service copies it to `billing_orders.policy_snapshot`. Every later decision
(cancellation quote, automatic refund, compensation) reads the **order's snapshot**, never the live settings, so changing a
preset never changes an existing customer's terms. The cart and My Servers show the text of the snapshot.
An order with no snapshot (bought before this feature) is treated as the old rule: prorated, 30 days, administrator approval, no
performance promise.

## Refunds: when it is automatic, and how it is made safe

A request is paid without an administrator only when **all** of these are true: the request is "cancel now", the order's snapshot
has the automatic switch on, the preset is rule based (guarantee or prorated), the rule gives an amount above 0, and the payment is a
PayPal capture (`policy_payment_refund_problem`: method paypal, invoice paid, a real capture id, an amount and a currency).
Anything else stays in the queue under Billing > Cancellations, with the reason written on the request
(`refund_status = manual_required`). End-of-term cancellations are never automatic. Only PayPal payments are automatic; Stripe and
manual payments need an administrator (an administrator's approval can still refund a Stripe payment through the Stripe gateway).

Safety, in `RefundProcessor`:

- `billing_refunds` has a **UNIQUE key on `invoice_id`**: a payment can have one refund row, ever. A double click, a retry or a cron rerun finds the first row.
- Only one process can move a row from `queued/failed` to `pending` (one UPDATE that checks the old status) and only that process calls PayPal.
- A row stuck in `pending` (a crash during the call) is never sent again automatically; an administrator checks PayPal.
- The same provider request id (`refund-invoice-<id>`) and the amount stored in the row are used for every retry, so even a retry cannot refund twice at PayPal.
- The amount is capped at what was paid minus what was already refunded.
- Every call is written to `billing_refund_attempts` with its result (started, refunded, failed, error text, http code).
- The PayPal call is behind `RefundGatewayInterface`. Tests use `StubRefundGateway`; no test reaches the network, and no live PayPal call was made while building this.

A failed refund does not cancel the service; the request becomes `failed` and shows again in the queue for a retry.

## Performance: what is measured

Only the status history rollup `status_day` is used (`samples` and `up_samples` per machine and finished day, from the poller that asks
each agent for `status_sample`). It measures **whether the panel could reach the machine's agent**, not an individual game server's
uptime, and the wording says "the machine that hosts your server". A day counts only when it has at least half the samples a full day
would hold (`policy_min_day_samples`: `86400 / (agents x interval) / 2`). With fewer samples the day is not trusted: if the figure is
below target it goes to manual review, otherwise nothing is recorded. A day before the purchase is never counted.

`tools/run_policies.php` (daily cron) looks at the last 14 finished days. `billing_compensation` has a **UNIQUE key on
(`home_id`, `window_start`)**, so one day is compensated once however often the job runs. The time is added through
`BillingLifecycleService::applyServiceCredit`, which uses the same rules as an administrator changing the term; while a renewal invoice
is open it is refused and the row stays `deferred` and is retried by the next run.

Cron: `30 3 * * * php /var/www/html/GSE/Panel/modules/billing/tools/run_policies.php` (`--dry-run` changes nothing).

## Storefront wording

Every refund or uptime sentence is generated: placeholders `{refund_headline}`, `{refund_headline_caps}`, `{refund_claim}` and
`{performance_claim}` (website_placeholders.php), the homepage benefit tile, the content-profile trust card, the Refund Policy page
(`policy.php?p=refund`, generated text first, then the administrator's own text), the cart and My Servers. The hardcoded "30-day
money-back guarantee" and "no questions asked" texts were removed. `tests/PolicyStorefrontTest.php` fails if a fixed refund or uptime
claim reappears in a storefront file. A website document that was already saved with literal text keeps that text: edit it in
Billing > Website.

## Tests

`php modules/billing/tests/PolicyRulesTest.php` (rules, snapshot, wording), `RefundFlowTest.php` (processor and cancellation flow),
`CompensationTest.php`, `PolicyStorefrontTest.php` (settings, wording, no fixed claims), plus `BillingLifecycleServiceTest.php`
(snapshot copied to the order, service credit). The SQLite stand-in is `tests/policy_sqlite.inc`. MySQL was not run (see TODO).

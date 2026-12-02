# Refund and performance policies (storefront)

Status: code and SQLite-stand-in tests done on `working` (Claude, 2026-12-01). MySQL runs, browser check, a sandbox PayPal refund and the live update are NOT done.
Owner: Claude. Branch: `working`. Baseline commit: 6afac187. How it works: docs/REFUND_PERFORMANCE_POLICIES.md.

## Original request (summary)
Part A of the storefront remaining work. Refund presets (No Refunds, 7/14/30-day guarantee, Prorated, Manual review) in the billing admin config, mapping today's cancellation rule onto them without changing the default; snapshot of the agreed policy on the order at purchase; refunds through PayPal automatic only where the payment record supports it, idempotent (unique refund record per payment), never above what was paid, every attempt recorded, everything else to the admin queue, PayPal behind an interface with a stub, no live calls. Performance presets (No guarantee, Manual review, Automatic compensation where measurable) using only the agent uptime samples, compensation as service time never cash, manual review when not reliably measurable, snapshot on the order, no duplicate compensation for one outage window. Storefront text generated from the policies; hardcoded claims removed. Tests, docs, TODO, CHANGELOG, commits on `working`, no push, no deploy. Visual testing and MySQL work are part B.

## Acceptance criteria
1. Presets are admin settings; defaults (prorated, 30 days, automatic off, no guarantee) behave exactly as before.
2. New orders carry a snapshot; old orders get today's rule; a later setting change changes nothing for existing orders.
3. A payment can be refunded at most once; the amount never exceeds what was paid; each attempt is recorded; the gateway is an interface with a stub.
4. Automatic refund only for an automatic preset, switch on, PayPal capture; everything else waits in Billing > Cancellations with the reason.
5. A day of outage is compensated once; thin data goes to review; compensation is service time.
6. No fixed refund/uptime claim in storefront files; wording comes from the policies.

## Checkpoints
- 2026-12-01 (Claude): read AGENTS.md, docs/TODO.md, WORK_STATUS, the billing refund and cancellation code (admin_cancellations.php, RefundCalculator, PayPalGateway::refund), the status history rollups. Implemented policies.php, policy_store.php, RefundProcessor, cancellation_flow.php, compensation.php, tools/run_policies.php, migration 0029 and billing db_version 24, snapshot at add_to_cart and copy to the order, applyServiceCredit, the admin settings and cancellations pages, generated storefront text (placeholders, homepage tile, trust card, refund page, cart, My Servers). Tests passed: PolicyRulesTest, RefundFlowTest, CompensationTest, PolicyStorefrontTest, BillingLifecycleServiceTest, HomepageSettingsTest and every other test in modules/billing/tests, tests/resource_cpu_test.php, tests/capacity_calc_test.php. php -l clean. Not run: MySQL, the browser, any PayPal call.
- Behaviour change found and fixed: the old Approve button refunded the whole invoice (`total_due`) although the page showed the prorated figure. Approve now refunds the shown amount, which the administrator may edit (never above what was paid).
- Security fix found on the way: my_servers.php inserted a cancellation request for any home and order id in the POST. With automatic refunds that would be exploitable, so the server and order must now belong to the signed-in customer and to each other.

## Next safe action
Part B: run migration 0029 / billing db_version 24 on a MySQL copy, open Billing > Settings and Cancellations, order and cancel in the browser; run one sandbox PayPal refund with the sandbox keys (never live) before turning the automatic switch on.

## Uncommitted changes
None after the commits on `working` (see git log).

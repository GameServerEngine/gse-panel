# Task
Tickets and invoices create notifications; find out why the order site shows servers as unavailable.

## User Request
"Those would be notifications, right? They should cause a new notification to be created and then displayed. Tickets should also create a user notification. Right? And the order site in modules/billing still shows all servers unavailable, so something with the resource placement is still wrong."

## Problem
The dashboard card counted open tickets and unpaid invoices instead of showing events. The order site shows almost every offer as Unavailable.

## Root Cause
Notifications: nothing created a notification for a ticket reply or an invoice event. Order site: not a defect in one place. Run against the live database, placement_evaluate gives 4 of 319 offers placeable: 99 (host 7, game3, Windows) "host has no calibration"; 216 (hosts 8 and 9) "configuration outside temporary pilot policy". The gate fails closed until real calibrations and approved profiles exist (docs/GSE-RESOURCE-PLACEMENT-ROLLOUT.md, docs/TODO.md owner row). The pilot policy on hosts 8 and 9 expires 24 hours after verified_at.

## Repositories Inspected
gse-panel (working).

## Files Read
modules/billing/includes/storefront_locations.php, placement_store.php, modules/billing/classes/BillingLifecycleService.php and BillingRepository.php, modules/tickets/include/ticket.php and functions.php, modules/notifications/*, docs/GSE-RESOURCE-PLACEMENT-ROLLOUT.md. Live: agent_resource_snapshots, placement_host, catalog_offer via a read-only script on core.

## Files Changed
modules/notifications/user_notify.php (new), modules/notifications/ntfy_helpers.php (Latin-1 safe text), modules/tickets/include/ticket.php, modules/billing/classes/BillingLifecycleService.php, tests (user_notify_test, ticket_notify_test), CHANGELOG.md, docs/TODO.md.

## Architecture Decisions
- gse_notify_user (panel database object) and gse_notify_user_mysqli (plain mysqli, billing) keep an unread notification and push to the user's own ntfy topic when ntfy_enabled is 1. Neither throws and neither changes a caller's result.
- Ticket: Ticket::message() tells the ticket's owner when is_admin or is_automatic is set, unless the owner wrote it. The text only says something arrived.
- Billing: BillingLifecycleService::notifyCustomer after commit in createRenewalInvoice, processPaidInvoice (first payment only) and expireServer. Guarded by instanceof BillingRepository so the fake repositories in tests are unaffected.
- Placement logic was NOT changed: loosening it decides how much can be oversold, which is the owner's call.

## Validation Performed
php -l on changed files; all tests pass, including BillingLifecycleServiceTest and SupportTicketsTest unchanged, and the new tests. Not done: a real ticket reply, invoice or payment, a push to a phone.

## Git Commits
See git log on working.

## Remaining Work
Notifications for ticket closed, overdue invoice, suspension, new ticket for staff. Owner decision on placement (options in the chat and docs/TODO.md).

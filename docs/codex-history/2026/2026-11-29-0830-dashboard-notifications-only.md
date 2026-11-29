# Task
Declutter the dashboard (notifications only), hide the account and news items, and stop the loading ring that never stops.

## User Request
"The dashboard has too much clutter. Let's not display links to the user's servers and I think right now we can hide the account completely. The notification is what we want to show with an important icon when it's unread, only display unread links and the link to all notifications. We can hide the user menu item then. Same thing for news and the news menu item. And we have an order page on the modules/billing folder that needs the same display for the home page. And for some reason the spinning icon in the upper right is always spinning now, never stops."

## Problem
The dashboard showed Account Overview, a Notifications box with server/ticket/invoice counts, and Latest News; the menu had the username dropdown and News; the page-loading ring never stopped.

## Root Cause
Dashboard and menu: by design, now unwanted. Ring: the theme loads Pace 1.0.0 with defaults; its event-lag monitor needs the 50 ms timers to run within 3 ms of on time, which never happens on a phone in low power mode (the user's screenshots show the yellow battery), so Pace never reports done. This is the likely cause; it was not reproduced in a browser.

## Repositories Inspected
gse-panel (working). Production uses the SimpleBootstrap theme (settings.theme).

## Files Read
modules/dashboard/dashboard.php, home.php (menus and user menu), themes/SimpleBootstrap and MasterControlProgram layout.html, pace.min.js defaults, pace css files, includes/refreshed.php, modules/billing/index.php and my_account.php.

## Files Changed
modules/dashboard/dashboard.php, modules/notifications/functions.php (get_unread_notifications), home.php, themes/SimpleBootstrap/layout.html, themes/MasterControlProgram/layout.html, modules/dashboard/tests/dashboard_cards_test.php, CHANGELOG.md, docs/TODO.md.

## Architecture Decisions
- The Notifications card lists only unread notifications (newest five, "and N more"), each with an important icon, the unread count in the title, and a link "All notifications" to the Notifications page (current and expired). Servers, tickets and invoices counts are no longer in the card; Server status below it is unchanged.
- Account and news cards stay in the code but are off unless the settings dashboard_show_account / dashboard_show_news are 1. The username dropdown and the News menu item are hidden unless show_account_menu / show_news_menu are 1. Logout is always shown as its own link: hiding the whole dropdown would have removed it. Guests still see News on the login page.
- Pace options are set before pace.min.js loads: eventLag false, restartOnRequestAfter false, restartOnPushState false, ajax.trackWebSockets false.

## Validation Performed
php -l on changed files; php modules/dashboard/tests/dashboard_cards_test.php passes (13 checks); notifications and assistant tests unchanged. Not done: the dashboard, the menu or the ring in a browser or on the phone.

## Git Commits
See git log on working.

## Remaining Work
Order site home page: same Notifications card for signed-in customers (needs a decision, see docs/TODO.md). Confirm on the phone that the ring stops; if it still spins, look at which request is open (Pace tracks GET requests).

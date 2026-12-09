# Storefront menu, Support with Discord, sales copy and icons

Feature record for panel 2.48.1 (storefront pages in `modules/billing`). Branch `working`, baseline commit `c73a020a`. Owner: Claude. Reconciled and finished by Claude on 2026-12-05 UTC after the first session was cut off by a usage limit before it committed or wrote this record.

## Request and scope

Storefront cleanup: no Contact link, contact details only on the Support page, Discord on the Support page, shorter sales copy, icon feature cards, a compact game filter, and a simpler Development page.

## Acceptance criteria (all checked in code on 2026-12-05)

- Default menu is Home, Game Servers, Development, Documentation, Support. `contact.php` answers 301 to `support.php#contact`. The footer address block is gone. Company and Careers point to Support instead of printing the email.
- Support page shows a Discord card (invite link) or, when the Discord server id and channel id are both set, a lazy-loaded WidgetBot guest chat. Open a Ticket and the contact email stay. Account Info and Server Status cards are gone.
- Website > General has three new settings: Discord invite link (default https://discord.gg/vStZSvcM), Discord server id, Discord channel id. `billing_brand()` maps `discord_url` to `discord_invite`.
- `server_status.php` and `status_feed.php` are deleted (nothing signed-in used them and they showed how many servers and locations we run).
- Game list filter is two drop-downs (Location, Collections) next to the search box. Same filtering as before; `js/catalog_filter.js` and `css/header.css` carry the behaviour and style.
- Development page: the chosen service shows its order form once; the list below shows only the other services.
- Home and feature cards use short sales copy. The refund card text comes from the refund policy preset. Saved cards that still hold the old shipped text are upgraded; edited cards are kept.
- Feature cards use inline Lucide SVG icons from `includes/icons.php` (ISC licence). Old saved icon names are renamed on load.

## Validation (2026-12-05 UTC)

- `php -l` on every changed PHP file: clean.
- All 68 PHP tests in `modules/billing/tests` pass, and `ConfigurationViewTest.js` passes. Tests changed with this work: `PolicyRulesTest.php`, `PolicyStorefrontTest.php`, `StorefrontProductTest.php`.
- Searched the repository for links to the two deleted pages: none left. Not run: a browser check of the drop-downs, the icon cards and the Discord card on a real page.

## Left over, recorded in docs/TODO.md

- The public status snapshot (`includes/status_snapshot.php`, `status_collect.php`, `tools/refresh_status_snapshot.php`, `StatusSnapshotTest.php`, the cron line) is now unused by any page, and two comments still mention the deleted feed. It was left in place to keep this release scoped.
- `serverlist.php` is read-only for the Leroy account. Its drop-down markup is already in the file. The helper patch in `docs/patches/` is no longer needed and is not committed.

## State

Implemented, tested, committed (e1298820), pushed and deployed to core on 2026-12-05 UTC. Deploy details and the backup path are in the docs/TODO.md row "Deployed 2.48.1 to core". Not yet checked in a browser.

## Fix after release

The drop-downs stayed closed for visitors whose browser cached the previous `catalog_filter.js` (no version stamp on the script address). `serverlist.php` now adds `?v=<filemtime>`, as `css/header.css` already does. Reproduced in headless Chromium against the live page.

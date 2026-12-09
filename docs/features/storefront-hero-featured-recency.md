# Feature: storefront hero and global featured-game recency

## Original request
Replace the storefront hero artwork with an original tactical scene, center Configure Server buttons, and make the homepage center card the globally most recently viewed eligible game while randomly selecting distinct side cards.

## Scope
`modules/billing` only: local hero artwork/CSS, featured-card selection, valid public order-page view recording, and one bounded recency table.

## Owner and branch
Owner: Codex. Branch: `working`. No deployment requested.

## Acceptance criteria
Keep the existing headline/button, use local original artwork, center card actions, preserve catalog/pricing/order logic, and use bounded global recency with graceful fallbacks.

## Work log

### 2026-12-04 UTC — Codex
- Inspected the project instructions, storefront feature records, homepage renderer, product selection, order page, migrations, CSS, and tests.
- Implemented the local SVG tactical hero, global singleton recency storage, order-page recording, center-card placement, distinct random side selection, and centered card actions.
- PHP lint and homepage/settings tests pass. Browser/mobile rendering and live cross-session database checks remain unrun because no browser/database fixture is available here.
- Not deployed or pushed.

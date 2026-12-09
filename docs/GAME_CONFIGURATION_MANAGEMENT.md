# Game configurations, artwork and commercial offers

The filesystem, imported configuration records, commercial offers and agent availability are separate stages. An XML file is not proof of database import, a successful installation or a published offer. The Game Catalog reads `config_homes` with left joins to optional details/offers, so successfully imported configurations appear without creating prices or enabling sales.

## Administrator workflow

1. Apply the normal panel database migrations after installing an authorized release. Migration `0024_configuration_sync` creates tracking tables, adds notification issue/resolution fields and converts `config_homes` and `config_mods` to InnoDB. Fresh installations receive the same schema through `install/gse_panel.sql`. No baseline is seeded from filesystem discovery.
2. Open Administration > Game/Mod Config (`home.php?m=config_games`). The page has no status block: a small dismissible message appears only when a file is invalid, an import failed, a database record lost its XML or a retired configuration can be activated. The **Update Configs** button in the toolbar carries a count of files not imported yet. Every `NAME.xml` is live; pick a game in the searchable picker (or open `?m=config_games&home_cfg_id=ID`, or `&config_file=NAME.xml` for a file with no database row). Whether a game is rentable is decided only by the Game Catalog. `NAME.xml.inactive` is a manual work-in-progress state, set with the single **Mark as work in progress (.inactive)** / **Make live** action in the editor header; the editor opens and saves `.inactive` files, and they are neither imported nor sold.
3. Review discrepancies. **Update Configurations** imports valid files in bulk. Each file and its successful-import metadata commit together. Invalid/failed files remain listed; partial success never clears remaining warnings. Configuration/mod IDs and commercial settings are preserved. Mods from every OS block are imported, while home assignment and billing provisioning filter profiles to the selected agent OS. The destructive reset/truncate option is no longer offered.
4. Newly imported configurations are available in Administration > Billing > Game Catalog. Matching artwork is selected automatically. Missing artwork is shown separately and does not disable otherwise valid hosting.
5. Configure pricing, enabled offers, locations and agents separately. Existing operating-system, installation-permission and resource decisions still apply. Importing a configuration never creates an offer or chooses a price.

The first administrator update after migration establishes a trustworthy baseline for existing installations. A fresh installer uses this same bulk importer and records its actual successful imports immediately. Historic file counts and timestamps cannot prove a prior successful import. An existing database record without successful-import metadata therefore shows **baseline requires import**, rather than silently being marked synchronized.

## Detection and notification lifecycle

The existing status poller checks once per panel loop, outside individual agent reports and before the optional telemetry-enabled check. `configuration_check` stores the last report and a five-minute check time. A named database lock serializes checks, bulk imports, editor imports and retirement actions across processes. There is no new cron job and no XML synchronization scan on storefront requests.

The check validates XML against the existing schema, rejects DTDs and symbolic links, calculates SHA-256 hashes of actual file contents and compares stable game keys, configuration IDs, imported names/files and mod IDs/keys/names against actual database rows. Added/removed OS blocks are described explicitly; other OS-block edits change the content hash. Equal counts and changed timestamps do not substitute for comparison. Changes to pricing, customer settings or custom mod pre/post commands are not mistaken for XML import drift.

`configuration_import` contains only successfully imported hashes/source/identities, plus separately recorded failed attempts and explicit retirement state. A failed import rolls back and preserves the last successful state. The previous importer selected only default Linux mods: DayZ Mod, Operation Harsh Doorstop and Unreal Tournament 3 consequently lost Windows-specific profile choices. The import view now unions OS profiles without changing runtime XML views, and new profile assignments are restricted to the actual agent OS. Schema and provisioning paths are absolute so billing callbacks work outside the panel working directory. Missing game/mod rows can be repaired with their original recorded IDs; reused conflicting IDs require administrator intervention. A game-key change in an already imported filename also requires review. Filename renames with an unchanged stable key preserve IDs and safely reconcile the old filename after successful administrator import.

One existing Yellow notification represents the current issue. Its details are refreshed while the issue persists, and administrator recipients added later can see it. Reading it or marking all notifications read does not remove it from Current. Push/email are attempted once when the issue opens, using existing ntfy transports and the panel mailer; delivery failures are logged and do not stop polling. Email has a bounded timeout and works independently of ntfy. Repeated scans do not resend the same issue.

After successful reconciliation, the next forced check sets the existing notification's resolution timestamp and marks its recipients read. The notification remains in history and cannot be deleted through the ordinary notification-removal helper. A later new discrepancy creates a new notification. Ordinary notification read/history behavior is unchanged.

Checks also run after imports, supported XML editor/creator writes and post-update operations. Errors are contained and logged; unavailable status is never displayed as synchronized. The administration page uses the cached result when a full check is not yet due.

## Removed and retired configurations

Removing XML never automatically removes database configuration rows, customer servers, files, services, invoices, subscriptions or pricing. New orders for a missing or explicitly retired configuration are refused before the existing OS/resource checks. Existing installations can read the last successfully imported XML source from the manifest when the active file has disappeared.

The configuration status page offers two reviewed actions for a removed file:

- **Retain for existing installations** keeps configuration records, IDs and offers, records retirement and resolves the explained removal. Dependencies are checked across tables containing configuration/mod references, using current and archived IDs. Missing/inconsistent retained database records remain actionable discrepancies. If a required source backup is unavailable, restore and import the XML first.
- **Remove unused database configuration** is offered only when no references are found. The action checks dependencies again and removes only unused configuration/mod rows. It keeps a reconciliation marker/source history; it never deletes customer or commercial records.

Restoring a deliberately retired XML and running a bulk import does not reactivate its offers. After restoring/importing valid matching state, an administrator may use the separate **Make configuration active again** action; existing enabled offers and all resource/OS rules then apply again. No prices or offer-enabled flags are invented by these actions.

## One game artwork directory

Canonical files are `images/games/`; panel pages use the relative URL `images/games/<filename>` and billing/storefront pages build it with `panel_asset_url()`. The shared path/URL helpers serve catalog selection/previews, storefront cards, orders, game documentation and panel game-picture fallbacks. Server-signature rendering converts those public URLs to local filesystem paths and supports WebP as well as legacy formats. Catalog and order CSS preserve aspect ratios.

Use the XML basename for new artwork: `luanti.xml` → `luanti.jpg`, `cs2.xml` → `cs2.png`, or another supported JPEG/PNG/WebP extension. GIF remains supported for legacy references. Keep useful transparency. Existing filenames and administrator selections are retained. `images/game_image_aliases.json` supplies reviewed aliases in addition to the existing punctuation-normalized matching; there is no title-similarity guessing across editions. CS2 must not receive CS:GO artwork, nor ARK Ascended receive ARK Evolved artwork.

`images/game_image_sources.json` records the source path/URL, content hash, identity review and reuse information. All artwork added in this work is copied from existing repository assets. Legacy third-party reuse grants were not recorded and are **not newly established** by this consolidation. LinuxGSM's software license does not grant rights to third-party game artwork. No new external artwork was downloaded or hotlinked during this task. Documentation's generic letter tiles, a generic gear and the VMware-marked VirtualBox icon were not counted as matching game artwork.

Before adding external artwork, verify the game/edition and applicable publisher/media license. Save the actual local bitmap, record its original URL and reuse basis, decode it, inspect the identity/dimensions and retain the aspect ratio. Do not save HTML errors, hotlink images, stretch artwork or mark placeholders as coverage. File size, dimensions, actual format and quality flags are included in the audit. Two legacy `.jpg` files contain valid PNG data; their existing names/bytes remain supported and the actual format is reported.

Six existing 120×45 default images gained separate canonical `.jpeg` files using reviewed 460×215 headers already in the repository. The old `.jpg` selections were preserved. Fifteen existing named game/service icons were copied at 256×256. The sole billing-only image was retained. No existing canonical image was overwritten.

## Routing and release handling

The panel domain serves the canonical directory beneath its document root. A standalone storefront builds the picture URL with `panel_asset_url()`, so the existing `/panel/images` alias is enough and no separate `/images/games` alias is needed.

Existing production vhosts are not rewritten automatically. Before an authorized rollout, verify the actual deployed vhost configuration and HTTP image responses on **both** panel and storefront hosts. These live checks were blocked by DNS restrictions in this session; a correct filesystem path or rendered template is not production verification.

The redundant bundled `modules/billing/images/games` files are removed from the release tree. Post-update consolidation uses the recorded bundled hashes: only unchanged bundled duplicates, already verified in the canonical directory, are deleted. Custom legacy images are copied and retained as backups. A filename conflict preserves both images and safely updates explicit `catalog_game` selections to a distinct local filename. Canonical custom images are never overwritten by this consolidation. Both image paths are now covered by the updater's customizable-content protection.

The first upgrade still executes the previously installed updater. Its handling of customized image files must be verified before rollout; do not assume a new protection rule has retroactively changed already loaded old updater code. No production updater or vhost was changed in this task.

## Reusable audits

Run each PHP command individually under a timeout:

```bash
timeout 120 php tools/audit_game_images.php
timeout 120 php tools/audit_game_images.php --json
timeout 120 php tools/audit_game_images.php --strict
timeout 120 php modules/config_games/tests/ConfigurationSyncTest.php
timeout 120 php modules/billing/tests/GameImagesTest.php
timeout 120 php modules/config_games/tests/validate_server_configs.php
timeout 120 php tools/lgsm_xml/check_xml.php
```

The strict artwork command intentionally exits 1 while any XML lacks artwork or a file fails validation. Missing artwork remains independent of hosting availability. `tools/find_missing_game_icons.py` delegates to this same audit, so documentation placeholders no longer supply an alternative coverage count. The current unresolved list and quality flags are recorded in [the audit report](audits/game-catalog-2026-11-30.md).

```bash
python3 tools/lgsm_xml/audit_catalog.py --save-reference /tmp/linuxgsm-current.json
timeout 120 php tools/audit_game_catalog.php > /private/path/panel-catalog.json
python3 tools/lgsm_xml/audit_catalog.py --snapshot /private/path/panel-catalog.json
python3 tools/lgsm_xml/test_audit_catalog.py
```

The LinuxGSM audit fetches the website by default and fails explicitly if it cannot retrieve/fully parse the list. `--reference docs/audits/linuxgsm-2026-11-30-reference.json` performs an explicitly dated offline comparison. It never substitutes the saved import mapping for a current website list.

The PHP catalog snapshot targets the installation/checkout containing the tool. It enforces a read-only database transaction and exports selected game/offer/availability fields, not credentials, agent keys, customer rows or archived XML scripts. It exits 2 with database stages marked unknown when it cannot connect. Do not install unfinished feature code on production merely to run an audit. A production audit from an existing deployment still needs authorized read-only host/database access. Compare snapshots only after confirming which checkout/filesystem each describes.

Availability decisions use the existing placement rules. Enabled storefront cards and orderable products are reported separately; resource and telemetry restrictions are distinct. One offer per agent is different from one product grouped by XML filename. Counts of different XML game-name strings are not an independently deduplicated census of game titles.

Installation and runtime evidence are separate from XML validation and placeholder/startup-line checks. None of the game installation procedures were exercised against remote agents in this task. See [LinuxGSM tooling](../tools/lgsm_xml/README.md) for current-upstream method comparisons before installation testing.

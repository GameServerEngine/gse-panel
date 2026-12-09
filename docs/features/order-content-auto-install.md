# Ordered Server Content installs by itself, and config files (2026-12-09)

Owner: Claude. Branch: working. Baseline: 33807136. Not pushed, not deployed.

## Request
1. Content ticked on the order page (A3Wasteland - Altis, BEC) was never installed; the Server Content page kept saying "not installed yet". Install it automatically once the game install has finished, idempotent, requires first, results in server_content_manifest, failures visible, never blocking the game provisioning, reusing the existing install code.
2. configuration_files: the XML editor did not understand sections inside <os> blocks; Edit Configuration Files must be controlled by the XML only; arma3.xml declared files nothing creates; audit all game XMLs.

## Done (implemented and unit-tested; not run against a live agent)
- cron/cron-content.php (every minute, installed by install-panel.sh) -> modules/billing/includes/order_content_install.php. One step per server per run: wait while the game install or another install runs; record a finished content install (manifest); else start the next item whose requirements are installed. rsync items run on the agent; Server Bot items finish at once.
- Shared install code: scm_rsync_content_begin/complete/failed (server_content_rsync.php), scm_server_bot_install and scm_resolve_post_script (server_content_helpers.php). The Install page now calls the same functions. Fixed the stray ';' after the foreach in the old post-script code (only the last IP was checked).
- State is the existing server_content_install_history: 3 failed tries then given up; result_code 2 = given up at once (method not automatic, or blocked by a failed requirement), 3 = does not apply (BEC on a Linux server); code 3 also clears the notice.
- Failures go to the panel log ("order_content_install ...") and /var/log/gse-content.log.
- Editor: sections set inside <os> platform blocks are no longer offered as "not in this file"; the os card lists what each platform sets.
- editconfigfiles: button needs real <file> entries; missing declared files are listed as "not on the server yet" with Create; the edit page no longer creates an empty file by reading and makes the folder when saving.
- arma3.xml post_install creates every declared file if missing (Windows and Linux; BEC files Windows only).
- docs/plans/CONFIG_FILES_AUDIT.md and tools/audit_config_files.php.

## Findings
- BEC (server_bot template, module.php / scm_seed_server_bot_catalog) has an empty download URL and is Windows-only: installing it only writes _alsoRun.cmd, it does not deliver bec.exe. An admin must set a URL or place the files.
- A3Wasteland rsync content (repository/mods/a3wasteland-altis/) is only checked for the path rules here; whether the folder exists on files.vpn.isaserver.net and the agent accepts it is unverified.
- Its post script only edits profile/server.cfg when that file exists, which is why arma3.xml must create it.
- rsync_content_test.php has 3 failures that were already there.

## Next action
Order Arma 3 + A3Wasteland - Altis on the test panel; watch /var/log/gse-content.log and the Server Content page. Check BEC files and BEC download URL. Run the cron line on the test panel (not installed there yet).

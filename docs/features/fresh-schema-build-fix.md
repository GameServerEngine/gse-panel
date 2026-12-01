# Fresh schema build fix

Status: fix committed on `working` (Claude, 2026-12-01). Build and drift check pass on the dev MySQL scratch database. Not pushed, merged or deployed.
Owner: Claude. Branch: `working`. Baseline commit: 1be01d41.

## Original request (summary)
`scripts/build-schema.sh` fails at step [4/7] on a fresh build: billing `install_queries[8]` creates indexes on `server_homes.billing_enabled` and `server_homes.last_invoice_id`, which no step has created at that point. Fix the original step (idempotent column steps before the index steps, using the existing `billing_add_column_if_missing` helper), with the owner's column types. Do not change other versions, do not connect to production, do not push, merge or deploy. Regenerate `install/gse_panel.sql` and make `tests/check_schema_drift.php` pass.

## Acceptance criteria
1. `scripts/build-schema.sh` exits 0 on database `gse_schema_build_20261201` (dev MySQL, port 3307).
2. `php tests/check_schema_drift.php` exits 0 against the regenerated dump.
3. Every non-MySQL PHP test in `modules/billing/tests/` and `tests/` exits 0, or the failure is recorded with its cause.
4. `php -l` is clean on changed PHP files.
5. No "schema guard failed" line in the build log. (Not fully met, see Remaining.)

## Checkpoints
- 2026-12-01 22:13Z (Claude): read AGENTS.md, CLAUDE.md, docs/TODO.md, WORK_STATUS.md. Found the failing step. Added two steps to `install_queries[8]` in `modules/billing/module.php`: `billing_enabled TINYINT(1) NOT NULL DEFAULT 0` and `last_invoice_id INT NOT NULL DEFAULT 0`.
- Build run 1: exit 0. One "schema guard failed" line on pass 1 (`billing_status`), then the step applied on pass 2.
- Drift check failed with 97 "MISSING" tables. Cause: `tests/check_schema_drift.php` looked for literal names such as `` `addons` ``, but the dump writes `` `DB_PREFIXaddons` `` (and lowercase names on this server). The check failed on HEAD too. Fixed the match (prefix placeholder, case-insensitive). One more table (`adminExternalLinks`, stored as `adminexternallinks`) then matched. Drift passes.
- Test sweep: all non-MySQL PHP tests exit 0 except `tests/map_images_test.php` (needs `uploads/map_images/999999/`, a test-setup issue).

## Architecture decisions
- Columns added in billing step 8 (as the owner asked) even though gamemanager install steps 2 and 3 also add them. The new steps are idempotent, so both paths are safe.
- The checker fix is a test-side change: the dump's naming convention is the source of truth, and the checker was comparing against a form the dump never uses.
- `billing_status` is left alone: the owner's column list did not include it, and its type should not be guessed.

## Validation performed
- `scripts/build-schema.sh --host=127.0.0.1 --port=3307 --db=gse_schema_build_20261201 --out=install/gse_panel.sql`: exit 0. Log shows one guard line for `billing_status` on pass 1 (retried successfully).
- `php tests/check_schema_drift.php`: PASS, 98 module tables checked.
- Test loop over `modules/billing/tests/*.php` and `tests/*.php` (skipping *Mysql*): only `tests/map_images_test.php` fails (environment).
- `php -l` clean: `modules/billing/module.php`, `tests/check_schema_drift.php`.
- Not run: MySQL-only tests (skipped by instruction), any browser check, any production contact.

## Remaining
- Decide whether to add a `billing_status` step to billing step 8 to remove the pass-1 guard line (owner decision on the column definition).
- Fix the map-images test setup.
- Commit: see Git commit in the history record.

Next safe command: `git log -1 --oneline` to confirm the commit, then `php tests/check_schema_drift.php`.

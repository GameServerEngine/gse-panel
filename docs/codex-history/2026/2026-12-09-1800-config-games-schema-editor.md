# Task

## User Request
Game/Mod Config page: keep layout and behaviour, add (1) tag order decided by the schema, (2) schema-derived templates for adding/editing tags with hints and examples, (3) live validation in the browser plus an admin-only AJAX full-document check with plain-language errors; Save blocked on errors, never write an invalid file.

## Problem
Only root-level additions were ordered; platform blocks and nested tags followed input order. Added tags were empty blocks or hand-written skeletons. Errors were raw libxml text and only shown after saving.

## Root Cause
Order was applied by one helper at one level; the schema was parsed in several places and partly hand-copied (order list, platform tags, skeletons).

## Repositories Inspected
gse-panel only (config_games module, includes/view.php, home.php AJAX pattern, js/modules).

## Files Read
modules/config_games/*.php, schema_server_config.xml, tests, includes/navig.php, includes/view.php.

## Files Changed
See docs/features/config-games-schema-editor.md.

## Architecture Decisions
One schema model (schema_model.php) feeds ordering, skeletons, JSON for the page and validation; the XML box stays the posted source of truth and the form edits it; the AJAX check reuses config_games_edit_dom and schemaValidate; no new tables.

## Validation Performed
php -l, node --check, config_games tests, billing and tests/*.php, validate_server_configs, headless Chromium smoke test against a static render with a PHP-backed stand-in for the AJAX answer.

## Git Commits
Release 2.50.0 commit on working (see git log).

## Remaining Work
Real-browser check on the test panel (live AJAX route, themes, narrow width), deploy.

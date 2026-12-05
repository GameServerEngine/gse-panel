# Task

Fix the wonky admin AI Assist Brain/Effort controls.

## User Request

Should be side by side; three brains; effort Medium or High; yellow warning icon on High and the top brain.

## Problem

Groups stacked with large underlined headings in the panel theme; Effort offered Minimal/Average/Die Trying.

## Root Cause

fieldset/legend restyled by Bootstrap-style theme rules; the two groups needed about 540 px on one row.

## Repositories Inspected

gse-panel (modules/assistant).

## Changes

assistant_ui.php (div/span radiogroups), assistant_chat.css (side-by-side, yellow warning), assistant_settings.php (Medium/High labels, assistant_effort_choices()), assistant_brain_effort_test.php.

## Verification

All assistant tests pass; Playwright render in three themes at 1100/418/340 px shows both groups on one row without overflow.

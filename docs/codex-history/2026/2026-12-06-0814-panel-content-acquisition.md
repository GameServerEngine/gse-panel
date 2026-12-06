# Task
Record Panel-managed content acquisition as planned work.

## User Request
Make acquisition part of the Panel, point it to storage and download files; add idea to GSE Panel TODO lists.

## Problem
Current bulk acquisition is driven by temporary external scripts.

## Root Cause
Panel-owned acquisition workflow is not yet implemented.

## Repositories Inspected
GSE Panel only; documentation scope.

## Files Read
AGENTS.md, CLAUDE.md, parent AGENTS.md, TODO.md, docs/TODO.md, docs/WORK_STATUS.md, docs/features/server-content-rsync.md.

## Files Changed
TODO.md, docs/TODO.md, docs/WORK_STATUS.md, docs/features/panel-content-acquisition.md, this history record.

## Architecture Decisions
Panel owns storage selection and jobs; existing workers execute; reuse repository conventions, private staging and Ask AI indexing.

## Validation Performed
Documentation references and TODO row checked; git diff --check required before commit. No runtime tests needed for planning-only changes.

## Git Commits
GSE Panel baseline 5d5f128e79d947c2a744f67d7f610f9109f48c6e; focused documentation commit follows validation.

## Remaining Work
Implementation is not authorized by this TODO task. Existing unrelated docs/patches/ left untouched.

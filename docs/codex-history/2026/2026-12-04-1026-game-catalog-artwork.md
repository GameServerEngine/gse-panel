# Task

## User Request
Add four previously approved images and sixteen additional game banners to gse-panel/images/games on dev for GitHub.

## Problem
Twenty requested games lacked canonical artwork.

## Root Cause
Matching image files were missing; four generated assets had not reached dev.

## Repositories Inspected
GSE panel, working branch.

## Files Read
AGENTS.md, parent instructions, catalog resolver, image audit and source manifest, matching XML files, feature and status records.

## Files Changed
20 canonical JPEGs in images/games, images/game_image_sources.json, TODO, WORK_STATUS, feature record and this history.

## Architecture Decisions
Retain existing basename-based resolver; no unnecessary XML or database modifications. Preserve four generated images, use verified game-specific Steam headers for fifteen titles, developer screenshot with title for original BrainBread. Record provenance without claiming third-party rights.

## Validation Performed
GameImagesTest passed all 32 checks. Audit verified 20/20 requested games resolve to exact valid JPEGs, 53/73 total matches, zero invalid images. Four generated transfers matched expected SHA-256 hashes.

## Git Commits
GSE panel: commit together with the artwork and source manifest on working; this record is included in that commit.

## Remaining Work
Live storefront display and production deployment not performed. Review third-party redistribution rights; remaining 20 unrelated missing images.

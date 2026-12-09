# Task

## User Request

Implement storefront abuse protection in modules/billing, including order guards, coupon redemption limits, verification/challenges, rate limits, bounded error logs, migration 0035, tests, documentation, and a local commit without push/deploy.

## Problem

Customer-facing order and public endpoints could reserve capacity, reuse coupons, create unverified accounts, brute force authentication, and write unbounded client logs.

## Root Cause

There was no shared admission guard, redemption ledger, common limiter/challenge helper, or bounded log writer.

## Repositories Inspected

Panel repository `/home/dev/projects/gse-panel`; no agent repository changes were needed.

## Files Read

AGENTS.md, `/home/dev/projects/AGENTS.md`, docs/TODO.md, docs/WORK_STATUS.md, billing module/bootstrap/module/order/payment/coupon files, migrations 0031/0034, install schema.

## Files Changed

Codex started the guard, migration, step 32 and log limits. Claude rewrote the guard (double counting, wrong established-account rule), migration 0035 (MySQL 8 has no ADD COLUMN IF NOT EXISTS), the coupon ledger, sign-up/sign-in/reset limits, verification, admin page and tests. See docs/features/storefront-abuse-protection.md.

## Architecture Decisions

Use prepared statements for runtime checks; keep all customer admission logic in `billing_order_guard`; use hashed IP/account keys in `billing_rate_limit`; skip Turnstile only when no secret is configured.

## Validation Performed

php -l on all changed files; StorefrontAbuseMysqlTest 85/85 on MariaDB; all billing tests pass; schema drift check passes.

## Git Commits

Repository

Commit

Hash

Pending local commit after validation.

## Remaining Work

Complete the requested auth, admin, coupon transaction, capture/webhook, tests, and schema snapshot work; then run validation and commit locally.

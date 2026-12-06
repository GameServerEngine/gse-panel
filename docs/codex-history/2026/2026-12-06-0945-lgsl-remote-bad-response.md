# Task

Game Monitor showed "REMOTE LGSL: BAD RESPONSE" and nothing else after the server row once queries were enabled.

## User Request

"I enabled the queries on the panel settings and get this on every game" (screenshot of the Nasdara server on the Game Monitor).

## Problem

The page ended right after the first server row.

## Root Cause

Panel setting remote_query is 1 on core, so LGSL sends the query to the game host's agent (remote_query RPC). The agent returns nothing (it needs php-cgi and its bundled php-query scripts; -1 otherwise), and lgsl_query_feed() called exit("REMOTE LGSL: BAD RESPONSE"), which stops the whole page.

## Repositories Inspected

gse-panel (protocol/lgsl, includes/lib_remote.php, modules/gamemanager), gse-agent-linux (agent_core.pl remote_query).

## Changes

protocol/lgsl/lgsl_protocol.php: return false instead of exit(); includes/tests/lgsl_remote_query_failure_test.php; CHANGELOG.md; docs/TODO.md.

## Verification

php includes/tests/lgsl_remote_query_failure_test.php passes. Why the agents give no answer is not yet confirmed on the game hosts.

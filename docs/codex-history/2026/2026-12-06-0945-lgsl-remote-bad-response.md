# Task

Game Monitor showed "REMOTE LGSL: BAD RESPONSE" and nothing after the first server row once queries were enabled; then remove the Remote query feature everywhere.

## User Request

"I enabled the queries on the panel settings and get this on every game", then "we are not going to ever use it. I dont like dead code. I would suggest we remove it across the board."

## Problem

The page ended right after the first server row.

## Root Cause

Panel setting remote_query was 1 on core, so LGSL sent the query to the game host's agent (remote_query RPC). The agent returned nothing (it needs php-cgi and its bundled php-query scripts) and lgsl_query_feed() called exit(), which stops the whole page. Direct queries from core work (Nasdara answered through GameDig from core).

## Repositories Inspected

gse-panel, gse-agent-linux, gse-agent-windows (agent_core.pl remote_query, php-query).

## Changes

Panel: removed the remote_query branch and home_info parameter in protocol/lgsl/lgsl_protocol.php, RemoteLibrary::remote_query(), the setting on the settings page, LANG_remote_query and LANG_remote_query_info in 20 language files. Agents: see their own records. An interim one-file fix (return false instead of exit) was deployed to core first; the removal is not deployed.

## Verification

php -l on the edited files; tests/game_query_port_test.php, includes/tests/gameq_library_test.php and includes/tests/gamedig_query_test.php pass. No leftover remote_query reference in gse-panel code.

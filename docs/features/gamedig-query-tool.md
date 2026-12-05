# GameDig query tool

Goal: use GameDig, installed as a real tool beside LGSL and GameQ, to get a live status of a hosted game server from the CLI and from PHP.

## What exists
- `protocol/gamedig/` bundled GameDig 5.3.3 (one file), `query.mjs` wrapper, `gamedig_lib.php`, `gamedig_types.php`, `README.md`, `build.sh`.
- `protocol/query.php`: provider `gamedig` (type from `gamedig_query_name` or from `game_key`, query port from `query_port`).
- `scripts/gamedig_status.php`: `--type` or `--game`, `--coverage`, `--list`.
- `includes/tests/gamedig_query_test.php`.

## Decisions
- Mods and servers built on another game use the base game's type (Arma 2 OA mods use `a2oa`, Counter-Strike and Half-Life mods use their base). Steam and GoldSrc games without their own GameDig id use `protocol-valve`.
- Bundled with esbuild so the panel needs only `node`, not npm. No node means GameDig is simply unavailable.
- The monitors were not changed. The game XML schema has no `gamedig` protocol yet (see TODO).

## Coverage (from the XML configs)
All 73 active game XMLs get a type. Of the 154 inactive ones, the ones with no type are old-protocol or non-game entries (Teeworlds, QuakeWorld, ET: Legacy, Shoutcast, SinusBot, VirtualBox and similar).

## Verified
Offline: every type id exists in the bundle; a live query against a fake Steam server returns name, map and max players; bad type, host and port are refused. NOT verified: a real game server per family.
